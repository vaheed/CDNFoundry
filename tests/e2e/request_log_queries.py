#!/usr/bin/env python3
"""Qualify the typed log filters and the Request logs queries on a disposable ClickHouse: correct rows, then speed at volume.

Everything goes through the application's own store and filter model, from a core container whose database is in-memory
SQLite, reading as the read-only `cdnf_reader` account. The development ClickHouse and databases are never touched. Run
from the repository root:

    python3 tests/e2e/request_log_queries.py [--events 2000000]

Every field is filtered with every operator it offers. What ClickHouse returns is compared with an independent Python
predicate over the seeded rows, so a wrong column, operator, escape or address range shows as a wrong set of events.
"""
from __future__ import annotations

import argparse
import base64
import ipaddress
import json
from pathlib import Path
import subprocess
import time
import uuid

import yaml

from docker_images import ensure_image

ROOT = Path(__file__).resolve().parents[2]
PASSWORD = 'isolated-clickhouse'
READER = 'isolated-reader'
COMPOSE = ['docker', 'compose', '-f', 'compose.dev.yml', '-f', 'compose.test.yml']
DOMAIN, OTHER = 999, 998

PRELUDE = r"""
use App\Models\Domain;
use App\Support\AnalyticsStore;
use App\Support\LogFilters;
use Carbon\CarbonImmutable;
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Refusing to run outside in-memory SQLite.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$domain = fn (int $id) => Domain::query()->forceCreate(['id' => $id, 'name' => "d{$id}.example.test", 'display_name' => "d{$id}", 'revision' => 1, 'created_at' => now()->subDays(30)]);
$store = app(AnalyticsStore::class);
$to = CarbonImmutable::now('UTC');
$range = ['from' => $to->subHours(23), 'to' => $to, 'raw' => true];
"""

CASES = r"""
$known = $domain(999);
foreach (json_decode(base64_decode('%(cases)s'), true) as $index => $case) {
    $stream = $case['stream'];
    try {
        $filters = LogFilters::parse($case['filters'], $stream, true);
        $rows = $store->logs($known, $range, $stream, null, filters: $filters)['items'];
        echo "CASE {$index} " . json_encode(array_column($rows, 'event_id')) . "\n";
    } catch (Throwable $error) {
        echo "CASE {$index} " . json_encode('FAIL ' . class_basename($error) . ' ' . $error->getMessage()) . "\n";
    }
}
$internal = $store->logEvents($known, $range, LogFilters::none(), null, true);
$second = $store->logEvents($known, $range, LogFilters::none(), $internal['next_cursor'], true);
$user = $store->logEvents($known, $range, LogFilters::none(), null, false);
echo 'PAGES ' . json_encode([array_column($internal['items'], 'event_id'), array_column($second['items'], 'event_id'), $second['next_cursor']]) . "\n";
echo 'COLUMNS ' . json_encode([array_keys($internal['items'][0]), array_keys($user['items'][0])]) . "\n";
echo 'ADDRESSES ' . json_encode(array_values(array_unique(array_column([...$internal['items'], ...$second['items']], 'client_ip')))) . "\n";
echo 'OUTCOMEOF ' . json_encode(array_count_values(array_map(fn (array $row) => LogFilters::outcomeOf($row), [...$internal['items'], ...$second['items']]))) . "\n";
echo 'CHART ' . json_encode($store->logOutcomes($known, $range, LogFilters::none(), 3600)) . "\n";
echo 'CHARTFILTERED ' . json_encode($store->logOutcomes($known, $range, LogFilters::parse([['field' => 'status', 'operator' => 'at_least', 'value' => '500']], 'requests', true), 3600)) . "\n";
echo 'EMPTYSCOPE ' . json_encode([$store->logEvents([], $range, LogFilters::none(), null, false)['items'], $store->logOutcomes([], $range, LogFilters::none(), 3600)]) . "\n";
"""

SPEED = r"""
$domains = array_map($domain, range(1, 20));
$day = ['from' => $to->subHours(24), 'to' => $to, 'raw' => true];
$filters = [
    'none' => [],
    'status and path' => [['field' => 'status', 'operator' => 'at_least', 'value' => '500'], ['field' => 'path', 'operator' => 'contains', 'value' => '/p/1']],
    'client network' => [['field' => 'client_ip', 'operator' => 'equals', 'value' => '203.0.113.0']],
    'no match' => [['field' => 'request_id', 'operator' => 'equals', 'value' => 'absent']],
];
foreach (['one domain' => $domains[0], 'twenty domains' => $domains, 'all domains' => null] as $scope => $selected) {
    foreach ($filters as $name => $input) {
        $component = $store->withinWidgetBudget();
        $parsed = LogFilters::parse($input, 'requests', true);
        $started = hrtime(true);
        try {
            $component->logOutcomes($selected, $day, $parsed, 3600);
            $rows = count($component->logEvents($selected, $day, $parsed, null, true)['items']);
            $outcome = "ok {$rows}";
        } catch (Throwable $error) {
            $outcome = 'FAIL ' . class_basename($error);
        }
        echo "TIMING {$scope}|{$name}|" . (int) ((hrtime(true) - $started) / 1e6) . "|{$outcome}\n";
    }
}
"""

# Real exports through the job, without a queue: a set of three domains for 24 hours (stopped by a size limit) and every
# domain for the last 15 minutes. Rows read come from ClickHouse's own query log for the time each export ran.
EXPORTS = r"""
use App\Jobs\ExportRequestLogs;
use App\Models\Operation;
use App\Models\User;
$domains = array_map($domain, range(1, 20));
$admin = User::query()->forceCreate(['name' => 'export', 'email' => 'export@example.test', 'password' => bcrypt(Illuminate\Support\Str::random(32)), 'type' => 'admin']);
foreach (['three domains, 24 hours' => [[1, 2, 3], 1440], 'all domains, 15 minutes' => [null, 15]] as $name => [$ids, $minutes]) {
    $operation = Operation::query()->create(['actor_id' => $admin->id, 'type' => ExportRequestLogs::TYPE, 'status' => 'pending', 'input' => [
        'user_id' => $admin->id, 'domain_ids' => $ids, 'format' => 'ndjson', 'internal' => true,
        'from' => $to->subMinutes($minutes)->toIso8601String(), 'to' => $to->toIso8601String(), 'filters' => [],
    ]]);
    $base = memory_get_usage(true);
    memory_reset_peak_usage();
    $started = hrtime(true);
    (new ExportRequestLogs($operation->id))->handle($store);
    $operation->refresh();
    $file = Illuminate\Support\Facades\Storage::disk('local')->path(ExportRequestLogs::path($operation));
    $lines = -1;
    if (is_file($file)) {
        for ($lines = 0, $handle = fopen($file, 'rb'); fgets($handle) !== false; $lines++);
        fclose($handle);
    }
    echo 'EXPORT ' . json_encode(['name' => $name, 'status' => $operation->status, 'error' => $operation->error, 'result' => $operation->result, 'lines' => $lines,
        'ms' => (int) ((hrtime(true) - $started) / 1e6), 'peak_mib' => round((memory_get_peak_usage(true) - $base) / 1048576), 'from' => $operation->started_at?->format('Y-m-d H:i:s'), 'to' => now('UTC')->addSecond()->format('Y-m-d H:i:s')]) . "\n";
    Illuminate\Support\Facades\Storage::disk('local')->delete(ExportRequestLogs::path($operation));
}
"""


def run(*args: str, check: bool = True, timeout: int = 900, stdin: str | None = None) -> subprocess.CompletedProcess[str]:
    return subprocess.run(args, check=check, text=True, capture_output=True, timeout=timeout, cwd=ROOT, input=stdin)


def seed_rows() -> list[dict]:
    """Sixty request events whose values differ on every filterable field."""
    pick = lambda values, n: values[n % len(values)]
    addresses = ['203.0.113.5', '203.0.113.250', '203.0.114.1', '198.51.100.9', '2001:db8:1234:ffff::1', '2001:db8:1235::1', '', 'unknown', '::ffff:203.0.113.5']
    paths = ['/', '/checkout', '/Checkout/step', "/a\\b'c%_d", '/search/ü', '/api/v1/orders']
    rows = []
    for n in range(60):
        rows.append({
            'event_id': f'00000000-0000-4000-8000-{n:012d}', 'domain_id': DOMAIN, 'age': 60 + n * 60,
            'hostname': pick(['www.example.test', 'api.example.test', 'xn--bcher-kva.example.test'], n), 'path': pick(paths, n),
            'method': pick(['GET', 'GET', 'POST', 'HEAD'], n), 'request_id': f'req{n:04d}', 'scheme': pick(['http', 'https'], n),
            'server_protocol': pick(['h2', 'h3', 'http/1.1', ''], n), 'ssl_protocol': pick(['TLSv1.3', 'TLSv1.2', ''], n),
            'referrer': pick(['', 'https://search.example/', 'https://other.example/page'], n), 'client_ip': pick(addresses, n),
            'country': pick(['DE', 'US', 'ZZ', 'FR'], n), 'continent': pick(['EU', 'NA', 'AS'], n), 'asn': pick([0, 64500, 15169], n),
            'ip_version': pick(['4', '6'], n), 'user_agent': pick(['curl/8.0', 'Mozilla/5.0 Firefox', ''], n), 'client_key': pick(['0a1b2c3d4e5f', ''], n),
            'status': pick([200, 301, 404, 500, 502, 0], n), 'request_time_ms': pick([0, 5, 900, 4000], n), 'bytes_sent': n * 1000,
            'compression_encoding': pick(['identity', 'gzip', 'br'], n),
            'cache_status': pick(['HIT', 'MISS', 'BYPASS', 'EXPIRED', 'STALE', 'REVALIDATED', 'UPDATING', ''], n),
            'origin_error': pick(['', '', '', '502', 'timeout'], n), 'origin_latency_ms': pick([None, 3, 250, 2000, None, None, 0], n),
            'origin_role': pick(['primary', 'backup', 'primary'], n), 'security_action': pick(['allow', 'allow', 'allow', 'block', 'allow'], n),
            'security_reason': pick(['', 'waf_block', 'custom_rule_log'], n), 'security_rule': pick(['', 'r1', 'waf', 'p2'], n),
            'waf_action': pick(['off', 'monitor', 'pass', 'block'], n), 'waf_rule_id': pick([0, 941100, 942100], n),
            'waf_rule_ids': pick(['', '941100', '942100,933100'], n), 'attack_score': pick([0, 4, 20, 99], n),
            'upload_verdict': pick(['', 'allowed', 'detected', 'blocked'], n), 'tls_error': pick(['', '', 'unknown_sni'], n),
            'edge_id': pick(['edge-1', 'edge-2'], n), 'cell': pick(['cell-01', 'cell-02', 'cell-03'], n), 'pop': pick(['ams', 'fra'], n),
            'region': pick(['europe', 'america'], n), 'event_type': 'request',
        })
    return rows


def dns_rows() -> list[dict]:
    pick = lambda values, n: values[n % len(values)]
    return [{
        'event_id': f'11111111-0000-4000-8000-{n:012d}', 'domain_id': DOMAIN, 'age': 60 + n * 60,
        'zone': f'd{DOMAIN}.example.test', 'qname': pick([f'www.d{DOMAIN}.example.test', f'mail.d{DOMAIN}.example.test', f'd{DOMAIN}.example.test'], n),
        'qtype': pick(['A', 'AAAA', 'MX'], n), 'rcode': pick(['NOERROR', 'NXDOMAIN'], n), 'client_ip': pick(['203.0.113.5', '2001:db8:1234::5', '192.0.2.1'], n),
        'dns_cluster': pick(['one', 'two'], n), 'country': pick(['DE', 'US'], n), 'continent': pick(['EU', 'NA'], n), 'asn': pick([0, 64500], n), 'outcome': 'answered',
    } for n in range(24)]


# The filter name differs from the stored column for these.
COLUMN = {'protocol': 'server_protocol', 'tls_version': 'ssl_protocol', 'response_time_ms': 'request_time_ms', 'compression': 'compression_encoding',
          'origin_time_ms': 'origin_latency_ms', 'edge': 'edge_id'}


def outcome(row: dict) -> str:
    if row['security_action'] == 'block':
        return 'blocked'
    if row['cache_status'] in ('HIT', 'STALE', 'UPDATING', 'REVALIDATED'):
        return 'cache'
    if row['cache_status'] in ('MISS', 'BYPASS', 'EXPIRED') or row['origin_latency_ms'] is not None or row['origin_error'] != '':
        return 'origin'
    return 'edge'


def in_network(address: str, network: str) -> bool:
    try:
        parsed = ipaddress.ip_address(address)
    except ValueError:
        return False
    target = ipaddress.ip_network(network)
    # The platform masks 203.0.113.5 to /24 and an IPv6 address to /48; a mapped address is an IPv6 string.
    return parsed.version == target.version and parsed in target


def matches(row: dict, field: str, operator: str, value: str) -> bool:
    if field == 'outcome':
        return (outcome(row) == value) == (operator == 'equals')
    if field == 'client_ip':
        return in_network(row['client_ip'], value) == (operator == 'equals')
    stored = row[COLUMN.get(field, field)]
    if field == 'waf_rule_id':
        return stored == int(value) or value in row['waf_rule_ids'].split(',')
    if field == 'attack_score' and stored == 0:
        return False
    if field == 'response_time_ms' and row['server_protocol'] == '':
        return False
    if stored is None:
        return False
    if isinstance(stored, int):
        number = int(value)
        return {'equals': stored == number, 'not_equals': stored != number, 'at_least': stored >= number, 'at_most': stored <= number}[operator]
    return {
        'equals': stored == value, 'not_equals': stored != value, 'contains': value.lower() in stored.lower(),
        'not_contains': value.lower() not in stored.lower(), 'starts_with': stored.startswith(value),
    }[operator]


def cases() -> list[dict]:
    values = {
        'hostname': ('api.example.test', 'API.'), 'path': ('/checkout', 'checkout'), 'method': ('post', None), 'request_id': ('req0007', None),
        'scheme': ('https', None), 'protocol': ('http/1.1', None), 'tls_version': ('TLSv1.3', None), 'referrer': ('https://search.example/', 'example'),
        'client_ip': ('203.0.113.77', None), 'country': ('de', None), 'continent': ('eu', None), 'asn': ('64500', None), 'ip_version': ('6', None),
        'user_agent': ('curl/8.0', 'mozilla'), 'client_key': ('0a1b2c3d4e5f', None), 'status': ('404', None), 'outcome': ('cache', None),
        'response_time_ms': ('900', None), 'bytes_sent': ('30000', None), 'compression': ('br', None), 'cache_status': ('miss', None),
        'origin_error': ('timeout', 'time'), 'origin_time_ms': ('250', None), 'origin_role': ('backup', None), 'security_action': ('block', None),
        'security_reason': ('waf_block', 'rule'), 'security_rule': ('r1', None), 'waf_action': ('block', None), 'waf_rule_id': ('933100', None),
        'attack_score': ('20', None), 'upload_verdict': ('detected', None), 'tls_error': ('unknown_sni', 'sni'), 'domain_id': (str(DOMAIN), None),
        'edge': ('edge-2', None), 'cell': ('cell-03', None), 'pop': ('fra', None), 'region': ('europe', None),
    }
    text = {'contains', 'not_contains', 'starts_with'}
    ranges = {'status', 'asn', 'domain_id'}
    result = []
    operators = {
        **{field: ['equals', 'not_equals'] for field in values},
        **{field: ['equals', 'not_equals', 'contains', 'not_contains', 'starts_with'] for field in ('hostname', 'path', 'referrer', 'user_agent', 'origin_error', 'security_reason', 'tls_error')},
        **{field: ['at_least', 'at_most'] for field in ('response_time_ms', 'bytes_sent', 'origin_time_ms')},
        'request_id': ['equals'], 'client_key': ['equals'], 'waf_rule_id': ['equals'], 'status': ['equals', 'not_equals', 'at_least', 'at_most'],
        'attack_score': ['equals', 'at_least', 'at_most'],
    }
    assert set(ranges) <= set(values)
    normalized = {'method': 'POST', 'country': 'DE', 'continent': 'EU', 'cache_status': 'MISS', 'client_ip': '203.0.113.0/24'}
    for field, (value, part) in values.items():
        for operator in operators[field]:
            sent = part if operator in text and part is not None else value
            if operator == 'starts_with':
                sent = value[:4]
            result.append({'stream': 'requests', 'filters': [{'field': field, 'operator': operator, 'value': sent}],
                           'oracle': [(field, operator, normalized.get(field, sent))]})
    # Hostile and awkward values, an IPv6 network, a mapped address, and several filters together.
    for operator, value in (('equals', "/a\\b'c%_d"), ('contains', "\\b'c%_"), ('starts_with', "/a\\"), ('contains', 'ü'), ('contains', "' OR 1=1 --")):
        result.append({'stream': 'requests', 'filters': [{'field': 'path', 'operator': operator, 'value': value}], 'oracle': [('path', operator, value)]})
    result.append({'stream': 'requests', 'filters': [{'field': 'client_ip', 'operator': 'equals', 'value': '2001:db8:1234::9'}], 'oracle': [('client_ip', 'equals', '2001:db8:1234::/48')]})
    result.append({'stream': 'requests', 'filters': [{'field': 'client_ip', 'operator': 'not_equals', 'value': '203.0.0.0/16'}], 'oracle': [('client_ip', 'not_equals', '203.0.0.0/16')]})
    for value in ('blocked', 'origin', 'edge'):
        result.append({'stream': 'requests', 'filters': [{'field': 'outcome', 'operator': 'equals', 'value': value}], 'oracle': [('outcome', 'equals', value)]})
    combined = [('status', 'at_least', '400'), ('status', 'at_most', '499'), ('scheme', 'equals', 'http')]
    result.append({'stream': 'requests', 'filters': [{'field': f, 'operator': o, 'value': v} for f, o, v in combined], 'oracle': combined})
    for field, operator, value, expected in (
        ('qname', 'starts_with', 'www.', None), ('zone', 'contains', 'd999', None), ('qtype', 'equals', 'aaaa', 'AAAA'), ('rcode', 'not_equals', 'noerror', 'NOERROR'),
        ('client_ip', 'equals', '203.0.113.200', '203.0.113.0/24'), ('client_ip', 'equals', '2001:db8:1234::1', '2001:db8:1234::/48'),
        ('country', 'equals', 'US', None), ('continent', 'not_equals', 'EU', None), ('asn', 'equals', '64500', None), ('dns_cluster', 'equals', 'two', None),
    ):
        result.append({'stream': 'dns', 'filters': [{'field': field, 'operator': operator, 'value': value}], 'oracle': [(field, operator, expected or value)]})
    return result


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--events', type=int, default=2_000_000, help='raw events in the last 24 hours for the timing run')
    options = parser.parse_args()

    image = yaml.safe_load((ROOT / 'compose.prod.yml').read_text())['services']['clickhouse']['image']
    ensure_image(image)
    name = 'cdnf-logs-' + uuid.uuid4().hex[:10]
    app = name + '-app'

    def query(sql: str, stdin: str | None = None) -> str:
        return run('docker', 'exec', *(['-i'] if stdin is not None else []), name, 'clickhouse-client', '--user', 'cdnf', '--password', PASSWORD, '--query', sql, stdin=stdin).stdout.strip()

    def tinker(code: str) -> str:
        result = run('docker', 'exec', '-e', f'CLICKHOUSE_URL=http://{name}:8123', '-e', 'CLICKHOUSE_USER=cdnf_reader',
                     '-e', f'CLICKHOUSE_PASSWORD={READER}', app, 'php', 'artisan', 'tinker', '--execute', PRELUDE + code, check=False)
        assert result.returncode == 0, (result.stdout[-2000:], result.stderr[-2000:])
        return result.stdout

    run('docker', 'network', 'create', '--internal', name)
    try:
        run('docker', 'run', '-d', '--name', name, '--network', name, '--memory', '4g',
            '-e', 'CLICKHOUSE_DB=cdnf', '-e', 'CLICKHOUSE_USER=cdnf', '-e', f'CLICKHOUSE_PASSWORD={PASSWORD}',
            '-e', 'CLICKHOUSE_DEFAULT_ACCESS_MANAGEMENT=1',
            '-e', 'GRAFANA_CLICKHOUSE_PASSWORD=isolated-grafana', '-e', 'CLICKHOUSE_INGEST_PASSWORD=isolated-ingest',
            '-e', f'CLICKHOUSE_READER_PASSWORD={READER}', '-e', 'CLICKHOUSE_ZONES_PASSWORD=isolated-zones',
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

        now = int(time.time())
        stamp = lambda age: time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime(now - age)) + '.000'
        requests, dns = seed_rows(), dns_rows()
        insert = lambda table, rows: query(f'INSERT INTO cdnf.{table} FORMAT JSONEachRow', ''.join(
            json.dumps({**{k: v for k, v in row.items() if k != 'age'}, 'occurred_at': stamp(row['age'])}) + '\n' for row in rows))
        insert('edge_events', requests)
        # Another tenant's identical events and a TLS event must never appear.
        insert('edge_events', [{**row, 'domain_id': OTHER, 'event_id': row['event_id'].replace('00000000-', '99999999-', 1)} for row in requests])
        insert('edge_events', [{**requests[0], 'event_id': 'eeeeeeee-0000-4000-8000-000000000000', 'event_type': 'tls'}])
        # A generation is a Unix time (older ones expire). DNS rows belong to the domain the served-zone dictionary names for their query name when they are stored.
        query(f"INSERT INTO cdnf.served_zones (generation, zone, domain_id) VALUES ({now}, 'd{DOMAIN}.example.test', {DOMAIN})")
        query('SYSTEM RELOAD DICTIONARY cdnf.served_zone_dictionary')
        insert('dns_events', dns)

        all_cases = cases()
        output = tinker(CASES % {'cases': base64.b64encode(json.dumps([{'stream': c['stream'], 'filters': c['filters']} for c in all_cases]).encode()).decode()}).splitlines()
        results = {}
        lines = {}
        for line in output:
            tag, _, rest = line.partition(' ')
            if tag == 'CASE':
                index, _, payload = rest.partition(' ')
                results[int(index)] = json.loads(payload)
            elif tag in ('PAGES', 'COLUMNS', 'ADDRESSES', 'OUTCOMEOF', 'CHART', 'CHARTFILTERED', 'EMPTYSCOPE'):
                lines[tag] = json.loads(rest)
        assert len(results) == len(all_cases) and len(lines) == 7, output[-20:]

        wrong, matched = [], 0
        for index, case in enumerate(all_cases):
            rows = dns if case['stream'] == 'dns' else requests
            expected = [row['event_id'] for row in rows if all(matches(row, *condition) for condition in case['oracle'])]
            actual = results[index]
            if not isinstance(actual, list) or sorted(actual) != sorted(expected):
                wrong.append((case['stream'], case['filters'], 'expected', len(expected), 'got', actual if not isinstance(actual, list) else len(actual)))
            matched += bool(expected) and len(expected) < len(rows)
        assert not wrong, 'wrong filtered results:\n' + '\n'.join(map(str, wrong))
        # A case that matches everything or nothing proves little; nearly all must split the rows.
        assert matched >= len(all_cases) * 0.9, f'only {matched} of {len(all_cases)} cases split the seeded rows'
        print(f'filters passed: {len(all_cases)} cases returned exactly the expected events ({matched} split the rows)')

        newest = [row['event_id'] for row in requests]
        first, second, cursor = lines['PAGES']
        assert first == newest[:50] and second == newest[50:] and cursor is None, (len(first), len(second), cursor)
        internal_columns, user_columns = lines['COLUMNS']
        stored = set(query("SELECT name FROM system.columns WHERE database = 'cdnf' AND table = 'edge_events'").split())
        # When a row reached ClickHouse is store bookkeeping for Log Push, not a field of the request.
        stored -= {'ingested_at'}
        assert set(internal_columns) == stored, ('not every stored field is shown', stored.symmetric_difference(internal_columns))
        assert set(internal_columns) - set(user_columns) == {'edge_id', 'cell', 'pop', 'region'}, user_columns
        assert all(address == 'unknown' or address.endswith(('/24', '/48')) for address in lines['ADDRESSES']), lines['ADDRESSES']
        print('paging, columns and masking passed')

        expected_outcomes = {key: sum(outcome(row) == key for row in requests) for key in ('cache', 'origin', 'blocked', 'edge')}
        assert all(expected_outcomes.values()), expected_outcomes
        totals = lambda chart: {key: sum(bar[key] for bar in chart) for key in expected_outcomes}
        assert totals(lines['CHART']) == expected_outcomes == {**{key: 0 for key in expected_outcomes}, **lines['OUTCOMEOF']}, (totals(lines['CHART']), expected_outcomes, lines['OUTCOMEOF'])
        failing = [row for row in requests if row['status'] >= 500]
        assert totals(lines['CHARTFILTERED']) == {key: sum(outcome(row) == key for row in failing) for key in expected_outcomes}, lines['CHARTFILTERED']
        assert lines['EMPTYSCOPE'] == [[], []], lines['EMPTYSCOPE']
        print('outcome chart passed: ' + json.dumps(expected_outcomes))

        query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, method, path, status, cache_status, country, edge_id, event_type, server_protocol, request_time_ms, client_ip, user_agent, request_id, security_action) '
              f"SELECT now64(3) - toIntervalSecond(intDiv(number * 86000, {options.events})), 1 + number % 20, concat('h', toString(number % 200), '.example.test'), 'GET', "
              "concat('/p/', toString(cityHash64(number) % 200000)), if(cityHash64(number, 3) % 4 = 0, 502, 200), 'MISS', 'DE', concat('edge-', toString(number % 8)), 'request', 'h2', "
              "cityHash64(number, 1) % 2000, concat('203.0.', toString(number % 256), '.7'), 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/126.0 Safari/537.36', "
              f"toString(generateUUIDv4()), if(cityHash64(number, 4) % 10 = 0, 'block', 'allow') FROM numbers({options.events})")
        print('seeded rows: ' + query('SELECT count() FROM cdnf.edge_events'))
        timings = [line.removeprefix('TIMING ') for line in tinker(SPEED).splitlines() if line.startswith('TIMING ')]
        assert timings, 'no timings were reported'
        print('scope|filters|milliseconds|outcome')
        print('\n'.join(timings))
        failed = [line for line in timings if '|FAIL' in line]
        assert not failed, f'queries over the page deadline or refused by a query limit: {failed}'

        exports = [json.loads(line.removeprefix('EXPORT ')) for line in tinker(EXPORTS).splitlines() if line.startswith('EXPORT ')]
        assert len(exports) == 2, exports
        query('SYSTEM FLUSH LOGS')
        parts = int(query("SELECT count() FROM system.parts WHERE database = 'cdnf' AND table = 'edge_events' AND active"))
        print(f'edge_events parts: {parts}')
        print('export|rows|stopped by|domains complete|rows read|read per row|milliseconds|added MiB')
        for export in exports:
            result = export['result'] or {}
            assert export['status'] == 'succeeded', export
            assert export['lines'] == result['rows'] > 0, export
            read = int(query("SELECT sum(read_rows) FROM system.query_log WHERE type = 'QueryFinish' AND user = 'cdnf_reader' "
                             f"AND has(tables, 'cdnf.edge_events') AND event_time BETWEEN '{export['from']}' AND '{export['to']}'"))
            print(f"{export['name']}|{result['rows']}|{result['stopped_by']}|{result['domains_complete']} of {result['domains_total']}|{read}|{read / result['rows']:.2f}|{export['ms']}|{export['peak_mib']}")
            # Each page reads about its own rows along the (domain_id, occurred_at) key: at most three rows read per row written.
            # ClickHouse reads whole granules of 8,192 rows, and a page needs one from every part that holds the domain's
            # window, so a page of 1,000 rows cannot read fewer than that. Along the (domain_id, occurred_at) key it reads no
            # more than one granule per part plus one: it never rescans the window.
            pages = -(-result['rows'] // 1000) + result['domains_total']
            assert read <= pages * (parts + 1) * 8192, f"{export['name']} read {read} rows in about {pages} pages over {parts} parts"
            # Memory the export itself adds, on top of the framework; the worker has 192 MiB.
            assert export['peak_mib'] <= 64, export
        assert exports[0]['result']['truncated'] is True and exports[0]['result']['stopped_by'] in ('rows', 'bytes'), exports[0]
        assert exports[1]['result']['truncated'] is False and exports[1]['result']['domains_total'] >= 20, exports[1]
        print('exports passed')
        print('e2e request log queries passed')
    finally:
        run('docker', 'rm', '-f', app, check=False)
        run('docker', 'rm', '-f', name, check=False)
        run('docker', 'network', 'rm', name, check=False)


if __name__ == '__main__':
    main()
