#!/usr/bin/env python3
"""Qualify the telemetry disk budget on a disposable ClickHouse with the production schema and accounts.

Seeds raw events today and three days ago, hourly and daily rollups this month and five months ago, and a renamed copy of a
ClickHouse log, then runs the budget from a core container on in-memory SQLite. The budget always connects as the control-plane writer:

- a minimum the disk already meets drops nothing;
- a minimum it cannot meet drops every partition outside the kept floor, oldest tier first, and keeps today's raw events and
  the current month of every rollup;
- the writer account cannot read rows or truncate a table, and cannot drop a partition of any other table.

The development ClickHouse and databases are never touched.

    python3 tests/e2e/telemetry_disk_budget.py
"""
from __future__ import annotations

import json

from response_time_queries import isolated_store, run

ENFORCE = r"""
$result = app(App\Support\TelemetryDiskBudget::class)->enforce(%(minimum)d);
echo "RESULT " . json_encode($result) . "\n";
"""


def main() -> None:
    with isolated_store() as (query, tinker):
        query("INSERT INTO cdnf.edge_events (occurred_at, domain_id, hostname, path, status, event_type) "
              "SELECT now64(3) - toIntervalDay(if(number % 2 = 0, 0, 3)), 7, 'budget.example.test', '/', 200, 'request' FROM numbers(1000)")
        for months in (0, 5):
            query("INSERT INTO cdnf.edge_hourly (interval_start, domain_id, hostname, requests) "
                  f"SELECT toStartOfHour(now()) - toIntervalMonth({months}), 7, 'budget.example.test', 10 FROM numbers(1)")
            query("INSERT INTO cdnf.edge_daily (interval_start, domain_id, hostname, requests) "
                  f"SELECT toStartOfDay(now()) - toIntervalMonth({months}), 7, 'budget.example.test', 10 FROM numbers(1)")
        query("SYSTEM FLUSH LOGS")
        query("CREATE TABLE IF NOT EXISTS system.query_log_7 ENGINE = MergeTree PARTITION BY toYYYYMM(event_date) ORDER BY event_time "
              "AS SELECT event_date, event_time FROM system.query_log LIMIT 10")

        def partitions() -> dict[str, list[str]]:
            rows = query("SELECT concat(database, '.', table), groupArray(DISTINCT partition_id) FROM system.parts WHERE active AND "
                         "(database = 'cdnf' AND table IN ('edge_events', 'edge_hourly', 'edge_daily') OR table = 'query_log_7') "
                         "GROUP BY 1 FORMAT JSONCompact")
            return {name: sorted(ids) for name, ids in json.loads(rows)['data']}

        def enforce(minimum: int) -> dict:
            line = next(line for line in tinker(ENFORCE % {'minimum': minimum}).splitlines() if line.startswith('RESULT '))
            return json.loads(line.removeprefix('RESULT '))

        before = partitions()
        assert all(len(ids) == 2 for name, ids in before.items() if name.startswith('cdnf.')), before
        assert 'system.query_log_7' in before, before

        relaxed = enforce(5)
        assert relaxed['dropped'] == [] and partitions() == before, relaxed

        strict = enforce(100)
        dropped = [entry['table'] for entry in strict['dropped']]
        assert dropped[0] == 'system.query_log_7', dropped
        assert dropped.index('cdnf.edge_events') < dropped.index('cdnf.edge_hourly') < dropped.index('cdnf.edge_daily'), dropped
        assert strict['exhausted'] is True, strict
        after = partitions()
        assert 'system.query_log_7' not in after, after
        for table in ('cdnf.edge_events', 'cdnf.edge_hourly', 'cdnf.edge_daily'):
            assert after[table] == [max(before[table])], (table, before[table], after[table])
        assert int(query("SELECT count() FROM cdnf.edge_events")) == 500, 'only the partition of three days ago is gone'
        print('dropped in order: ' + json.dumps(strict['dropped']))

        # The writer drops partitions of the listed tables only: it cannot read their rows, truncate them, or touch another table.
        for statement in ("SELECT count() FROM cdnf.edge_events",
                          "TRUNCATE TABLE cdnf.edge_events",
                          "ALTER TABLE cdnf.served_zones DROP PARTITION ID 'all'"):
            refused = run('docker', 'exec', query.container, 'clickhouse-client', '--user', 'cdnf_zones', '--password', 'isolated-zones', '--query', statement, check=False)
            assert refused.returncode != 0 and 'ACCESS_DENIED' in refused.stderr, (statement, refused.stdout, refused.stderr[:300])
        print('e2e telemetry disk budget passed')


if __name__ == '__main__':
    main()
