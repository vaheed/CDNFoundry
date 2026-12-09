<!-- The written guide for the cdnf-pop-fleet dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

One row per PoP with its health, heartbeat, applied configuration revision, traffic, errors, latency, host load, and cache fill, plus counters for PoPs that fall behind.

## Reader

The NOC and platform administrators, to compare PoPs and find the one that differs.

## Questions

- Which PoP has an old heartbeat or an old configuration revision?
- Which PoP runs component versions different from the desired ones?
- Is any rollout paused or any gateway not ready?
- Does one PoP have more errors, latency, load, or cache fill than the rest?

## Empty panels

The counters are Prometheus gauges. A real zero shows `0`; **Not reporting** means the control plane or gateway metrics are not scraped. In the **PoP fleet** table, a dash in a cell means that query returned nothing for that PoP, for example a PoP with no host exporter has no load value. A PoP missing entirely from the table has no series at all: check that it is enabled and scraped.

## Investigate

**Observation:** **Edges behind** shows 1.

1. In **Applied revision by PoP**, find the line that stays flat while the others step up.
2. In the **PoP fleet** table, compare its heartbeat age. A fresh heartbeat with an old revision means the edge reports in but refused or has not applied the new artifact.
3. Open [Config & purge propagation](propagation.md): **Slowest PoP** lists the edge and how many artifacts it is behind.
4. Open the edge in the admin panel (**Infrastructure → Edges**) and read **Deployment failure**, or search its agent log in [Logs explorer](logs-explorer.md).

**Conclusion it supports:** a PoP that heartbeats but stays behind kept its last valid configuration and refused the new one; follow the [stale edge map runbook](../../operations/runbooks.md#stale-edge-map-or-endpoint-mismatch).
