<!-- The written guide for the cdnf-capacity dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Headroom per PoP and cell for cache, connections, memory, CPU, and bandwidth, with a linear 30-day forecast that names the first cache to fill.

## Reader

The business team and platform administrators planning capacity.

## Questions

- How close is the busiest cell to full cache or connection use?
- Which PoP runs out first, and when?
- What was each PoP's peak bandwidth, and where is the total heading?

## Empty panels

The forecasts are straight lines through the last 7 days. On a new install, or right after a cache volume was emptied, they are not meaningful. **First to run out** shows **Not within a year** when no cache is on course to fill. All panels read Prometheus gauges; **Not reporting** means the cells or host exporters are not scraped.

## Investigate

**Observation:** **First to run out** shows 20 days.

1. **Forecast: first PoP to run out** names the PoP and cell.
2. **Cache headroom per PoP** shows whether that PoP fills faster than the others.
3. Options are a larger cache profile on the pool, more cells, or another PoP; see [Scaling](../../operations/scaling.md).
4. Follow the [cell cache or compression pressure runbook](../../operations/runbooks.md#cell-cache-or-compression-pressure).

## Panel: First to run out

Days until the first cell cache is full: for each cell, the free share divided by the cache fill's growth per second over 7 days (`deriv`), converted to days, clamped between 0 and 365, and the smallest value shown.
