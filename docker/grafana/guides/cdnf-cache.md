<!-- The written guide for the cdnf-cache dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

How well the cache works: hit ratio by requests and by bytes, the cache status mix, bytes saved, how full each cell's cache volume is, and how long purges take to apply.

## Reader

The NOC, and platform administrators sizing cache volumes.

## Questions

- What share of requests and bytes is served from cache?
- Did the hit ratio drop, and which cache statuses replaced hits?
- How many bytes did the cache save the origins?
- Is any cell's cache volume close to full?
- How many purges were requested, and how long did they take to reach every PoP?

## Empty panels

**Hit ratio** stats and **Hit ratio over time** read ClickHouse; they show their empty text when the window holds no requests. **Cache status mix** reads Prometheus rates and shows **No traffic** when no counter reports. **Purge pending age** shows **Not reporting** when the control plane is not scraped; when every purge has been applied it shows a small age or 0, not empty. **Purge volume** always covers the last 7 days.

## Investigate

**Observation:** **Hit ratio over time** drops from 70 to 30 percent at 14:00.

1. In **Cache status mix**, see which status grew: `MISS` growth with steady traffic suggests a purge or a cache-key change; `BYPASS` growth means requests now skip the cache, for example because of a cookie or a cache rule.
2. Check the annotations at 14:00: a **Purges** marker or a **Settings changes** marker explains a sudden drop.
3. Check **Cache fill by cell**: a volume near full evicts objects early and lowers the hit ratio gradually, not at once.
4. If one domain is the cause, its owner can use **Explain caching** on the domain page to see why a URL is not cached.

**Conclusion it supports:** a sudden drop that lines up with a purge annotation recovers as the cache refills; a drop that lines up with a settings change needs that change reviewed. See the [cache hit ratio runbook](../../operations/runbooks.md#cache-hit-collapse).
