<!-- The written guide for the cdnf-pop-detail dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Everything about the PoPs you select: their share of traffic, gateways and cells, host resources, and their operational logs.

## Reader

The NOC and platform administrators, after a PoP was named by an alert, the map, or another dashboard. Select the PoP with the **PoP** variable first.

## Questions

- Are the gateways of this PoP ready and holding connections?
- Does the gateway refuse connections or routing maps?
- How full are the cells' cache, memory, and connection budgets?
- Is the host short of CPU, memory, or network?
- What did the PoP's services log?

## Empty panels

The traffic stats read two sources. **Requests** and **Bandwidth** are Prometheus rates built from counters that Vector on each PoP derives from the edge access log; **5xx ratio**, **Cache hit**, and the p95 stats read the ClickHouse rollups that the same log feeds. A rate panel shows **No traffic** both when nothing was requested and when no PoP reports at all: the panel alone cannot tell the two apart. Check **Events dropped** and **Events delivered** on [Now](now.md), or [Telemetry pipeline](telemetry-pipeline.md), before you read an empty panel as an idle platform. A ClickHouse ratio or percentile shows its empty text when the window holds no requests, never 0 percent.

The gateway panels read the edge gateway's own metrics. **Not reporting** on **Ready gateways** means Prometheus cannot scrape the gateway, which is different from a gateway that reports not ready (shown as `0`). **PoP logs** shows **No data** when Loki holds no line for the selected PoPs in the range; check [Telemetry pipeline](telemetry-pipeline.md) and the operational log collector before you conclude the PoP was quiet.

## Investigate

**Observation:** an alert names PoP `seed-fra` for 5xx.

1. Set **PoP** to that PoP. With **All** selected the page sums every PoP, which hides a single bad one.
2. Read **Ready gateways** and **Rejected connections**. Rejections that rise with traffic point at the gateway's per-client or handshake limits.
3. Read **Cell capacity**. A cell near 1 on connections is saturated; near 1 on cache it is evicting.
4. Check the **Host** row: high CPU or memory on the host explains slow answers on every cell.
5. Read **PoP logs** around the start of the errors, then follow the [edge or cell failure runbook](../../operations/runbooks.md#edge-or-cell-failure).

**Conclusion it supports:** errors in one PoP with saturated cells or host resources are a capacity problem there; errors with healthy resources point at the origin, so continue on [Origin health](origin-health.md).
