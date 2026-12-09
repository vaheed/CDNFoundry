#!/usr/bin/env python3
"""Qualify the cache and origin diagnosis tables on a disposable ClickHouse against seeded values.

The tables go through the application's own store, scoped as the domain Analytics card and API scope them. Events of a domain
outside the scope are far busier than the scoped ones, so a missing condition would put them at the top of every table. The
development ClickHouse and databases are never touched. Run from the repository root:

    python3 tests/e2e/analytics_diagnosis.py
"""
from __future__ import annotations

import json

from response_time_queries import isolated_store

CODE = r"""
$mine = [$domain(1), $domain(3)];
$domain(2);
$day = ['from' => $to->subDay(), 'to' => $to];
foreach (['set' => $mine, 'one' => $mine[0]] as $name => $scope) {
    foreach (['cache', 'origin'] as $view) {
        $tables = $store->investigation($scope, $day, $day, $view);
        echo "RESULT {$name} {$view} " . json_encode(array_column($tables, 'rows', 'key')) . "\n";
    }
}
echo "RESULT none cache " . json_encode(array_column($store->investigation($mine, $day, null, 'cache'), 'rows', 'key')) . "\n";
"""

# domain, hostname, path, status, cache result, origin error, origin time, requests
EVENTS = [
    (1, 'a.mine.example.test', '/cached', 200, 'HIT', '', None, 60),
    (1, 'a.mine.example.test', '/miss', 200, 'MISS', '', 100, 30),
    (1, 'a.mine.example.test', '/cart', 200, 'BYPASS', '', 300, 10),
    (1, 'a.mine.example.test', '/slow', 504, 'MISS', '504', 2000, 8),
    (1, 'a.mine.example.test', '/broken', 502, 'BYPASS', '502', None, 4),
    (1, 'a.mine.example.test', '/failover', 200, 'MISS', '502, 200', 500, 2),
    (3, 'b.mine.example.test', '/second', 200, 'MISS', '', 50, 1),
    (2, 'theirs.example.test', '/secret', 504, 'MISS', '504', 9000, 5000),
]
A, B = 'a.mine.example.test', 'b.mine.example.test'


def picked(rows: list[dict], *keys: str) -> list[tuple]:
    """The named columns of each row, with ClickHouse's quoted 64-bit counts read as numbers."""
    return [tuple(int(row[key]) if str(row[key]).isdigit() and key != 'origin_error' else row[key] for key in keys) for row in rows]


def main() -> None:
    with isolated_store() as (query, tinker):
        for domain, hostname, path, status, cache, error, latency, requests in EVENTS:
            query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, method, path, status, cache_status, origin_error, origin_latency_ms, bytes_sent, event_type) '
                  f"SELECT now64(3) - INTERVAL 1 HOUR, {domain}, '{hostname}', 'GET', '{path}', {status}, '{cache}', '{error}', "
                  f"{'NULL' if latency is None else latency}, 100, 'request' FROM numbers({requests})")
        results = {}
        for line in tinker(CODE).splitlines():
            if line.startswith('RESULT '):
                _, scope, view, payload = line.split(' ', 3)
                results[scope, view] = json.loads(payload)
        assert len(results) == 5, results
        assert 'theirs.example.test' not in json.dumps(list(results.values())), results

        cache, origin = results['set', 'cache'], results['set', 'origin']
        assert picked(cache['outcomes'], 'cache_status', 'requests', 'share', 'bytes_out') == [
            ('HIT', 60, 52.2, 6000), ('MISS', 41, 35.7, 4100), ('BYPASS', 14, 12.2, 1400)], cache['outcomes']
        assert picked(cache['hostnames'], 'hostname', 'requests') == [(A, 54), (B, 1)], cache['hostnames']
        assert picked(cache['paths'], 'hostname', 'path', 'cache_status', 'requests') == [
            (A, '/miss', 'MISS', 30), (A, '/cart', 'BYPASS', 10), (A, '/slow', 'MISS', 8), (A, '/broken', 'BYPASS', 4),
            (A, '/failover', 'MISS', 2), (B, '/second', 'MISS', 1)], cache['paths']
        assert picked(origin['failures'], 'hostname', 'failures', 'origin_error') == [(A, 14, '504')], origin['failures']
        assert picked(origin['reasons'], 'origin_error', 'requests') == [('504', 8), ('502', 4), ('502, 200', 2)], origin['reasons']
        assert picked(origin['slowest'], 'hostname', 'average_ms', 'samples') == [(A, 460, 50), (B, 50, 1)], origin['slowest']
        assert picked(origin['failed_paths'], 'hostname', 'path', 'status', 'requests') == [(A, '/slow', 504, 8), (A, '/broken', 502, 4)], origin['failed_paths']

        # One domain leaves the user's other domain out, and a range without request details keeps only the totals.
        assert picked(results['one', 'cache']['hostnames'], 'hostname', 'requests') == [(A, 54)], results['one', 'cache']
        assert results['none', 'cache']['paths'] == [] and results['none', 'cache']['outcomes'], results['none', 'cache']
        print('e2e analytics diagnosis passed')


if __name__ == '__main__':
    main()
