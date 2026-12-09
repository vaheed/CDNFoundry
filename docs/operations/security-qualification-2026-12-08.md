---
title: Security qualification, 8 December 2026
description: What was run to qualify the managed WAF, upload scanning and security update requests on a development host, what passed, and what has not run.
---

# Security qualification, 8 December 2026

This records the qualification of the [security programme](../roadmap.md) on the `dev` branch after release 2.4.1. It is
not a release record. **No release is ready:** nothing below ran on a deployed fleet, and no upgrade or rollback has run.

## What was tested

| Item | Value |
| --- | --- |
| Source | `dev` after 2.4.1; the last tested change is the commit that adds this page |
| OpenResty base | `1.31.1.1-2-alpine`, digest `sha256:5f621903212e` |
| ModSecurity, connector | commits `1925753989cc`, `3f4b57df10ce` |
| OWASP CRS | commit `e03a4f6dabc7` (4.30.0) |
| ClamAV | 1.4.7 image, digest `sha256:918b668d446b` |
| Topology | One 32-CPU development host (kernel 6.8, Docker 29.1.3): the development stack, and disposable cells, scanner and origin containers |
| Limits | Cell 1 CPU; scanner 1 CPU and 3 GiB |

Newer upstream versions existed on that day (CRS 4.31.0, ClamAV 1.5.5) and are not pinned or qualified.

## Qualification matrix

| Configuration | What passed | Not shown |
| --- | --- | --- |
| WAF Off | Within 3% of 2.4.1 in CPU per request ([cost](waf-verification-baseline.md#disabled-features)) | |
| Managed CRS | Real-cell WAF, body inspection, scoped exclusion and rule set mismatch tests; detection and clean blocks no worse than the baseline | Accuracy on real traffic |
| Upload scanning | Clean, unsafe, unsupported, overload, outage and cleanup cases; no refused upload during a signature reload | A scanner deployed by Fleet |
| Security updates | Laravel and Fleet tests for requests, canary, offline archives, refusals and rollback; host preflight against local images | Any update, canary or rollback on real hosts; the Component images workflow |
| All enabled | Both engines on the same uploads; with the scanner stopped, uploads get `503`, the WAF still blocks, other requests are served | More than one cell |

## Cost of each combination

1,000,000-byte file in a multipart POST, 200 requests one at a time for latency and CPU, then 200 at each level across
20 domains. Latency is p50 / p95 / p99.

| Case | Latency | Cell CPU per request | Scanner CPU per request |
| --- | --- | ---: | ---: |
| WAF Off, not scanned | 26 / 36 / 43 ms | 21 ms | 2 ms |
| WAF Off, scanned | 73 / 100 / 131 ms | 34 ms | 43 ms |
| Recommended, not scanned | 188 / 224 / 240 ms | 181 ms | 6 ms |
| Recommended, scanned | 233 / 279 / 318 ms | 193 ms | 47 ms |

| Uploads in flight, scanned | WAF Off: per second, p99, refused | Recommended: per second, p99, refused |
| ---: | --- | --- |
| 1 | 8.1, 114 ms, 0 | 3.5, 342 ms, 0 |
| 4 | 21, 328 ms, 0 | 5.9, 1,188 ms, 0 |
| 8 | 19, 689 ms, 0 | 7.6, 1,745 ms, 0 |
| 16 | 18, 1,204 ms, 76 | 8.8, 2,966 ms, 1 |

With the WAF off the scanner's CPU is the limit; with it on, the cell's. Cell memory peaked at 112 MiB and the scanner at
2.0 GiB. Peak figures for ordinary requests, accuracy, false positives and the size of each corpus are in the
[WAF verification baseline](waf-verification-baseline.md); what is not covered is in
[Security limitations](security-limitations.md).

**One unexplained failure:** in the first run with the WAF on, one upload received no response. Two further full runs and
a diagnostic run, several thousand uploads, did not repeat it. Its cause is not known.

## Automated and runtime checks

| Check | Result |
| --- | --- |
| Laravel suite | 1,137 passed and 1 failed (a table missing from the documented inventory); fixed, and the affected tests rerun |
| Pint, PHPStan, OpenAPI, Compose configuration, supply chain policy | Passed |
| Contract and observability tests | 176 passed |
| Fleet tests | 498 passed, 2 skipped |
| Go (`edge-agent`, `edge-gateway`): format, vet, tests | Passed |
| Real runtime: upload scanning, managed WAF, body inspection, scoped exclusions, rule set mismatch, OpenResty runtime | Passed |
| Outages and exhaustion: serving with control and telemetry services stopped, control plane faults, analytics unavailable, full telemetry buffer, full rate limit memory, key floods | Passed |
| Browser, light and dark, desktop and phone: security updates, upload scanning, every screen with accessibility checks, edge health, WAF tuning, assistant settings, domain dashboard | 161 passed, 3 skipped |
| Full browser suite | Not run; it runs before a pull request into `main` |

Policy corruption is covered by the OpenResty runtime test (an invalid runtime file keeps the last valid one) and by the
edge agent's tests for corrupt manifests. Update interruption is covered by Fleet tests only.

## Not run

- Upgrade from 2.4.1 and rollback with existing domains and settings.
- The scanner deployed by Fleet, a component update, a canary or a rollback on real hosts.
- The Component images workflow, so no component image or SBOM has been published.
- Any load or failure test on staging.

Every feature stays off by default.
