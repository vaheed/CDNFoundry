#!/usr/bin/env python3
"""Analytics for a user with 5,000 domains on the development ClickHouse: correct totals, bounded time and memory.

Takes the 5,000 busiest domain ids of the development ClickHouse (about 20,000 domains of generated traffic), creates
those domains and one user who owns them in an in-memory SQLite control database (the development PostgreSQL is never
touched), and runs every query of the Analytics page for the last 24 hours and the last 7 days as the read-only ClickHouse
account. It then requires

- the summary to equal the sum of the 5,000 single-domain totals,
- every query to finish in under 500 ms and use under 64 MiB, read from ClickHouse's own query log,
- no query to match domains by name.

ClickHouse is only read. Run from the repository root with the development stack up:

    python3 tests/e2e/analytics_scale.py [--domains 5000]
"""
from __future__ import annotations

import argparse
import json
from pathlib import Path
import subprocess
import time
import uuid

ROOT = Path(__file__).resolve().parents[2]
COMPOSE = ['docker', 'compose', '-f', 'compose.dev.yml', '-f', 'compose.test.yml']
LIMIT_MS, LIMIT_BYTES = 500, 64 * 1024 * 1024

PHP = r"""
use App\Models\Domain;
use App\Models\User;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Refusing to run outside in-memory SQLite.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$ids = json_decode('%(ids)s', true);
$user = User::query()->forceCreate(['name' => 'scale', 'email' => 'scale@example.test', 'password' => bcrypt(Illuminate\Support\Str::random(32)), 'type' => 'user']);
$created = now()->subYear();
foreach (array_chunk($ids, 500) as $chunk) {
    Domain::query()->insert(array_map(fn (int $id): array => ['id' => $id, 'name' => "d{$id}.scale.test", 'display_name' => "d{$id}", 'revision' => 1,
        'lifecycle_state' => 'active', 'created_at' => $created, 'updated_at' => $created], $chunk));
    Illuminate\Support\Facades\DB::table('domain_user')->insert(array_map(fn (int $id): array => ['domain_id' => $id, 'user_id' => $user->id, 'created_at' => now()], $chunk));
}
$domains = $user->domains()->orderBy('name')->limit(AnalyticsStore::MAX_SCOPE_DOMAINS)->get()->all();
$store = app(AnalyticsStore::class);
$now = CarbonImmutable::now('UTC');
foreach (['24 hours' => $now->subDay(), '7 days' => $now->subDays(7)] as $label => $from) {
    $range = [...AnalyticsStore::coveringHours($from, $now), 'raw' => false];
    $started = CarbonImmutable::now('UTC')->subSecond();
    $summary = $store->summary($domains, $range);
    foreach (['timeseries', 'status-codes', 'cache', 'countries', 'hostnames', 'origin', 'edges', 'domains', 'dns'] as $view) {
        $store->aggregate($domains, $range, $view);
    }
    echo 'RANGE ' . json_encode(['label' => $label, 'domains' => count($domains), 'requests' => (int) ($summary['requests'] ?? 0), 'dns' => (int) ($summary['dns_queries'] ?? 0),
        'from' => $range['from']->format('Y-m-d H:i:s'), 'to' => $range['to']->format('Y-m-d H:i:s'),
        'started' => $started->format('Y-m-d H:i:s'), 'ended' => now('UTC')->addSecond()->format('Y-m-d H:i:s')]) . "\n";
}
"""


def run(*args: str, check: bool = True, timeout: int = 900) -> subprocess.CompletedProcess[str]:
    return subprocess.run(args, check=check, text=True, capture_output=True, timeout=timeout, cwd=ROOT)


def clickhouse(sql: str) -> str:
    return run('docker', 'compose', '-f', 'compose.dev.yml', 'exec', '-T', 'clickhouse', 'clickhouse-client', '--query', sql).stdout.strip()


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--domains', type=int, default=5000)
    options = parser.parse_args()
    ids = [int(value) for value in clickhouse(
        f"SELECT domain_id FROM cdnf.edge_hourly WHERE domain_id > 0 AND interval_start >= now() - INTERVAL 7 DAY GROUP BY domain_id ORDER BY sum(requests) DESC LIMIT {options.domains}").split()]
    assert len(ids) == options.domains, f'the development ClickHouse has only {len(ids)} domains with traffic; seed it first'
    name = 'cdnf-analytics-scale-' + uuid.uuid4().hex[:8]
    run(*COMPOSE, 'run', '-d', '--no-deps', '--name', name, '--entrypoint', 'sleep', 'core', '900')
    try:
        result = run('docker', 'exec', name, 'php', '-d', 'memory_limit=512M', 'artisan', 'tinker', '--execute', PHP % {'ids': json.dumps(ids)}, check=False)
        assert result.returncode == 0, (result.stdout[-3000:], result.stderr[-3000:])
        ranges = [json.loads(line.removeprefix('RANGE ')) for line in result.stdout.splitlines() if line.startswith('RANGE ')]
        assert len(ranges) == 2, result.stdout[-3000:]
        clickhouse('SYSTEM FLUSH LOGS')
        listed = ','.join(map(str, ids))
        failed = []
        print('range|domains|requests|DNS queries|queries|slowest ms|most memory MiB')
        for item in ranges:
            expected = int(clickhouse(f"SELECT sum(requests) FROM cdnf.edge_hourly WHERE domain_id IN ({listed}) AND interval_start >= '{item['from']}' AND interval_start < '{item['to']}'") or 0)
            assert item['requests'] == expected, f"{item['label']}: summary {item['requests']}, sum of single-domain totals {expected}"
            rows = clickhouse(
                "SELECT query_duration_ms, memory_usage, positionCaseInsensitive(query, 'LIKE') > 0 AS uses_like, substring(query, 1, 120) FROM system.query_log "
                # The log holds the query with its parameters filled in, so a domain set shows as a literal array.
                f"WHERE type = 'QueryFinish' AND user = 'cdnf_reader' AND event_time BETWEEN '{item['started']}' AND '{item['ended']}' "
                "AND query LIKE '%_CAST([%' FORMAT JSONEachRow").splitlines()
            queries = [json.loads(row) for row in rows]
            assert len(queries) >= 10, f"{item['label']}: only {len(queries)} queries found in the query log"
            slowest = max(int(q['query_duration_ms']) for q in queries)
            memory = max(int(q['memory_usage']) for q in queries)
            print(f"{item['label']}|{item['domains']}|{item['requests']}|{item['dns']}|{len(queries)}|{slowest}|{memory / 1048576:.1f}")
            for query in queries:
                if int(query['query_duration_ms']) >= LIMIT_MS or int(query['memory_usage']) >= LIMIT_BYTES or int(query['uses_like']):
                    failed.append((item['label'], query))
        assert not failed, 'queries over 500 ms, over 64 MiB or matching by name:\n' + '\n'.join(map(str, failed))
        print('e2e analytics scale passed')
    finally:
        run('docker', 'rm', '-f', name, check=False)


if __name__ == '__main__':
    main()
