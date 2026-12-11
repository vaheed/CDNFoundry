---
title: Limits reference
description: Reference CDNFoundry API, DNS, edge, cache, security, analytics, and resource bounds.
---

# Limits reference

::: warning Limits protect shared capacity
These ceilings are correctness and failure-isolation controls, not sizing
recommendations. Do not remove them to solve load; measure the constrained
resource and add bounded capacity instead.
:::

These limits are enforced by application validation or the shipped runtime.
[Platform settings](platform-settings.md) can make some limits stricter within
their documented bounds.

## API and bulk work

| Resource | Limit |
| --- | --- |
| Normal list page | 50 or 100 items depending on endpoint |
| Active API tokens | 50 per user across password login, API creation, and panel creation |
| Edge routing snapshot | 250 edges per page |
| Edge manifest | 500 artifacts |
| Full edge snapshot | 100,000 domain artifacts, 96 MiB response |
| BIND import | 1 MiB and 5,000 records |
| Asynchronous import threshold | over 64 KiB or over 100 physical lines |
| URL purge | 100 URLs, 2,048 characters each, 128 KiB payload |
| Cache key | 128 query arguments; none is cached beyond that |
| Request rules | 50 per type per domain, 5 conditions per rule, 10 header changes per rule, 50 header changes per request; ignored cookie names 32 |
| Persisted URL purges per PoP | 50,000 keys, kept one year |
| Outstanding purges (pending or running) | 1,000 per domain |
| Platform rulesets | 10 rulesets, 100 rules per ruleset, 500 listed domains per ruleset |
| Rule presets | 50 user agents, 50 file extensions, and 48 allowed referer hosts per domain |
| Managed WAF adjustments | 100 disabled rules and 100 log-only rules per domain, from the pinned ruleset's catalog |
| Upload scanning | 10 paths per domain; 50 files and 8 MiB per request; 8 concurrent scans per cell, 4 per domain |
| Security rules | 1,000 per domain, 500 per import, 5 conditions per rule, 100 values per list condition, 20 rate-limit rules (ceiling 50) |
| Usage export | 10,000 rows |
| Request log export | 100,000 requests and about 64 MiB per file; one unfinished export per account; 2 GiB for all stored files; files kept 24 hours |
| TLS upload | 16 KiB leaf, 64 KiB chain, 16 KiB key. Keys: RSA 2048 to 4096 bits, or EC P-256 or P-384 |

## Queue lanes

| Lane | Production processes | Worker memory | Tries | Timeout |
| --- | --- | --- | --- | --- |
| `interactive` | 4 | 128 MiB | 1 | 60 s |
| `dns` | 2 | 128 MiB | 3 | 120 s |
| `edge` | 3 | 128 MiB | 3 | 120 s |
| `verification` | 2 | 128 MiB | 3 | 120 s |
| `tls` | 2 | 128 MiB | 3 | 120 s |
| `purge` | 1 | 128 MiB | 3 | 120 s |
| `bulk_maintenance` | 1 | 192 MiB | 2 | 300 s |
| `log_exports` | 1 | 192 MiB | 1 | 300 s |
| `assistant` | 1 | 128 MiB | 1 | 45 s |

Fleet-wide and pool-wide edge reconciliation runs on `bulk_maintenance`; a single domain's change runs on `edge`. Request log exports run one at a time on `log_exports`, so a long export never delays maintenance work. A service pool policy change waits up to 30 minutes for edge acknowledgements.

Health marks a queue degraded when its depth is above 1,000 or its oldest job is older than 900 seconds.

## Security profiles

| Limit | Standard | Protected | Quarantine |
| --- | ---: | ---: | ---: |
| Requests/second | 100 | 50 | 10 |
| Request burst | 200 | 75 | 10 |
| Connections/client | 64 | 24 | 4 |
| Connections/domain | 512 | 256 | 48 |
| TLS handshakes/second per client | 50 | 20 | 5 |
| TLS handshakes/second per domain (cell ceiling, 20 × per client) | 1,000 | 400 | 100 |
| Maximum body bytes | 8,388,608 | 4,194,304 | 1,048,576 |
| Maximum header bytes | 32,768 | 16,384 | 8,192 |
| Header timeout seconds | 10 | 7 | 5 |
| Body timeout seconds | 30 | 15 | 10 |
| Keepalive seconds | 30 | 15 | 5 |
| Requests/connection | 1,000 | 250 | 50 |
| Maximum request seconds (time a client may take to send the request, body included; a response is not cut by it) | 60 | 30 | 15 |
| Origin connections | 128 | 64 | 16 |
| Origin connect seconds | 3 | 2 | 1 |
| Origin read/send seconds | 30 | 15 | 10 |
| Origin retry limit | 2 | 1 | 0 |
| Origin failure threshold | 10 | 5 | 3 |
| Origin recovery seconds | 30 | 60 | 120 |
| Maximum cache-key bytes | 4,096 | 2,048 | 1,024 |
| Cache admissions/second | 50 | 20 | 5 |

Manual profile values cannot exceed the standard ceiling.

### What a client sees at a limit

Measured on a staging fleet from one client address:

| Condition | Result |
| --- | --- |
| Above 100 requests/second plus the 200-request burst from one address | `503` from the cell's request limiter, bounded to that address. Other clients are not affected. Recorded as blocked requests with the reason `client_rate_exceeded`. |
| More than 64 concurrent connections from one address to one cell | `503` for the extra connections, recorded with the reason `client_connections_exceeded`. |
| More than 256 TLS connections from one address to the gateway | The connection is refused. Idle connections that send no request are closed after the header timeout (10 seconds in the standard profile). |
| 20 escalating events (for example blocked attack requests) in a minute | `429` with `client_temporarily_blocked` for five minutes on that cell and domain, then it clears by itself. |
| A request body above the domain's body limit | `413`. |
| A flood of refused or served requests faster than the log pipeline reads them | Serving is unaffected, but some events are lost, so analytics and security views undercount. See the [10 December record](../operations/staging-qualification-2026-12-10.md#findings). |
| A request whose body is not complete within the maximum request seconds, for example one sent a byte at a time | `408` with the reason `request_duration_exceeded`. |
| One header field above 8 KB on HTTP/1.1, or about 16 KB on HTTP/2, or more than about 32 KB of headers in total | HTTP/1.1: `400`. HTTP/2: the connection is closed without a status. A request line above 8 KB answers `414`. |
| Many concurrent uncached requests to a slow origin | `504` after the origin timeout; the cell stays up and cached objects keep answering. |

## Standard cell resources

Compose sets these limits in `compose.prod.yml`. Every OpenResty cell uses the
same limits.

| Container | Memory | CPU | PID limit |
| --- | ---: | ---: | ---: |
| OpenResty cell (each of the eight slots) | 512 MiB (`EDGE_CELL_MEMORY`) | 1 (`EDGE_CELL_CPUS`) | 128 |
| Edge agent | 1 GiB (`EDGE_AGENT_MEMORY`) | 1 (`EDGE_AGENT_CPUS`) | 64 |
| Edge gateway | 1 GiB (`EDGE_GATEWAY_MEMORY`) | 2 (`EDGE_GATEWAY_CPUS`) | 128 |

A cell gets whole CPUs because a fractional limit pauses its single worker for the
rest of each 100 ms scheduling period once it has used its share, which shows up as
tens of milliseconds of added latency. The gateway's memory covers its default of
8,192 connections: each relayed connection holds two 32 KiB buffers.

Each cell caches on its own volume. Four cache areas bound the disk use of one
cell. These are the defaults:

| Cache area | Maximum size | Key index memory |
| --- | ---: | ---: |
| `small` | 256 MiB | 8 MiB |
| `standard` | 1 GiB | 16 MiB |
| `large` | 4 GiB | 32 MiB |
| `streaming` | 8 GiB | 32 MiB |

Set `EDGE_CACHE_MAX_SIZE` (from `1g` to `64t`) to give the four areas of every cell
that much disk together, in the same 1 : 4 : 16 : 32 proportions. Key index memory
grows with each area up to 32, 128, 64 and 64 MiB, which is shared memory inside
the cell's memory limit: raise `EDGE_CELL_MEMORY` to at least `1g` when the cache is
larger than about 50 GiB. Minimum free space and the inactive times stay as in the
cache guide.

The OpenResty runtime also reserves shared memory for limit state:

| Shared state | Size |
| --- | ---: |
| Runtime limits | 10 MiB |
| Security limits | 32 MiB |
| Traffic limits | 16 MiB |
| Cache limits | 16 MiB |
| Cache purges | 16 MiB |
| Domain limits | 8 MiB |
| Connections per client address | 10 MiB |
| Connections per hostname | 10 MiB |
| Request rate per client address | 10 MiB |

Attacker-controlled keys stay bounded in length and lifetime.

## Analytics and telemetry

| Resource | Limit |
| --- | --- |
| Aggregate query range | 90 days |
| Raw query range | 24 hours |
| Domains in one Analytics or log view | 5,000 |
| Vector batch, request and DNS sinks | 1,000 events or 2 seconds |
| Vector batch, security sink | 500 events or 1 second |
| Vector disk buffer, request sink | 1 GiB |
| Vector disk buffer, security and DNS sinks | 256 MiB each |
| Vector buffer when full | Drops the newest events; serving never stops |
| Vector dnstap frame | 102,400 bytes |
| Vector dnstap connections | 32 |
| Raw event TTL | 7 days |
| Hourly aggregate TTL | 400 days |
| Daily aggregate TTL | 3 years |

## Runtime health

Edge capacity health scans at most 1,000 cells. It marks a cell as under
pressure at 80% of a reported memory, cache, temporary-storage, or connection
limit. It also reports degraded when more than 1,000 cells exist, because the
scan is then incomplete. The default fresh-heartbeat threshold is 45 seconds
(`heartbeat_fresh_seconds` in [Platform settings](platform-settings.md)).
