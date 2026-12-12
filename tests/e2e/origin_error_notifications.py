#!/usr/bin/env python3
"""Qualify the origin error notification on a disposable ClickHouse, through the production reader account.

The reader's server-side profile and the application both set prefer_column_name_to_alias, so a query whose HAVING or
ORDER BY names an alias that is also a column name is refused. This seeds request events, runs the store query and the
scheduled command from a core container on in-memory SQLite, and checks that the busy failing domain is found, the quiet
one is left out, and the command decides to notify only the failing domain. The development ClickHouse and databases are never touched.

    python3 tests/e2e/origin_error_notifications.py
"""
from __future__ import annotations

import json

from response_time_queries import isolated_store

CHECK = r"""
use Illuminate\Support\Facades\Artisan;
$failing = $domain(501);
$quiet = $domain(502);
$rows = $store->originErrorsByDomain($to->startOfMinute()->subMinutes(5)->addMinute(), $to->startOfMinute()->addMinute(), 100);
echo "ROWS " . json_encode($rows) . "\n";
Illuminate\Support\Facades\Date::setTestNow($to->startOfMinute()->addMinute());
Artisan::call('cdnf:notifications:origin-errors');
echo "OUTPUT " . json_encode(trim(Artisan::output())) . "\n";
// The command marks each notified domain for an hour, so the mark is the proof it decided to notify.
echo "EVENTS " . json_encode(array_values(array_filter([501, 502], fn (int $id): bool => Illuminate\Support\Facades\Cache::has("notify:origin-errors:{$id}")))) . "\n";
"""


def main() -> None:
    with isolated_store(user='cdnf_reader', password='isolated-reader') as (query, tinker):
        # Domain 501: 200 requests, 120 failed at the origin. Domain 502: 50 requests, all failed, under the 100-request minimum.
        for domain_id, requests, failures in ((501, 200, 120), (502, 50, 50)):
            query('INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, method, path, status, event_type, origin_error) '
                  f"SELECT now64(3) - INTERVAL 1 MINUTE, {domain_id}, 'd{domain_id}.example.test', 'GET', '/', "
                  f"if(number < {failures}, 502, 200), 'request', if(number < {failures}, '502', '') FROM numbers({requests})")
        output = {line.split(' ', 1)[0]: json.loads(line.split(' ', 1)[1]) for line in tinker(CHECK).splitlines()
                  if line.split(' ', 1)[0] in {'ROWS', 'OUTPUT', 'EVENTS'}}
        assert set(output) == {'ROWS', 'OUTPUT', 'EVENTS'}, output
        rows = [(int(row['domain_id']), int(row['requests']), int(row['origin_errors'])) for row in output['ROWS']]
        assert rows == [(501, 200, 120)], rows
        assert 'unavailable' not in output['OUTPUT'].lower(), output['OUTPUT']
        assert output['EVENTS'] == [501], output['EVENTS']
        print('origin error rows: ' + json.dumps(rows))
        print('e2e origin error notification passed')


if __name__ == '__main__':
    main()
