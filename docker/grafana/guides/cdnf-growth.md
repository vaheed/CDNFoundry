<!-- The written guide for the cdnf-growth dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Growth over time: domains, requests, and bandwidth by month, and the hostnames that grew most.

## Reader

The business team.

## Questions

- How many domains are there, and how many are new?
- Are requests and bandwidth growing month over month?
- Which hostnames grew most?

## Empty panels

The month charts always cover the last year. **Traffic growth (30d)** and **Bandwidth growth (30d)** compare the last 30 days with the 30 days before; on an install younger than 60 days the earlier window is short or empty and the percentage is misleading or empty.

## Investigate

**Observation:** **Traffic growth (30d)** shows +80 percent.

1. **Top growing domains** names the hostnames behind it.
2. **Traffic by month** shows whether it is a trend or one month.
3. Check [Capacity](capacity.md) for whether the PoPs have headroom for it.

## Panel: Traffic growth (30d)

Ratio: requests in the last 30 days divided by requests in the 30 days before, minus one, as a percentage.

## Panel: Bandwidth growth (30d)

Ratio: bytes sent in the last 30 days divided by bytes sent in the 30 days before, minus one, as a percentage.
