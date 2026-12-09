<!-- The written guide for the cdnf-global-traffic dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Every traffic measure summed across the PoPs you select, then split by region, PoP, protocol, IP version, country, ASN, and hostname.

## Reader

The NOC, during normal operation and when a traffic change needs explaining.

## Questions

- How many requests and bits per second does the fleet serve?
- Which region or PoP carries the traffic, and did that change?
- How is traffic split between HTTP versions and between IPv4 and IPv6?
- Which countries, networks, and hostnames send the most requests, bytes, or errors?

## Empty panels

The traffic stats read two sources. **Requests** and **Bandwidth** are Prometheus rates built from counters that Vector on each PoP derives from the edge access log; **5xx ratio**, **Cache hit**, and the p95 stats read the ClickHouse rollups that the same log feeds. A rate panel shows **No traffic** both when nothing was requested and when no PoP reports at all: the panel alone cannot tell the two apart. Check **Events dropped** and **Events delivered** on [Now](now.md), or [Telemetry pipeline](telemetry-pipeline.md), before you read an empty panel as an idle platform. A ClickHouse ratio or percentile shows its empty text when the window holds no requests, never 0 percent.

**Top ASNs (last 7 days)** reads raw events, which ClickHouse keeps 7 days. Over a longer range it still covers 7 days at most. **Top domains** panels use the hourly rollup because hostnames are not in the 1-minute rollup, so a range shorter than one hour still shows whole hours.

## Investigate

**Observation:** **Requests** doubles within ten minutes.

1. In **Requests by PoP**, find whether one line rises or all of them. One line is a local event; all lines is global demand or an attack spread across PoPs.
2. Check **Top domains by requests** for the selected range. One hostname that jumps to the top is the candidate.
3. Set the **Hostname** variable to it and narrow the time range to the spike by dragging across the chart.
4. Open [L7 attack and flood](l7-flood.md): **Request rate against baseline** shows whether the domain is several times above its own normal, and the top networks, ASNs, and user agents show who sends it.

**Conclusion it supports:** a spike on one hostname well above its baseline, from few networks, is a flood candidate; a spread rise across many hostnames and countries is demand. Follow the [request flood runbook](../../operations/runbooks.md#request-flood).
