<!-- The written guide for the cdnf-propagation dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

How long configuration and purges take to go from the control plane to every PoP, and which PoP is slowest.

## Reader

The NOC and platform administrators, when changes seem not to apply.

## Questions

- What is the oldest purge or edge artifact a PoP has not applied yet?
- How long did the slowest recent purge take?
- Is any DNS zone serial behind?
- Which edge is behind, and by how many artifacts?

## Empty panels

The age stats are gauges from the control plane. A small value or 0 means nothing is pending; **Not reporting** means the control plane is not scraped. **Slowest PoP** is a table from the control database: **No data** there is the healthy case, because only edges that are behind are listed.

## Investigate

**Observation:** a domain user says a purge has not taken effect after five minutes.

1. Read **Oldest pending purge**. If it is near five minutes, the purge is still waiting on at least one PoP.
2. **Slowest PoP** names the edge that has not applied the newest artifact.
3. Open that edge in [PoP fleet](pop-fleet.md) and check its heartbeat. A stale heartbeat means it cannot fetch anything.
4. Follow the [cache purge failure runbook](../../operations/runbooks.md#cache-purge-failure).

**Conclusion it supports:** a purge applies on each PoP independently; until the slowest PoP applies it, that PoP can still serve the old object.
