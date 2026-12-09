<!-- The written guide for the cdnf-usage-billing dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Usage for reporting and billing: bandwidth, 95th-percentile bandwidth, requests, and DNS queries this month and by domain, region, PoP, edge, cell, and country, from rollups only.

## Reader

The business team. It is the home of the `business` team.

## Questions

- How many bytes, requests, and DNS queries were served this month?
- What is the 95th-percentile bandwidth?
- Which domains, regions, PoPs, edges, cells, and countries account for the usage?
- What do the hourly billing rollups hold?

## Empty panels

The month stats cover the calendar month so far, whatever range you choose. **Requests this month**, **DNS this month**, and **Billing rollups** read the usage database (the control database unless the fleet has a dedicated one), which the hourly usage rollup job fills. The two month stats add up with `COALESCE(..., 0)`, so they show `0`, not an empty panel, before the first rollup: a `0` there does not prove the platform served nothing. Compare it with **Bandwidth this month**, which reads ClickHouse directly. The download and upload panels count bytes the edge sent and received; origin-side traffic is not measured.

## Investigate

**Observation:** **Bandwidth this month** is 30 percent above last month at the same date.

1. **Usage by domain** for the month shows which domains grew.
2. **Monthly bandwidth** shows whether the growth is steady or a jump.
3. **Download by country** shows where it goes.
4. Compare with [Growth](growth.md), and follow the [egress anomaly runbook](../../operations/runbooks.md#egress-anomaly) if the jump is unexpected. The monthly usage report is in the admin API (see [Usage and operations reports](../../operations/reports.md)).

## Panel: p95 bandwidth

Percentile: the 95th percentile of the month's 5-minute bandwidth samples for all domains together, in bits per second. It is the figure many transit contracts bill on, but CDNFoundry does not bill; it only reports.
