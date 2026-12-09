<!-- The written guide for the cdnf-dns-abuse dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Finds DNS abuse: NXDOMAIN and REFUSED shares, response-rate-limit hits, the most queried zones and client networks, and query types used for amplification.

## Reader

The SOC, when DNS query volume or NXDOMAIN rises.

## Questions

- Is a random-subdomain (NXDOMAIN) flood under way, and against which zone?
- Is the response limiter truncating answers to clients?
- Which client networks send the most queries?
- Are amplification-prone query types (ANY, TXT, DNSKEY) rising?

## Empty panels

The share stats read the 1-minute DNS rollup, kept 48 hours, so a longer range covers the last 48 hours only. **Response-limit hits** shows **No traffic** when no answer was truncated or DNSdist is not scraped. **Top client networks** covers the last 7 days and shows networks as /24 or /48. **Amplification-prone queries** always covers the last 24 hours.

## Investigate

**Observation:** **NXDOMAIN rate** rises steeply.

1. **Zones with the most NXDOMAIN** names the zone that is asked for random names.
2. **Top client networks** shows whether a few resolvers or networks send it.
3. **Response-limit hits** shows whether the limiter already truncates answers to those clients.
4. Follow the [DNS flood runbook](../../operations/runbooks.md#dns-flood).

**Conclusion it supports:** a steep NXDOMAIN rise on one zone is a random-subdomain attack; authoritative answers stay correct while the limiter bounds the cost.
