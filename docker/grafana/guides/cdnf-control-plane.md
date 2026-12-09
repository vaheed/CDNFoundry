<!-- The written guide for the cdnf-control-plane dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The control plane itself: component health, API and panel latency, queue lanes, scheduler heartbeat, failed jobs and operations, ACME orders, and alert delivery.

## Reader

Platform administrators. It is the home of the `platform-admin` team.

## Questions

- Which control-plane component is degraded or unavailable?
- Are API or panel requests slow, and on which routes?
- Are jobs waiting in a queue lane, and for how long?
- Is the scheduler running?
- Did operations, jobs, or ACME orders fail?
- Does Alertmanager deliver alerts?

## Empty panels

Every panel reads Prometheus metrics the control plane, Horizon, and Alertmanager export. `0` is a real zero; **Not reporting** means the series is missing, which on this dashboard usually means the control plane metrics endpoint is not reachable. Follow the [control-plane metrics unavailable runbook](../../operations/runbooks.md#control-plane-metrics-unavailable) in that case.

## Investigate

**Observation:** **Horizon oldest job age** for the `runtime` lane climbs past 5 minutes.

1. **Horizon queue depth** shows whether jobs accumulate in that lane only or in every lane.
2. **Component health** shows whether Horizon or the database reports degraded.
3. **Bad jobs** and **Failed ops** show whether waiting jobs also fail.
4. In the admin panel, open **Operations** and filter by status to see what is stuck. Follow the [queue backlog runbook](../../operations/runbooks.md#queue-backlog).

**Conclusion it supports:** a backlog in one lane delays that kind of change (for example edge delivery); the edges keep serving their last valid configuration meanwhile.
