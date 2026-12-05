---
title: Staging qualification, 5 December 2026
description: Load, stress, fault, accounting and observability results from the three-host staging fleet on release 2.2.2, with the findings that remain open.
---

# Staging qualification, 5 December 2026

All addresses, hostnames and credentials are masked. Raw values stay in the untracked `.stage` directory, never in this
repository. The fleet is the three-host staging fleet (one control node, two PoPs) on release 2.2.2. The owner confirmed
that no production service sits behind any of its domains, so they were valid targets. A canary (one request per second to
one domain, alternating between both PoPs, from the control node, a different address from the load generator) ran throughout.

| Gate | Status |
| --- | --- |
| Implementation | Not applicable: no platform behavior was changed for these runs. |
| Documentation | Limits, analytics and monitoring pages were corrected from these results. |
| Automated and runtime qualification | Partial. Rows below marked "not verified" were not run. |
| Browser suite | Not run: no panel changed in the runs. |

## Before any run

- Running version: `v2.2.2` on all three hosts; every container healthy; disk 59 percent, 24 percent and 23 percent.
- Backups first: a Restic backup snapshot (verified), a PostgreSQL dump, and the TLS and secret material of every host, kept
  outside the repository. Application encryption and signing keys were confirmed present without printing them.
- Public status page fresh (heading **Updated**, not **Last reported**). `/horizon` and the administrator panel answered `403`
  to a non-management address.

## Results

| Scenario | Result |
| --- | --- |
| HTTP/1.1 per-client limit | One address above 100 requests per second plus the 200 burst got `503`. The canary, a different address, kept `302`. |
| HTTP/2 multiplexing | 1,000 requests over 100 concurrent streams on one connection: 936 `503` (limiter), 64 `504` (origin timeout). No cell crash. |
| Connection exhaustion | 400 idle TLS connections from one address: 256 accepted, 144 refused by the gateway; all idle connections closed within 12 seconds. |
| Header, URI and body bounds | Passed: see [Limits](../reference/limits.md#what-a-client-sees-at-a-limit). |
| Slow client, headers | Closed at 10 seconds. |
| Slow client, body | One byte every 4 to 5 seconds kept the request open for over 115 seconds. The maximum request duration was not enforced in 2.2.2; fixed afterwards (finding 2). |
| WAF load | 300 attack-pattern requests from one address: blocks, then `429` containment (`client_temporarily_blocked`), cleared by itself after five minutes. The canary was unaffected. |
| Cache stampede | 50 concurrent requests on a cold object, on each of two PoPs and two paths: one `MISS`, the rest `HIT`. |
| Range and large object | `206` for a range, 49 KB object served in 0.4 seconds. |
| Disk pressure | One PoP filled to 83 percent: serving unaffected, `LokiHostFilesystemPressure` went pending, and the filler was removed (23 percent after). |
| Fault: Valkey (cache and queue), PostgreSQL, ClickHouse | Each stopped alone: serving continued on both PoPs, canary unbroken, service restored. |
| Fault: one cell, the edge agent | Each stopped alone: serving continued, restored. |
| Fault: control outage | `core`, `horizon` and `scheduler` stopped for about two and a half minutes: serving and certificate fingerprints unchanged. |
| Fault: PoP node restart | One PoP restarted: that PoP refused connections for about 19 seconds while the other PoP kept serving; it recovered by itself. A client is protected only by the second PoP and its DNS answer. |
| Fault: DNS node loss | Measured from the control node. DNSdist stopped on one PoP: that PoP's DNS failed at once, the other answered. PowerDNS stopped on the other PoP: the same. Both restored. A test from a network that intercepts port 53 gave false answers (an address with no server answered), so DNS tests need a clean vantage. |

## Accounting

300 requests with a unique path: 300 recorded events (exact). In closed five-minute buckets, the usage counters and the
event table agreed exactly except one request in one bucket (0.7 percent). In the 10:00 UTC hour the usage counter
(10,659 requests plus 281 mitigations) equals the event table (10,939) to one request: the counter keeps refused requests
apart as mitigations. The hourly row was still provisional when checked, so the finalized value was not compared.

## Findings

Findings 1 to 3 are fixed in the checkout and verified by real-runtime tests on the built cell image. They are **not
deployed to staging and not re-measured there**; the owner upgrades staging through Fleet.

1. **Limiter refusals were invisible. Fixed in code.** A client that flooded one cell sent 2,756 requests in 6 seconds; 779
   were recorded and 1,977 `503` refusals from the per-client limiter appeared in no analytics, usage or security view,
   because they carried no domain. Cells now resolve the domain before the limiter answers and record the refusal as a
   `block` with the reason `client_rate_exceeded` or `client_connections_exceeded`; usage counts it as a mitigation.
   Test: `tests/e2e/limiter_refusals_recorded.py`.
2. **The maximum request duration was not enforced. Fixed in code.** A body that is not complete within the limit now gets
   `408` (`request_duration_exceeded`). Test: `tests/e2e/request_duration_enforced.py`.
3. **A stuck log collector alert. Fixed in Fleet.** After an upgrade recreated containers, the collector kept asking for
   removed containers and `TelemetryDeliveryFailures` kept firing until it was restarted. Fleet now restarts the collector
   after an activation recreates containers.
4. **Origin behavior under concurrent misses.** Uncached requests to a slow origin return `504` after the origin timeout, as
   designed; the origin's own capacity was the limit.
5. **Open: WebSocket through a cell.** In a local real-runtime harness the cell answers `101` and the origin sees the right
   upgrade headers, but the client connection is reset when it sends its first frame. The same happens on an image built
   without these changes, so it predates them. Not root-caused; no test is committed for it.
6. **`429` for `client_temporarily_blocked` had no `Retry-After`. Fixed in the checkout, not yet deployed to staging.** The cell now
   sends the time left on the block. Test: `tests/e2e/client_containment.py`.
7. **`TelemetryEventsRejected` fired during the run. Cause found, fixed in the checkout, not yet deployed.** Prometheus on the fleet shows
   a peak of 94,239 discarded events in ten minutes on one PoP, all marked intentional and all from `decoded_edge_syslog`. That
   component dropped both lines that failed the node proof and lines that were cut short or had empty fields, and the alert read
   both. Shape drops now happen in `framed_edge_syslog`, which the alert does not read, so it counts only failed proofs.
   Tests: the Vector unit tests and `TelemetryRejectionAlertTest`. The reason of the lines behind the 94,239 was not sampled.

## Also run, with an administrator token generated for the test

- **Purge under load:** URL and full purge returned `202` and completed on both PoPs. Both showed non-`HIT` within 2 to 4
  seconds (about 7 seconds of skew once); 1,230 of 1,230 requests during the purges returned `200`.
- **Origin faults:** an unreachable scheme or port gave `502` in about 0.08 seconds while cached objects kept serving `HIT`; a
  bad certificate with verification on gave `502`. The origin was restored to its original value each time. Ports outside the
  allowed list are rejected by validation.
- **PostgreSQL restart under load:** 1,388 of 1,388 requests returned `200`.

## Not verified

- **WebSocket:** see finding 5.
- **HTTP/3:** the platform does not serve it (no UDP 443 listener; a forced-QUIC browser connection fails). This matches
  the product scope.
- **A truly slow (black-holed) origin; control outage of one hour or more; 24 hours of
  baseline traffic; duplicate and reordered reports:** not run.
- **Grafana panels with data, alert fire-and-recover pairs, panel and usage rollup totals:** Loki has both roles and all
  three hosts; the rest needs a Grafana login and was not run.
