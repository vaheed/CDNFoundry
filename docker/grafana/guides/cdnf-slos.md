<!-- The written guide for the cdnf-slos dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Each service level objective (SLO) with its target, the share of bad events over 30 days, the error budget left, and the current burn rate.

## Reader

The NOC, SOC, and on-call engineers.

## Questions

- Which SLO is burning its error budget, and how fast?
- How much of each 30-day budget is left?
- Which alerts fire because of SLO burn?

## Variables

The extra **SLO** variable lists the seven objectives by name and defaults to `edge_5xx`. No panel on this page filters by it: every panel shows all seven SLOs.

## Empty panels

All panels read the SLO recording rules in Prometheus. A missing SLO row means its recording rules have no data yet, for example on a new install with less history than the rule needs. A burn rate of 1 uses the budget exactly as fast as it accrues; above 1 the budget runs out before the 30 days end.

## Investigate

**Observation:** **Burn rate** for `edge_5xx` jumps above 14.

1. **SLO status** confirms the bad ratio and the budget left.
2. **Firing alerts** shows `SLOBurnEdge5xxFast`; its dashboard link opens [Global traffic](global-traffic.md) at the start time.
3. Find the PoP or hostname responsible there.
4. Follow the [edge 5xx budget runbook](../../operations/runbooks.md#edge-5xx-burn).

## Panel: SLO status

Four queries merged into one row per SLO: the objective, the bad-event ratio over 30 days, the budget left, and the 1-hour burn rate (the 1-hour bad ratio divided by the error budget). The SLO targets are defined in `docker/prometheus/slo-rules.yml`.
