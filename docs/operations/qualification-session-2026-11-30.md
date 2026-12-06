---
title: Qualification session, 30 November 2026
description: Verified recovery coverage, runtime checks, staging rule measurements, and the remaining release gates.
---

# Qualification session, 30 November 2026

This is an in-progress qualification record for `dev`, starting at
`4abdd2e10aef0eaede3283848d6d8a1217dfa77a`, with uncommitted qualification
harness corrections. It is not a release approval. No candidate release has
been deployed over the original serving staging installation.

## Recovery coverage

The owner authorized cold filesystem backups and temporary staging downtime.
All four servers have authenticated off-host encrypted backups of the complete
cold root, boot filesystem, partition and LVM metadata, service inventory,
network and firewall configuration, and recovery material. Original volatile
edge keys were captured separately. Local Fleet state and SSH material were
also backed up and verified. Backup passwords, private keys, and raw server
metadata remain outside the repository's tracked files and build context.

The control root was restored into a private sandbox on the spare using native
Restic restoration with content verification. All 451,111 filesystem nodes,
including 498 device nodes, matched the authenticated path/type manifest.
Both restored PostgreSQL databases started on their original pinned image;
75 PowerDNS tables and 128 control tables were read, and physical `pg_amcheck`
checks passed. The sandbox, test image, and temporary transport credentials
were removed. This establishes filesystem and database restoration, not a VM
boot or a completed rollback after candidate deployment.

Independent checks confirmed the original running/all container names, image
IDs, and volume names on every staging server after backup. The spare's image
tags and digest references also matched after its benchmark. Final restoration
and serving-path verification remain required after any further staging work.

## Executed checks

| Check | Observed result | Limit |
| --- | --- | --- |
| Isolated PHP suite | Regional origin state increment: 1,003 passed; 17,622 assertions in 366.993 seconds | Verified `testing`, SQLite, `:memory:`; isolated worktree source subsequently integrated; integrated source matches the tested PHP implementation; no persistent database refresh |
| Origin worker schema and scheduling | PHPStan passed; real PostgreSQL constraints, independent family cursors, retry, rollback and re-expansion passed | No staging or persistent development migration applied |
| Latest regional origin state | Bounded current readings, individual age/staleness, no-worker unknowns, replacement and role/signal isolation passed; native PostgreSQL JSON and rollback checks passed | PostgreSQL JSON holds at most three selected groups plus one confirmation; no schema migration; raw ClickHouse probe history remains open |
| Origin worker runtime | Final dual-stack and network-isolated worker checks passed on the committed source | Signed leases, assigned family and lost-route guard covered; all three Go modules passed formatting, vet, tests and builds |
| Go modules | Formatting, vet, tests, builds passed | Two agent tests now use independent temporary state directories |
| Cumulative real runtime | All 17 scripts passed on the complete retry | Initial mTLS attempt failed; preserved as failed evidence |
| Fleet engine suite | 428 passed on the network-enabled run | Sandbox-denied socket attempt is not a pass |
| Disposable control-plane scale | 500,000 domains, 1,000,000 records, 50,000 API changes passed | Fresh tmpfs PostgreSQL and loopback API; no persistent database refresh |
| Upgrade and rollback | Tagged 2.1.4 to checkout 2.1.5 passed | Disposable local stack; real-host upgrade gate remains open |
| Off-host recovery | Encrypted backup, replacement database, derived reconciliation passed | Sparse usage coverage is checked without fabricated zero rows |
| HA alert delivery | Lost active node reached an authenticated webhook | Separate from the complete control HA lifecycle test |
| Usage backup | Backup, ClickHouse outage, restoration, overwrite refusal passed | Built core image resolved to an immutable local ID |
| Production observability fixture | Passed | Isolated Compose network ranges selected outside existing Docker IPAM |
| Anonymous edge pages | Passed, including stale `HEAD` inside and beyond its window | Real cell; five protocol paths over IPv4 and IPv6 |
| Qualification tools | 42 tests passed | Includes external-review evidence, upgrade selection, scale isolation, management denial |
| Full panel browser attempt | 545 passed, 42 skipped, 5 failed | Complete suite is not passed |
| Five failing browser files, complete rerun | 86 passed across both themes and widths | Does not replace the full-suite gate or explain the original intermittent failures |
| Current Phase 10 browsers | 40 passed across both themes and desktop/phone layouts in 8 minutes; accessibility and existing snapshots included | Scoped security events and alert specs; disposable stack removed |

The complete local HA lifecycle passed over IPv4 and IPv6. The clean Fleet
browser runs passed 150 cases, with 42 expected viewport-specific skips,
including the separate documentation captures. Grafana qualification was
interrupted after 95 passes and three network-change failures; it is not passed.
The complete panel and Grafana reruns remain open. Unselected, running, failed, or skipped checks are not
counted as passed. These results are preflight evidence; a final release must
bind its required checks to one source identity and signed release manifest.

## Rule CPU measurement on staging

One spare staging server has four logical CPUs and an Intel Xeon E5-2697 v4.
The benchmark used one cell CPU, a two-CPU load generator, 20 generated
hostnames, 64 connections, four load threads, cached 10 KiB HTTP responses,
and WAF off. Six 30-second measurements followed warmup, in alternating
blocks `0, 50, 50, 0, 0, 50` rules per type. All used runtime image
`sha256:80e11ea2952b5a313fdf4e685bb16b239382a7f164e8ce94dc5ea79590e4d8e3`.

| Rules per type | CPU microseconds per cached request | Median | Requests/second, median |
| --- | --- | --- | --- |
| 0 | 449.5, 399.4, 467.1 | 449.5 | 2,224.3 |
| 50, all four types | 436.5, 419.8, 428.2 | 428.2 | 2,335.4 |

Every run had zero errors. The measured median CPU change was **-4.739%**,
meeting the Phase 12 maximum increase of 5%. Run-to-run variation prevents
interpreting the negative change as an optimization. This is the specified
never-matching-rule comparison; it does not establish integrated fleet capacity,
WAF performance, origin misses, or saturation headroom. The test containers,
images, network, and files were removed, and original spare inventory matched.

## Original staging public boundary

From the spare, control health and readiness returned verified-TLS `200`.
Both PoPs returned authoritative SOA answers over UDP and TCP with equal
serials. The spare is outside the management allowlist: Grafana and the admin
API correctly returned bare, uncacheable `403` responses without a cookie or
redirect. This is an outside-management boundary check, not proof of internal
Grafana health or administrator login.

This workspace has an existing localhost override for the staging control
hostname, and its direct DNS path returned recursive answers. Those direct
probes failed and are not authoritative-serving evidence. Staging-vantage
results are recorded separately; no hostname or allowlist configuration was
changed to obtain a pass.

## Completion gates

| Phase | Implementation | Documentation | Automated and real runtime | Browser |
| --- | --- | --- | --- | --- |
| 11 | Existing qualification harness improved; mandatory Phase 10.5 work remains | Current operating changes documented; release record incomplete | Integrated signed-release, real-host failures/load/rollback, external routing and independent review remain open | Fleet passed locally; complete panel and Grafana gates remain open |
| 12 | Existing four rule types and migrations preserved | Existing reference plus this staging CPU measurement | Local rules/runtime tests and staging CPU comparison pass; release integration remains open | Rules cases passed in the full attempt; full suite remains failed pending qualification |

The owner confirmed that no independent external security review is arranged
and no approved public Anycast prefix or BGP/provider routing access is available.
Public IPv4 edge samples passed on both PoPs; public IPv6 ingress refused
connections on both original PoPs. Private IPv6 fixtures do not close that gate.
An agent's own tests or code inspection cannot satisfy that review. Phase 11
also requires every mandatory Phase 10.5 checkpoint; this session's passing
checks do not close the remaining implementation or infrastructure gaps.

## Phase 10 checkpoint audit at commit closeout

The owner requested a check of every Phase 10 stage. This audit checked the
current roadmap, implementation paths, test entry points and retained dated
results, then reran the real-cell trace, Vector/ClickHouse/API pipeline,
million-event paging, attack episodes and false-positive candidate checks.
All five passed on the local stack. This is not a staging release run. The four implementation stages are present; the release gate is
still open.

| Phase 10 stage | Implementation and retained proof | Current conclusion |
| --- | --- | --- |
| 1: traces and unavailable signals | Bounded client key and snapshot sequence; trace pipeline and byte-budget results recorded in the roadmap | Delivered locally; unavailable bot, reputation and external dataset signals remain explicit |
| 2: scoped queries and telemetry bounds | Cursor paging, redaction and retention; recorded million-event walk with maximum page latency of 0.50 seconds historically; current 301-page run: p50 0.501, p95 0.614, maximum 0.749 seconds | Local qualification recorded; release-topology repeat remains open |
| 3: episodes and alerts | Counted ClickHouse episodes and one-alert-per-episode tests; bounded episode queries and marker lifetime | Delivered locally; integrated staging evidence remains open |
| 4: investigation views and candidates | Top sources/rules/keys and challenge-based candidates; fresh four-project security browser run: 40 passed | Delivered and scoped browser qualification passed locally; current full panel suite is not passed |

Phase 10's historical coherent local matrix passed 498 cases with 94 skips.
The newer full attempt failed five cases, so the historical result cannot be
used to declare the current release qualified. Its owner staging sequence,
source/image identity and release evidence are still required.

Phase 10.5 is a separate mandatory dependency. Every stage was checked against
its documented acceptance boundary:

| Stage | Remaining completion boundary |
| --- | --- |
| A: observability | Expected-value fixtures, dashboard query budgets and complete Grafana browser qualification; all 23 seven-day Loki queries passed on the current local stack |
| B: accounting | Growth/WAL audit, fallback age/status/timeouts, provisional/reconciled counters, both-panel outage and scale measurements |
| C: anonymous pages | Local checkpoints passed: real-cell 503 browser snapshots and stale HEAD runtime checks; integrated release qualification remains in K |
| D: public headers | Legacy header removal after proving no old cells remain |
| E: Fleet reconciliation | Real-host continuity, targeted recreation, service/one-shot restarts and partial failure |
| F: origin state | Existing implementation and local tests retained; integrated panel/API/Grafana agreement remains part of the release gate |
| G: origin workers | Family scheduling and ClickHouse probe history qualified locally; regional panel presentation, Fleet switch synchronization, serving headroom and 100-edge lifecycle/load qualification remain open |
| H: origin TLS default | Existing implementation and local evidence retained; release-matched worker/runtime and upgrade proof still required |
| I: health classification | Existing implementation and local evidence retained; integrated health consumers and browser qualification remain required |
| J: reliability | Distribution/drift, stale acknowledgements, telemetry saturation and protection during outage/restart matrix |
| K: final qualification | Complete browsers, real-host prior-release upgrade/rollback, accounting and integrated signed-release evidence |

No staging candidate was deployed. Cold backup, isolated restore and spare
benchmark resources were cleaned, and the last recorded independent inventory
matched the original servers. A fresh final comparison passed on all four servers: Docker active, running and
all container names, image IDs and volume names matched the original encrypted
inventory. Original control health/readiness, authoritative UDP/TCP DNS and
management-denial checks passed again; temporary probe files were removed.
Approval review recovered and the previously blocked final checks ran. The recovery repository,
keys and raw evidence remain private and excluded from commits and builds.
Implementation commits preserve unfinished work; they do not close these gates.

The regional increment also passed all 17 guarded disposable PostgreSQL checks,
including native JSON array shape, replacement without history growth, unknown
readings without a fake time, and preservation through worker-schema rollback.
Development/test Compose validation, the PHPStan schema artifact check and Pint
passed. No new schema migration or staging operation was needed for this increment.

## Origin probe observation history

Signed origin tasks now bind the record, origin checksum and active/manual signal.
The agent sends only completed observations through the authenticated Vector
endpoint, with one asynchronous batch in flight, at most 32 queued observations
and a three-second delivery deadline. Worker admission failures and task replays
do not become origin failures in history. The collector validates and redacts
the separate event type before ClickHouse storage; these observations never
enter request, security or accounting counters or Laravel's ingest path.

The isolated production Vector/ClickHouse test passed authentication, read/insert
role restrictions, duplicate delivery, domain-scoped reads, optional measurement
nulls, redaction, traffic isolation, ClickHouse outage and buffered recovery, and
actual seven-day TTL deletion. The table uses a stable signed-expiry partition
and probe identity for eventual duplicate replacement; bounded history queries
must use `FINAL` and explicit domain/time predicates. This is additive storage,
not a claim that the per-region panel or all of G.9 is complete.

Validation also passed the complete edge-agent race suite, the 13 production
Vector unit cases, existing Vector traffic regression, all 18 ClickHouse
migrations including repeat-application checks, 30 origin PHP tests with 164
assertions, PHPStan with zero errors, Pint and 50 supply-chain/qualification tool
unit tests. Those tool tests deliberately exercise failed release decisions;
their expected failures are not a release pass. No frontend changed in this
increment, so browser tests were not rerun. The ClickHouse migration and updated
collector must be deployed through Fleet before agents emit this event type;
neither staging nor persistent development databases were migrated here.

## Anonymous maintenance page checkpoint

The browser fixture now configures a disabled site on the real OpenResty cell,
which renders the production 503 template. All 24 scoped 502/503/504 browser
cases passed, and a second run passed comparison against the recorded snapshots.
Both themes at desktop and phone widths were visually reviewed. The tests check
the actual HTTP status, HTML wording, JSON response, empty HEAD body, reference
format, no-store policy, absence of server branding, document width and axe
accessibility. Only the dynamic reference is normalized after its real value is
validated. No production template change or staging operation was needed.

Completion gate for this checkpoint: implementation present; operator wording
matches the existing guide; automated real-runtime and browser checks passed;
antislop Delivery Gate passed for the four reviewed captures. This closes the
missing local Stage C snapshot checkpoint, not the integrated release gate.

## Origin health panel and analytics availability

The domain DNS-record table opens a policy-authorized, read-only origin-health
sheet. It separates scheduled, manual and passive signals for primary and
configured backup origins. Each of the bounded regional readings retains its
own age, address family, state and latency; zero milliseconds remains zero.
Pending and disabled checks do not display invented observations. Long group
names truncate, with the full name available only when clipped.

The isolated PHP suite passed 1,009 tests and 17,651 assertions in 256.93 seconds.
The origin-health browser specification passed eight cases and eight snapshot
comparisons across both themes at desktop and phone widths, including keyboard
focus, missing and disabled states, overflow and axe checks. Four final layout
captures received a separate comparison and visual review. These are scoped
checks; the full browser suite and integrated release gate remain open.

Analytics queries now share a ten-second failure memory, so subsequent widgets
do not repeat a known ClickHouse failure. A real HTTP transport fixture measured
the first timeout at 4.063 seconds, the remembered failure at zero seconds, and
successful recovery after expiry. Query identity changes and failure of the
optional cache are covered. This does not establish dashboard query correctness
or replace a complete ClickHouse-outage check of both panels.

## Accounting counter experiment tooling

The isolated edge benchmark has an optional seven-counter, preallocated
per-domain dictionary fixture and a forced worker count for contention tests.
It reports allocation per counter and checks that generated request volume
does not allocate more keys. The DNS benchmark has a bounded served-zone Lua
counter candidate and reports CPU microseconds per received query. Neither
fixture enables production accounting.

Run `python3 tests/e2e/accounting_counter_cost.py --edge-image IMAGE
--output /tmp/accounting-evidence` as one command to alternate baseline and
candidate runs with one and four cell workers, followed by DNS cost runs. The
output directory must be new. It retains complete logs and a JSON summary.
At this checkpoint, Python compilation and CLI checks passed. The
development-host cost measurements are recorded below.
Durable journals, authenticated accounting report ingestion, ownership-period
attribution and counter-backed usage remain unimplemented. Accounting stays
operational, and Stage B.7 remains open.

All four staging servers were checked again against their original container,
image and volume inventories during this continuation. Every comparison passed.
No candidate release or accounting change was deployed to staging.

## Phase 10.5 local verification update {#phase-105-local-verification-update}

The following checks used the development host, disposable browser fixtures
and in-memory SQLite. Development PostgreSQL and the existing named volumes
were preserved.

| Stage | Implementation | Documentation | Automated and runtime qualification | Browser |
| --- | --- | --- | --- | --- |
| A | The Grafana harness reads provisioned dashboard and library models, runs selected region, PoP and domain queries, and records response time and row count. | The owner qualification sequence describes the evidence file. | Using 35 dashboards and 23 library models, 997 of 998 query checks passed. The seven-day Loki shared rate-limit and reputation search timed out. Backend query costs and expected-value fixtures remain open. | Grafana rendering remains open. |
| B | Domain analytics shows stored hourly coverage and the build age. A query-specific ClickHouse error leaves other widgets available. Shared failure memory covers transport and upstream gateway or availability failures. | The analytics guide explains the coverage window. | Usage accounting, analytics availability and analytics API tests passed on isolated SQLite. A real ClickHouse outage across both panels and independent accounting remain open. | Eight scoped Playwright cases passed. The new coverage snapshots and accessibility checks cover both themes at desktop and phone widths. |
| D, F, G, H, I | No runtime changes in this update. | Existing contracts apply. | The focused public-header policy, origin health state and panel, monitoring policy, probe budget and family, origin TLS default, and platform health checks passed on isolated SQLite. This does not measure worker serving impact. | No new browser run for these stages. |
| J | The distribution scenario uses its own pools and records endpoint publication diagnostics. | The roadmap keeps the DNS continuity and distribution checkpoint open. | Both run-owned endpoints were ready and published in the control plane. DNSdist returned neither expected IPv4 nor IPv6 answer before the timeout. Artifact, placement and drain checks later in the scenario did not run. | Not applicable to the fixture. |
| E, K | The signed release and real-host work remains open. | The existing owner staging sequence applies. | No real-host upgrade, rollback or production-like integrated run. | No complete browser suite run. |

The accounting benchmark completed three single-worker pairs without request
loss. Median cell CPU rose from 345.2 to 396.0 microseconds per request
(14.7%). Two four-worker pairs completed at 435.3 versus 436.0 and 406.9
versus 408.3 microseconds per request. The local run ended with exit 143 during
the final edge pair, before the DNS measurements. Other development workloads
were active. These measurements do not qualify counter cost or justify
enabling production accounting.

## Phase 10.5 storage and Grafana follow-up {#phase-105-storage-and-grafana-follow-up}

The Grafana desktop rerun passed all 10 cases for the NOC Wall and Fleet
Rollouts dashboards. It covered rendering at 15 minutes, six hours, seven
days and 30 days, plus variables and links on both dashboards. The rerun
took 49 seconds on the seeded development stack.

The six-hour rendering run reached all 35 dashboards at desktop and phone
widths. It passed 67 of 70 cases in six minutes. Logs Explorer timed out on
both layouts, and PoP Detail timed out on phone while waiting for a query to
settle. Broader Grafana browser qualification remains open.

The ClickHouse cost run matched 105 default-range Grafana targets to 105
completed ClickHouse queries across 18 of the 35 dashboards. The other
dashboards had no ClickHouse targets. Growth read the most rows in a single
refresh, about 6.38 million rows and 99 MB across five targets. Edge latency
had the highest per-target peak memory at 36.8 MB. These measurements reflect
the seeded development stack. Production budgets and deterministic expected
values remain open.

The storage harness applied the checkout's migrations in a disposable
PostgreSQL 18.6 container without access to the development database. The
fixture wrote 32 rollup intervals per domain with one owner. It repeated each
population with ten times the request, byte, cache-hit and DNS-query counts.
The [data model](../architecture/data-model.md#growth-and-retention) describes
the fixture and how to reproduce it.

| Domains | Rows per run | Baseline relation bytes | 10× traffic relation bytes | Baseline insert WAL bytes | 10× traffic insert WAL bytes |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 100 | 3,200 | 1,138,688 | 1,138,688 | 1,842,720 | 1,834,304 |
| 10,000 | 320,000 | 101,376,000 | 101,376,000 | 176,780,008 | 178,216,688 |
| 100,000 | 3,200,000 | 1,011,965,952 | 1,011,974,144 | 2,432,482,680 | 2,526,053,768 |

All six inserts passed. The largest pair took 132 and 130 seconds and
allocated the same heap and index bytes at both traffic rates. WAL differed
by at most 3.9% across the paired runs. These are batch insert measurements
for one sparse fixture. The dense retention case, the fleet's daily WAL
budget and the per-table growth audit remain open.

## Phase 10.5 analytics availability and accounting cost {#phase-105-analytics-availability-and-accounting-cost}

On 1 December, the administrator telemetry page began handling query failures
by section. A failed summary, traffic, DNS, compression, log preview or
drilldown displays an unavailable state while successful sections remain
visible. When every query fails, the page still exposes PostgreSQL usage and
coverage. The error states sit outside horizontally scrolling tables.

The targeted Analytics API, availability and operations dashboard tests
passed 36 tests and 297 assertions in 14.15 seconds on in-memory SQLite.
PHPStan, the scoped Pint check and Compose validation passed.

All 16 scoped Playwright cases passed across the final run and a focused
retry. The first run exposed clipping in the phone screenshot. The updated
error state passed all four snapshot comparisons and the axe checks. A
sign-in locator timed out in one unrelated security-card case on the rerun.
The same case passed on a fresh fixture.

A separate seeded SQLite browser stack queried the pinned ClickHouse 26.8
image on a private network. Two desktop Playwright checks passed with the
store running, and both passed again after stopping the store. The panels
showed the live analytics outage and retained stored usage and its
coverage. Both domain list pages stayed readable. No development data
or serving containers were used in this fixture.

The HTTP accounting experiment completed 12 trials at 100 hostnames, with
three 20-second baseline and counter trials per worker count. All reported
zero request errors. Median cell CPU cost was 437.7 versus 444.9 µs per
request with one worker (+1.65%) and 416.5 versus 446.0 µs with four workers
(+7.08%). The 707 preallocated counters used about 196 KiB of dictionary
space, or 284 bytes per counter at this fixture size. Served requests
allocated no extra keys. The trials ran on a shared development host with
overlapping checks, and individual CPU samples varied. Production CPU and
latency budgets still need production-like evidence. The benchmark now warms
all hostnames in one Docker exec session, carrying out the same three
requests per hostname and verifying the final cache hit before measurement.

The DNS fixture makes its generated files readable to the unprivileged
containers under a restrictive umask. With no GeoIP volume, it uses
SQLite-only PowerDNS configuration. Three 20-second baseline and three
counter trials at 10,000 offered queries per second used 100 zones and
dnsperf 2.10.0. Median DNSdist CPU cost rose from 148.55 to 177.22 µs per
received query (+19.30%). The three baseline trials lost zero queries.
The three counter trials lost 801, 626 and 1,614 queries respectively, each
matching the DNSdist UDP receive-buffer error count for that trial. This
candidate failed the 1% CPU budget and loss check. DNS usage stays on the
analytics path.

The pinned PowerDNS 5.1.4 image emitted a mandatory update notice during a
fixture startup. [PowerDNS advisory](https://doc.powerdns.com/authoritative/security-advisories/powerdns-advisory-2026-13.html).

Independent widget deadlines, durable accounting journals and ingestion,
and production-like qualification remain open. No schema migration or
deployment was required for this increment.

## Phase 10.5 Fleet live activation follow-up {#phase-105-fleet-live-activation-follow-up}

The local Fleet fixture exercised the engine's generated Compose commands
with the production-pinned images. Loki, DNSdist, PowerDNS Authoritative
and ClickHouse each recovered after a targeted restart. The target kept
its container ID and changed start time. Every unrelated service kept its
container ID, start time and restart count.

The shipped ClickHouse migration command applied a fixture migration once
and skipped it on the next run. A second activation restarted DNSdist
successfully, rejected an edit to the applied migration's checksum, and
stopped before the planned Loki recreation. DNSdist answered again and
ClickHouse remained readable. This exercised command ordering and failure
propagation. Grouped rollback still needs a real-host run.

A separate disposable Caddy test issued 73 requests to a serving path
during an allowlist reload. All returned HTTP 200. Caddy preserved its
container ID, start time and restart count. The test also refused an invalid
allowlist and restored the previous valid list. The measurements cover
one local gateway. DNS continuity during a reload and the continuity
measurements during a targeted recreation still need qualification.

The Fleet live activation and actions tests reported 45 passes and one
gateway skip. The gateway test passed on a focused rerun using the
production-pinned image. This update adds qualification coverage and
documentation. The full browser gate and real-host release gates remain open.

## Counter-backed usage and Stage J follow-up, 3 December 2026 {#counter-backed-usage-follow-up}

These runs used the development host and disposable containers. No production system, development volume or persistent database was reset; the development control database received two non-destructive changes (the new migrations, and one platform serial raised so the replica could transfer again).

**Counter path, cell.** `tests/e2e/usage_counters_cell.py` ran one real cell from the checkout's runtime and configuration with its own access log. Twenty allowed requests (one cache miss, nineteen hits, and one readiness poll), five refused requests and three requests for an unknown host closed into one bucket. The counted requests, request bytes and bytes sent equalled the access log exactly; cache hits, cache bytes and origin requests (the cache misses) matched; the five refusals were counted as mitigations for the domain and the three unknown-host requests as unattributed. A reload kept the generation, a restart began a new one with sequence zero, and a wrong secret was refused. The test sets `EDGE_USAGE_BUCKET_SECONDS=10` so it does not wait five minutes; production and the control plane use 300. An allowed request is served after an internal redirect that resets `ngx.ctx`, so the first run attributed every allowed request to nobody; the domain is now read from the variable the access log reads.

**Counter path, control plane on PostgreSQL.** `tests/e2e/usage_counter_ledger_postgres.py` migrated a disposable PostgreSQL 18 with the real migrations and ran four concurrent processes that each reported the same twelve buckets twice in a different random order (96 deliveries). Twelve were accepted and 84 were duplicates, the totals equalled one delivery of each bucket, the ledger held no gap and no lost interval, the 64-gap check constraint held, and the reconciler found both domains in agreement and marked their rows `reconciled`. The SQLite unit tests (21 in `UsageCounterLedgerTest`) cover duplicates, reordering, a late first report, a new generation closing the previous one, lost and partial buckets, the ledger bounds, an inconsistent report, unattributed counts, a counter-created hour that the analytics build later fills (a first build, not a correction), the endpoint answering every report, the reconciler states, and pruning.

**Agent.** The journal tests (7, with `go vet` and `gofmt` clean) cover one journal entry per bucket, a new generation starting a new sequence space, an explicit lost marker for every sequence the agent never saw, an inconsistent bucket never sent as a count, acknowledgement removing every answered report, the 2,000-report and 10 MB bounds turning the oldest counts into lost markers, persistence across an agent restart, and an unreadable journal starting over instead of being guessed at. The agent was not run against a real control plane in this session, so the end-to-end path cell to agent to control plane is qualified in three parts (cell, agent, ledger), not as one run.

**Cost on the request path.** `edge_cell_benchmark.py` ran nine alternating rounds per variant of 15 seconds (one core, 32 connections, 20 hostnames, cache on, WAF off, no errors) on the same host, the commit before the counters against the working tree. CPU per request: before median 459.1 µs (range 366.0 to 508.9), after median 477.9 µs (range 369.0 to 498.0), a median difference of +4.1 percent. The spread between rounds of one variant (about 40 percent) is larger than the difference, and the host drifted upward during the run, so the cost is not resolved below about five percent. The earlier micro-benchmark predicted 2.2 to 3.2 µs for the shared-dictionary increments, under one percent. The acceptance budget in the roadmap (no more than about one percent of the cached-object CPU) is therefore **not demonstrated**; a quieter host or a paired measurement is needed.

**Telemetry buffer saturation.** See the Stage J record: a Vector disk buffer stops accepting events at its maximum minus one 128 MiB data file and loses the rest with no discard metric and no log line (62,500 of 100,000 events in the run). The alerts now read the usable capacity.

**Not done.** DNS counters (DNSdist per-zone cost was not measured, so DNS usage stays analytics-grade). The ownership-period table and the split of an hour at an owner change (the owners at the time the row is written are kept, as before). Cell, agent and node kill-and-restart runs under load measured against the loss windows, a control-plane outage of one hour and of more than 24 hours, and the run on a production-like stack. The 1 percent tolerance is a candidate and not ratified.

**Panel view of the counter state, 3 December 2026.** Both usage cards ("Finalized usage" on domain Analytics and administrator Telemetry) now show a Cell counters strip (hours covered, partial, intervals that agree, differ or were counted from cells) and one state word per interval: Finalized, Reconciled, Differs, Counted or Corrected. The strip is absent when no counter reached the range. Browser seed rows cover every state. The analytics spec (4 tests) passes in all four projects (light and dark, desktop and phone), including the axe check, with the usage card snapshots regenerated and reviewed in both themes at both widths (`analytics-usage-coverage.png` changed on purpose and `admin-usage-counters.png` is new). Three defects were found by looking at the screenshots and fixed: the State column cut "Corrected" at the fixed 6.5 rem number width, the Interval column printed only "2026-12" because the time column had the same width, and on a phone the table had no room for the State column, so the admin table hides Transfer and DNS and the domain table moves the state under the time. Playwright rewrites a snapshot only when it differs by more than the 2 percent tolerance, so the first two fixes passed against the old image; the images were deleted and regenerated. Running a two-test subset across four projects triggers Filament's sign-in throttle on the sixth sign-in, so the projects were run one at a time. The documentation screenshot scenes (`app-analytics`, `admin-telemetry`) were not regenerated. The full browser suite was not run.
