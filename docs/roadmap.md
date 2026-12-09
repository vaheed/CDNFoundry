---
title: CDNFoundry roadmap
description: Owner-admitted features and fixes, and the proposed performance and scalability programme for 100,000 domains on 20 PoPs.
---

# CDNFoundry roadmap

This page tracks owner-approved features and fixes. Work happens on the `dev` branch in bounded increments. Nothing is
built until the owner admits it here; the rules in `AGENTS.md` still apply to every item.

The closed security and analytics programme (managed WAF, SafeUpload, administrator-requested security updates,
analytics and observability) is kept as a
[programme record](operations/security-and-analytics-programme-record.md). Its history also stays in git.

## How an item is written

Add one section per admitted item, using this shape, and keep it short:

| Field | Content |
| --- | --- |
| Id | `FIX-n` for a fix, `FEAT-n` for a feature, `PERF-n` for a performance or scalability item. Ids are never reused. |
| Requirement | What must be true when it is done, in one or two sentences. |
| Durable state | Tables, settings or files that change, and how it rolls back. |
| Bounds and permissions | Limits, who may use it, and what it must not touch. |
| Tests | The unit, e2e, and browser specs that prove it. |
| Docs | The pages that must be updated. |

## Status

An item is `open`, `in progress`, `blocked` (say on what) or `done` (say the commit range and which tests ran).
Record implementation, documentation, automated and runtime qualification, and browser results separately.

## Open fixes

None admitted.

## Open features

None admitted.

## Performance and scalability programme

Status: **proposed**. The owner asked for this audit on 2026-12-10. No item below is admitted yet, and nothing in it is
implemented. Each `PERF-n` item becomes `open` only when the owner admits it here. Items that change data accuracy,
retention or the deferred scope say so and need an explicit owner decision.

The target is one deployment that serves **at least 100,000 active domains from 20 PoPs**, with **5 ClickHouse nodes**,
**2 control nodes** (primary and warm standby) and distributed DNS, without a later change of architecture. Every item
keeps tenant isolation, the security decisions on the edge, the signed and revisioned delivery, and the rule that
nothing is created per domain.

### How to read the evidence

Every number on this page is one of three kinds, and says which:

- **Measured**: run on 2026-12-10 on this branch, or taken from an earlier measured page that is linked.
- **Calculated**: derived from measured numbers with a formula shown on this page.
- **Assumption**: not measured; the item that would measure it is named.

Raw results stay outside git, because some were taken against the staging fleet.

### Test environment and method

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

### Current performance baseline

#### Edge cell, one cell (measured)

| Case | Requests per second | CPU per request | p50 | p99 |
| --- | ---: | ---: | ---: | ---: |
| Cache HIT, HTTP, WAF off, 1 CPU, 32 connections | 2,315 to 2,539 | 393 to 432 µs | 12 ms | 30 ms |
| Cache HIT, HTTPS (keep-alive), WAF off, 1 CPU | 1,914 to 1,997 | 499 to 522 µs | 15 ms | 35 ms |
| Cache MISS, local origin by hostname, 1 CPU, 16 connections | 789 to 804 | 1,240 to 1,266 µs | 18 ms | 41 to 45 ms |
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
  workers. Every worker updates the same shared dictionaries under one lock each (see PERF-3).
- During the MISS runs `dockerd` used **1.26 to 1.48 cores**. The cell resolves the origin hostname through Docker's
  embedded DNS (`127.0.0.11`) on every miss, twice (A and AAAA). That is about 1.7 ms of `dockerd` CPU per miss,
  more than the cell's own cost (see PERF-4).
- The WAF costs 8.6 times a cached request.
- A 1 MB object costs about 2.7 ms per request at the cell: about **3.1 Gbit/s per cell core**, before the gateway.

#### Edge runtime state against domain count (measured)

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

#### Edge gateway (measured, indicative)

The gateway relays every byte in user space with a 32 KiB buffer per direction and two deadline updates per read
(`copyWithIdle` in `edge-gateway/relay.go`). In the isolated test it used about **0.15 core for 0.34 Gbit/s**, about
**2.2 Gbit/s per core**. Kernel splice (`io.Copy`) measured the same in this setup. The test was limited by its own
generator, so neither figure is a line-rate result. Production limits the gateway to **1 CPU, 256 MiB and 8,192
connections** (`compose.prod.yml`), which caps a PoP host at roughly 2 Gbit/s and 8,192 concurrent client connections
(calculated).

#### TLS (measured with `openssl speed`, one core)

| Operation | Per second per core |
| --- | ---: |
| ECDSA P-256 sign (managed certificates are P-256) | 25,359 |
| X25519 key agreement | 12,476 |
| RSA 2048 sign (uploaded RSA certificates) | 942 |

A full TLS 1.3 handshake with a P-256 certificate needs one sign and one key agreement, about 120 µs of crypto, plus
the handshake and certificate selection (assumption: 250 to 300 µs in total, see PERF-9). An RSA 2048 certificate
adds about 1 ms per handshake.

#### Staging, low rate (measured)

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
p99 (see PERF-1).

#### DNS (measured earlier)

The [2026-11-21 audit](operations/performance-audit-2026-11-21.md#dns) measured about **12,000 queries per second
with no loss** per DNS node with DNSdist at 1.6 cores, PowerDNS at 0.86 and the dnstap Vector at 1.45 (about 3,000
queries per second per vCPU). The first failure is UDP receive buffer drops, not CPU. A random-name flood costs
PowerDNS about 3 times a positive query. The [sizing page](operations/hardware-requirements.md)
records zone onboarding at about **1.6 zones per second**: 100,000 zones take about 17 hours (calculated). Not
re-measured in this audit.

#### Telemetry and ClickHouse (measured)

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

#### Control plane (measured)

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

### Bottlenecks by component

The items below are ordered by the stage that holds them. Each names its files, the current cost, the cause, the
change, the evidence, the expected effect, the risk and the acceptance test.

#### Stage: edge state at scale

This stage removes the hard ceilings that stop 100,000 domains from fitting on an edge at all. It comes first because
nothing else on this page reaches the target without it.

##### PERF-1: give latency-critical containers whole CPUs, not fractional quotas

- **Files:** `compose.prod.yml` (`x-edge-cell` `cpus: ${EDGE_CELL_CPUS:-0.5}`, `edge-agent` `cpus: 0.25`,
  `edge-gateway` `cpus: 1`), `docker/openresty/entrypoint.sh` (worker count from the quota), Fleet bundle rendering.
- **Now:** cells get 0.5 CPU and one worker. Staging cells are throttled in about 10 % of active periods for about
  58 ms each; an idle cached page takes 15 ms.
- **Cause:** a CFS quota smaller than the work of one burst stops the whole container until the next 100 ms period.
- **Change:** size cells in whole CPUs (at least 1, with as many workers as CPUs), pin the cell set of a host with
  `cpuset` per cell or per group of cells on dedicated cores when the host is large, and keep quotas only as a
  ceiling for noisy neighbours (CPU weight inside the edge slice). Give the agent at least 1 CPU and 1 GiB at 10,000
  domains (until PERF-2 lands). Raise the gateway to the host's network cores (see PERF-6).
- **Evidence:** staging cgroup counters above; the cell benchmark is throttled less than 1 % at a 1 CPU quota.
- **Impact:** p95 and p99 at idle and moderate load drop toward the network round trip plus about 1 ms; no change in
  throughput per core.
- **Complexity and risk:** low. More reserved CPU per host; the sizing tables below already assume whole CPUs.
- **Acceptance:** at 50 % of a cell's measured capacity, `nr_throttled` grows by less than 0.5 % of periods, and an
  idle cached request has a first byte within 2 ms of the gateway-only answer.

##### PERF-2: incremental, indexed runtime state on the cell

- **Files:** `docker/openresty/runtime.lua` (`load`, `refresh`, `state.hosts[...]` lookups in `access`,
  `origin_access`, `select_certificate`, header and log phases), `edge-agent/main.go` (`activateWithKeys`,
  `compileRuntime`, `writeCellRuntime`), `edge-agent/state_store.go`, `edge-agent/generation.go`,
  `docs/operations/runtime-generations.md`.
- **Now:** every change rewrites each affected cell's whole file; every worker decodes it whole (1.2 s per worker at
  10,000 hostnames, 6.4 s at 50,000) and keeps its own copy (112 MiB per worker at 10,000). The domain's settings,
  security, WAF and rules are copied into every hostname of the domain. A 64 MiB bound caps a cell at about 10,900
  TLS hostnames.
- **Cause:** one JSON document is the unit of change, delivery and loading.
- **Change:** keep the generation and its signed, atomic activation, but make the unit a hostname:
  1. The agent writes a generation as a directory of per-domain entries plus a small index (hostname to domain entry
     and content digest), and a per-generation change list against the previous generation.
  2. The cell loads the index into one `lua_shared_dict` per cell (one copy, not one per worker) and keeps decoded
     domain entries in a per-worker `lua-resty-lrucache` bounded by entry count. A lookup miss decodes one entry of a
     few kilobytes (about 20 µs, calculated from the measured 178 ms per 1,000 entries).
  3. A change applies only the listed entries: the old entry stays served until the new one is verified, and the
     generation pointer still switches atomically.
  4. Domain-level blocks are stored once per domain, and hostnames point to them.
  5. Certificates move to their own store keyed by certificate id, in DER (see PERF-9).
  A second implementation choice, `lua-resty-lmdb` with one memory-mapped file per cell, is worth a spike: it is the
  proven pattern for very large NGINX configurations, but it adds a native module to the image.
- **Evidence:** the decode and heap tables above.
- **Impact:** cell reload cost becomes proportional to the change (one domain: milliseconds), memory per cell becomes
  one shared copy plus a bounded cache, and the 64 MiB bound disappears (calculated: about 6 KB per hostname in
  shared memory, 600 MB for 100,000 hostnames per cell set).
- **Complexity and risk:** high. It changes the cell's loading model; the generation identity, rollback, the
  cell-generation mismatch report and `cell_generation_reload` must keep working. Keep the whole-file path behind a
  setting for one release.
- **Acceptance:** with 100,000 hostnames on a cell: a one-domain change is served within 1 s of activation, no worker
  is blocked for more than 5 ms by a change, the p99 of a constant 50 % load does not change during 10 changes per
  second, and cell memory is below 1.5 GiB.

##### PERF-3: agent work proportional to the change

- **Files:** `edge-agent/main.go` (`sync`, `full`, `activate`, `compileRuntime`), `edge-agent/state_store.go`
  (`loadStoredState`, `persistState`), `core/app/Http/Controllers/EdgeAgentController.php` (`full`).
- **Now:** every 5-second poll reads and hashes every stored domain file (1.6 s at 10,000 domains, 97 s at 100,000);
  every activation recompiles and re-marshals all domains (9 s at 10,000, 72 s at 100,000) and allocates 6.2 GiB at
  100,000. The full snapshot is one signed document with a 64 MiB bound.
- **Cause:** the state is reloaded from disk instead of kept in memory, and compilation is not incremental.
- **Change:** keep the loaded state and the digests in memory between polls and read the disk only at start; compile
  only changed domains into the per-hostname store of PERF-2; page the full snapshot (for example 2,000 artifacts per
  signed page, with the sequence of the last page as the snapshot sequence) so a new PoP can load 100,000 domains.
- **Evidence:** the agent table above.
- **Impact:** a poll with no change costs microseconds; a one-domain change costs milliseconds; a new PoP onboards
  100,000 domains in minutes instead of failing.
- **Complexity and risk:** medium. Crash recovery and the backup must still rebuild the state; the paged snapshot must
  stay signed and refuse a mixed set of pages.
- **Acceptance:** at 100,000 domains: idle poll CPU below 5 ms, one-domain change from manifest to written store below
  200 ms, agent memory below 1 GiB, and an empty PoP serves all domains within 15 minutes of enrollment.

##### PERF-4: control-plane delivery that does not grow with domains times edges

- **Files:** `core/app/Jobs/ReconcileEdgeDomain.php`, `core/app/Actions/PromoteReadyEdgePlacements.php`,
  `core/app/Http/Controllers/EdgeAgentController.php` (`heartbeat`, `applied`, `completeAcknowledgedTombstones`),
  `core/app/Console/Commands/PruneEdgeRevisionHistory.php`, `config/horizon.php`, `edge_artifacts`.
- **Now:** one reconcile is about 215 ms and 59 queries with 2 edges, with a query loop per edge; it stores one
  artifact row with the whole payload per edge (7.5 KB average), so one revision of 100,000 domains is 2,000,000 rows
  and about 15 GB before TOAST compression. Pruning handles at most 1,000 domains a day. Promotion runs inside the
  heartbeat and the `applied` request, with about three queries per placement per edge.
- **Cause:** per-edge payload copies differ only in the cell list and the PoP label; promotion and tombstone checks are
  N+1 loops on the request path.
- **Change:**
  1. Store the payload once per domain revision and keep per-edge rows small (edge, domain, revision, cells, PoP
     label, checksum, signature). The agent merges the cell list and label, which are already signed per edge.
  2. Move `PromoteReadyEdgePlacements` and `completeAcknowledgedTombstones` out of the heartbeat into a unique queued
     job that the heartbeat only dispatches, and rewrite promotion as set queries (acknowledgement per placement from
     one join of `domain_edge_cells`, `edge_cells` and the latest artifact sequence per edge).
  3. Batch platform-wide recompiles: one job compiles a chunk of domains, writes artifacts with one insert, and the
     bulk lane gets its own worker pool sized from the queue age (bounded, never per domain).
  4. Prune per revision count as well as age, in chunks that keep up with the change rate.
  5. Filter operations by the indexed `domain_id` column instead of `input->domain_id`.
- **Evidence:** the control-plane table above; the query loops are visible in the named methods.
- **Impact:** artifact storage drops about 20 times at 20 edges (calculated); a heartbeat costs a fixed few queries; a
  platform-wide recompile of 100,000 domains finishes in under 15 minutes on 8 bulk workers (calculated from 215 ms
  per domain, which batching should reduce).
- **Complexity and risk:** medium. Artifact signatures and the per-edge delivery scope must keep binding the cell
  list; rejection and tombstone handling must keep their current tests.
- **Acceptance:** with 100,000 domains and 20 edges in a disposable PostgreSQL: heartbeat p99 below 50 ms with 1,000
  placements deploying, `edge_artifacts` below 3 GB, and a platform-wide setting change acknowledged by every edge
  within 20 minutes.

#### Stage: edge request path

This stage cuts CPU per request. It holds the largest efficiency gains per core.

##### PERF-5: precompute per-domain decisions and cut shared-dictionary traffic

- **Files:** `docker/openresty/runtime.lua` (`access`, `request_cache_key`, `effective_limits`, `emergency_actions`,
  `prepare_compression`, `client_ban_remaining`, `usage_count`, `finish`, `public_headers`, `cache_status`), and
  `docker/nginx/edge-runtime.conf` (`set_by_lua_block` lines).
- **Now:** about 223 µs of Lua per cached request; CPU per request grows 25 % from one to four workers.
- **Cause (from the code):**
  - about 25 to 30 shared-dictionary operations per request, most on `runtime_limits`, which has one lock for all
    workers; two keys are global and hot (`capacity:requests:<second>` and `compression:active`);
  - `request_cache_key` builds a policy string and its MD5 on every request although it depends only on the domain's
    snapshot and the matching cache rule; four to six `ngx.md5` calls per request;
  - `ngx.req.get_headers(100)` builds a table of every header on every request, used only by header conditions;
  - the host is lowered and normalized six or more times per request (`early_domain_id`, `early_telemetry_proof`,
    `access`, `prepare_waf`, header filters, log phase);
  - `effective_limits` and `emergency_actions` read and sometimes decode JSON from shared memory on every request;
  - the usage counters add six `incr` calls per request.
- **Change:** compute per-domain constants once per loaded entry (cache policy digest, allowed-method set, limits
  merged with the overlay when the overlay changes); keep per-worker counters for global capacity numbers and flush
  them once a second; build the header table only when a rule reads a header; normalize the host once and keep it in
  a request variable; read emergency state from a per-worker copy refreshed by the existing 0.5 s timer; batch usage
  counts per worker and add them to the shared dictionary once a second, keeping the bucket rotation exact.
- **Evidence:** the floor measurements (111 µs without Lua and logging) and the worker scaling above.
- **Impact:** target **below 250 µs per cached HTTP request** at one CPU and **below 10 % growth** from one to eight
  workers (assumption until measured).
- **Complexity and risk:** medium. Every security decision stays where it is; only how state is read changes. The
  usage accounting must stay exact; `traffic_volume_accuracy` and the counter tests prove it.
- **Acceptance:** `edge_cell_benchmark.py` HIT case at 1, 2, 4 and 8 CPUs meets the targets; all runtime security
  suites named in the [2026-11-21 audit](operations/performance-audit-2026-11-21.md#test-results) pass unchanged.

##### PERF-6: an access log that is not one datagram per request

- **Files:** `docker/nginx/openresty.conf` (`log_format edge_json`, `access_log syslog:...`),
  `docker/vector/vector.yaml` (`edge_syslog`, `framed_edge_syslog`, `decoded_edge_syslog`).
- **Now:** about 78 µs per request (19 % of a cached request) for a JSON line of about 70 fields sent as one UDP
  datagram. Vector parses it with a regular expression, parses the JSON, and computes the proof hash on every event.
- **Cause:** NGINX's syslog target has no buffering, and every line repeats every field name.
- **Change:** write the access log to a buffered target (for example a per-cell file or socket on tmpfs with
  `buffer=256k flush=1s`, read by Vector's file or socket source), shorten the line (positional or short keys that
  Vector maps back), and compute the expected proof once at Vector start. A full buffer must drop lines and count
  them, never block a worker.
- **Evidence:** floor with and without the access log.
- **Impact:** about 60 µs less per request (calculated), and less Vector CPU per event.
- **Complexity and risk:** medium. The telemetry proof, the drop-on-full rule and the startup fallback must keep
  working; `telemetry_proof` and `edge_telemetry_startup` cover them.
- **Acceptance:** HIT CPU per request falls by at least 50 µs; no event is lost at 5,000 requests per second per cell
  for 10 minutes; a stopped Vector never changes serving latency.

##### PERF-7: cache origin name resolution

- **Files:** `docker/openresty/runtime.lua` (`resolve`, `origin_access`, `M.balance`).
- **Now:** every cache MISS creates a resolver, queries A and then AAAA in sequence, spawns two light threads and
  destroys the resolver. Docker's embedded DNS does not cache, so the `dockerd` process used 1.3 to 1.5 cores at 800
  misses per second.
- **Cause:** no cache of resolution results.
- **Change:** a per-worker cache of validated addresses keyed by origin host, bounded by entries, honouring the answer
  TTL with a floor and a ceiling (for example 5 to 300 seconds), queried in parallel for A and AAAA, with
  stale-while-refresh. The destination checks (`blocked`, allowed ports) still run on every request against the
  cached address and again in `balance()`, so the security rule "revalidate resolution before connection" still holds.
  Point the cell at a local caching resolver instead of `127.0.0.11`.
- **Evidence:** MISS benchmark and `dockerd` CPU above.
- **Impact:** removes two DNS round trips from each miss (sub-millisecond locally, tens of milliseconds when the
  upstream resolver is remote), and about 1.7 ms of `dockerd` CPU per miss.
- **Complexity and risk:** low to medium. A DNS answer that changes to a blocked address must be refused at its next
  use; `origin_destinations` covers this and needs a TTL case.
- **Acceptance:** MISS benchmark: `dockerd` below 0.05 core, MISS p50 down by at least the measured DNS time;
  `origin_destinations` passes with a rebinding case.

##### PERF-8: one proxy hop for a cache miss

- **Files:** `docker/nginx/edge-runtime.conf` (`@cache_*` locations, the 127.0.0.1:9081 server),
  `docker/nginx/cache-upstream.conf`, `docker/nginx/origin-proxy.conf`.
- **Now:** a miss is proxied twice: the cache location sends it over loopback HTTP to a second server, which runs
  `origin_access` and proxies to the origin. The loopback upstream has no keep-alive, so each miss opens a new TCP
  connection, parses the request twice and buffers the response twice. A miss costs 1,253 µs against 412 µs for a hit.
- **Cause:** the second hop gives the origin request its own phase handlers (failover, circuit, retries) separate from
  the cache.
- **Change:** first, add an `upstream` block with `keepalive` for the loopback hop (small, measurable). Then evaluate
  running `origin_access` inside the cache location's balancer and moving its failover bookkeeping to the log phase,
  removing the hop.
- **Evidence:** MISS cost against HIT cost; the configuration shows the second hop.
- **Impact:** keep-alive alone: assumption, 50 to 150 µs per miss; removing the hop: assumption, 300 to 500 µs per
  miss.
- **Complexity and risk:** keep-alive low; removing the hop high (stale-if-error, `origin_failure`, passive failure
  recording and WebSocket upgrades depend on it).
- **Acceptance:** MISS CPU per request below 800 µs; `edge_purge_protocol`, origin failover and WebSocket suites pass.

##### PERF-9: certificate selection without per-handshake parsing

- **Files:** `docker/openresty/runtime.lua` (`select_certificate`, `certificate_cache`).
- **Now:** each worker keeps at most 512 converted certificates in insertion order; past that every handshake converts
  PEM to DER, and `set_der_cert` and `set_der_priv_key` parse the DER again on every handshake.
- **Change:** keep parsed objects (`ngx.ssl.parse_pem_cert`, `parse_pem_priv_key`, `set_cert`, `set_priv_key`) in an
  LRU sized to the cell's certificates, filled from the certificate store of PERF-2 (DER written by the agent). Prefer
  P-256 for uploaded certificates in the panel guidance; RSA 2048 costs 1 ms per handshake.
- **Evidence:** `openssl speed` above; the code path.
- **Impact:** assumption, 30 to 100 µs less per handshake, and no cliff past 512 certificates.
- **Complexity and risk:** low.
- **Acceptance:** new-connection benchmark (to be added to the harness) at 5,000 handshakes per second: CPU per
  handshake below 300 µs with 10,000 certificates on the cell.

##### PERF-10: cheaper GeoIP lookups

- **Files:** `docker/openresty/geoip.lua`, `access` in `runtime.lua`.
- **Now:** two MMDB lookups per request (city and ASN), each decoding a record into a Lua table before reading one or
  two fields.
- **Change:** profile first; if the lookups show up, cache results per worker by client address (bounded LRU, a few
  seconds) or read only the needed paths.
- **Evidence:** code path only. Not measured.
- **Acceptance:** profile shows GeoIP below 3 % of a cached request.

##### PERF-11: WAF cost per request

- **Files:** `docker/openresty/runtime.lua` (`score_request`, `prepare_waf`), `docker/openresty/waf-score.conf`,
  `docker/openresty/waf.conf`.
- **Now:** 3,556 µs per cached request with the balanced profile (8.6 times a request with the WAF off). Earlier work
  removed ModSecurity from requests that do not need it and moved to jemalloc.
- **Change:** measure, then decide in this order: skip scoring for requests that cannot carry an attack in scope of the
  rules (for example a `GET` of a static extension with no query and no body, when the domain opts in), cache scores
  of identical normalized requests for a short time per domain, and evaluate Coraza or a newer ModSecurity only with
  the [security acceptance thresholds](operations/security-acceptance-thresholds.md). Any skip changes what is
  inspected, so it needs an owner decision and the WAF verification baseline.
- **Impact:** assumption, 30 to 60 % less WAF CPU on typical web traffic.
- **Complexity and risk:** high (security behaviour).
- **Acceptance:** the WAF verification baseline passes unchanged, and balanced HIT CPU falls below 1,500 µs.

#### Stage: edge host, network and storage

##### PERF-12: gateway throughput and connection capacity

- **Files:** `edge-gateway/relay.go` (`relay`, `copyWithIdle`), `edge-gateway/main.go` (`accept`, `handle`),
  `compose.prod.yml` (`edge-gateway` limits, cell networks).
- **Now:** every byte passes through Go user space; 64 KiB of buffers and two goroutines per connection; deadlines are
  set twice per read; limits of 1 CPU, 256 MiB and 8,192 connections; cells sit behind a Docker bridge.
- **Change:** move the idle timeout to a per-connection timer reset on progress instead of a deadline per read, so the
  copy can use `io.Copy` between TCP sockets (kernel splice); pool buffers; size the connection limit and memory from
  the host (for example 100,000 connections and 2 GiB); put cells on host networking or a macvlan/ipvlan network so
  the gateway-to-cell hop does not cross a bridge and NAT. Benchmark at line rate before choosing.
- **Evidence:** relay measurement (about 2.2 Gbit/s per core, indicative), production limits.
- **Impact:** assumption: 10 Gbit/s or more per gateway core with splice on a real NIC; 100,000 concurrent connections
  per host.
- **Complexity and risk:** medium. Idle and half-close bounds must keep their tests (`relay_test.go`).
- **Acceptance:** on a 25 GbE host: 20 Gbit/s of 1 MB cached objects with the gateway below 4 cores; 100,000 idle
  keep-alive connections held with gateway memory below 2 GiB.

##### PERF-13: cache capacity that follows the disk

- **Files:** `docker/nginx/openresty.conf` (`proxy_cache_path` lines), `docker/nginx/proxy-cache.conf`,
  `compose.prod.yml` (cell cache volumes), `core` pool cache profiles (`CachePolicy::profile`).
- **Now:** fixed per cell: `small` 256 MB, `standard` 1 GB (16 MB keys, about 128,000 objects), `large` 4 GB,
  `streaming` 8 GB, with `inactive` from 30 minutes to 24 hours. Eight cells give at most 106 GB per host whatever the
  disk. `proxy_cache_lock_timeout` is 65 s.
- **Cause:** sizes are constants in the image.
- **Change:** render `max_size`, `keys_zone` (about 8,000 keys per MB) and `inactive` per cell from settings, defaulting
  to a share of the cache volume; set the lock timeout from the origin response timeout; keep one cache directory per
  profile and cell (never per domain).
- **Evidence:** configuration.
- **Impact:** calculated: a 3.84 TB NVMe per host holds 30 to 35 times more content; hit ratio is workload-specific
  and must be measured.
- **Complexity and risk:** low to medium (disk budgeting and `min_free`).
- **Acceptance:** a cell configured for 500 GB fills to its limit without evictions before `inactive`, and serves the
  same HIT CPU per request as today.

##### PERF-14: host kernel and NIC settings for edge and DNS hosts

- **Files:** `scripts/install-production-prerequisites.sh`, Fleet host preparation, `docs/operations/production-best-practices.md`.
- **Now:** not set by the installer. The DNS limit is UDP receive buffer drops; DNS is published through Docker port
  mapping, so each UDP query creates a connection-tracking entry.
- **Change:** set and verify `net.core.rmem_max`/`wmem_max`, `somaxconn`, `tcp_max_syn_backlog`, the `fq` qdisc with
  BBR, `ip_local_port_range`, connection-tracking size or `NOTRACK` for DNS UDP, and IRQ and RSS spread across cores.
- **Evidence:** the earlier DNS audit (receive buffer drops at about 12,000 queries per second).
- **Impact:** assumption: DNS loss-free rate up by 50 % or more per node; fewer SYN drops under connection floods.
- **Acceptance:** DNS benchmark loss-free rate of at least 20,000 queries per second on 4 cores; no
  `RcvbufErrors` or conntrack drops at that rate.

##### PERF-15: DNS node throughput and zone onboarding

- **Files:** `docker/dnsdist/dnsdist.conf`, `docker/pdns/pdns.conf`, `edge-agent/dns_sync.go`,
  `core/app/Jobs/ReconcileDnsZone.php`, `core/app/Support/PowerDnsClient.php`.
- **Now:** about 3,000 queries per second per vCPU; the global `MaxQPSRule(50000)` caps a node; onboarding about 1.6
  zones per second on the hidden primary; a DNS node pulls at most 1,000 changed zones per agent loop; one reconcile
  job writes one zone to every cluster in sequence. Proxied records are CNAMEs to the pool hostname (apex uses a LUA
  lookup), so a pool change does not rewrite customer zones. That is the right design and must stay.
- **Change:** more DNSdist listeners and backends only together with PERF-14; make the global QPS cap a setting sized
  per node; batch zone writes on the hidden primary (one transaction per batch through the PowerDNS API or a bulk
  loader for initial import); move PowerDNS secondaries from SQLite to LMDB if write contention shows during mass
  transfers (assumption, measure first); keep the dnstap stream sampled or aggregated at Vector for high query rates.
- **Impact:** assumption: 100,000 zones onboard in under 2 hours; a node serves 30,000 to 50,000 queries per second.
- **Acceptance:** onboarding 100,000 generated zones completes in under 2 hours on the reference primary; the DNS
  benchmark at 30,000 queries per second shows no loss and p99 below 5 ms.

#### Stage: telemetry and analytics

##### PERF-16: ClickHouse batching and the five-node layout

- **Files:** `docker/vector/vector.yaml` (ClickHouse sinks), `docker/clickhouse/init.sql` and migrations,
  `core/app/Support/AnalyticsStore.php`, `compose.prod.yml` (`clickhouse`).
- **Now:** one MergeTree node; Vector inserts 500 to 1,000 events every 1 to 2 seconds per sink per PoP.
- **Change:** raise batches to 50,000 events or 10 MB with a 5-second timeout (or use asynchronous inserts), keep the
  disk buffers and `drop_newest`; for five nodes use `ReplicatedMergeTree` with ClickHouse Keeper on three of the
  nodes, sharded by `cityHash64(domain_id)` so per-domain queries stay on one shard, and a `Distributed` table for
  reads. A layout of 2 shards times 2 replicas plus a fifth node for Keeper, the rollup queries and spare capacity
  keeps every shard replicated (see sizing below).
- **Impact:** calculated: inserts per second into `edge_events` fall from hundreds to about 20 (one per PoP every 5
  seconds per sink); merges stay bounded.
- **Complexity and risk:** medium. The outage rule stays: the panels read through `AnalyticsStore` and answer
  `analytics_unavailable` when ClickHouse is down; `AnalyticsOutageTest` must pass on the distributed tables.
- **Acceptance:** 500,000 events per second sustained for one hour across 20 synthetic PoPs with active parts per
  partition below 300 and no Vector buffer growth.

##### PERF-17: raw request events at CDN volume (needs an owner decision)

- **Files:** `docker/vector/vector.yaml`, `docker/clickhouse/init.sql` (`edge_hourly_mv`, `edge_traffic_1m`),
  usage rollups.
- **Now:** every request becomes one raw row, and the hourly and per-minute rollups are built from raw rows by
  materialized views. At 1,000,000 requests per second that is 86 billion rows a day, about 4.2 to 5.3 TB a day
  compressed at 49 to 61 bytes per row, and about 38 cores of JSON parsing alone at the measured 26,000 rows per
  second per core (calculated).
- **Change (decision needed):** keep counts exact and make raw rows selective. Aggregate per minute at Vector (or from
  the cells' counter-backed usage that already exists) into the rollup tables, and keep raw rows for every request
  that is not a plain allowed cache hit (errors, security decisions, misses) plus a configurable sample of plain hits,
  per domain. The log views then say which rows are sampled. This changes what the request log shows, so it is not
  proposed as a default without the owner.
- **Impact:** calculated: with a 10 % sample of plain hits at a 90 % hit ratio, raw rows fall to about 19 % of today's.
- **Acceptance:** usage and analytics totals equal the edge counters within 0.1 % over 24 hours at the target rate.

##### PERF-18: panel and API queries at 100,000 domains

- **Files:** `core/app/Support/AnalyticsStore.php`, `core/app/Support/QueriesLogs.php`,
  `core/app/Http/Controllers/MetricsController.php`, Filament resources with `searchable()` columns.
- **Now:** per-domain ClickHouse queries read 20 to 140 ms at 645,000 rows per domain per day; platform queries on
  raw events read about 1 s per 30 million rows. The Prometheus scrape of the control plane runs about 50 PostgreSQL
  queries every 15 seconds, several of them counts over whole tables (DNS deployments, certificates, edge cells).
  Text search in the panels uses `LIKE` on columns without trigram indexes.
- **Change:** every platform-wide view reads `edge_traffic_1m` or the hourly rollups (add a rollup where one is
  missing, such as blocked requests per minute); compute the control-plane gauges in a scheduled job every 30 seconds
  and serve the cached text; add `pg_trgm` indexes for the searched columns of domains, DNS records, operations and
  audit logs.
- **Acceptance:** with 100,000 domains, 1,000,000 DNS records and 30 days of rollups: every panel page used in the
  handbook renders in under 1 s at p95, `/metrics` in under 100 ms, and no analytics query reads raw events across
  domains.

#### Stage: control plane and data stores

##### PERF-19: scheduler and queue workers

- **Files:** `core/routes/console.php`, `config/horizon.php`, the `cdnf:*` scheduled commands.
- **Now:** about two dozen commands start a new PHP process every minute (about 1 CPU-second each, measured in the
  earlier audit, about 0.45 core). Sweeps are bounded per run (for example origin checks 100 a minute, DNS drift 100
  every 5 minutes, revision pruning 1,000 domains a day), so at 100,000 domains a full sweep takes many hours.
- **Change:** run the minute commands as queued jobs from one long-running scheduler process (`schedule:work` already
  keeps one process; dispatching instead of spawning removes the boot cost), and size each sweep's limit from the
  domain count so a sweep finishes inside its own period (for example DNS drift over 100,000 zones in 24 hours needs
  about 350 zones every 5 minutes).
- **Acceptance:** scheduler CPU below 0.1 core at idle; every sweep reports its cycle time and finishes within its
  target with 100,000 domains.

##### PERF-20: PostgreSQL at the target size

- **Files:** `compose.prod.yml` (`control-db`), `docs/operations/control-plane-high-availability.md`, migrations.
- **Now:** the dev `dns_records` table holds about 1 MB of live data in 677 MB with indexes, after bulk tests, because
  plain `VACUUM` does not shrink files; failed jobs are 767 MB for 42 rows.
- **Change:** set explicit memory and autovacuum settings for the control database; put PgBouncer in transaction mode
  in front of FPM and Horizon when worker count grows; trim stored exception payloads; document a reindex and
  repack procedure; keep the standby replica for HA and point read-only report and analytics-metadata reads at it
  only if the primary is CPU bound (measure first).
- **Acceptance:** with 100,000 domains: database below 20 GB excluding artifacts, p99 of the agent API queries below
  20 ms, and replication lag below 1 s during a platform-wide recompile.

### Implementation order

| Order | Stage | Items | Why here |
| --- | --- | --- | --- |
| First | Measurement harness | Benchmarks in the regression section | Every later item is accepted against it |
| Second | Edge state at scale | PERF-1, PERF-2, PERF-3, PERF-4 | Without them 100,000 domains do not fit on an edge |
| Third | Edge request path | PERF-5, PERF-6, PERF-7, PERF-8, PERF-9, PERF-10 | Largest CPU per request gains |
| Fourth | Edge host, network and storage | PERF-12, PERF-13, PERF-14, PERF-15 | Bandwidth, connections, cache size, DNS rate |
| Fifth | Telemetry and analytics | PERF-16, PERF-17, PERF-18 | Event volume at the target rate |
| Sixth | Control plane and data stores | PERF-19, PERF-20, PERF-11 | Operational headroom; WAF needs the security baseline |

PERF-1, PERF-7 and the keep-alive part of PERF-8 are small and can be admitted on their own at any time.

### Target performance metrics

| Metric | Today | Target | Kind |
| --- | --- | --- | --- |
| Cached HTTP request, CPU per request, 1 CPU | 412 µs | below 250 µs | measured / target |
| Cached request, growth from 1 to 8 workers | 25 % at 4 workers | below 10 % | measured / target |
| Cache MISS, CPU per request | 1,253 µs plus 1.7 ms in `dockerd` | below 800 µs, no `dockerd` cost | measured / target |
| WAF balanced, CPU per request | 3,556 µs | below 1,500 µs | measured / target |
| Idle cached request, first byte over the network round trip | about 13 ms | below 2 ms | measured / target |
| Hostnames per cell | about 10,900 | 100,000 | calculated / target |
| Domains per edge | about 8,900 (full snapshot bound) | 100,000 | calculated / target |
| One-domain change, control commit to served on every PoP | about 6 s plus 9 s per 10,000 domains | p95 below 15 s at 100,000 domains | calculated / target |
| Worker stall per change | 1.2 s per 10,000 hostnames | below 5 ms | measured / target |
| Gateway, per core | about 2.2 Gbit/s (indicative) | at least 10 Gbit/s | measured / target |
| DNS node, loss-free | about 12,000 queries per second | at least 30,000 | measured / target |
| ClickHouse inserts per second per table | hundreds at target load | about 20 | calculated / target |
| Panel page p95 at 100,000 domains | not measured | below 1 s | target |

### Capacity planning formulas

Symbols: `R` peak requests per second, `h` cache hit ratio, `w` share of requests with the WAF on, `t` share of
requests that open a new TLS connection, `S` average response size in KB, `u` target utilization (0.6).

Edge CPU cores at a PoP:

```text
cores = ( R·(1−w)·h·C_hit + R·w·C_waf + R·(1−w)·(1−h)·C_miss + R·t·C_tls + R·max(0, S−10)·C_kb
          + (R·S·8/10^6) / G_gw + R / E_vec ) / u
```

| Constant | Today (measured) | After the roadmap (target) |
| --- | --- | --- |
| `C_hit` (HTTPS, keep-alive) | 511 µs | 200 µs |
| `C_waf` | 3,556 µs | 1,500 µs |
| `C_miss` | 1,253 µs | 500 µs |
| `C_tls` | 300 µs (assumption) | 250 µs |
| `C_kb`, per KB above 10 KB | 2.67 µs | 1.0 µs (assumption) |
| `G_gw`, gateway Gbit/s per core | 2.2 | 10 (assumption) |
| `E_vec`, events per second per Vector core | 20,000 (assumption) | 40,000 (assumption) |

Other formulas:

- Uplink, Gbit/s at a PoP: `R·S·8/10^6 / 0.7` (keep 30 % headroom). Monthly egress: average Gbit/s × 328.5 TB.
- Edge memory: cells `1 GiB + 2 GiB per 10,000 hostnames per cell today` (measured heap times workers plus a reload
  copy), after PERF-2 `1 GiB + 0.6 GiB per 100,000 hostnames` per cell set; gateway `2 GiB per 100,000 connections`;
  page cache for hot objects on top.
- Cache disk: `hot working set ÷ 0.8`, never less than one day of unique cacheable bytes for the PoP's region.
- Cache disk throughput: `R·(1−h)·S` written plus the share of hits not in page cache read; size NVMe for at least
  `2 ×` that.
- DNS cores: `Q / 3,000` today, `Q / 7,500` after PERF-14 and PERF-15 (assumption); memory `1 GiB + 8 KB per zone`.
- ClickHouse raw rows a day: `86,400 · R_total · f_raw`, where `f_raw` is the raw-row fraction (1 today, about 0.19 with
  PERF-17); storage: rows × 55 bytes × retention days × replicas; ingest cores: rows per second ÷ 26,000.
- Control plane: agent API requests per second `≈ 6 · edge hosts / 5`; bulk recompile time
  `domains × 0.215 s ÷ bulk workers` today.

### Workload profiles

Calculated with the formula above for **10,000 requests per second at one PoP**, before the 0.6 utilization divisor
is applied in the "cores" columns. Cores are E5-2697 v4 class at 2.3 GHz; a current 3.5 GHz server core does roughly
1.6 to 2 times the work (assumption, measure on the chosen CPU).

| Profile | Size | Hit | WAF | Gbit/s | Cores today | Cores after roadmap |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Small websites | 30 KB | 85 % | 10 % | 2.4 | 19 | 8 |
| High-traffic websites | 80 KB | 92 % | 10 % | 6.4 | 24 | 9 |
| API | 4 KB | 10 % | 50 % | 0.3 | 41 | 17 |
| Static files | 500 KB | 97 % | 0 % | 40 | 62 | 19 |
| Video and HLS segments | 1.5 MB | 98 % | 0 % | 120 | 167 | 49 |
| WAF-intensive | 40 KB | 60 % | 100 % | 3.2 | 64 | 27 |
| Mixed CDN | 60 KB | 90 % | 20 % | 4.8 | 27 | 10 |

DNS-intensive workloads are sized by queries: 30,000 queries per second need about 10 cores today and 4 after
PERF-14 and PERF-15 (calculated), plus 1 GiB and 8 KB per zone of memory.

Large-object and video profiles are limited by bytes, not requests. Today they need more cores for the gateway than
for the cells, which is why PERF-12 comes before scaling hardware for those workloads.

### Node sizing for the target deployment

The reference load (an assumption to replace with the owner's forecast): **1,000,000 requests per second at the
platform peak**, mixed profile (60 KB average, 90 % hits, 20 % WAF, 5 % new TLS connections), unevenly spread so the
busiest PoP takes 75,000 requests per second and a typical PoP 50,000; 100,000 domains, 300,000 proxied hostnames,
200,000 DNS queries per second at the platform peak.

Calculated per PoP:

| PoP | Requests per second | Egress | Edge cores today | Edge cores after roadmap |
| --- | ---: | ---: | ---: | ---: |
| Busiest | 75,000 | 36 Gbit/s | 200 | 78 |
| Typical | 50,000 | 24 Gbit/s | 133 | 52 |
| Small | 25,000 | 12 Gbit/s | 67 | 26 |

#### Per node type

| Node | Minimum | Recommended | Disk throughput | Network | Notes |
| --- | --- | --- | --- | --- | --- |
| Edge host | 16 cores at 3 GHz or more, 64 GB RAM, 2 × 1.92 TB NVMe | 32 to 64 cores at 3 GHz or more (x86-64 with AES-NI and AVX2, or Arm Neoverse with crypto extensions), 128 to 256 GB RAM, 2 to 4 × 3.84 TB NVMe | 200,000 random read IOPS and 2 GB/s sequential per host for 25 GbE; size from the formula above | 2 × 10 GbE minimum, 2 × 25 GbE recommended, 100 GbE for video PoPs | Cache on NVMe, no swap, whole-CPU cells (PERF-1). Memory today grows with hostnames per cell; after PERF-2 page cache dominates |
| DNS node | 4 cores, 8 GB RAM, 100 GB SSD | 8 to 16 cores at 3 GHz or more, 16 GB RAM, 200 GB NVMe | low; SQLite writes during mass transfers | 2 × 10 GbE, public IPv4 and IPv6 | Two or more per region; can share edge hosts until query rates pass 20,000 per second per node |
| Primary control node | 8 cores, 32 GB RAM, 200 GB NVMe | 16 cores, 64 GB RAM, 500 GB NVMe | 10,000 IOPS for PostgreSQL | 10 GbE private, 1 GbE public | Runs FPM, Horizon, scheduler, Valkey; PostgreSQL may stay on this node up to the sizes below |
| Backup control node | Same as primary | Same as primary | Same | Same | Warm standby with streaming replication, same keys; promotion is a command, not automatic |
| PostgreSQL (if split from control) | 8 cores, 32 GB RAM, 500 GB NVMe | 16 cores, 64 GB RAM, 1 TB NVMe | 20,000 IOPS, low latency | 10 GbE private | Needed when FPM, Horizon and PostgreSQL compete for CPU; artifacts dominate size until PERF-4 |
| ClickHouse node (× 5) | 16 cores, 64 GB RAM, 4 TB NVMe | 32 cores, 128 to 256 GB RAM, 8 to 16 TB NVMe | 1 GB/s sequential write per node | 10 GbE minimum, 25 GbE recommended | See the layout below |
| Monitoring and telemetry node | 8 cores, 16 GB RAM, 500 GB SSD | 16 cores, 32 GB RAM, 1 TB NVMe | moderate | 10 GbE private | Prometheus (30 days), Loki, Grafana, Alertmanager; Vector runs on each edge |

#### ClickHouse at the reference load

| Option | Raw rows per day | Compressed per day (55 bytes) | 7 days, 2 copies | Ingest cores (parse) | Fits 5 nodes of 32 cores and 16 TB |
| --- | ---: | ---: | ---: | ---: | --- |
| Every request raw (today) | 86.4 billion | 4.75 TB | 66.5 TB | 38 | No: storage exceeds 80 TB raw capacity once rollups and merges are added |
| PERF-17 at 10 % plain-hit sample | 16.4 billion | 0.9 TB | 12.6 TB | 7.3 | Yes, with room for rollups (400 days) and merges |

Recommended layout: 2 shards × 2 replicas on four nodes, ClickHouse Keeper on three nodes, and the fifth node as a
third replica of the busier shard or as the rollup query node. Vector writes to the `Distributed` table through a
load balancer that spreads inserts across replicas.

#### Network capacity per uplink (calculated, mixed profile, 60 KB, 70 % utilization)

| Uplink | Sustainable egress | Requests per second | Edge cores today | After roadmap | Monthly egress at 50 % average |
| --- | ---: | ---: | ---: | ---: | ---: |
| 1 Gbit/s | 0.7 Gbit/s | 1,460 | 4 | 2 | 164 TB |
| 10 Gbit/s | 7 Gbit/s | 14,600 | 39 | 15 | 1.6 PB |
| 25 Gbit/s | 17.5 Gbit/s | 36,500 | 97 | 38 | 4.1 PB |
| 100 Gbit/s | 70 Gbit/s | 146,000 | 389 | 151 | 16.4 PB |

At 100 Gbit/s a PoP needs several edge hosts behind ECMP or anycast; one host today cannot saturate 25 Gbit/s at
this profile.

#### Headroom rules

- Plan edges at 60 % CPU and uplinks at 70 % at the forecast peak, and keep N+1 hosts per PoP.
- DNS at 50 % of the measured loss-free rate.
- ClickHouse disks below 70 % full including merges; Vector disk buffers sized for one hour of the PoP's events.
- Control plane: Horizon queue age below 60 s on every lane at the forecast change rate.

### Scalability limits found

| Limit | Where | Value today | Removed by |
| --- | --- | --- | --- |
| Cell runtime file bound | `runtime.lua` `load()` | 64 MiB, about 10,900 TLS hostnames | PERF-2 |
| Full snapshot bound | `EdgeAgentController::full()`, agent `full()` | 64 MiB, about 8,900 domains | PERF-3 |
| Domains per edge | agent `activate()` | 100,000 | PERF-2, PERF-3 make it reachable |
| Gateway connections | `GATEWAY_MAX_CONNECTIONS` | 8,192 (max 65,536) at 256 MiB | PERF-12 |
| Gateway CPU | `compose.prod.yml` | 1 CPU, about 2 Gbit/s | PERF-12 |
| Cache size per cell | `openresty.conf` | 13.25 GB in four zones | PERF-13 |
| Per-worker connections | `worker_connections 4096`, `nofile` 32,768 | about 2,000 proxied requests per worker | PERF-1, PERF-12 |
| DNS per-node cap | `MaxQPSRule(50000)` | 50,000 queries per second, then truncation | PERF-15 |
| DNS sync per loop | `dns_sync.go` | 1,000 zone changes per agent loop | PERF-15 |
| Bulk lane | `config/horizon.php` | 1 worker | PERF-4, PERF-19 |
| Revision pruning | `PruneEdgeRevisionHistory` | 1,000 domains a day | PERF-4 |
| Purge markers | `cache_purges` 16 MB with one-year TTL | evicted markers fall back to generation 0 | Recorded for a correctness review; size it with PERF-13 |

### Performance regression prevention

- Add the probes used here to the repository as reproducible harnesses: the runtime decode probe, the agent scale
  probe (as a Go benchmark), the gateway relay probe, and a ClickHouse query probe on a generated table. Each prints
  one JSON line like `edge_cell_benchmark.py`.
- Keep a baseline file per harness with the reference CPU named. A change that touches `docker/openresty`,
  `docker/nginx`, `edge-agent`, `edge-gateway` or `docker/vector` runs the matching harness and fails when CPU per
  request, decode time or allocation grows more than 10 % against the baseline on the same host.
- Add Prometheus series for the new bounds (cell state load time, LRU hit ratio, agent compile time per change,
  gateway active connections against the limit, ClickHouse parts per partition) with alerts, documented in the
  alert reference.
- Run a 24-hour soak at 60 % of measured capacity before each release that changes the edge.

### Final acceptance for the target infrastructure

The programme is complete when, on a qualification fleet of the recommended node sizes (at least 3 PoPs, scaled
results extrapolated with the formulas on this page and stated as such):

1. 100,000 domains and 300,000 proxied hostnames are deployed; every PoP serves all of them; an empty PoP enrolls and
   serves all of them within 15 minutes.
2. A one-domain change is served on every PoP within 15 s at p95 and 30 s at p99, while 10 changes per second run, and
   no edge worker is blocked for more than 5 ms by a change.
3. A platform-wide setting change is acknowledged by every edge within 20 minutes, without raising the p99 of
   customer changes above 30 s.
4. Each edge host sustains its sized request rate at 60 % CPU for 24 hours with cached p99 below 50 ms at the host
   and no errors from the edge.
5. Each PoP sustains its sized egress with the gateway below 20 % of host CPU.
6. Each DNS node answers 30,000 queries per second with no loss and p99 below 5 ms; 100,000 zones onboard in under 2
   hours.
7. ClickHouse ingests the reference event rate for 24 hours with no Vector buffer growth, parts per partition below
   300, and every panel page under 1 s at p95; a ClickHouse outage still leaves every panel page loading.
8. Usage and analytics totals match edge counters within 0.1 %.
9. The security suites, the WAF verification baseline, tenant isolation tests and the browser suite pass unchanged.

### Not measured in this audit

- A whole edge host under combined load, HTTP/2 with many streams, new-connection TLS rate at the cell, and
  bandwidth at a real 10 or 25 GbE line rate.
- Vector CPU per edge event, Loki and Prometheus at the target fleet size, dashboard response times in the panels
  (the browser suite measures function, not speed), and API throughput under concurrent load.
- DNS was not re-measured; its numbers come from the 2026-11-21 audit.
- Load tests against staging: this audit only sampled latency at a low rate.

HTTP/3 and an origin shield stay in the deferred scope below. Neither is needed to reach the target; an origin shield
would cut origin load for multi-PoP misses and should be evaluated after PERF-13 if origin load becomes the limit.

## Done

Nothing yet on this roadmap. See the [programme record](operations/security-and-analytics-programme-record.md) for
earlier work.

## Deferred scope

Moved from the previous roadmap, still not admitted:

- Machine learning detection, until a candidate passes the
  [thresholds](operations/security-acceptance-thresholds.md) in a new owner-admitted proposal.
- Scheduled or automatic security updates, and previewing an update in the panel.
- Bot scoring, shared reputation enforcement and an interactive CAPTCHA.
- Origin shield, HTTP/3, and a rewrite of the documentation site or of all dashboards.
