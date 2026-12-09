---
title: CDNFoundry roadmap
description: Owner-admitted features and fixes, and the proposed programme to run 1,000,000 domains on 150 PoPs.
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

Status: **proposed**. The owner asked for this programme on 2026-12-10 and widened it the same day: it must carry a
real CDN of **1,000,000 domains on 150 PoPs**, and it may change code, logic and architecture. No item below is
admitted and nothing in it is implemented. Each `PERF-n` item becomes `open` only when the owner admits it here.
Items that change the contract in `AGENTS.md`, data accuracy or the deferred scope say so in
[Contract changes this needs](#contract-changes-this-needs) and need an explicit owner decision first.

The measurements behind this programme are in the
[performance audit of 2026-12-10](operations/performance-audit-2026-12-10.md). Every number on this page is marked:

- **Measured**: taken on 2026-12-10 on this branch, or on an earlier measured page that is linked.
- **Calculated**: derived from measured numbers with a formula on this page.
- **Assumption**: not measured; it must be replaced by a measurement or by the owner's forecast before hardware is
  bought.

### The target

| Dimension | Target |
| --- | --- |
| Domains | 1,000,000 active, about 3,000,000 proxied hostnames, about 1,200,000 certificates |
| DNS | 1,000,000 zones, about 20,000,000 records (assumption: 20 per zone) |
| PoPs | 150: about 30 large PoPs at major exchange points and 120 small ones (assumption about the split) |
| Change rate | 10 domain changes per second on average, 200 at peak; 2,000 URL purges per second at peak; about 17,000 certificate renewals a day (assumption, except renewals, which follow from 1.2 million certificates and 70-day renewal) |
| Propagation | a change or purge is served by 99 % of edge hosts within 5 s at p95 |
| Traffic | three reference scenarios, all assumptions to be replaced by the owner's forecast: **S** 2 million requests per second at the global peak, **M** 5 million, **L** 10 million; mixed profile of 60 KB average response, 90 % cache hits, 20 % of requests with the WAF on, 5 % new TLS connections |
| Availability | losing any one host, any one PoP, any one regional hub, the control region, or the ClickHouse cluster never stops serving cached or proxied traffic |

### Why the current architecture cannot reach it

The current design is correct and safe at the size it was built for. Its cost grows with **domains times edges**,
and at this target that product is 1,000,000 × about 330 edge hosts. The audit found these hard limits
(measured, see the audit for the figures):

1. **Every change rewrites and reloads whole state.** A cell's whole runtime file is decoded by every worker
   (1.2 s per worker at 10,000 hostnames, 6.4 s at 50,000), and the file is capped at 64 MiB, about 10,900 TLS
   hostnames per cell. The agent recompiles every domain on every change (72 s at 100,000 domains) and re-reads every
   stored domain on every 5-second poll. At 1,000,000 domains none of this finishes.
2. **The control plane writes one artifact per domain per edge.** `ReconcileEdgeDomain` signs and stores a copy for
   every edge: 1,000,000 domains on 330 hosts is 330 million artifact rows for one revision of every domain. Placement
   (`PlanDomainEdgeCells`) loops over every edge per domain, and promotion and tombstones are acknowledged per domain
   per edge inside the heartbeat.
3. **Purges are per-edge tasks.** Each purge becomes an `edge_tasks` row per edge, and each agent rewrites one JSON
   file of every purge of the past year, refusing purges past 50,000 keys (`edge-agent/cache_purges.go`). At 2,000
   purges per second across 330 hosts that is 660,000 task rows per second, and the key limit is reached in seconds.
4. **Raw telemetry is one event per request,** sent as one datagram (78 µs of CPU per request at the cell), with
   small inserts into one ClickHouse node. At scenario M that is 216 billion raw rows a day.
5. **Every byte crosses a user-space relay** (the gateway: about 2.2 Gbit/s per core, indicative), and a cell's CPU
   quota pauses it under bursts.
6. **DNS distribution is per zone over AXFR** with a SQLite secondary per PoP and onboarding at about 1.6 zones per
   second (17 hours per 100,000 zones; about 7 days for 1,000,000).
7. **A cache miss at any of 150 PoPs goes to the origin.** With no tier between edge and origin, a popular object can
   be fetched from the customer's origin up to 150 times, once per PoP, and once per host inside a PoP.

The edge request path itself is the least of the problems: it needs about 2.8 times the CPU of the target below, which
is a cost, not a wall.

### Target architecture

The design keeps every product rule that matters for safety: one modular monolith as the control plane, PostgreSQL
as the only desired state, everything at the edge derived and rebuildable, signed and revisioned delivery, no
traffic or security decision through Laravel, and nothing created per domain. It changes **how state travels and
where it lives**.

```text
                        Control region (active) ── async replica ── Control region (standby)
   ┌────────────────────────────────────────────────────────────────────────────────────┐
   │ App nodes (Laravel: panels, API, Horizon compile workers)   PostgreSQL primary+sync │
   │ Change log publisher: one ordered, signed log of objects    Valkey (3, Sentinel)    │
   │ Object storage (log segments, snapshots, DNS LMDB, backups) PowerDNS hidden primary │
   │ ClickHouse cluster + Keeper      Central Prometheus, Loki, Grafana, Alertmanager    │
   └───────────────┬──────────────────────────────────────────────▲─────────────────────┘
          log, snapshots, DNS (pull)                     aggregates, sampled events, metrics
   ┌───────────────▼──────────────────────────────────────────────┴─────────────────────┐
   │ Regional hubs, 2 per region, 6 regions: log relay and cache, Vector aggregator,    │
   │ regional Prometheus. Also the upper cache tier for their region's PoPs.            │
   └───────────────┬────────────────────────────────────────────────────────────────────┘
   ┌───────────────▼────────────────────────────────────────────────────────────────────┐
   │ PoP (150): 2 to 4 edge hosts behind the operator's anycast and ECMP                 │
   │ Edge host: agent applies the log into a local LMDB store; OpenResty on the host     │
   │ network reads it per hostname; DNSdist + PowerDNS (LMDB) answer DNS; Vector sends   │
   │ per-minute aggregates and sampled events to the hub.                                │
   └────────────────────────────────────────────────────────────────────────────────────┘
```

Eight design rules, each turned into items below:

1. **Cost follows the change, not the fleet.** A one-domain change costs the same at 1,000 domains and at
   1,000,000, and the same at 2 PoPs and at 150.
2. **One global log instead of per-edge artifacts.** The control plane writes each changed object once, as an
   immutable, content-addressed, signed entry in one ordered log. Every edge applies the same log. Nothing is stored
   or signed per edge.
3. **Shared objects are referenced, not copied.** Platform defaults, pool settings, WAF profiles and rule sets are
   their own log objects that domain records point to by digest, so a platform-wide setting is one entry, not
   1,000,000.
4. **Placement is computed, not delivered.** Which cell or host serves a domain is a deterministic function of the
   domain, the pool and the local topology, with explicit overrides (quarantine, dedicated) as log entries.
5. **Every edge host holds every domain in a memory-mapped store** and decodes only what it serves, on demand.
6. **Acknowledgement by sequence.** An edge reports the last log sequence it applied; a change is live everywhere when
   every serving edge's sequence passes it. That is one number per edge, not one row per domain per edge.
7. **Aggregate at the edge, keep raw events selectively.** Exact counts per domain per minute come from the edge;
   raw rows are kept for errors, security decisions and a sample.
8. **Tiers for traffic.** Anycast spreads load over PoPs, a cache tier per region protects origins, and hosts inside a
   PoP share one cache instead of each fetching the same object.

### Contract changes this needs

These change rules in `AGENTS.md` or documented behaviour. Each needs the owner's decision before the items that
depend on it can be admitted. Kafka, Kubernetes, microservices and a second backend stay excluded: the design does
not need them.

| Change | Rule it touches | Why it is needed | Items |
| --- | --- | --- | --- |
| Add a private S3-compatible object store (3 or more nodes) | New private service | Log segments, full snapshots for new hosts, DNS LMDB snapshots and ClickHouse backups are large immutable files; serving them from PostgreSQL does not scale to 330 hosts | PERF-21, PERF-23, PERF-34 |
| Add a regional hub role | New private role; telemetry no longer goes from Vector at the edge straight to ClickHouse | 330 hosts writing to ClickHouse over long-distance links make hundreds of small inserts per second and lose data on every link fault; 330 hosts pulling the log from one region multiplies its bandwidth | PERF-22, PERF-29 |
| Replace per-edge artifacts with one signed log, and per-edge cell plans with computed placement | Runtime changes; [runtime generations](operations/runtime-generations.md), placement and acknowledgement as documented | Rules 1 to 6 above | PERF-2, PERF-3, PERF-4, PERF-21 |
| Store raw request events selectively | Analytics accuracy: today every request is a log row | Scenario M is 216 billion raw rows a day; see PERF-28 | PERF-27, PERF-28 |
| Admit tiered caching and an origin shield | Deferred scope | Origins would see up to 150 fetches per object | PERF-24, PERF-25 |
| Admit HTTP/3 | Deferred scope | Expected by clients on mobile networks at this scale; not a capacity need | PERF-36 |
| Serve OpenResty on the host network and remove the gateway from the byte path | Cells, gateway and placement as documented | The relay costs more CPU than the cell for large objects | PERF-12 |
| Distribute DNS as LMDB snapshots (PowerDNS Lightning Stream) instead of AXFR to SQLite | DNS runtime documentation | 1,000,000 zones cannot be transferred zone by zone to 150 PoPs | PERF-15 |
| Packet-level filtering on edge hosts (XDP) | "Protection does not claim volumetric scrubbing" stays true, but hosts drop floods earlier | Anycast spreads floods, but each host must survive its share | PERF-35 |
| Health-gated anycast announcements | CDNFoundry never controls BGP ([Simple Anycast](operations/simple-anycast.md)) | 150 PoPs cannot be steered by hand. The proposal keeps the rule: CDNFoundry publishes a signed health state per host, and the operator's own route speaker reads it to announce or withdraw | PERF-33 |
| Several active application nodes and automatic PostgreSQL failover | Today: one primary control node and a warm standby with manual promotion | 1,000,000 domain users and 330 polling hosts need more than one application node, and minutes of manual failover stop every change | PERF-30, PERF-31 |

### Programme items

Each item names its files, the current cost, the cause, the change, the evidence, the expected effect, the risk and
the acceptance test. Items PERF-1 to PERF-20 were written for the first target of 100,000 domains and are revised
here; PERF-21 onwards are new. Ids are kept stable.

#### Stage: state delivery that scales with change

This stage removes the walls. Nothing else reaches the target without it.

##### PERF-21: one ordered, signed change log

- **Files:** `core/app/Jobs/ReconcileEdgeDomain.php`, `core/app/Actions/PlanDomainEdgeCells.php`,
  `core/app/Actions/PromoteReadyEdgePlacements.php`, `core/app/Http/Controllers/EdgeAgentController.php`
  (`manifest`, `full`, `applied`, `rejected`, `heartbeat`), `core/app/Support/ArtifactSigner.php`, the
  `edge_artifacts`, `domain_edge_cells` and `edge_tasks` tables, new `change_log` tables.
- **Now:** one signed artifact per domain per edge; placement and acknowledgement per domain per edge; one reconcile
  takes about 215 ms and 59 queries with two edges and grows per edge (measured).
- **Cause:** delivery is addressed to an edge instead of published once.
- **Change:**
  1. A compile job turns one domain revision into immutable objects: the domain record, its certificates (sealed, see
     PERF-26), and references by digest to shared objects (platform defaults, pool, WAF profile, rule sets).
  2. The job appends one entry per changed object to `change_log` (sequence, object kind, key, digest, previous
     digest, tombstone flag) in the same transaction that marks the revision compiled. Sequence comes from one
     PostgreSQL sequence.
  3. A publisher cuts the log into segments (for example every second or every 1,000 entries), writes each segment
     and its objects to object storage, and signs the segment once with the platform key. A segment names the
     segment before it, so an edge can prove it has a gap-free log.
  4. Every 6 hours (and after large changes) the publisher writes a **full snapshot**: the store image at a sequence,
     signed, for new or recovering hosts.
  5. Placement overrides (quarantine, dedicated cells or hosts, a domain restricted to some PoPs) are log objects too.
- **Evidence:** the per-edge loops in the files above and the audit's control-plane table.
- **Impact (calculated):** storage per revision is one copy, not 330; a platform-wide change is one shared object;
  compile cost no longer depends on the number of edges.
- **Complexity and risk:** high. Signatures, rejection handling, tombstones and rollback must be rebuilt on the log.
  The previous valid state stays: an edge that cannot verify a segment keeps serving the last verified sequence.
- **Acceptance:** with 1,000,000 generated domains and 330 simulated hosts: a one-domain change is published in a
  signed segment within 1 s of commit; a platform setting change is one log entry; `change_log` plus objects stay
  below 50 GB with 3 revisions kept.

##### PERF-22: regional hubs relay the log and snapshots

- **Files:** `edge-agent` (a relay mode of the same binary), `compose.prod.yml` (new hub role), Fleet roles.
- **Now:** every agent polls the control plane every 5 s and downloads its own artifacts.
- **Change:** hub nodes (2 per region) long-poll the control plane for new segments, cache segments, objects and
  snapshots on NVMe, and serve them to the PoPs of their region over mutual TLS. Agents long-poll their hub and fall
  back to the second hub, then to the control region. Everything served is immutable and signed, so a hub is a cache,
  not a source of truth, and needs no keys that sign.
- **Impact (calculated):** the control region serves about 12 hub connections instead of 330 hosts; a full snapshot
  (about 10 GB, PERF-2) leaves the control region 6 times instead of 330 times; propagation is control to hub to host,
  two long-poll hops.
- **Complexity and risk:** medium. A hub outage must only add latency (fallback), never stop delivery.
- **Acceptance:** with 330 simulated hosts: p95 from commit to applied on 99 % of hosts below 5 s; stopping both hubs
  of a region raises that region's p95 below 15 s; control-region egress for log delivery below 50 Mbit/s at 200
  changes per second.

##### PERF-2: a memory-mapped store on every edge host

- **Files:** `docker/openresty/runtime.lua` (`load`, `refresh`, every `state.hosts[...]` read, `select_certificate`),
  `edge-agent/main.go` (`activateWithKeys`, `compileRuntime`, `writeCellRuntime`), `edge-agent/state_store.go`,
  `docker/openresty/Dockerfile` (adds `lua-resty-lmdb`), [runtime generations](operations/runtime-generations.md).
- **Now:** each cell holds a whole JSON file per worker; capped at about 10,900 TLS hostnames per cell (measured).
- **Change:** the agent applies log entries into one LMDB environment per host (hostname index, domain records,
  shared objects, certificates, purge markers, overlays). LMDB gives readers a consistent snapshot without locks, and
  a write transaction commits a whole segment atomically, so the "generation" becomes the log sequence and
  activation stays atomic. OpenResty opens the environment read-only, looks up the hostname on the first request of a
  connection, and keeps the decoded record in a per-worker `lua-resty-lrucache` bounded by entries, invalidated by the
  record digest. A record that fails to decode is refused and reported, and the previous digest stays served.
- **Evidence:** decode and heap tables in the audit (178 ms and 11.6 MiB per 1,000 hostnames per worker today).
- **Impact (calculated):** store size about 4 KB per domain after deduplication plus about 2.5 KB per certificate
  (DER, sealed key) plus about 100 bytes per hostname: roughly **8 to 12 GB for 1,000,000 domains**, read through
  the page cache and shared by every process on the host. A one-domain change touches a few pages. A cold lookup
  costs one decode of a few kilobytes (about 20 µs, from the measured 178 ms per 1,000 records).
- **Complexity and risk:** high. A native module joins the image. A corrupt store must fail closed to the last
  verified sequence; the agent keeps the previous environment until the new sequence is verified.
- **Acceptance:** 1,000,000 domains and 3,000,000 hostnames on one host: first byte of a cold hostname within 1 ms of
  the store lookup, no worker blocked more than 5 ms by applying a segment of 1,000 entries, OpenResty resident
  memory below 4 GiB on top of the page cache, and the cached p99 under constant load unchanged during 200 changes
  per second.

##### PERF-3: the agent applies the log instead of recompiling state

- **Files:** `edge-agent/main.go` (`sync`, `full`, `activate`, `compileRuntime`), `edge-agent/state_store.go`.
- **Now:** a poll reads and hashes every stored domain (97 s at 100,000 domains, measured); an activation recompiles
  everything (72 s and 6.2 GiB allocated at 100,000, measured).
- **Change:** the agent verifies each segment's signature and chain, fetches the objects it names from the hub,
  validates each object with the same strict typed checks it applies today, and writes the segment in one LMDB
  transaction. A new host loads the latest snapshot, then the segments after it. Polling becomes a long poll on the
  hub with the last sequence.
- **Impact (calculated):** idle CPU near zero; work per segment proportional to its entries.
- **Acceptance:** at 1,000,000 domains: idle agent CPU below 0.01 core; 200 changes per second applied with less
  than 0.2 core; agent memory below 512 MiB; an empty host serves all domains within 15 minutes of enrollment over a
  1 Gbit/s link to its hub.

##### PERF-4: acknowledgement by sequence, placement by computation

- **Files:** `core/app/Actions/PromoteReadyEdgePlacements.php`, `core/app/Actions/PlanDomainEdgeCells.php`,
  `core/app/Http/Controllers/EdgeAgentController.php` (`heartbeat`, `applied`, `completeAcknowledgedTombstones`),
  `core/app/Console/Commands/PruneEdgeRevisionHistory.php`, the domain status shown in both panels.
- **Now:** per domain per edge rows and checks, run inside the heartbeat (measured cost in the audit).
- **Change:** each host reports its applied sequence and the entries it refused. A domain revision is deployed when
  every serving host's sequence is at or past it; the panel status reads one indexed comparison. Refused entries are
  rare and tracked per entry. Placement of domains on cells inside a host is a stable hash of the domain over the
  pool's cells on that host; moves follow the documented rule "activate a target before draining a source" through an
  override entry. Pruning keeps the last 3 revisions per object and deletes in chunks.
- **Acceptance:** heartbeat p99 below 20 ms at 330 hosts; "deployed" status correct for 1,000,000 domains with one
  query; no per-domain per-edge table remains.

##### PERF-23: purges on the log, markers in the store

- **Files:** `core/app/Jobs` purge dispatch, `CachePurge` model, `edge-agent/cache_purges.go`, `edge-agent/main.go`
  (`runCachePurge`, `restorePurges`), `docker/openresty/runtime.lua` (purge checks), `docker/nginx/edge-runtime.conf`
  (`cache_purges`).
- **Now:** one task per edge per purge; an agent rewrites its whole purge file per purge and refuses purges past
  50,000 keys a year; cells keep markers in a 16 MB shared dictionary where eviction can bring a purged object back
  (code).
- **Change:** purges get their own fast log (same signing and hub path, smaller segments, cut every 100 ms). URL
  purges become markers in the store keyed by cache key hash, kept as long as the longest cache lifetime and pruned by
  the agent; full purges keep the per-domain epoch. A marker is checked on every cache hit with one LMDB read.
- **Impact:** 2,000 purges per second cost about 2,000 small entries per second on each host instead of 660,000
  task rows per second at the control plane (calculated); purge markers are never evicted early.
- **Acceptance:** 2,000 URL purges per second for one hour: p95 from accepted to stale on 99 % of hosts below 2 s,
  and no purged object served afterwards in a sampled check of 10,000 keys.

#### Stage: control plane at a million domains

##### PERF-30: several active application nodes

- **Files:** `compose.prod.yml` (`core`, `web`, `horizon`, scheduler), `config/horizon.php`, `routes/console.php`,
  `docs/operations/control-plane-high-availability.md`.
- **Now:** one primary control node; Horizon lanes of 3 edge workers and 1 bulk worker in production; about two dozen
  scheduled commands start a PHP process each minute (earlier audit: about 0.45 core).
- **Change:** run 3 or more identical application nodes behind the existing reverse proxy, with sessions and locks in
  Valkey, one scheduler elected by lock, and Horizon workers on every node. Compile, DNS, TLS, purge, analytics and
  bulk lanes get their own process pools sized from queue age, so bulk work cannot starve interactive changes. Run the
  minute commands as queued jobs. Measure whether Laravel Octane (an application server package, not a second
  backend) cuts per-request cost enough to adopt it.
- **Acceptance:** with 1,000,000 domains: panel and API p95 below 300 ms at 2,000 requests per second (assumption for
  the peak), compile lane queue age below 5 s at 200 changes per second, and losing one application node raises
  neither.

##### PERF-31: PostgreSQL at a million domains

- **Files:** `compose.prod.yml` (`control-db`), migrations for large tables, `docs/operations/control-plane-high-availability.md`.
- **Now:** one primary and a streaming standby promoted by hand; no partitioning; some dev tables are mostly bloat
  (`dns_records` 677 MB for about 1 MB of live rows, measured on dev).
- **Change:** a synchronous standby in a second failure domain with automatic failover (Patroni with a 3-member
  etcd, or `pg_auto_failover`; choose by a failover test), an asynchronous replica in the standby region, PgBouncer in
  transaction mode on every application node, monthly partitions for operations, audit logs, change log and probe
  results, `pg_trgm` indexes for panel search, explicit autovacuum settings for the hot tables, and trimmed stored
  exception payloads.
- **Sizing (calculated, assumption on row sizes):** domains, hostnames and settings about 10 GB; 20 million DNS records
  about 10 GB with indexes; certificates about 6 GB; change log and objects with 3 revisions about 50 GB; 90 days of
  operations and audit about 100 GB: **about 200 to 300 GB**.
- **Acceptance:** failover with no committed change lost and writes back within 30 s; p99 of log and heartbeat
  queries below 10 ms; replication lag below 1 s during a platform-wide recompile.

##### PERF-37: compile work in batches

Carried over from the first draft of PERF-4: a platform-wide recompile is chunked (one job compiles 500 to 2,000
domains and writes their objects in one insert), runs on its own bounded pool, and with shared objects (rule 3)
it is needed only when the record format itself changes. Acceptance: 1,000,000 domains recompiled in under 30
minutes on 64 workers, with the interactive compile lane's queue age unchanged.

##### PERF-19: scheduled sweeps sized to the domain count

- **Files:** `core/routes/console.php` and the swept commands.
- **Now:** fixed limits per run (origin checks 100 a minute, DNS drift 100 every 5 minutes, revision pruning 1,000
  domains a day). At 1,000,000 domains a DNS drift sweep takes about 35 days.
- **Change:** each sweep derives its batch from the domain count and its target cycle (for example DNS drift over
  1,000,000 zones in 24 hours is about 3,500 zones every 5 minutes) and reports its cycle time as a metric.
- **Acceptance:** every sweep finishes its cycle within its target at 1,000,000 domains, without raising the
  interactive lanes' queue age.

##### PERF-26: certificates for 1,200,000 names

- **Files:** `core/app/Jobs` certificate issuance and renewal, `core/app/Support/EdgeKeyEnvelope.php`, ACME
  client settings, `runtime.lua` (`select_certificate`).
- **Now:** issuance through one ACME account; private keys sealed per edge.
- **Change:** spread issuance and renewal with ACME Renewal Information and a renewal window; use several ACME
  accounts and at least two certificate authorities with automatic failover, inside each authority's published rate
  limits (and a raised limit agreed with the authority); seal private keys once per object to a key that every
  authorized host can open, rotated, instead of once per edge; keep P-256 keys (an RSA 2048 handshake costs about
  1 ms of CPU, measured).
- **Impact (calculated):** about 17,000 renewals a day, about 0.2 per second, well inside one worker; the risk is the
  authorities' limits, not CPU.
- **Acceptance:** a simulated renewal wave of 100,000 certificates completes inside its window with no certificate
  closer than 20 days to expiry; a revoked host can open no key issued after its revocation.

#### Stage: edge host and request path

##### PERF-1: whole CPUs and no CPU quota pauses

- **Files:** `compose.prod.yml` (`EDGE_CELL_CPUS`, agent and gateway limits), `docker/openresty/entrypoint.sh`.
- **Now:** cells at 0.5 CPU are paused in about 10 % of active periods for about 58 ms each on staging (measured).
- **Change:** run OpenResty with one worker per dedicated core and no quota on edge hosts; keep CPU weights and
  memory limits for noisy-neighbour protection; pin network interrupts to their own cores.
- **Acceptance:** under 60 % load, no throttled periods and a cached first byte within 2 ms of the network round trip.

##### PERF-12: OpenResty on the host network, no relay in the byte path

- **Files:** `edge-gateway/main.go`, `edge-gateway/relay.go`, `compose.prod.yml` (gateway, cells, networks),
  `core/app/Http/Controllers/EdgeAgentController.php` (`gatewayConfig`), pool and cell documentation.
- **Now:** every byte passes through the Go gateway (about 2.2 Gbit/s per core, indicative), which sends it over a
  Docker bridge to a cell; production allows the gateway 1 CPU and 8,192 connections.
- **Cause:** the gateway exists to send one public address to several cells by SNI. With every domain in the shared
  store (PERF-2), any OpenResty worker can serve any domain of its pool, so SNI routing is no longer needed.
- **Change:** OpenResty listens on the pool's addresses on the host network with `reuseport`; isolation between
  pools (shared, quarantine, dedicated) is by address, which pools already own. The gateway keeps only the duties
  that are not in the byte path (readiness, the address map) or is removed. Cells become worker groups bound to pool
  addresses rather than containers behind a relay.
- **Impact (assumption until measured at line rate):** removes the relay's CPU (calculated today: about 0.2 ms per
  60 KB response, more than the cell's own cached cost) and one loopback hop; per-host connection limits follow
  memory, not a fixed 8,192.
- **Complexity and risk:** high. Quarantine and dedicated isolation must stay as strong; the tests for pool
  isolation and cell drain move to address-based checks.
- **Acceptance:** on a 2 × 25 GbE host: 40 Gbit/s of cached 1 MB objects below 30 % host CPU; 500,000 open keep-alive
  connections held below 16 GiB; quarantine traffic never reaches shared workers.

##### PERF-5: cut Lua work per request

Unchanged from the first draft: compute per-domain constants once per decoded record (cache policy digest, method
set, merged limits), normalize the host once, build the header table only when a rule reads headers, keep global
counters per worker and flush every second, read emergency state from a per-worker copy. Measured today: about
223 µs of Lua per cached request, and 25 % more CPU per request at four workers than at one. Target: below 120 µs of
Lua and below 10 % growth from 1 to 32 workers. Acceptance: `edge_cell_benchmark.py` at 1, 4, 16 and 32 workers, and
the runtime security suites unchanged.

At 1,000,000 domains the per-domain shared dictionaries also need resizing or moving into per-worker counters
(`usage_counters` is 24 MB, `domain_limits` 8 MB, about 100,000 to 150,000 keys each by size, calculated): usage
counters flush per worker into the per-minute aggregates of PERF-27 instead.

##### PERF-6 and PERF-27: count at the edge, log selectively

- **Files:** `docker/nginx/openresty.conf` (`log_format edge_json`, `access_log`), `docker/openresty/runtime.lua`
  (`finish`, usage counters), `docker/vector/vector.yaml`, `docker/clickhouse/init.sql`.
- **Now:** a JSON line of about 70 fields per request sent as one datagram: about 78 µs per cached request (measured);
  Vector parses every line.
- **Change:** OpenResty keeps exact per-minute counters per domain (requests, bytes, status class, cache status,
  security action, country, PoP) in per-worker tables, flushed once per minute through one buffered local socket to
  Vector; it writes a full log line only for requests chosen by the raw-row policy of PERF-28, through a buffered
  target (`buffer=256k flush=1s`) that drops and counts on overflow. The telemetry proof moves to the aggregate
  stream.
- **Impact (calculated):** about 70 µs less per request for the 90 % of requests not logged raw; Vector handles about
  one tenth of today's events.
- **Acceptance:** per-minute counts equal a full log of the same traffic within 0.01 % for 24 hours; stopped Vector
  never changes serving latency.

##### PERF-7: cache origin name resolution

A per-worker cache of resolved origin addresses for the answer's own TTL, at most 300 seconds, never for a TTL of 0,
with the destination checks run on every use. The first audit figure that put about 1.3 cores of `dockerd` CPU on
origin lookups was a benchmark artefact (see the audit's correction): on a local Docker network the lookup is cheap.
The gain is for origins resolved through an upstream resolver, where every miss today waits for two sequential DNS
round trips. Parallel A and AAAA queries were not adopted: the documented lookup deadline covers both queries in
sequence. Acceptance: `origin_destinations` passes with a cached-answer case, a stricter-origin reuse case and the
TTL 0 rebinding case.

##### PERF-8: one proxy hop for a miss

Unchanged: keep-alive on the loopback upstream first, then evaluate folding `origin_access` into the cache location.
Measured today: a miss costs about 960 µs against 412 µs for a hit. Acceptance: miss CPU below 500 µs.

##### PERF-9: parsed certificates in a bounded cache

Unchanged, now reading DER from the store: keep parsed `cdata` certificate and key objects in an LRU sized by memory,
so 1,200,000 certificates cost only the ones in use. Acceptance: handshake CPU below 250 µs with 1,200,000
certificates in the store and a 20 % working set.

##### PERF-10 and PERF-11: GeoIP and WAF

Unchanged: profile GeoIP and cache per client address if it shows; reduce WAF CPU only within the
[security acceptance thresholds](operations/security-acceptance-thresholds.md) (measured today: 3,556 µs per
request with the balanced profile).

##### PERF-13: cache sized from the disk

Unchanged: render `max_size`, `keys_zone` and `inactive` from settings per pool and host instead of the fixed
256 MB to 8 GB zones (13.25 GB per cell today), one cache directory per pool and profile, never per domain.

##### PERF-24: one cache per PoP, not per host

- **Files:** `docker/nginx/edge-runtime.conf`, `docker/nginx/cache-upstream.conf`, `runtime.lua`.
- **Now:** each host (and each cell) caches on its own; with 3 hosts a PoP stores and fetches every object up to 3
  times.
- **Change:** on a miss, the receiving host sends the request to the host that owns the cache key in the PoP
  (consistent hashing over the PoP's healthy hosts, from the topology in the log), which fetches and caches it; very
  hot objects are also kept on the receiving host. The hop uses the private PoP network with keep-alive.
- **Impact (calculated):** PoP cache capacity becomes the sum of its disks; origin and upper-tier fetches fall by up to
  the number of hosts.
- **Acceptance:** with 3 hosts and a working set of twice one host's cache, the PoP hit ratio is within 2 points of
  one host with 3 times the disk.

##### PERF-25: a regional cache tier (origin shield)

- **Files:** `runtime.lua` (`origin_access`, `balance`), domain and pool settings, the data model, both panels.
- **Change:** a miss at a PoP goes to the upper tier of its region (the regional hubs, or chosen large PoPs) before the
  origin, over mutual TLS between PoPs; a domain may pin one shield near its origin. The upper tier applies the same
  origin checks as an edge. Failover to direct origin access when the tier is unhealthy.
- **Impact (calculated):** origin fetches per object fall from up to 150 to up to 6 (one per region), or 1 with a
  pinned shield.
- **Acceptance:** for a new object requested from all 150 PoPs within one minute, the origin sees at most 6 requests
  (1 with a pinned shield); with the tier down, misses still reach the origin within the origin timeout.

##### PERF-14 and PERF-35: kernel, NIC and packet filtering

- **Files:** `scripts/install-production-prerequisites.sh`, Fleet host preparation, `docker/dnsdist/dnsdist.conf`.
- **Change:** set and verify socket buffers, backlogs, the `fq` qdisc with BBR, port ranges, interrupt and RSS spread,
  and no connection tracking for DNS UDP. Add an XDP program, loaded by Fleet, that drops malformed packets, applies
  per-source SYN and UDP rate limits, and passes DNS to DNSdist's own AF_XDP path. It never claims to absorb a flood
  larger than the uplink.
- **Acceptance:** a 4-core DNS host answers 50,000 queries per second with no loss; an edge host keeps serving cached
  traffic at its sized rate during a SYN flood of 5 million packets per second.

##### PERF-15: DNS for a million zones

- **Files:** `docker/pdns/pdns.conf`, `docker/dnsdist/dnsdist.conf`, `edge-agent/dns_sync.go`,
  `core/app/Jobs/ReconcileDnsZone.php`, `core/app/Support/PowerDnsClient.php`.
- **Now:** AXFR per zone to a SQLite secondary per PoP; about 1.6 zones per second onboarding; about 3,000 queries
  per second per vCPU per node; no DNSdist packet cache (measured earlier and in code).
- **Change:** the hidden primary uses the PowerDNS LMDB backend; PowerDNS Lightning Stream copies its changes to object
  storage, and every PoP's PowerDNS (LMDB backend) pulls them, so a change reaches every PoP as one small diff, without
  NOTIFY or AXFR per zone. The agent's catalog and transfer loop is removed. Zone writes are batched by the reconcile
  job. DNSdist gets a packet cache sized to the PoP's query mix, invalidated by the short TTLs CDNFoundry already uses
  for proxied records. DNS runs on every edge host, so every PoP answers DNS.
- **Impact (assumption until measured):** onboarding bounded by the primary's write rate (target 500 zones per second
  in batches, so 1,000,000 zones in about 35 minutes); propagation in seconds; a node serves well above today's
  12,000 queries per second because most answers come from the packet cache.
- **Acceptance:** 1,000,000 zones and 20,000,000 records on the primary and 150 simulated PoPs; a record change
  answered by every PoP within 5 s at p95; a 4-core node answers 50,000 queries per second with p99 below 2 ms and
  no loss.

#### Stage: telemetry and analytics

##### PERF-29: hubs aggregate telemetry, ClickHouse becomes a cluster

- **Files:** `docker/vector/vector.yaml`, hub Vector configuration, `docker/clickhouse/init.sql` and migrations,
  `core/app/Support/AnalyticsStore.php`.
- **Now:** one ClickHouse node; Vector inserts 500 to 1,000 events every 1 to 2 s per sink per PoP (configuration).
- **Change:** edge Vector sends aggregates and sampled events to its hub over a disk-buffered, acknowledged
  connection; hub Vector merges per minute and inserts batches of about 100,000 rows or every 5 s per table in
  ClickHouse's native format. ClickHouse runs `ReplicatedMergeTree` tables sharded by `cityHash64(domain_id)` so a
  domain's queries stay on one shard, with a `Distributed` table for reads, 3 dedicated ClickHouse Keeper nodes, and
  cold parts older than 30 days on object storage. The outage rule stays: panels read through `AnalyticsStore` and
  answer `analytics_unavailable` when ClickHouse is down, and `AnalyticsOutageTest` runs on the cluster tables.
- **Impact (calculated):** about 1 insert per table per hub every 5 s (about 2 to 3 per second in total) instead of
  hundreds; JSON parsing (measured: about 26,000 rows per second per core) leaves the insert path.
- **Acceptance:** scenario M for 24 hours across 12 hubs: no buffer growth at hubs or edges, active parts per
  partition below 300, a hub outage loses no event (its PoPs fail over to the other hub), and per-domain panel
  queries p95 below 300 ms.

##### PERF-28: which raw rows are kept (owner decision)

- **Proposal:** keep a raw row for every request with a 4xx or 5xx status, every security action, and a configurable
  sample of the rest (default 5 %), per domain; counts and bytes always come from the exact per-minute aggregates.
  The request log in the panels says which rows are sampled. An optional, later feature can deliver a domain's full
  logs to the customer's own storage instead of ClickHouse.
- **Impact (calculated):** about 10 % of requests become raw rows (assumption: 5 % errors and security actions).
- **Acceptance:** analytics and usage totals equal edge counters within 0.1 %, and every blocked request remains
  findable in the log.

##### PERF-18: panel queries on rollups only

Unchanged and wider: every platform view and every chart over more than one hour reads the per-minute or hourly
aggregates; only the request log reads raw rows, always for one domain and a bounded window. The control-plane
`/metrics` endpoint serves gauges computed by a job. Acceptance: no panel query scans raw rows across domains; every
handbook page under 1 s p95 at 1,000,000 domains.

##### PERF-32: monitoring at 330 hosts

- **Files:** `docker/prometheus`, `compose.prod.yml`, Grafana dashboards, alert rules.
- **Change:** a Prometheus pair on each hub scrapes its region's hosts and keeps local detail for 15 days; the central
  Prometheus pair reads pre-aggregated series by federation (per PoP, per pool) and evaluates global alerts;
  Alertmanager runs as a 3-member cluster; Loki receives only service and error logs, never request logs.
- **Acceptance:** losing the control region leaves regional alerting working; central Prometheus below 2 million
  active series.

#### Stage: operating 150 PoPs

##### PERF-33: health-gated anycast

- **Files:** `edge-agent` health reporting, Fleet, [Simple Anycast](operations/simple-anycast.md).
- **Change:** each host exposes a signed, local health state ("serve" or "withdraw", with the reason: store sequence
  too old, cells not ready, disk full, uplink saturated). The operator's route speaker on the host or router reads it
  and announces or withdraws the PoP's prefixes. CDNFoundry still never runs BGP itself.
- **Acceptance:** a host whose store falls 60 s behind or whose OpenResty fails is withdrawn by the operator's
  speaker within 10 s, and its traffic moves to the next PoP without client errors beyond in-flight requests.

##### PERF-34: Fleet for 330 hosts

- **Files:** `scripts/cdnfoundry_fleet`, its web page and inventory.
- **Now:** Fleet drives releases host by host over SSH.
- **Change:** releases roll out in waves (one canary host, one PoP, 5 %, 25 %, then the rest), with bounded
  parallelism, an automatic halt when error rate, latency or store lag passes a limit during a wave, and an inventory
  that groups hosts by region and PoP. Release images are served from object storage or a registry mirror on the hubs.
- **Acceptance:** a release reaches 330 hosts in under 2 hours; a bad release halts after the canary or first PoP with
  no other host changed.

##### PERF-36: HTTP/3

- **Files:** `docker/openresty/Dockerfile`, `docker/nginx/edge-runtime.conf`, gateway removal (PERF-12).
- **Change:** enable the HTTP/3 module of the NGINX core in OpenResty on the host-network listeners, with UDP
  connection IDs that survive the PoP's ECMP spread (QUIC load-balancer aware routing, or one host per address).
- **Acceptance:** HTTP/3 to cached objects at the same CPU per request as HTTP/2 within 20 %, and no connection
  breaks when a host is added to a PoP.

##### PERF-16 and PERF-20

PERF-16 (ClickHouse batching and layout) is replaced by PERF-29. PERF-20 (PostgreSQL) is replaced by PERF-31.

### Milestones

The programme is delivered in three milestones. Each ends with its own qualification fleet and measured results
before the next starts.

| Milestone | Scale proven | Items | Exit condition |
| --- | --- | --- | --- |
| Foundations | 10,000 domains, 20 PoPs, current architecture | PERF-1, PERF-5, PERF-7, PERF-8 (keep-alive), PERF-13, PERF-14, PERF-19, the harnesses below | Cached CPU per request below 250 µs; no throttling; benchmarks in CI |
| State at scale | 100,000 domains, 50 PoPs | PERF-21, PERF-22, PERF-2, PERF-3, PERF-4, PERF-23, PERF-26, PERF-30, PERF-31, PERF-37, PERF-6/27, PERF-28, PERF-29 | One-domain change and purge within 5 s at p95; new host serves everything within 15 minutes; hub and control-region failover proven |
| Global | 1,000,000 domains, 150 PoPs | PERF-12, PERF-15, PERF-24, PERF-25, PERF-32, PERF-33, PERF-34, PERF-35, PERF-36, PERF-9 to PERF-11, PERF-18 | The final acceptance below |

### Target metrics

| Metric | Today (measured) | Target |
| --- | --- | --- |
| Domains per edge host | about 8,900 (full snapshot bound) | 1,000,000 |
| Hostnames per serving process | about 10,900 per cell | 3,000,000 |
| Commit to served on 99 % of hosts, p95 | about 6 s plus about 9 s per 10,000 domains | 5 s at any domain count |
| URL purge to stale on 99 % of hosts, p95 | per-edge tasks, capped at 50,000 keys a year per edge | 2 s, unbounded count |
| Worker stall per change | 1.2 s per 10,000 hostnames | below 5 ms |
| Cached HTTPS request, CPU, 2.3 GHz core | 511 µs | 200 µs |
| Cached request, CPU growth from 1 worker to many | 25 % at 4 workers | below 10 % at 32 |
| Cache miss, CPU | 947 to 981 µs | 500 µs |
| WAF balanced, CPU | 3,556 µs | 1,500 µs |
| Bytes in the relay | every byte, about 2.2 Gbit/s per core | none |
| Origin fetches per new object | up to 150 PoPs × hosts | at most 6, or 1 with a pinned shield |
| DNS zones onboarded per second | about 1.6 | 500 in batches |
| DNS node, 4 cores, loss-free | about 12,000 queries per second | 50,000 |
| ClickHouse inserts per second into the events tables | hundreds at the target | about 3 |
| Raw rows per request | 1 | about 0.1 (owner decision) |

### Capacity formulas

Symbols: `R` peak requests per second, `h` cache hit ratio, `w` share with the WAF on, `t` share of requests that open
a TLS connection, `S` average response in KB, `u` target utilization (0.6), `k` speed of the chosen core against the
measured 2.3 GHz core (assumption: 1.7 for a current server core at 3.5 GHz or more; measure it).

```text
µs per request = (1−w)·h·C_hit + w·C_waf + (1−w)·(1−h)·C_miss + t·C_tls + max(0, S−10)·C_kb
               + relay(S) + 10^6 / E_vec
edge cores     = R · (µs per request) / 10^6 / k / u
```

| Constant | Today (measured) | Target |
| --- | --- | --- |
| `C_hit` | 511 µs | 200 µs |
| `C_waf` | 3,556 µs | 1,500 µs |
| `C_miss` | 960 µs (the sizing tables below used the first, uncorrected 1,253 µs; the difference in their results is under 2 %) | 500 µs |
| `C_tls` | 300 µs (assumption) | 250 µs |
| `C_kb`, per KB above 10 KB | 2.67 µs | 1.0 µs (assumption) |
| `relay(S)` | `S·8 / 2.2` µs (1 Gbit/s = 1 kbit/µs) | 0 (PERF-12) |
| `E_vec`, events per second per Vector core | 20,000 (assumption) | 40,000 aggregate events (assumption) |

For the mixed profile this gives **1,596 µs per request today and 572 µs at the target** on the measured core, or
**939 and 336 µs** on a current core (calculated, `k` = 1.7).

Other formulas:

- Uplink: `R·S·8/10^6` Gbit/s at peak, divided by 0.7 for headroom. Monthly egress: average Gbit/s × 328.5 TB.
- Edge store: `4 KB × domains + 2.5 KB × certificates + 0.1 KB × hostnames`, plus 50 % for LMDB free pages.
- Edge memory: store size + per-worker LRU (10,000 records × 10 KB × workers) + DNS store + the hot-object page cache.
- DNS store: assumption about 300 bytes per record in the PowerDNS LMDB backend, so `0.3 KB × records`.
- DNS cores: `Q / (3,000 · k)` without a packet cache; with a packet cache hit ratio `p`, `Q·(1−p) / (3,000 · k)` plus
  the cache path (assumption: 50,000 cached answers per second per core).
- ClickHouse raw rows a day: `86,400 · R_avg · f_raw`; storage `rows × 55 bytes × days × 2 replicas`; aggregate rows
  per second `A` (active domain and PoP pairs per minute × about 4 tuples ÷ 60); aggregate storage
  `A × 86,400 × 20 bytes × days × 2`; leave disks at most 65 % full.
- Control plane: compile workers `peak changes per second × compile seconds ÷ 0.6`; log bytes per host per second
  `changes per second × 6 KB`.

### Sizing for 1,000,000 domains on 150 PoPs

All figures in this section are **calculated** from the formulas above with the mixed profile, the target constants,
a current server core (`k` = 1.7), 60 % CPU and 70 % uplink at peak, and N+1 hosts per PoP. The traffic scenarios are
assumptions. 30 large PoPs carry 60 % of traffic and 120 small PoPs 40 %.

#### Edge PoPs

| Scenario | PoP | Peak requests per second | Peak egress | Uplink at least | Cores at 60 % (target) | Cores at 60 % (today's code) | Hosts |
| --- | --- | ---: | ---: | ---: | ---: | ---: | --- |
| S, 2 M rps | Large | 40,000 | 19 Gbit/s | 2 × 25 GbE | 22 | 63 | 2 × 32 cores |
| S | Small | 6,700 | 3.2 Gbit/s | 2 × 10 GbE | 4 | 10 | 2 × 16 cores |
| M, 5 M rps | Large | 100,000 | 48 Gbit/s | 2 × 100 GbE | 56 | 157 | 3 × 48 cores |
| M | Small | 16,700 | 8 Gbit/s | 2 × 25 GbE | 9 | 26 | 2 × 16 cores |
| L, 10 M rps | Large | 200,000 | 96 Gbit/s | 4 × 100 GbE | 112 | 313 | 4 × 48 cores |
| L | Small | 33,300 | 16 Gbit/s | 2 × 25 GbE | 19 | 52 | 2 × 32 cores |

| Scenario | Edge hosts | Edge cores | Peak egress | Monthly egress at a 50 % average |
| --- | ---: | ---: | ---: | ---: |
| S | 300 | about 5,800 | about 1 Tbit/s | about 160 PB |
| M | 330 | about 8,200 | about 2.4 Tbit/s | about 390 PB |
| L | 360 | about 13,400 | about 4.8 Tbit/s | about 790 PB |

Small PoPs are sized by redundancy, not load: two hosts are the minimum for N+1. Today's code would need about 2.8
times the edge cores, and it cannot hold 1,000,000 domains at all.

Edge host specification:

| Part | Small PoP host | Large PoP host |
| --- | --- | --- |
| CPU | 16 to 32 cores at 3 GHz or more, AES-NI and AVX2 (or Arm Neoverse with crypto extensions) | 48 to 64 cores at 3 GHz or more |
| RAM | 128 GB: 12 GB store, 8 GB DNS, about 8 GB processes, the rest page cache | 256 to 512 GB |
| Disk | 2 × 3.84 TB NVMe for cache, 1 × 960 GB NVMe for the system, store and DNS | 4 to 8 × 7.68 TB NVMe for cache, 2 × 960 GB NVMe mirrored for the system and store |
| Disk throughput | 100,000 read IOPS | 500,000 read IOPS and 4 GB/s per host |
| Network | 2 × 25 GbE | 2 × 100 GbE (video PoPs), otherwise 2 × 25 GbE per 25 Gbit/s of peak egress |

#### DNS

Run DNSdist and PowerDNS on every edge host (assumption: 1,000,000 queries per second at the global peak in scenario M,
plus floods). A large PoP at 60 % of 1,000,000 ÷ 30 = 20,000 queries per second needs about 2 cores at 50 % load
with an 80 % packet cache hit ratio (calculated, assumptions as stated), spread over its hosts; floods need the
headroom of PERF-35, not more cores. Memory: about 6 GB
for 20,000,000 records (assumption). The hidden primary is 2 nodes (active and standby) of 16 cores, 64 GB RAM and
1 TB NVMe.

#### ClickHouse

The answer to "how many ClickHouse nodes" depends on the raw-row decision more than on domains or PoPs:

| Scenario | Average requests per second | Raw rows per day (10 % kept) | Stored, 7 days raw, 30 days per minute, 400 days hourly, 2 copies | Data nodes (32 cores, 256 GB RAM, 24 TB NVMe) | Keeper | Data nodes if every request is kept raw |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| S | 1 M | 8.4 billion | about 21 TB | **4** (2 shards × 2 replicas) | 3 | 8 |
| M | 2.5 M | 21 billion | about 50 TB | **6** (3 shards × 2 replicas) | 3 | 16 |
| L | 5 M | 42 billion | about 96 TB | **10** (5 shards × 2 replicas) | 3 | 32 |

Storage uses 55 bytes per raw row (measured 49 to 61) and 20 bytes per aggregate row (assumption), with 50 % added for
the other tables and disks at most 65 % full. Disk alone allows fewer nodes in S and M; the counts above add CPU for
merges and panel queries (assumption: about 100 cores in scenario M). The 5 nodes of the first draft fit scenario S
only. Keeper nodes need 4 cores, 16 GB RAM and 200 GB NVMe each.

#### Control region and hubs

| Node | Count | Each | Purpose |
| --- | ---: | --- | --- |
| Application | 4 (3 + 1 spare) | 32 cores, 64 GB RAM, 500 GB NVMe | Panels, API, Horizon lanes, log publisher, scheduler by election |
| PostgreSQL | 3 (primary, synchronous standby, asynchronous replica in the standby region) | 32 cores, 256 GB RAM, 4 TB NVMe, 50,000 IOPS | Desired state, about 200 to 300 GB |
| Failover coordination | 3 (can share the PostgreSQL and application nodes) | 2 cores, 4 GB RAM | etcd or the `pg_auto_failover` monitor |
| Valkey | 3 | 8 cores, 32 GB RAM | Queues, sessions, locks, with Sentinel |
| Object storage | 4 or more | 16 cores, 64 GB RAM, 12 × 16 TB | Log segments, snapshots, DNS diffs, release images, ClickHouse cold parts and backups: about 300 TB usable in scenario M (assumption) |
| PowerDNS hidden primary | 2 | 16 cores, 64 GB RAM, 1 TB NVMe | LMDB primary and Lightning Stream |
| ClickHouse | see above | 32 cores, 256 GB RAM, 24 TB NVMe | Analytics |
| ClickHouse Keeper | 3 | 4 cores, 16 GB RAM, 200 GB NVMe | Replication coordination |
| Monitoring | 2 Prometheus, 3 Alertmanager, 3 Loki, 2 Grafana (can share 4 nodes of 16 cores, 128 GB, 4 TB) | | Central view and alerts |
| Regional hub | 12 (2 in each of 6 regions) | 16 to 32 cores, 128 GB RAM, 2 × 7.68 TB NVMe, 2 × 25 GbE | Log relay and cache, telemetry aggregation, regional Prometheus, optionally the upper cache tier (then sized like a large PoP host) |
| Standby control region | the same as the control region, without ClickHouse | | Takes over the control plane if the active region is lost; edges keep serving meanwhile |

#### Network capacity per uplink

Mixed profile, 60 KB average, target CPU constants on a current core, 70 % uplink use:

| Uplink | Sustained egress | Requests per second | Edge cores at 60 % | Monthly egress at a 50 % average |
| --- | ---: | ---: | ---: | ---: |
| 1 Gbit/s | 0.7 Gbit/s | 1,460 | 1 | 164 TB |
| 10 Gbit/s | 7 Gbit/s | 14,600 | 8 | 1.6 PB |
| 25 Gbit/s | 17.5 Gbit/s | 36,500 | 20 | 4.1 PB |
| 100 Gbit/s | 70 Gbit/s | 146,000 | 82 | 16.4 PB |

#### Workload profiles

Cores at 60 % for 10,000 requests per second on the measured 2.3 GHz core (divide by `k` for a current core):

| Profile | Size | Hit | WAF | Gbit/s | Today | Target |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Small websites | 30 KB | 85 % | 10 % | 2.4 | 19 | 8 |
| High-traffic websites | 80 KB | 92 % | 10 % | 6.4 | 24 | 9 |
| API | 4 KB | 10 % | 50 % | 0.3 | 41 | 17 |
| Static files | 500 KB | 97 % | 0 % | 40 | 62 | 19 |
| Video and HLS segments | 1.5 MB | 98 % | 0 % | 120 | 167 | 49 |
| WAF-intensive | 40 KB | 60 % | 100 % | 3.2 | 64 | 27 |
| Mixed CDN | 60 KB | 90 % | 20 % | 4.8 | 27 | 10 |

The target column still counts the relay; with PERF-12 the byte-heavy profiles (static, video) fall further. Video
PoPs are sized by uplink and disk throughput, not CPU. DNS-intensive workloads are sized by the DNS formula.

#### Headroom rules

- Edge CPU at most 60 % and uplinks at most 70 % at the forecast peak, with N+1 hosts per PoP and one PoP's loss
  absorbed by its neighbours.
- DNS at most 50 % of the measured loss-free rate.
- ClickHouse disks at most 65 % full; Vector buffers at edges and hubs hold 2 hours of events.
- Compile lane queue age below 5 s; purge lane below 1 s.

### Scalability limits removed

| Limit today | Where | Value | Removed by |
| --- | --- | --- | --- |
| Cell runtime file | `runtime.lua` `load()` | 64 MiB, about 10,900 TLS hostnames | PERF-2 |
| Full snapshot | `EdgeAgentController::full()`, agent `full()` | 64 MiB, about 8,900 domains | PERF-21, PERF-3 |
| Domains per pool cell | `maximum_domains_per_cell` | at most 100,000 | PERF-2, PERF-4 |
| Artifacts | `ReconcileEdgeDomain` | one per domain per edge | PERF-21 |
| Purge keys | `edge-agent/cache_purges.go` | 50,000 per edge per year | PERF-23 |
| Purge markers | `cache_purges` 16 MB | evicted markers fall back | PERF-23 |
| Per-domain dictionaries | `usage_counters` 24 MB, `domain_limits` 8 MB | about 100,000 to 150,000 keys | PERF-5, PERF-27 |
| Gateway | `compose.prod.yml` | 1 CPU, 8,192 connections | PERF-12 |
| Cache per cell | `openresty.conf` | 13.25 GB | PERF-13, PERF-24 |
| DNS per node | `MaxQPSRule(50000)`, about 12,000 loss-free | | PERF-14, PERF-15, PERF-35 |
| Zone onboarding | hidden primary | about 1.6 zones per second | PERF-15 |
| Sweeps | `routes/console.php` | fixed per run | PERF-19 |

### Regression prevention

- Commit the audit's probes as harnesses that print one JSON line each: the cell benchmark (exists), the store lookup
  and apply probe, the agent apply probe at 1,000,000 synthetic domains, the log publisher at 200 changes per second,
  the relay or host-network throughput probe, and a ClickHouse probe on a generated table.
- Keep a baseline per harness with the reference CPU named; a change under `docker/openresty`, `docker/nginx`,
  `edge-agent`, `edge-gateway`, `docker/vector` or the compile jobs fails when its harness regresses more than 10 %
  on the same host.
- Export and alert on the new bounds: store sequence lag per host, segment apply time, LRU hit ratio, purge lag,
  compile queue age, hub buffer size, ClickHouse parts per partition, and certificates closer than 20 days to expiry.
- A synthetic fleet test (330 simulated agents, 1,000,000 synthetic domains) runs before each release that changes
  delivery, and a 24-hour soak at 60 % of measured capacity before each release that changes the edge.

### Final acceptance

The programme is complete when, on a qualification fleet of the recommended node types (at least 3 regions with hubs,
10 PoPs and the full control region; results for 150 PoPs extrapolated with the formulas on this page and labelled as
such), with 1,000,000 synthetic domains, 3,000,000 hostnames, 1,200,000 certificates and 1,000,000 zones:

1. Every host serves every domain; an empty host serves all of them within 15 minutes of enrollment.
2. A one-domain change and a URL purge are served by 99 % of hosts within 5 s and 2 s at p95, during 200 changes and
   2,000 purges per second, with no worker blocked more than 5 ms.
3. A platform-wide setting change is one log entry and is served everywhere within 5 s.
4. Each host sustains its sized rate at 60 % CPU for 24 hours with cached p99 below 50 ms at the host.
5. A new object requested from every PoP reaches the origin at most once per region.
6. Each DNS node answers 50,000 queries per second with no loss; a record change is answered everywhere within 5 s.
7. ClickHouse ingests the scenario's events for 24 hours with no buffer growth; aggregates match edge counters within
   0.1 %; a ClickHouse outage still leaves every panel page loading.
8. Losing a host, a PoP, a hub, the active control region, or the PostgreSQL primary never stops serving, and the
   control plane is writable again within the stated failover time.
9. The security suites, the WAF verification baseline, tenant isolation tests and the browser suite pass unchanged.

## Done

Nothing yet on this roadmap. See the [programme record](operations/security-and-analytics-programme-record.md) for
earlier work.

## Deferred scope

Moved from the previous roadmap, still not admitted:

- Machine learning detection, until a candidate passes the
  [thresholds](operations/security-acceptance-thresholds.md) in a new owner-admitted proposal.
- Scheduled or automatic security updates, and previewing an update in the panel.
- Bot scoring, shared reputation enforcement and an interactive CAPTCHA.
- Origin shield and HTTP/3. Both are proposed for admission as PERF-25 and PERF-36 in the performance programme.
- A rewrite of the documentation site or of all dashboards.
