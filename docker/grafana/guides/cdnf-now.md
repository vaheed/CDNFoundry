<!-- The written guide for the cdnf-now dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The home dashboard. It answers "is anything wrong right now, and where do I look?" in one screen: one status sentence, every firing alert with the dashboard that explains it, a strip of health counters, global traffic, PoPs, DNS, and the telemetry pipeline.

## Reader

Everyone. It is the organization home and the home of the `noc` team. Start every shift and every page here.

## Questions

- Is the platform healthy, and if not, what is the one-line reason?
- Which alerts fire, since when, and which dashboard explains each one?
- Are edges stale, operations failing, DNS zones drifting, or rollouts paused?
- How much traffic is the fleet serving, with what error ratio, cache hit ratio, and latency?
- Is any PoP different from the others?
- Is telemetry arriving, so the other numbers can be trusted?

## Empty panels

**Platform status** comes from `cdnfoundry_status_summary`, which the control plane exports on its metrics endpoint. When the control plane is not scraped the panel says **Not reporting**; that is a monitoring problem, not a healthy platform.

The health counters (**Unhealthy**, **Stale**, **Failed ops**, **DNS drift**, **Paused**) are gauges the control plane exports. A real zero is shown as `0`. **Not reporting** means the series is missing, for example because the control plane metrics endpoint is down. **Alerts** uses `or (0 * max(up))`, so it shows 0 while Prometheus scrapes anything at all.

The traffic stats read two sources. **Requests** and **Bandwidth** are Prometheus rates built from counters that Vector on each PoP derives from the edge access log; **5xx ratio**, **Cache hit**, and the p95 stats read the ClickHouse rollups that the same log feeds. A rate panel shows **No traffic** both when nothing was requested and when no PoP reports at all: the panel alone cannot tell the two apart. Check **Events dropped** and **Events delivered** on [Now](now.md), or [Telemetry pipeline](telemetry-pipeline.md), before you read an empty panel as an idle platform. A ClickHouse ratio or percentile shows its empty text when the window holds no requests, never 0 percent.

**Events dropped** and **Delivery errors** show 0 only while a Vector target is scraped (the query adds `0 * max(up{job=~"vector.*"})`). **Not reporting** there means Prometheus cannot see any Vector, which also explains empty traffic panels.

## Investigate

**Observation:** **Platform status** reads *Degraded: 2 edges stale* and **Stale** shows 2, while **Requests** looks normal.

1. Look at **Firing alerts**. A `StaleEdgeHeartbeat` row names the PoP in its **PoP** column. Select its **Dashboard** link: it opens the explaining dashboard at the time the alert started.
2. In the **PoPs** table, sort by **Heartbeat age**. The stale PoPs have an age far above the others; if their **Requests/s** is still non-zero, the edges serve traffic but cannot reach the control plane.
3. Set the **PoP** variable to one stale PoP and open [PoP detail](pop-detail.md) from **Siblings**. The variables carry over.
4. If its gateways are ready and traffic flows, the problem is the control link, not serving: follow the [stale edge heartbeat runbook](../../operations/runbooks.md#stale-edge-heartbeat).

**Conclusion it supports:** stale edges with steady traffic keep serving their last valid configuration but will not receive new changes until the heartbeat recovers.

## Panel: Platform status

The sentence is built by the control plane from the same health checks as the counters below it. It names at most the most important causes; open the counters and the alerts table for the complete list.

## Panel: PoPs

Three Prometheus queries are merged into one table: requests per second and the 5xx share by PoP (both from the 5-minute rates), and the heartbeat age the control plane reports. The 5xx share here is a 5-minute ratio of rates, so it can differ from the **5xx ratio** stat, which covers the whole selected range from ClickHouse.
