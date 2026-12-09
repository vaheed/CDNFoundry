<!-- The written guide for the cdnf-telemetry-integrity dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Shows whether the security and traffic data is complete: events Vector rejected or dropped, ClickHouse inserts that failed, how far behind ingestion is, and events stored per PoP.

## Reader

The SOC, before trusting the numbers on the other security dashboards.

## Questions

- Did Vector reject events that failed authentication or validation?
- Were events dropped because a buffer was full?
- Did ClickHouse inserts fail?
- How old is the newest stored event, and does any PoP stop delivering?

## Empty panels

The 1-hour counts are Prometheus increases; `0` is a real zero. **Ingest delay** looks back one day at most: if nothing arrived in a day it has no value. **Events stored by PoP**: a PoP whose line goes flat has stopped delivering, which is exactly the case where the traffic dashboards show **No traffic** for it.

## Investigate

**Observation:** **Events stored by PoP** shows one PoP flat since 10:00.

1. Check **Dropped at buffers (1h)** and **Insert failures (1h)**: non-zero values say where events are lost.
2. Open [Telemetry pipeline](telemetry-pipeline.md) to see that PoP's Vector buffer and sink errors.
3. Until it recovers, read that PoP's traffic from the Prometheus panels (Requests, Bandwidth), which do not depend on ClickHouse.
4. Follow the [telemetry integrity runbook](../../operations/runbooks.md#telemetry-integrity).

**Conclusion it supports:** missing events reduce analytics and security counts for that PoP; serving is not affected.
