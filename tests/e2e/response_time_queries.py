#!/usr/bin/env python3
"""Qualify the response time queries on a disposable ClickHouse: correct numbers, then speed at volume.

Both parts go through the application's own store, from a core container whose database is in-memory SQLite. The development
ClickHouse and databases are never touched. Run from the repository root:

    python3 tests/e2e/response_time_queries.py [--events 5000000] [--combinations 2000] [--days 90]

The same dataset then runs every other view that ranks request paths, which must stay inside the query memory limit and still
count the busiest paths exactly.

Correctness uses a domain with known timings, including rows with no recorded timing. Speed seeds raw events for the last 24
hours and hourly rollup history, then times each component (overall plus one breakdown) against its shared deadline.
"""
from __future__ import annotations

import argparse
import contextlib
import json
from pathlib import Path
import subprocess
import time
import uuid

import yaml

from docker_images import ensure_image

ROOT = Path(__file__).resolve().parents[2]
PASSWORD = 'isolated-clickhouse'
COMPOSE = ['docker', 'compose', '-f', 'compose.dev.yml', '-f', 'compose.test.yml']
KNOWN_DOMAIN = 999

PRELUDE = r"""
use App\Models\Domain;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Refusing to run outside in-memory SQLite.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$domain = fn (int $id) => Domain::query()->forceCreate(['id' => $id, 'name' => "d{$id}.example.test", 'display_name' => "d{$id}", 'revision' => 1]);
$store = app(AnalyticsStore::class);
$to = CarbonImmutable::now('UTC');
"""

CORRECTNESS = r"""
$known = $domain(999);
foreach (['hourly' => 1, 'daily' => 6] as $source => $days) {
    $range = ['from' => $to->subDays($days), 'to' => $to];
    echo "RESULT {$source} " . json_encode($store->responseTimes($known, $range)) . "\n";
}
$day = ['from' => $to->subDay(), 'to' => $to];
echo "RESULT path " . json_encode($store->responseTimes($known, $day, 'path')) . "\n";
"""

PATH_VIEWS = r"""
$domains = array_map($domain, range(1, 20));
$day = ['from' => $to->subDay(), 'to' => $to, 'raw' => true];
$views = [
    'top-urls one domain' => fn () => $store->topUrls($domains[0], $day),
    'top-urls twenty domains' => fn () => $store->topUrls($domains, $day),
    'focus traffic' => fn () => $store->investigation(null, $day, $day, 'traffic'),
    'focus cache' => fn () => $store->investigation(null, $day, $day, 'cache'),
    'focus origin' => fn () => $store->investigation(null, $day, $day, 'origin'),
    'security paths' => fn () => $store->aggregate($domains[0], $day, 'security-paths'),
    'security paths all domains' => fn () => $store->aggregate(null, $day, 'security-paths'),
    'blocked paths' => fn () => $store->blockedBreakdown($domains[0], $day, 'path'),
];
foreach ($views as $name => $view) {
    $started = hrtime(true);
    try {
        $view();
        $outcome = 'ok';
    } catch (Throwable $error) {
        $outcome = 'FAIL ' . class_basename($error);
    }
    echo "VIEW {$name}|" . (int) ((hrtime(true) - $started) / 1e6) . "|{$outcome}\n";
}
try {
    echo 'HOT ' . json_encode(array_slice($store->topUrls($domains[0], $day), 0, 3)) . "\n";
} catch (Throwable $error) {
    echo "HOT []\n";
}
"""

SPEED = r"""
$domains = array_map($domain, range(1, 20));
$scopes = ['one domain' => $domains[0], 'twenty domains' => $domains, 'all domains' => null];
foreach ([1, 7, 30, %(days)d] as $days) {
    foreach ($scopes as $name => $scope) {
        foreach (['hostname', 'country', 'edge', 'path'] as $by) {
            $range = ['from' => $to->subDays($days), 'to' => $to];
            if ($by === 'path' && $days > 1) {
                continue;
            }
            $component = $store->withinWidgetBudget();
            $started = hrtime(true);
            try {
                $component->responseTimes($scope, $range);
                $rows = count($component->responseTimes($scope, $range, $by));
                $outcome = "ok {$rows}";
            } catch (Throwable $error) {
                $outcome = 'FAIL ' . class_basename($error);
            }
            $milliseconds = (int) ((hrtime(true) - $started) / 1e6);
            echo "TIMING {$days}d|{$name}|{$by}|{$milliseconds}|{$outcome}\n";
        }
    }
}
"""


def run(*args: str, check: bool = True, timeout: int = 900) -> subprocess.CompletedProcess[str]:
    return subprocess.run(args, check=check, text=True, capture_output=True, timeout=timeout, cwd=ROOT)


@contextlib.contextmanager
def isolated_store(user: str = 'cdnf', password: str = PASSWORD):
    """A disposable ClickHouse with the product schema, and a core container that reads it through in-memory SQLite.

    Yields (query, tinker): SQL run on that ClickHouse as the administrator, and PHP run after PRELUDE in the application,
    which connects as `user` (the production reader account is `cdnf_reader` with password `isolated-reader`).
    """
    image = yaml.safe_load((ROOT / 'compose.prod.yml').read_text())['services']['clickhouse']['image']
    ensure_image(image)
    name = 'cdnf-timing-' + uuid.uuid4().hex[:10]
    app = name + '-app'

    def query(sql: str) -> str:
        return run('docker', 'exec', name, 'clickhouse-client', '--user', 'cdnf', '--password', PASSWORD, '--query', sql).stdout.strip()

    # Checks that need another account run clickhouse-client in this container themselves.
    query.container = name  # type: ignore[attr-defined]

    def tinker(code: str) -> str:
        return run('docker', 'exec', '-e', f'CLICKHOUSE_URL=http://{name}:8123', '-e', f'CLICKHOUSE_USER={user}',
                   '-e', f'CLICKHOUSE_PASSWORD={password}', '-e', 'CLICKHOUSE_ZONES_PASSWORD=isolated-zones', app, 'php', 'artisan', 'tinker', '--execute', PRELUDE + code).stdout

    run('docker', 'network', 'create', '--internal', name)
    try:
        run('docker', 'run', '-d', '--name', name, '--network', name, '--memory', '4g',
            '-e', 'CLICKHOUSE_DB=cdnf', '-e', 'CLICKHOUSE_USER=cdnf', '-e', f'CLICKHOUSE_PASSWORD={PASSWORD}',
            '-e', 'CLICKHOUSE_DEFAULT_ACCESS_MANAGEMENT=1',
            '-e', 'GRAFANA_CLICKHOUSE_PASSWORD=isolated-grafana', '-e', 'CLICKHOUSE_INGEST_PASSWORD=isolated-ingest',
            '-e', 'CLICKHOUSE_READER_PASSWORD=isolated-reader', '-e', 'CLICKHOUSE_ZONES_PASSWORD=isolated-zones',
            '-v', f'{ROOT}/docker/clickhouse/init.sql:/docker-entrypoint-initdb.d/10-init.sql:ro',
            '-v', f'{ROOT}/docker/clickhouse/users.d/grafana.xml:/etc/clickhouse-server/users.d/grafana.xml:ro',
            '-v', f'{ROOT}/docker/clickhouse/users.d/telemetry.xml:/etc/clickhouse-server/users.d/telemetry.xml:ro', image)
        for _ in range(90):
            if run('docker', 'exec', name, 'clickhouse-client', '--user', 'cdnf', '--password', PASSWORD,
                   '--query', 'SELECT count() FROM cdnf.edge_traffic_daily', check=False).returncode == 0:
                break
            time.sleep(1)
        else:
            raise RuntimeError('Isolated ClickHouse did not initialize')
        # The image restarts once after its init scripts.
        time.sleep(5)
        run(*COMPOSE, 'run', '-d', '--no-deps', '--name', app, '--entrypoint', 'sleep', 'core', '1800')
        run('docker', 'network', 'connect', name, app)

        yield query, tinker
    finally:
        run('docker', 'rm', '-f', app, check=False)
        run('docker', 'rm', '-f', name, check=False)
        run('docker', 'network', 'rm', name, check=False)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--events', type=int, default=5_000_000, help='raw events in the last 24 hours')
    parser.add_argument('--combinations', type=int, default=2000, help='rollup rows per hour of history')
    parser.add_argument('--days', type=int, default=90, help='days of hourly rollup history')
    options = parser.parse_args()

    with isolated_store() as (query, tinker):
        # Known timings 1..100 ms, origin 1000..1039 ms on the first 40, and 50 rows with no recorded timing.
        for age in ('1 HOUR', '3 DAY'):
            query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, method, path, status, event_type, server_protocol, request_time_ms, origin_latency_ms) '
                  f"SELECT now64(3) - INTERVAL {age}, {KNOWN_DOMAIN}, 'known.example.test', 'GET', '/known', 200, 'request', "
                  "if(number < 100, 'h2', ''), if(number < 100, number + 1, 0), if(number < 40, 1000 + number, NULL) FROM numbers(150)")
        results = {}
        for line in tinker(CORRECTNESS).splitlines():
            if line.startswith('RESULT '):
                _, source, payload = line.split(' ', 2)
                results[source] = json.loads(payload)
        assert set(results) == {'hourly', 'daily', 'path'}, results
        for source, rows in results.items():
            copies = 2 if source == 'daily' else 1
            assert len(rows) == 1, (source, rows)
            row = rows[0]
            assert row['total_requests'] == 100 * copies and row['origin_requests'] == 40 * copies, (source, row)
            for key, expected in {'total_p50_ms': 50, 'total_p95_ms': 95, 'total_p99_ms': 99,
                                  'origin_p50_ms': 1020, 'origin_p95_ms': 1037, 'origin_p99_ms': 1039}.items():
                assert abs(row[key] - expected) <= 2, (source, key, row[key], expected)
        print('correctness passed: ' + json.dumps(results))

        query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, method, path, status, cache_status, country, edge_id, event_type, server_protocol, request_time_ms, origin_latency_ms, security_action) '
              f"SELECT now64(3) - toIntervalSecond(intDiv(number * 86000, {options.events})), 1 + number % 20, concat('h', toString(number % 200), '.example.test'), 'GET', "
              "concat('/p/', toString(cityHash64(number) % 200000)), if(cityHash64(number, 3) % 4 = 0, 502, 200), 'MISS', concat('C', toString(number % 50)), concat('edge-', toString(number % 8)), 'request', 'h2', "
              f"cityHash64(number, 1) % 2000, if(number % 3 = 0, cityHash64(number, 2) % 1500, NULL), if(cityHash64(number, 4) % 4 = 0, 'block', 'allow') FROM numbers({options.events})")
        # Three paths far busier than the long tail: the ranking must find them and count them exactly.
        for path, requests in (('/hot/first', 3000), ('/hot/second', 2000), ('/hot/third', 1000)):
            query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, path, status, event_type, server_protocol, request_time_ms) '
                  f"SELECT now64(3) - INTERVAL 1 HOUR, 1, 'h0.example.test', '{path}', 200, 'request', 'h2', 5 FROM numbers({requests})")
        # Raw events expire after seven days, so older history goes straight into the hourly rollup; the daily view follows it.
        for day in range(2, options.days + 1):
            query('INSERT INTO cdnf.edge_traffic_hourly (interval_start, domain_id, hostname, country, edge_id, protocol, status, requests, origin_latency_samples, edge_latency_q, origin_latency_q) '
                  f"SELECT toStartOfDay(now()) - INTERVAL {day} DAY + toIntervalHour(intDiv(g, {options.combinations})) AS hour, 1 + c % 20, concat('h', toString(c % 200), '.example.test'), "
                  "concat('C', toString(c % 50)), concat('edge-', toString(c % 8)), 'h2', 200, count(), count(), "
                  'quantilesTDigestState(0.5, 0.95, 0.99)(toUInt32(cityHash64(number) % 2000)), quantilesTDigestState(0.5, 0.95, 0.99)(toUInt32(cityHash64(number, 2) % 1500)) '
                  f'FROM (SELECT number, intDiv(number, 3) AS g, g % {options.combinations} AS c FROM numbers({24 * options.combinations * 3})) GROUP BY hour, c')
        counts = {table: int(query(f'SELECT count() FROM cdnf.{table}')) for table in ('edge_events', 'edge_traffic_hourly', 'edge_traffic_daily')}
        print('seeded rows: ' + json.dumps(counts))

        output = tinker(PATH_VIEWS).splitlines()
        views = [line.removeprefix('VIEW ') for line in output if line.startswith('VIEW ')]
        print('path view|milliseconds|outcome')
        print('\n'.join(views))
        hot = json.loads(next(line for line in output if line.startswith('HOT ')).removeprefix('HOT '))

        lines = [line.removeprefix('TIMING ') for line in tinker(SPEED % {'days': options.days}).splitlines() if line.startswith('TIMING ')]
        assert lines, 'no timings were reported'
        print('range|scope|breakdown|milliseconds|outcome')
        print('\n'.join(lines))
        failed = [line for line in views + lines if '|FAIL' in line]
        assert not failed, f'components over their deadline or refused by a query limit: {failed}'
        assert [(row['path'], int(row['requests'])) for row in hot] == [('/hot/first', 3000), ('/hot/second', 2000), ('/hot/third', 1000)], hot
        print('e2e response time and path view queries passed')


if __name__ == '__main__':
    main()
