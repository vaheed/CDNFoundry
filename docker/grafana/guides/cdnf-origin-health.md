<!-- The written guide for the cdnf-origin-health dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

How customer origins behave from the edge's point of view: response time percentiles, failures, failovers to a backup origin, and the slowest and failing hostnames.

## Reader

The NOC, when 5xx or latency rises and the cause may be an origin rather than the platform.

## Questions

- Are origins slower than usual, and at which percentile?
- How many origin attempts fail, as a rate and as a share?
- Which hostnames have the slowest or most failing origins?
- Did requests move to a backup origin?

## Empty panels

Origin measures exist only for requests that went to an origin. A domain served entirely from cache has no origin time at all, so **Origin p95** and **Failure ratio** show their empty text, not 0. **Origin failures** (Prometheus) shows **No traffic** both when no origin failed and when the counters are not reported. **Failover events (1h)** always covers the last hour, whatever range the dashboard shows.

## Investigate

**Observation:** **Failure ratio** rises to 8 percent.

1. In **Failing origins**, find the hostname with the most failures.
2. Set **Hostname** to it and compare **Origin latency percentiles**: rising p99 before failures suggests an overloaded origin; failures without latency change suggest refused connections or TLS errors.
3. Check **Failover events**: if the hostname has a backup origin, requests should move to it.
4. Open [Logs explorer](logs-explorer.md) and read **Origin connectivity and TLS** for that period.

**Conclusion it supports:** failures limited to one hostname are that customer's origin; follow the [origin failure runbook](../../operations/runbooks.md#origin-failure) and tell the domain owner, who sees the same on the domain's **Analytics and logs** page.
