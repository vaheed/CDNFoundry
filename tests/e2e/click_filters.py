#!/usr/bin/env python3
"""Qualify the click-to-filter narrowing on a disposable ClickHouse against seeded values.

The status, country, hostname and path filters narrow the hourly rollup (no path) and the raw events (all four). The
development ClickHouse and databases are never touched. Run from the repository root:

    python3 tests/e2e/click_filters.py
"""
from __future__ import annotations

import json
import subprocess

from response_time_queries import isolated_store

CODE = r"""
$mine = [$domain(6)];
$hour = $to->startOfHour();
$range = ['from' => $hour->subHours(3), 'to' => $hour, 'raw' => false];
$raw = ['from' => $hour->subHours(3), 'to' => $hour, 'raw' => true];
$with = fn (array $dimensions): App\Support\AnalyticsStore => $store->withDimensions($dimensions);
$requests = fn (array $dimensions): int => (int) ($with($dimensions)->summary($mine, $range)['requests'] ?? 0);
$out = [
    'all' => $requests([]),
    'status404' => $requests(['status' => 404]),
    'countryDE' => $requests(['country' => 'DE']),
    'hostA' => $requests(['hostname' => 'a.example.test']),
    'status502DE' => $requests(['status' => 502, 'country' => 'DE']),
    'pathIgnoredHourly' => $requests(['path' => '/y']),
    'nothing' => $requests(['status' => 418]),
    'series' => array_sum(array_column($with(['hostname' => 'b.example.test'])->operationalTrafficSeries($mine, $range, null, 'hour'), 'requests')),
    'statusRows' => $with(['country' => 'NL'])->aggregate($mine, $range, 'status-codes'),
    'urlsAll' => $with([])->topUrls($mine, $raw),
    'urls404' => $with(['status' => 404])->topUrls($mine, $raw),
    'urlsPath' => $with(['path' => '/x'])->topUrls($mine, $raw),
];
echo "RESULT filters " . json_encode($out) . "\n";
"""

# domain, hostname, status, country, path, requests: all inside the three whole hours before this one.
EVENTS = [
    (6, 'a.example.test', 200, 'DE', '/x', 100),
    (6, 'b.example.test', 404, 'NL', '/y', 40),
    (6, 'a.example.test', 502, 'DE', '/y', 10),
    # Another domain with the same shape: a filter never reaches it because the scope is the user's own domain.
    (7, 'a.example.test', 404, 'DE', '/y', 999),
]


def main() -> None:
    with isolated_store() as (query, tinker):
        for domain, hostname, status, country, path, requests in EVENTS:
            query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, method, path, status, country, event_type, server_protocol, request_time_ms) '
                  f"SELECT toStartOfHour(now64(3)) - INTERVAL 90 MINUTE, {domain}, '{hostname}', 'GET', '{path}', {status}, '{country}', 'request', 'h2', 10 FROM numbers({requests})")
        try:
            output = tinker(CODE)
        except subprocess.CalledProcessError as error:
            raise SystemExit(f'tinker failed:\n{error.stdout}\n{error.stderr}') from error
        line = next((row for row in output.splitlines() if row.startswith('RESULT filters ')), None)
        assert line, output
        result = json.loads(line.removeprefix('RESULT filters '))

        assert result['all'] == 150, result
        assert result['status404'] == 40 and result['countryDE'] == 110 and result['hostA'] == 110, result
        assert result['status502DE'] == 10 and result['nothing'] == 0, result
        # The hourly rollup has no path, so it is not narrowed by one and the page says so.
        assert result['pathIgnoredHourly'] == 150, result
        assert result['series'] == 40, result
        assert [(int(row['status']), int(row['requests'])) for row in result['statusRows']] == [(404, 40)], result
        assert {row['path']: int(row['requests']) for row in result['urlsAll']} == {'/x': 100, '/y': 50}, result
        assert {row['path']: int(row['requests']) for row in result['urls404']} == {'/y': 40}, result
        assert {row['path']: int(row['requests']) for row in result['urlsPath']} == {'/x': 100}, result
        print('e2e click filters passed')


if __name__ == '__main__':
    main()
