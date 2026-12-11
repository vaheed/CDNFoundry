---
title: Staging qualification, 10 December 2026
description: Release 2.5.1 on the three-host staging fleet, with retests of the open findings, fault drills, and two new defects in monitoring and telemetry.
---

# Staging qualification, 10 December 2026

All addresses, hostnames and credentials are masked. Raw values stay in the untracked `.stage` directory. The fleet is the
three-host staging fleet (one control node, two PoPs) on release 2.5.1. A canary on the control node requested one domain
once a second, alternating between both PoPs.

**Release 2.5.1 is not qualified on staging.** Serving passed the fault drills, but two defects are open and several
checks were not run.

| Gate | Status |
| --- | --- |
| Implementation | No platform behavior was changed by these runs. |
| Documentation | This page and [Limits](../reference/limits.md). |
| Automated and runtime qualification | Partial: failed on the two findings below, with the gaps listed under [Not verified](#not-verified). |
| Browser suite | Not run: no panel changed in these runs. |

## Results

| Check | Result |
| --- | --- |
| Release identity | `v2.5.1` on all three hosts, images built from the release commit. Latest Laravel migrations applied. |
| Health | Components healthy, 29 scrape targets up, no error lines in the control services' logs for the last hour. |
| Backups | The newest scheduled backups succeeded. A fresh database dump was taken before the load and fault tests. |
| DNS, from a host that does not intercept port 53 | Authoritative answers over UDP and TCP from both PoPs, `NXDOMAIN` for a missing name, `REFUSED` for a foreign name, zone transfer refused. IPv4 only. |
| HTTPS | Verified certificate chain, HTTP/2, HTTP redirects to HTTPS, unknown host refused (`421`, or no TLS connection). |
| Management paths | `/horizon` and the administrator panel answered `403` from a non-management address; the admin API refused that network. |
| Slow headers | Closed at 10 seconds. |
| Slow body | Ended at the maximum request duration, recorded as `408 request_duration_exceeded`. The 5 December finding is closed. |
| WAF attack burst | `403`, then `429 client_temporarily_blocked` with `Retry-After`. The 5 December finding is closed. |
| TLS handshake flood | The gateway refused handshakes above the per-client budget; the rest were served. |
| TLS handshake failures | Recorded in ClickHouse (invalid hello, handshake budget, unknown route). |
| Limiter refusals | Now recorded with their reasons, but not all of them: see finding 2. |
| Docker socket proxy | Container inspect, stats, `info` and images answered `403`; ping and the container list `200`. The 5 December finding is closed. |
| Origin under a flood of uncached paths | The canary, a different client, got `504` from both PoPs for about 25 seconds. The origin was the limit. |
| Fault: cache, queue broker, control database, ClickHouse, each stopped alone | Passed. Canary unbroken. |
| Fault: one cell, the edge agent, each stopped alone | Passed. Canary unbroken. |
| Fault: control services stopped for about two and a half minutes | Passed. Serving unchanged. |
| Fault: PoP Docker restart | Passed. That PoP refused connections for about 21 seconds; the other kept serving. |

## Findings

1. **Open, high: monitoring services keep running old configuration.** The metrics server on the control node had not
   reloaded since 29 November, although its alert files changed on 6 and 9 December. 13 alerts in the release are not
   loaded, among them `UploadScannerUnavailable`, `UsageCountersDisagree`, `UsageFinalizationStale`,
   `TelemetryBufferFull`, `CellRulesetDiffers` and `CDNFoundryDnsDeploymentsDrifted`. The control node's log pipeline
   process is also older than its configuration file. Fleet in 2.5.1 reloads services whose files change; services that
   were already stale before it appear to stay stale (inferred from the dates, not reproduced).
2. **Open, high: access log lines are lost under load.** Cells send them to the local log pipeline over UDP. Its receive
   buffer is the kernel default (212 KB) and overflows: the kernel's drop counter was 100 on one PoP and 2,073 on the
   other, which matches the refusals missing from ClickHouse (100 and 2,072). The largest run lost 1,828 of 2,696
   refusals. Analytics, request logs and security views undercount during a flood, and no alert reports it. Usage
   counters are counted in the cell and were not checked here.
3. **Open, low: the shared pool offers upload scanning but no edge runs a scanner.** The edge pages show **Upload
   scanner: Unavailable**. No domain has scanning enabled, so no upload is refused today. The PoPs have about 2.2 GB of
   available memory and the scanner needs a limit of at least 2.5 GiB. The alert for this state is one of those not
   loaded in finding 1.
4. **Open, high: one PoP's log pipeline is stale, and origin probes are counted as requests.** The log pipeline on one
   PoP had run since 29 November with a newer configuration file on disk. Its origin probe events reach the request
   table instead of the probe table, so analytics and usage count them as customer requests (99 of 246 requests in a
   12 hour window for the test domain). Not restarted. Other services on that PoP and the control node are also older
   than a mounted file; this was judged by file times only.
5. **Closed, not a defect: older usage rows disagree.** Hours before 14:00 UTC were read from a rollup that also counts
   refused requests, which cells do not count. For one domain hour, six events less two refused requests matched the
   counters in count and bytes. The rollup added by 2.5.1 counts allowed requests only, and every hour judged since it
   started agrees.
6. **Open, medium: an origin update without a `host` answers `500`.** `PUT .../origin` with a partial body fails in the
   hostname check instead of returning a validation error. Nothing is changed by the failed request.
7. **Open, medium: a `version.bind` query can raise the critical DNS alert.** The DNS answer objective counts every
   `SERVFAIL`. The only failed queries found were `version.bind` `TXT`, and `SLOBurnDnsAnswerFast` fired on this
   low-traffic fleet.

## Follow-up the same day

With the owner's approval, three changes were made and the checks that need an administrator were run with a temporary
token, revoked afterwards.

| Change | Result |
| --- | --- |
| **Offer upload scanning** turned off on the shared pool | Reconciliation succeeded. `UploadScannerUnavailable` cleared. Finding 3 is closed. |
| Metrics server reloaded on the control node | Loaded alerts went from 77 to 90. |
| Log pipeline restarted on the control node | Healthy. Finding 1 is not closed: see finding 4. |

| Check | Result |
| --- | --- |
| URL purge and full purge | Passed on both PoPs. The URL purge left the other cached object in place. |
| Origin test | Healthy. |
| Origin fault (closed port), then restore | New requests got `502`, cached objects kept serving, and both PoPs recovered within seconds. The origin was restored unchanged. |
| Request log export | Succeeded. |
| Usage reconciliation | Failed: 93 of the last 48 hours' domain rows disagree. See findings 4 and 5. |
| Analytics parity | Failed for the test domain: the API total includes origin probes. See finding 4. |

Log Push was not run, because it needs an external destination. The other items under Not verified are unchanged.

## Second follow-up

| Check or change | Result |
| --- | --- |
| Swap | 4 GB added to both PoPs and kept across reboots. The control node already had it. |
| Upload scanner, enabled through Fleet | Ready on both PoPs. The shared pool offers scanning again. A standard antivirus test file was refused with `403` on both, a clean file passed, and the test domain was set back to Off. |
| DNS node loss | One PoP's DNSdist stopped: the other kept answering over UDP and TCP. Restored. |
| Zone serials | Equal on both PoPs for the four zones checked. |
| Protocol limits | Oversized header and path refused, `TRACE` `405`, oversized body `413`, TLS 1.1 refused, range `206`, WebSocket upgrade `101`. |
| Logs and resources, last hour | The errors found came from these tests. Worker restarts were the hourly recycle. Memory available on the PoPs is about 1.3 GB with the scanner running. |

Further findings:

- **The scanner's signature updater stops for good when refused.** The update servers answered `403` with a day's
  cool-down on both PoPs; the updater exited and the scanner stayed healthy.
- **The PoPs lack Fleet's network settings.** The receive buffer is still the kernel default, because only bootstrap
  applied them. This contributes to finding 2.
- **DNSdist 2.1.2 needs a security update** (PowerDNS Security Advisory 2026-15).

The repository fixes findings 2, 4, 6 and 7 and these three. None of the fixes is on staging until the next release is
deployed.

## Short re-checks on release 2.5.2

Run on 10 December after the upgrade. They are not a qualification, and the list below still applies to what they did
not cover.

| Check | Result |
| --- | --- |
| Versions, containers, monitoring | Release 2.5.2 everywhere, containers healthy, 29 scrape targets up, DNSdist 2.1.4. |
| PoP network settings | Applied by the upgrade. No UDP drops seen. |
| Purge | URL and full purge: a short bypass, then cache hits again. |
| Origin fault | New requests answered `502`, cached objects kept serving, recovery in about 7 s. The origin was restored unchanged. |
| Upload scanner | A standard antivirus test file refused with `403` on both PoPs, a clean file passed, then set back to Off. |
| Request log export | Succeeded with 251 rows, not truncated. |
| Analytics | API totals equal to the raw events. |
| DNS node loss | One PoP stopped: the other kept answering. Recovered. |
| Protocol limits | `ANY` over UDP truncated, a 40 KB header refused. |

The scanner signature updater was still inside the update server's cool-down, so the stale signature alert was firing.
Panels were not checked in a browser.

## Not verified

- HTTP/3, IPv6 (the fleet has none), DNSSEC (not enabled on the test zones).
- Sustained load and saturation figures, connection exhaustion, header and body size bounds, cache stampede, large
  objects, WebSocket.
- Purge, origin faults, request log exports, Log Push, analytics parity between panel, API and Grafana, usage
  reconciliation: these need an administrator session or token and were not run.
- Grafana panels, alert fire-and-recover pairs, DNS node loss, disk pressure, restore from backup, upgrade and rollback.
- The local runner (`make dev-production-qualification`), the browser suite, and the owner evidence gates
  (external IP, Anycast, external load, Fleet installer, independent review).
