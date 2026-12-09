#!/usr/bin/env python3
"""Qualify the traffic jump alert query and the previous-period comparison on a disposable ClickHouse against seeded values.

The jump query reads the one-minute rollup of the last five minutes beside the hour before it; the comparison reads the hourly
summary of a range and of the same length just before it. The development ClickHouse and databases are never touched. Run from
the repository root:

    python3 tests/e2e/traffic_jumps.py
"""
from __future__ import annotations

import json
import subprocess

from response_time_queries import isolated_store

CODE = r"""
$minute = $to->startOfMinute();
$split = $minute->subMinutes(5);
$rows = $store->trafficJumpsByDomain($split->subMinutes(60), $split, $minute, 10);
echo "RESULT jumps " . json_encode($rows) . "\n";
$mine = [$domain(4)];
$hour = $to->startOfHour();
$current = ['from' => $hour->subHours(2), 'to' => $hour, 'raw' => false];
$previous = ['from' => $hour->subHours(4), 'to' => $hour->subHours(2), 'raw' => false];
echo "RESULT current " . json_encode($store->summary($mine, $current)) . "\n";
echo "RESULT previous " . json_encode($store->summary($mine, $previous)) . "\n";
$domain(5);
"""

# domain, minutes ago, status, requests, request time ms (server_protocol is set only for timed requests)
EVENTS = [
    # Domain 1: calm and fast for the hour before, then 30% errors and ten times slower in the last three minutes.
    (1, 30, 200, 600, 100), (1, 20, 200, 600, 120),
    (1, 2, 200, 140, 1500), (1, 2, 503, 60, 1500),
    # Domain 2: the same errors and slowness the whole hour, so nothing jumped. Another domain's rows never mix in.
    (2, 30, 200, 600, 1500), (2, 30, 503, 200, 1500), (2, 2, 200, 140, 1500), (2, 2, 503, 60, 1500),
    # Domain 3: too few requests in the last five minutes to be judged.
    (3, 30, 200, 600, 100), (3, 2, 503, 5, 5000),
]
# domain, minutes before the start of this hour, requests: the comparison reads the hourly rollup, and these stay outside the
# hour before the alert window. The range is the two whole hours before this one, and the two before them.
HOURLY = [(4, 100, 150), (4, 170, 100), (5, 100, 9999)]


def main() -> None:
    with isolated_store() as (query, tinker):
        for domain, minutes, status, requests, time_ms in EVENTS:
            query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, method, path, status, event_type, server_protocol, request_time_ms) '
                  f"SELECT now64(3) - INTERVAL {minutes} MINUTE, {domain}, 'd{domain}.example.test', 'GET', '/', {status}, 'request', 'h2', {time_ms} FROM numbers({requests})")
        for domain, minutes, requests in HOURLY:
            query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, method, path, status, event_type, server_protocol, request_time_ms) '
                  f"SELECT toStartOfHour(now64(3)) - INTERVAL {minutes} MINUTE, {domain}, 'd{domain}.example.test', 'GET', '/hourly', 200, 'request', 'h2', 10 FROM numbers({requests})")
        results = {}
        try:
            output = tinker(CODE)
        except subprocess.CalledProcessError as error:
            raise SystemExit(f'tinker failed:\n{error.stdout}\n{error.stderr}') from error
        for line in output.splitlines():
            if line.startswith('RESULT '):
                _, name, payload = line.split(' ', 2)
                results[name] = json.loads(payload)
        assert set(results) == {'jumps', 'current', 'previous'}, results

        jumps = {int(row['domain_id']): row for row in results['jumps']}
        # Domain 3 is below the minimum of ten requests in the window.
        assert set(jumps) == {1, 2}, jumps
        one, two = jumps[1], jumps[2]
        assert (int(one['window_requests']), int(one['window_errors_5xx']), int(one['base_requests']), int(one['base_errors_5xx'])) == (200, 60, 1200, 0), one
        assert (int(two['window_requests']), int(two['window_errors_5xx']), int(two['base_requests']), int(two['base_errors_5xx'])) == (200, 60, 800, 200), two
        assert int(one['window_timed_requests']) == 200 and int(one['base_timed_requests']) == 1200, one
        # The digest is approximate; a P95 of identical samples is exact enough to be within a millisecond.
        assert abs(one['p95_ms'] - 1500) <= 1 and 100 <= one['base_p95_ms'] <= 120, one
        assert abs(two['p95_ms'] - 1500) <= 1 and abs(two['base_p95_ms'] - 1500) <= 1, two

        # The previous period is the same length just before the range, scoped to the domain.
        assert int(results['current']['requests']) == 150 and int(results['previous']['requests']) == 100, results
        print('e2e traffic jumps passed')


if __name__ == '__main__':
    main()
