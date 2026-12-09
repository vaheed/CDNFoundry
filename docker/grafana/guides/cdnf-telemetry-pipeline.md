<!-- The written guide for the cdnf-telemetry-pipeline dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The path from edge logs to ClickHouse: events Vector delivers, buffer sizes, drops, sink errors, and the delay from an event to its arrival, per PoP.

## Reader

Platform administrators.

## Questions

- How many events per second reach ClickHouse?
- Do buffers grow or drop events?
- Does any Vector sink fail?
- Which PoP's events arrive late?

## Empty panels

The Vector panels read Prometheus metrics from every Vector instance. `0` drops is a real zero only while Vector is scraped. **Slowest PoP delay** and **Ingest delay by PoP** look back one day; a PoP that delivered nothing in a day is missing from the table rather than shown with a large delay.

## Investigate

**Observation:** **Buffer size** grows for one component and **Sink errors (5m)** is above 0.

1. **Sink errors** names the failing component.
2. Check [Data stores](data-stores.md) for ClickHouse disk and inserts.
3. Read **Telemetry delivery** in [Logs explorer](logs-explorer.md) for the error.
4. Follow the [ClickHouse or Vector outage runbook](../../operations/runbooks.md#clickhouse-or-vector-outage).

**Conclusion it supports:** while buffers hold, events arrive late but complete; once a buffer is full, **Dropped (5m)** rises and the gap is permanent.
