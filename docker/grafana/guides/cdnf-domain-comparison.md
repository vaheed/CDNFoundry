<!-- The written guide for the cdnf-domain-comparison dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Several hostnames side by side: requests, errors, cache hit, bytes, and latency, to see whether one customer differs from the rest.

## Reader

Support.

## Questions

- Is this hostname's error rate, cache hit, or latency different from comparable ones?
- Did they change at the same time?

## Empty panels

The table follows the selected range; the four charts always show the last 24 hours. With **Hostname** on **All**, the charts draw every hostname, which can be many lines: select the hostnames to compare first.

## Investigate

**Observation:** one hostname has twice the latency of the others in **Domains side by side**.

1. Select it and two comparable hostnames in **Hostname**.
2. **Latency by domain** shows whether it has always been slower or started recently.
3. **Cache hit by domain** lower than the others explains higher latency: more requests go to the origin.
4. Open [Domain overview](domain-overview.md) for that domain.
