<!-- The written guide for the cdnf-noc-wall dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

A kiosk screen for a large display: the global traffic stats, a map of PoP health, probe results, and alerts, laid out to fit one 1080p screen without scrolling.

## Reader

The NOC, on a wall display. The `NOC wall` playlist starts here.

## Questions

- Is global traffic, error ratio, cache hit, and latency normal at a glance?
- Is any PoP unhealthy on the map?
- Is any synthetic probe failing, and from which PoP and IP version?
- Which alerts fire and for how long?

## Empty panels

The traffic stats read two sources. **Requests** and **Bandwidth** are Prometheus rates built from counters that Vector on each PoP derives from the edge access log; **5xx ratio**, **Cache hit**, and the p95 stats read the ClickHouse rollups that the same log feeds. A rate panel shows **No traffic** both when nothing was requested and when no PoP reports at all: the panel alone cannot tell the two apart. Check **Events dropped** and **Events delivered** on [Now](now.md), or [Telemetry pipeline](telemetry-pipeline.md), before you read an empty panel as an idle platform. A ClickHouse ratio or percentile shows its empty text when the window holds no requests, never 0 percent.

The map reads enabled edges and their heartbeat from the control database. An empty map means no enabled edge has a country set, or the control database source is unreachable. **Probe results** is empty when Prometheus has no `probe_success` series, which means the blackbox exporter is not scraped.

## Investigate

**Observation:** one dot on **PoPs by health** turns red and **5xx and p95** shows the p95 line rising.

1. Select the red dot. Its data link opens [PoP detail](pop-detail.md) for that PoP.
2. On the wall itself, check **Probe results**: a 0 for the same PoP on both IP versions points at the PoP; a 0 on one IP version only points at that address family's path.
3. Compare with **Requests by status class**: if 5xx rises at the same time, clients are affected.
4. Follow the [edge or cell failure runbook](../../operations/runbooks.md#edge-or-cell-failure).

**Conclusion it supports:** a red PoP with failing probes and rising 5xx is a serving problem in that PoP; a red PoP with passing probes is usually a heartbeat or control-link problem.

## Panel: PoPs by health

Green means the heartbeat is fresh and red means it is not, from the control database `grafana_edges` view. The map places one marker per country, so two PoPs in one country share a marker.
