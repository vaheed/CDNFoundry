---
title: Performance audit, 2026-12-10
description: Measured cost of the edge cell, runtime state, edge agent, gateway, TLS, ClickHouse and control plane against domain count, on this branch.
---

# Performance audit, 2026-12-10

This page records the measurements behind the [performance and scalability programme](../roadmap.md#performance-and-scalability-programme):
what one edge cell, the runtime state, the edge agent, the gateway, ClickHouse and the control plane cost today, and
how that cost grows with domain count. It changes no behaviour. The proposed changes, targets and sizing are on the
roadmap. Sizing for the current release is in [Hardware requirements](hardware-requirements.md).

## How to read the evidence

Every number on this page is one of three kinds, and says which:

- **Measured**: run on 2026-12-10 on this branch, or taken from an earlier measured page that is linked.
- **Calculated**: derived from measured numbers; the formula or the inputs are given next to it.
- **Assumption**: not measured.

Raw results stay outside git, because some were taken against the staging fleet.

## Test environment and method

| Part | Setup |
| --- | --- |
| Host | 32 vCPU Intel Xeon E5-2697 v4 at 2.3 GHz (the CPU model of the staging fleet), 16 GB RAM, kernel 6.8, cgroup v2, Docker 29 |
| Edge cell | `tests/e2e/edge_cell_benchmark.py` with the image built from this tree (`runtime.lua` checksum equal to the repository file). 20 hostnames, 10 KB cached object unless noted, keep-alive, 20-second runs after a 5-second warm-up, two runs per case. CPU per request comes from the cell's cgroup, so throttling is included |
| Floor | The same harness with `--nginx-conf`: plain OpenResty `proxy_cache` with no Lua, once with the same JSON syslog access log and once with no access log |
| Runtime state | Synthetic cell runtime files built from a real dev cell host entry (4.3 KB per hostname plus a 1.8 KB ECDSA certificate entry), decoded with the image's LuaJIT and `cjson`, one CPU |
| Edge agent | `compileRuntime`, the cell file `json.Marshal`, and the stored-state read and digest that `sync()` runs on every poll, at 100 to 100,000 domains built from a real dev artifact, Go 1.26, two CPUs |
| Gateway | The gateway's `relay()` alone in a one-CPU container between two Docker containers, compared with `io.Copy` (kernel splice) |
| ClickHouse | A scratch database on the dev ClickHouse 26.8 with the production `edge_events` definition, 30 million synthetic rows over one day for 100,000 domains with a skewed distribution. Dropped afterwards |
| Control plane | `ReconcileEdgeDomain::handle()` and `PromoteReadyEdgePlacements::execute()` on the dev database inside a transaction that was rolled back, with queues faked |
| Staging | Low-rate sampling only (at most 4 requests per second): 60 new HTTPS connections and 60 DNS queries per PoP, and read-only cgroup counters on one PoP. No load test was run against staging in this audit |

## Baseline

### Edge cell, one cell (measured)

| Case | Requests per second | CPU per request | p50 | p99 |
| --- | ---: | ---: | ---: | ---: |
| Cache HIT, HTTP, WAF off, 1 CPU, 32 connections | 2,315 to 2,539 | 393 to 432 µs | 12 ms | 30 ms |
| Cache HIT, HTTPS (keep-alive), WAF off, 1 CPU | 1,914 to 1,997 | 499 to 522 µs | 15 ms | 35 ms |
| Cache MISS, local origin by hostname, 1 CPU, 16 connections, origin access log off (see the correction below) | 1,019 to 1,055 | 947 to 981 µs | 14 to 15 ms | 32 to 34 ms |
| Cache HIT, WAF balanced, 1 CPU | 274 to 288 | 3,467 to 3,645 µs | 104 to 109 ms | 216 to 222 ms |
| Cache HIT, WAF off, 2 CPU, 64 connections | 4,120 to 4,723 | 422 to 485 µs | 13 ms | 37 to 44 ms |
| Cache HIT, WAF off, 4 CPU, 128 connections | 7,354 to 7,508 | 496 to 531 µs | 16 to 17 ms | 39 to 46 ms |
| 1 MB cached object, WAF off, 1 CPU | 345 to 406 | 2,458 to 2,889 µs | 37 to 41 ms | 84 to 91 ms |
| Cache HIT, WAF off, 50 request rules and 50 firewall rules, 1 CPU | 1,766 to 1,813 | 551 to 567 µs | 17 ms | 41 to 43 ms |
| Floor: plain `proxy_cache`, same JSON syslog log, 1 CPU | 5,146 to 5,430 | 184 to 194 µs | 5.4 to 5.9 ms | 13 ms |
| Floor: plain `proxy_cache`, no access log, 1 CPU | 8,707 to 9,336 | 107 to 115 µs | 3.2 to 3.3 ms | 7.5 to 8 ms |

What this shows (calculated from the table):

- A cached request costs about **412 µs** of CPU. About **111 µs** is NGINX and the network, about **78 µs** is the
  JSON access log sent as one syslog datagram per request, and about **223 µs** (54 %) is the CDNFoundry Lua logic.
- CPU per request **rises with workers**: 412 µs at one worker, 453 µs at two and 513 µs at four, a 25 % loss at four
  workers. Every worker updates the same shared dictionaries under one lock each.
- A cache miss costs about **2.3 times** a cached request at the cell. It is proxied twice: once to the cell's own
  origin server on loopback, then to the origin.
- **Correction.** The first MISS runs showed `dockerd` at 1.26 to 1.48 cores, and this page first put that down to
  the cell resolving the origin name through Docker's embedded DNS on every miss. That was wrong. The benchmark's
  origin wrote its own access log to Docker's log driver. With that log turned off, the same image shows `dockerd`
  at 0.12 cores and the cell at 947 to 981 µs per miss instead of 1,240 to 1,266 µs. Docker's embedded DNS answers a
  container name with a 600-second TTL and costs little. The earlier MISS figures included that harness cost.
- The WAF costs 8.6 times a cached request.
- A 1 MB object costs about 2.7 ms per request at the cell: about **3.1 Gbit/s per cell core**, before the gateway.

### Edge runtime state against domain count (measured)

Decode of one cell runtime file, as every OpenResty worker does on every change (`load()` in `runtime.lua`):

| Hostnames in the cell | File size | Decode CPU per worker | Lua heap per worker |
| ---: | ---: | ---: | ---: |
| 100 | 0.6 MB | 21 ms | 1.2 MiB |
| 1,000 | 5.9 MB | 178 ms | 11.6 MiB |
| 10,000 | 58.7 MB | 1,211 ms | 112.5 MiB |
| 25,000 | 147 MB | 2,960 ms | not measured |
| 50,000 | 294 MB | 6,444 ms | 610 MiB |

Edge agent work per activation and per poll (two CPUs):

| Domains on the edge | `compileRuntime` | Cell file marshal | Cell JSON | Allocated | Stored-state read and digest, every 5 s poll |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 100 | 59 ms | 40 ms | 0.5 MiB | 6 MiB | 17 ms |
| 1,000 | 618 ms | 260 ms | 5.3 MiB | 60 MiB | 224 ms |
| 10,000 | 4.9 s | 4.3 s | 53 MiB | 670 MiB | 1.6 s |
| 50,000 | 25.9 s | 14.0 s | 266 MiB | 3.1 GiB | 9.4 s |
| 100,000 | 39.6 s | 32.7 s | 533 MiB | 6.2 GiB | 97.5 s |

Calculated consequences with the production defaults (cell 0.5 CPU, agent 0.25 CPU and 256 MiB):

- The cell file limit is 64 MiB, so **one cell can hold about 10,900 TLS hostnames** today. The full snapshot from
  `EdgeAgentController::full()` has the same 64 MiB bound; at the measured 7.5 KB per domain artifact it fits about
  **8,900 domains per edge**. 100,000 domains per edge do not fit.
- A cell at 0.5 CPU spends about **2.4 seconds of wall time** decoding a 10,000-host file, and its worker serves
  nothing meanwhile. Every change to any domain of that cell repeats it.
- At 10,000 domains the agent needs about 9 CPU-seconds per activation, about 37 seconds at its 0.25 CPU quota, and
  its per-poll stored-state read (1.6 CPU-seconds) already needs more than its whole quota every 5 seconds.
- Configuration propagation is therefore bounded by domain count, not by the change. With hostnames spread over cells
  (calculated, for 10,000 domains per edge): 0.2 s control-plane job, 2.5 to 3 s average poll wait, about 37 s of agent
  compile at 0.25 CPU, then up to 1 s refresh tick and 2.4 s decode per cell. At 100,000 domains it is several minutes.

### Edge gateway (measured, indicative)

The gateway relays every byte in user space with a 32 KiB buffer per direction and two deadline updates per read
(`copyWithIdle` in `edge-gateway/relay.go`). In the isolated test it used about **0.15 core for 0.34 Gbit/s**, about
**2.2 Gbit/s per core**. Kernel splice (`io.Copy`) measured the same in this setup. The test was limited by its own
generator, so neither figure is a line-rate result. Production limits the gateway to **1 CPU, 256 MiB and 8,192
connections** (`compose.prod.yml`), which caps a PoP host at roughly 2 Gbit/s and 8,192 concurrent client connections
(calculated).

### TLS (measured with `openssl speed`, one core)

| Operation | Per second per core |
| --- | ---: |
| ECDSA P-256 sign (managed certificates are P-256) | 25,359 |
| X25519 key agreement | 12,476 |
| RSA 2048 sign (uploaded RSA certificates) | 942 |

A full TLS 1.3 handshake with a P-256 certificate needs one sign and one key agreement, about 120 µs of crypto, plus
the handshake and certificate selection (assumption: 250 to 300 µs in total). An RSA 2048 certificate
adds about 1 ms per handshake.

### Staging, low rate (measured)

| Measure | PoP 1 | PoP 2 |
| --- | ---: | ---: |
| Network round trip from the test host | 1.7 ms | 2.0 ms |
| New HTTPS connection, TLS handshake p50 / p95 | 26.6 / 37.5 ms | 26.1 / 36.1 ms |
| Cached 3 KB page, first byte after TLS, p50 / p95 | 14.7 / 23.2 ms | 14.9 / 23.2 ms |
| Plain HTTP to the gateway only (421 answer), first byte after connect | 3 ms | not measured |
| DNS, p50 / p95 | under 1 / 1 ms | under 1 / 1 ms |

On an idle PoP with a 2 ms round trip, a cached page takes about 15 ms and a handshake about 26 ms. The gateway alone
answers in about 3 ms, so most of the time is in the cell. The cells' cgroups on PoP 1 showed CPU throttling in about
**10 % of active periods, about 58 ms each** (`nr_throttled`, `throttled_usec`), and the host had CPU pressure
`some avg10` of 8 %. A 0.5 CPU quota pauses a busy cell for the rest of each 100 ms period, which lands in p95 and
p99.

### DNS (measured earlier)

The [2026-11-21 audit](performance-audit-2026-11-21.md#dns) measured about **12,000 queries per second
with no loss** per DNS node with DNSdist at 1.6 cores, PowerDNS at 0.86 and the dnstap Vector at 1.45 (about 3,000
queries per second per vCPU). The first failure is UDP receive buffer drops, not CPU. A random-name flood costs
PowerDNS about 3 times a positive query. The [sizing page](hardware-requirements.md)
records zone onboarding at about **1.6 zones per second**: 100,000 zones take about 17 hours (calculated). Not
re-measured in this audit.

### Telemetry and ClickHouse (measured)

| Measure | Result |
| --- | ---: |
| Synthetic `edge_events` row, compressed | about 61 bytes (the earlier production-like figure is 49 bytes) |
| JSONEachRow insert of 1,000,000 full rows | 12.1 s wall, 38 CPU-seconds of parsing: about 26,000 rows per second per core |
| Log page of the busiest domain (645,000 rows that day), last hour | 20 to 63 ms |
| Log page of a median domain, 24 hours | 29 to 59 ms |
| Blocked requests per minute, busiest domain, 24 hours | 35 to 61 ms |
| Top client addresses, busiest domain, 24 hours | 103 to 139 ms |
| Platform requests per minute, 24 hours, raw events, 30 million rows | 0.74 to 1.51 s |
| Platform top hostnames by 5xx, 24 hours, raw events | 1.04 to 1.13 s |

Per-domain queries are fast because `edge_events` is ordered by `domain_id`. Platform-wide queries on raw events grow
linearly with rows: at the target's event volume (below) one day is billions of rows, so they must read rollups.

Vector sends each ClickHouse sink in batches of **500 to 1,000 events every 1 to 2 seconds** per PoP. At 20 PoPs and
tens of thousands of events per second per PoP, that is hundreds of small inserts per second into one table, and each
insert creates a part (calculated; ClickHouse's guidance is about one insert per second per table with large batches).

### Control plane (measured)

| Measure | Result |
| --- | ---: |
| `ReconcileEdgeDomain` for one domain, 2 edges, warm | 211 to 221 ms, 59 queries |
| `PromoteReadyEdgePlacements::execute()`, nothing deploying | 7.5 to 8.6 ms, 2 queries |
| Production Horizon processes: `edge` / `bulk_maintenance` lanes | 3 / 1 |

Calculated: a change that touches every domain (a platform setting that every snapshot carries, such as public
headers or proxy defaults) needs 100,000 reconciles, about **6 worker-hours** at 215 ms on the single bulk worker,
plus 20 artifact rows per domain. While placements are deploying, `promoteWhenQuorumAcknowledged` runs about three
queries per placement per edge: 100 placements times 20 edges is about **6,000 queries inside one heartbeat
request**, and every agent sends a heartbeat every 5 seconds.

## Not measured in this audit

- A whole edge host under combined load, HTTP/2 with many streams, new-connection TLS rate at the cell, and
  bandwidth at a real 10 or 25 GbE line rate.
- Vector CPU per edge event, Loki and Prometheus at the target fleet size, dashboard response times in the panels
  (the browser suite measures function, not speed), and API throughput under concurrent load.
- DNS was not re-measured; its numbers come from the 2026-11-21 audit.
- Load tests against staging: this audit only sampled latency at a low rate.
