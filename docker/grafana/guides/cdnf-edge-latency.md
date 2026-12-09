<!-- The written guide for the cdnf-edge-latency dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

How long the edge takes to serve requests, at the median and 95th percentile, by PoP, protocol, and country, and how much of it is origin time.

## Reader

The NOC, when latency alerts fire or users report slowness.

## Questions

- What are the median and 95th percentile edge times?
- Is the time spent at the edge or waiting for origins?
- Is one PoP, HTTP version, or country slower than the rest?

## Empty panels

All panels read ClickHouse quantile states. With no requests in the window the stats show their empty text. **Origin p95 vs edge p95** has no value when the edge p95 is empty or zero. Edge time includes sending the response to the client, so slow client networks raise it even when the origin and the cell are fast.

## Investigate

**Observation:** **Edge p95** is 900 ms, three times its usual value.

1. Read **Origin p95 vs edge p95**. Near or above 1 means requests wait for origins; well below 1 means the time is spent at the edge or on the way to clients.
2. In **Edge latency by PoP**, check whether one PoP leads. One PoP points at that PoP; all PoPs together point at origins or demand.
3. In **Slowest countries**, a single country at the top with normal PoP lines points at client networks in that country.
4. Continue on [Origin health](origin-health.md) or [PoP detail](pop-detail.md) accordingly.

**Conclusion it supports:** high edge p95 with a ratio near 1 is origin latency, which the platform passes through; follow the [edge latency budget runbook](../../operations/runbooks.md#edge-latency-burn).

## Panel: Origin p95 vs edge p95

A ratio of two percentiles over the same selection: origin p95 divided by edge p95. The two populations differ (origin time exists only for requests that went to an origin), so the ratio is a comparison, not the share of time spent at the origin.
