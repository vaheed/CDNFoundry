<!-- The written guide for the cdnf-fleet-rollouts dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The serving fleet as the control database records it: edges, cells, placements of domains on pools, pool endpoints that DNS publishes, Fleet rollout state, and edge tasks.

## Reader

Platform administrators.

## Questions

- How many edges are enabled and how many cells are ready?
- Are domain placements settling, and in which state?
- Is a rollout paused on a safety threshold?
- Which pool endpoints does DNS publish or withhold?
- Do edge tasks fail?

## Empty panels

Most panels read the control database. **No matching records** means the query found no rows, for example no rollout exists yet. **Pool endpoints published** and **Endpoint revision mismatches** read Prometheus gauges; **Not reporting** means the control plane is not scraped.

## Investigate

**Observation:** **Paused** shows 1.

1. **Fleet rollouts by state** confirms a paused rollout.
2. **Edges** shows the edge with an old applied sequence or a stale heartbeat, which is what paused it.
3. Open [PoP fleet](pop-fleet.md) for that edge's errors and latency.
4. Follow the [paused fleet rollout runbook](../../operations/runbooks.md#paused-fleet-rollout).
