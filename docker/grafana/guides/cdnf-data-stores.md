<!-- The written guide for the cdnf-data-stores dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The health of the data stores: control database size and connections, standby replication lag, ClickHouse inserts, merges, parts, and disk, and Loki ingest and retention.

## Reader

Platform administrators.

## Questions

- Is the control database growing or running out of connections?
- Is the standby behind?
- Is ClickHouse keeping up with inserts and merges, and how full is its disk?
- Is Loki receiving logs and applying retention?

## Empty panels

**Replication lag** has a value only when a standby control database exists; on a single-node control plane it stays empty, and that is expected. **ClickHouse disk used** and the parts panels read ClickHouse's own metrics; **Not reporting** means ClickHouse is not scraped. A ClickHouse outage never stops the control plane, but it empties every ClickHouse-based panel on the other dashboards.

## Investigate

**Observation:** **Parts per partition** keeps rising.

1. **ClickHouse merges and queries** shows whether merges keep up.
2. **ClickHouse insert rate** shows whether inserts became many small batches.
3. **ClickHouse disk used** shows whether merges have room to run.
4. Follow the [ClickHouse or Vector outage runbook](../../operations/runbooks.md#clickhouse-or-vector-outage).
