<!-- The written guide for the cdnf-domain-overview dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

One domain's traffic, cache, origin, security, TLS, DNS, purges, and configuration changes. Select the domain with the **Domain** variable.

## Reader

Support. It is the home of the `support` team.

## Questions

- How much traffic does the domain get, with what errors and cache hit ratio?
- Are its origins slow or failing?
- Is it attacked or blocked?
- When do its certificates expire?
- When was it purged or reconfigured?

## Empty panels

With **Domain** on **All**, the page sums every domain, which is rarely what support wants: pick the domain first. The ClickHouse panels show their empty text when the domain had no requests in the range. **DNS queries** always covers the last 24 hours. The tables read the control database and list nothing when the domain has no certificates, purges, or published configuration.

## Investigate

**Observation:** a customer reports errors since this morning.

1. Set **Domain** to the customer's domain and the range to the last 12 hours.
2. **Requests** shows when 5xx started; **Requests by status code** shows which code.
3. **Configuration changes** and **Purge history** show whether something changed at that time.
4. **Origin latency** rising with the errors points at the origin.
5. Compare with other domains in [Domain comparison](domain-comparison.md), and follow the [one domain returns 5xx runbook](../../operations/runbooks.md#domain-5xx-ratio-high).
