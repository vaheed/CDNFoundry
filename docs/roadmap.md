---
title: CDNFoundry roadmap
description: What remains after release 2.2.0 - the Phase 10.5 qualification that needs real hosts, the release validation programme, Phase 11 and Phase 12 - with the gate rules and the staging session prompt.
---

# CDNFoundry roadmap

**Status: active, rewritten 3 December 2026 after release 2.2.0.** Everything that could be implemented and qualified
without real servers is done and recorded in the [qualification records](operations/qualification-session-2026-11-30.md)
and the [2.2.0 release notes](operations/releases/v2.2.0.md). This file lists only what remains. The completed phases
(0 to 10 and the implemented part of 10.5) are not repeated: the previous roadmap is in git history
(`git show af43a189:docs/roadmap.md`), and each finished increment keeps its evidence in `docs/operations/`.

This roadmap is part of the product contract in `AGENTS.md`. Security comes first, measured performance second, and
simplicity third. A conflicting idea stops here until the contract and documented evidence are reconciled. Work happens on
`dev`, in bounded increments. Commit and push only on owner request.

## Gate rules

A phase is complete only when every field passes, recorded separately at the end of the phase.

| Field | Required evidence |
| --- | --- |
| Implementation | Merged to `dev` in small commits. Replaced code is deleted. |
| Tests | Feature and unit tests for the happy path, permissions, validation, idempotency, failure, and last valid state. Go and Lua tests where the runtime changed. |
| Runtime qualification | Python E2E under `tests/e2e` on real cells, including IPv4 and IPv6, with the benchmark numbers recorded. On staging, the same scripts run against the real fleet. |
| Browser suite | `tests/browser` passes for every changed screen, with visual snapshots and accessibility checks. |
| Documentation | Every affected operator and user page states the new behavior and its limits. |

Measurement rules: reuse `tests/e2e/edge_cell_benchmark.py`, `dns_benchmark.py` and the qualification runner. Record the
commit, image digest, kernel, CPU quota, memory limit, network, object and body size, domain and rule cardinality, generator
capacity, concurrency, errors, warm or cold state, p50/p95/p99, CPU per request, peak RSS, disk and temporary bytes, drops
and recovery. Repeated control runs establish noise, and a difference smaller than the noise is not a result. Publish
sustainable capacity with stated headroom, not the highest burst. A development-host number is labeled as such and cannot
alone close fleet qualification. A test that was not executed is never reported as passed.

## Part A: what remains of Phase 10.5

Release 2.2.0 implements the stages of Phase 10.5 (observability audit, storage ownership and bounded summaries, anonymous
edge pages, public headers, service-level Fleet changes, origin health, the dedicated origin probe worker, origin TLS
default, platform and customer health, cross-system reliability) and qualifies them on a development host and in disposable
containers. Phase 10.5 closes when the rows below have evidence from real hosts. Where a row names a decision, the owner
decides before the work starts.

| ID | Work | Where | Acceptance |
| --- | --- | --- | --- |
| A1 | Upgrade from 2.1.5 to 2.2.0 through Fleet with a signed, digest-pinned release; rollback to 2.1.5; the mixed-version window with an old cell and a new agent and the reverse | Staging | The 22 PostgreSQL and 4 ClickHouse migrations apply in the documented order. Serving and DNS continue during the upgrade. Rollback restores service; the expand-only tables stay. Request and DNS success rates are recorded during each step. **Partially evidenced** by the [4 December qualification](operations/staging-qualification-2026-12-04.md): the upgrade already applied, the migration counts, image digests and rollback bundles check out, and low-traffic serving continuity shows no gap or 5xx. The mixed-version window, a deliberate rollback drill, and recorded success rates under real traffic remain open. |
| A2 | Counter path on a real fleet: 24 hours of real traffic, then a cell kill, an agent kill and a node restart under load, a control-plane outage of one hour and of more than 24 hours, a ClickHouse outage, and duplicate and reordered reports through a real agent | Staging | Measured loss never exceeds the stated windows (a) to (f) in [Two measurements of one hour](guides/analytics.md#two-measurements-of-one-hour). An outage beyond 24 hours yields explicit lost markers and never a zero. Every disagreement above the tolerance has an explained cause. **Partially evidenced** by the [4 December maintenance-window drills](operations/staging-qualification-2026-12-04.md#maintenance-window-drills-control-outage-and-a-node-restart-under-real-traffic): a bounded control-plane outage, a real PoP node restart, a single cell killed alone, the edge agent killed alone, and a ClickHouse outage all passed, with serving continuity, TLS fingerprint stability and unchanged named volumes recorded from the real fleet each time. Still open: 24 hours of real traffic as a baseline, the 1-hour and >24-hour control outages (today's was under two minutes), and duplicate/reordered reports. |
| A3 | Hot-path cost of the counters: a paired, quiet-host measurement with counting on and off (`EDGE_USAGE_COUNTERS_DISABLED`) at three request rates on the staging cell | Staging | The difference is resolved above the noise. The budget is about 1 percent of the cached-object CPU per request; the development-host median was +4.1 percent inside a 40 percent spread. If the budget is exceeded, reduce the per-request work (count fewer values and derive the rest at rotation) or keep counting off by default, and record which. |
| A4 | DNS counters: DNSdist per-zone counting cost at the reference query rate | Staging | At most 1 percent of query CPU, else DNS usage stays analytics-grade and says so. Decision recorded either way. |
| A5 | Fleet live activation on real hosts: HTTP and DNS continuity during a reload and a targeted recreation, grouped rollback, and the one-shot migration and bootstrap containers | Staging | Container IDs, start times and request and DNS continuity recorded; a failed step leaves the previous state running. **Related evidence, 4 December**: a direct (non-Fleet) control-plane stop/restart and a direct node restart both preserved HTTP continuity and named volumes on the real fleet; see [the maintenance-window drills](operations/staging-qualification-2026-12-04.md#maintenance-window-drills-control-outage-and-a-node-restart-under-real-traffic). This does not close A5: it used `docker compose`/`systemctl` directly rather than a Fleet reload, targeted recreation or grouped rollback action, since no new release is being deployed in this window. |
| A6 | Origin probe worker: automatic convergence after a panel change, serving protection under load, and the G.10 scenarios (3 to 200 edges, synthetic topology plus real) | Staging | The probe budget holds regardless of fleet size, the worker never takes serving headroom, and a disabled switch stops the worker without touching serving containers. **Real finding, 4 December**: on the current staging fleet, scheduled active origin monitoring is on for a domain but the worker is deployed on neither edge, so every scheduled check fails with "no fresh compatible worker" — correctly the domain's own health, but it was reaching platform-wide health until the [classification bug fixed the same day](operations/staging-qualification-2026-12-04.md#a-live-bug-found-from-a-real-alert-scheduled-origin-tests-wrongly-marked-the-whole-platform-degraded). Convergence itself (deploy the worker fleet-wide, or turn scheduling off per domain until it is) is still open and needs the Fleet session that actually manages this fleet. |
| A7 | Cross-system reliability: the Stage J outage matrix over IPv6, a real PoP restart, resource exhaustion, saturation of the production 1 GiB telemetry buffer, and PoP-to-PoP probe cost at 80 and 100 edges | Staging | Every protection holds during each outage and after the restart. The buffer alerts fire before data is lost. The probe cost is negligible or capped. **Partially evidenced** by the [4 December maintenance-window drill](operations/staging-qualification-2026-12-04.md#maintenance-window-drills-control-outage-and-a-node-restart-under-real-traffic): a real PoP node restart (pop-1, full `systemctl restart docker`) passed, with the peer edge continuing to serve correctly throughout and pop-1 recovering with unchanged volumes. A single cell on pop-2 killed alone, and ClickHouse killed alone on control-1, both also passed with serving continuity intact. Still open: the Stage J matrix run against this real fleet (the existing Stage J run used a disposable local cell, not this fleet), resource exhaustion, telemetry buffer saturation, and the 80/100-edge probe cost (this fleet has two edges). |
| A8 | End of life for the legacy `X-CDNF-*` response header names | Staging, after A1 | No old cell remains, then the legacy names are removed in a release and the removal is tested on a real cell. |
| A9 | Grafana: a deterministic expected-value fixture per panel, production query-cost budgets from the default range, and browser coverage of the dashboards | Local and staging | Each panel's value is checked against a fixture; a dashboard over its budget fails the run. |
| A10 | Storage: representative daily WAL of the control database under a mixed workload, the dense 100,000-domain retention case, and ClickHouse-down timing of both panels on real data | Staging | Sizes and WAL recorded with the formula; both panels usable within the recorded time. |
| A11 | Usage reconciliation: 30 days of reconciliation on real traffic, and the decision to ratify (or change) the 1 percent tolerance | Staging, owner | The disagreement rate over 30 days is recorded and the owner ratifies the tolerance. Until then usage stays an operational measure. |
| A12 | Release record: the full browser suite on the staging release, the integrated run on a production-like stack, and the root `README.md` update before any pull request into `main` | Local and staging | Suite, snapshots and accessibility pass; the README matches the merged behavior. |

Open owner decisions: whether a stale-operation rule (close operations that never finish after a stated age, then prune
failed rows) replaces the current rule that keeps pending, running and unacknowledged failed operations without limit, which
the growth audit shows is unbounded; and the 1 percent tolerance (A11).

Known limits carried into staging: unattributed counts include cell readiness and health requests; counts for a domain the
platform does not know are kept as unattributed totals, and unattributed mitigations are not stored; the first bucket of
every cell generation is partial; a Vector disk buffer drops new events without a counter once it holds its maximum minus
128 MiB (alerts read that capacity).

::: tip The real domains on staging are test targets
The [4 December staging check](operations/staging-qualification-2026-12-04.md#safety-finding-this-fleet-is-not-synthetic-only)
found real-looking domains configured beside the declared test domain. On 5 December the owner confirmed that no production
service sits behind any of them, so A2 through A7 and the G.10 scenarios may target them. Keep a canary from a separate
source address, take a backup first, set stop conditions, and restore after each scenario. A destructive run still needs
the fleet deployed from a signed release. The [5 December run](operations/staging-qualification-2026-12-05.md) covers load, stress, fault, accounting and
observability results, and lists what stays open.
:::

## Part B: usage and reporting storage on a dedicated node

**Admitted by the owner on 2026-12-04.** The control database must hold desired state and only the bounded summaries the
control plane needs for its own decisions. A usage and reporting store may hold richer history. ClickHouse keeps holding
full per-request detail; Grafana keeps showing that detail; operational logs stay short-lived. The
[4 December storage check](operations/staging-qualification-2026-12-04.md#storage-shape-checked-against-the-intended-model)
found every piece of this already true except one: the usage tables (`usage_rollups` and its producer/unattributed tables)
already compact on a bounded schedule, but they share the same PostgreSQL instance as domains, DNS records, security rules
and TLS state, rather than a separate one.

| ID | Work | Where | Acceptance |
| --- | --- | --- | --- |
| B1 | A new optional Fleet node role, `usage`, alongside the existing `monitoring` role: a second PostgreSQL instance that the control plane's usage/reporting code path writes to and reads from over its own connection, while every other table stays on the control database. Single-node installs keep usage colocated on the control database by default; nothing changes for them. | Implementation | A fresh install and an existing colocated install both pass `cdnf:usage:*` and the usage panel's tests unchanged. Enabling the dedicated role moves only the usage tables, verified by `pg_stat_user_tables` on both instances before and after. **Application side implemented 5 December** ([guide](operations/usage-database.md)): the usage tables follow `USAGE_DB_HOST`, the usage migrations and `cdnf:usage:migrate` exist, and Fleet passes the values and the `usage-db-password` secret to the control bundle. **Fleet `usage` role implemented 5 December** and qualified on a development host (`tests/e2e/usage_database_role.py`: TLS only, closed access list, `verify-full`, migration on real PostgreSQL). Open: the run on separate staging hosts with the `pg_stat_user_tables` check on both, and the Grafana usage view, which still reads the control database. |
| B2 | The admin and domain panels read a domain's usage/report data from the usage connection and its desired state from the control connection in the same page, so the split is invisible to the user the owner named this requirement for ("panel must show data from usage and main database"). | Implementation, tests | A domain page renders correctly with the usage connection unreachable: control-plane fields still show, the usage section shows a bounded "unavailable" state, consistent with the contract's fail-closed-without-losing-the-rest rule. Browser test added for both states. **Implemented 5 December**: both panels and the API show a bounded unavailable state, health and metrics report the outage. Tested on SQLite connections in `DedicatedUsageDatabaseTest`. Open: the Playwright test of both states and its snapshots. |
| B3 | Backup, restore and HA for the `usage` role follow the same Fleet actions already proven for `control` (own encrypted backup, own restore drill), not a new mechanism. | Implementation, tests | A restore drill on a `usage`-role node restores usage history without touching the control database, and a control database restore does not require the usage node. **Backup and restore implemented 5 December**: its own `cdnfoundry-usage` snapshot, `cdnf:backups:restore-usage`, drill in `tests/e2e/usage_backup_restore.py` (restore with the control database stopped, control restore with the usage server stopped). Open: the drill on a staging `usage` node and high availability of that node, which is not designed. |
| B4 | Migrate existing colocated installs to the dedicated role without losing usage history. | Tests, runtime qualification | A staging install migrates its existing `usage_rollups` history to a new `usage`-role node with row counts and totals verified equal before and after, and zero application downtime during the copy. **Copy and verification implemented 5 December** as `cdnf:usage:copy` (tested on SQLite). Open: the staging run with equal counts and totals and the downtime measurement. |

Not in scope: moving `operations`, `audit_logs` or `security_events` off the control database — the 4 December check found
their existing retention already bounded, so there is no measured problem to justify moving them, and the contract's
prohibition on an added service applies equally to them. Not in scope: any new query language, a GraphQL layer, or exposing
the usage database directly to a customer; the panel remains the only interface to it.

## Part C: release validation programme

**Admitted by the owner on 2026-12-04.** One execution run takes the current `dev` to the next stable release: audit, real
staging validation, stress and recovery testing, fixes, a public validation report, a documentation rebuild, completion of
this roadmap, a clean release-candidate cycle, and publication of the release. The owner's admission authorizes publishing
the release (tag, GitHub Release, images and artifacts through the existing pipeline) once every gate below passes. It does
not authorize any change to production infrastructure, and it does not rewrite shared history.

Operating rules for the run. The run is sequential and in one session, with no second agent. A result is recorded only with
evidence; a failure is a finding, never a skipped or weakened test. Active security, load, fault and destructive tests run
only against the authorized staging fleet, after a backup or snapshot, with a stated resource budget and an automatic stop
condition, and the fleet is restored to healthy after each scenario. Raw evidence stays in the untracked `.stage` directory.
Everything published (documents, reports, benchmark artifacts, screenshots, release notes, commits) uses only documentation
addresses and names (`192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`, `2001:db8::/32`, `example.com`, `example.net`,
`example.org`), and an automated privacy and secret scan covers documentation and generated reports. A finding is classified
critical, high, medium or low, fixed at its root cause with regression coverage, deployed to staging, and the affected test is
repeated. Priorities stay security, then performance, then simplicity.

| ID | Work | Acceptance |
| --- | --- | --- |
| C1 | Repository and infrastructure audit: branches, tags, every `AGENTS.md`, Compose files, migrations, workflows, deployment procedures, and a feature validation matrix built from the source for every implemented component | The matrix lists every feature with its expected behavior and the test that proves it; nothing is listed from memory of the old documentation. |
| C2 | Real staging validation of every matrix row: domain lifecycle (including nameserver hijack and duplicate-claim protection), DNS (record types, UDP and TCP, EDNS, IPv4 and IPv6, wildcard, delegation, malformed queries, no open recursion), HTTP (HTTP/1.1, HTTP/2, HTTP/3 and QUIC, methods, streaming, large bodies, compression, WebSocket, ranges, redirects, origin reuse, timeouts and failure), cache (keys, purge, isolation between domains, stampede, stale, eviction, private responses never cached), WAF and security (injection, traversal, SSRF, smuggling and desynchronization, rate limits, lists, challenges and replay, exclusions, rule order, origin logs proving a blocked request never reached the origin, no project name or internal identifier in public responses, public header prefix follows the administrator setting), edge isolation (per domain and per cell CPU, memory, connections, descriptors, disk; a noisy neighbour leaves other domains served; origin checks use their own worker), authentication and authorization (separate identities, tenant isolation, tokens, sessions, recovery, CSRF), analytics and accounting (generated requests against edge counters, Vector, ClickHouse, API, both dashboards and accounting, every difference explained; ClickHouse down leaves both panels usable without invented numbers), and observability (every Grafana panel, every scrape target, Loki from every role, alert delivery and recovery, redaction, retention, buffers, limits) | Every row records normal, invalid, boundary, permission, dependency-failure and recovery behavior with logs and metrics, or is recorded as not verified with the reason. |
| C3 | Docker socket proxy: review the pinned upstream implementation and the exact reachable endpoints, then enforce the smallest method and path allowlist the operational Vector collector needs, with no container inspection, environment, archive, export, statistics, image, secret, exec or mutation access, on an isolated internal network with no published port | Positive and negative authorization tests with disposable containers and synthetic secrets pass against the running staging configuration, not only locally. Found 2026-12-04: the stock proxy cuts every idle container log stream after 10 minutes, which Vector counts as delivery errors and which keeps `TelemetryDeliveryFailures` firing. |
| C4 | Stress, performance, stability and recovery: baselines (rates, throughput, TTFB, p50/p95/p99, errors, CPU, memory, disk, network, connections, database, queues, telemetry delay) with cache hit and miss kept apart; progressive, peak, burst, concurrent-domain, cache-heavy, origin-heavy, WAF-heavy, DNS-heavy, large-file, streaming and combined load; a sustained run that shows leaks and growth; fault injection for every service and for network, DNS, TLS and disk exhaustion; fresh install, upgrade from the latest stable release, migrations, backup and restore, and rollback | Real bottlenecks are measured and fixed without weakening security; each fault shows isolation, degradation, recovery, reconciliation and data integrity; limits that protect the fleet (per-client rate limits) are recorded as results, not worked around. |
| C5 | Findings backlog: every finding has a severity, a root cause, a fix, a regression test, a staging retest and its documentation | No confirmed defect remains open before C8. |
| C6 | Public validation report under `docs/operations/validation/`: release candidate and commit, method, sanitized topology, coverage matrix, security, performance, resource use, stress, failure, upgrade and rollback, integrity, findings and fixes, retests, limitations, reproduction steps and a verdict, with sanitized machine-readable results; every result marked passed, failed, fixed and retested, not applicable or not verified | The privacy and secret scan passes over the documentation and report, and `.stage` cannot be committed. |
| C7 | Documentation rebuilt against the implementation and the staging results: every Markdown file in the repository read and corrected (README, architecture, installation, operations, security, API, monitoring, troubleshooting, upgrade, backup and recovery, development, sizing, diagrams), duplicated and obsolete text removed, history kept apart from current behavior, documented commands executed on staging, and the root `README.md` rewritten for a reader who has never seen the project | `make docs-check` passes; a statement not verified on staging says so. |
| C8 | This roadmap reconciled: every Part A and Part B row, Phase 11 and Phase 12 inspected, never trusted by marker, classified as verified, partial, missing, superseded or externally blocked, then every remaining valid item implemented, tested, deployed to staging, validated and documented; after it, the functional, security, performance and resilience tests that the changes touch are repeated and the report is updated | An externally blocked row is named as a release blocker with its exact limitation and all independent work continues. |
| C9 | Release candidate cycle from the exact release commit: unit, feature, end-to-end, security regression and browser tests, CI, image builds, Compose and migration validation, fresh install, upgrade from the latest stable release, rollback, documentation, secret and privacy scans, dependency audits, a healthy staging fleet, and a repository with no temporary files or private artifacts | A failing or incomplete candidate is not released. |
| C10 | Release: the next version from the tags and semantic versioning, a changelog and release notes generated from the real changes, upgrade and migration instructions and verified limitations, logical commits as the repository owner, the existing review and merge process and branch protection, the tag, the GitHub Release, images and artifacts from the existing pipeline, and a check of the published notes, artifacts, image tags and CI | The release is verified after publication; production deployment is not part of it. |

Findings opened by this programme so far, 2026-12-04, from the first staging pass on release 2.2.1: scheduled health and the
administrator dashboard failed on PostgreSQL because origin test classification read a JSON path with `pluck` (fixed, see
`SystemHealth`); origin tests fail since the worker is not deployed, because an upgrade could not read the origin probe
policy (the gate was fixed and the worker still has to be reconciled); and the log stream cut described in C3.

## Staging session prompt

Give this prompt to the agent that runs on the staging servers after the owner has upgraded them to 2.2.0.

```text
You are qualifying CDNFoundry 2.2.0 on the owner's staging servers. Work on the `dev` branch of the checkout you are given.

Read first, in this order: AGENTS.md, docs/roadmap.md (Part A, Phase 11, Phase 12 and the gate rules), docs/operations/releases/v2.2.0.md,
docs/operations/production-qualification.md and docs/operations/qualification-session-2026-11-30.md. The product contract in
AGENTS.md outranks this prompt.

Rules. Staging only: never production, never real customer data, never real credentials. Use generated test credentials and
seeded test domains. Never print or commit secrets, keys, tokens or certificate material. Mask real addresses, domains and
hostnames in everything you commit; raw evidence stays in an untracked `.stage` directory. Do not delete volumes, reset
databases or run destructive refreshes. Before any step that restarts a service, record the container IDs and start times, and
state the rollback. If a step could cause an outage you cannot reverse, stop and ask the owner. Do not push, tag or release.
Commit only when the owner asks, in several small logical commits, with Conventional Commit messages, as the repository
owner, with no tool or agent attribution and no roadmap phase numbers in the messages.

First, confirm what runs: read the release version and image digests on every host, the Fleet inventory, and the migration
status of the control database and ClickHouse. If any host is not on 2.2.0, stop and report. Then check access: the Fleet CLI,
the panels, Grafana and the test domains. Ask the owner for anything missing instead of guessing.

Then execute roadmap Part A in the order A1 to A12, and Phase 11 and Phase 12 when the owner says to start them. For every item:
state the requirement, the durable state it touches, the external effects, the rollback and the bounds before you run it; run
the existing script under tests/e2e or tests/browser against staging where one exists (point it at staging with its documented
environment variables, never at production), and write a new script only for new behavior; record the release, the commit, the
image digests, the host sizes, the workload, every number and every failure. A failure is a result: record it, find the cause,
and fix only what the evidence shows, with a regression test. Never report a test you did not run as passed, and never widen a
tolerance to make a result pass.

Evidence goes in docs/operations/staging-qualification-<date>.md, masked, with one table per roadmap row (requirement,
what ran, result, limits). When an item closes, update the roadmap row with the record's link; when it fails, leave it open
with the finding. Run the formatting, PHPStan, documentation checks and the relevant tests before each commit.

Report at the end: items closed, items failed with their cause, items blocked and what they need, files changed, tests actually
executed and those left out, the migrations or operations performed, and the open owner decisions.
```

## Phase 11 and Phase 12

The two phases below are unchanged from the previous roadmap and start after Part A. Phase 11 integrates the same release, including Phase 12.

## Phase 11: Full qualification and external review

**Execution plan.** Priority: P1 release gate; reproduced unsafe failure is P0.

**Ordered stages.** 1. Reconcile every earlier gate against one release manifest. 2. Execute integrated load, IPv4/IPv6, failure, recovery and soak scenarios. 3. Obtain scoped external security review and close release-blocking findings.

**Security, resources and failure boundary.** No production/customer testing or new fleet topology just for optional features. The origin health-check container admitted in Phase 10.5 is part of the standard edge host and release manifest, not an added topology. Use existing qualification tooling; choose the smallest topology that proves actual PoP/cell failover and record coverage limits. Measure whole-host headroom, disk/network limits, recovery and rollback, not summed container throughput.

Each stage closes the shared phase gate with the phase-specific tests and
acceptance criteria. Scope not named in this phase is excluded.

**Objective.** Prove that the finished WAF works as one system on a real
multi-PoP fleet, under load and failure.

**Current state.** Staging and local performance records exist, as linked in
the starting point. They leave integrated load/failure/IPv6 gates open. No
release-matched external review was established by this audit.

**Scope.**

- A production-like staging fleet that proves independent PoP failure and
  multi-cell behavior. The original three-PoP/two-region target is used only
  when the deployed routing/failure model requires it; justify the topology
  instead of creating infrastructure for an arbitrary count.
- **Attack scenarios**: an L7 flood from 10,000 addresses and from IPv6
  rotation, credential stuffing, scanners, the evasion corpus, and a headless
  browser farm. The clean corpus runs at the same time.
- **Failure injection**: control plane down, agent down, a corrupt dataset, the
  scoring listener down, full shared memory, ClickHouse down, and a PoP lost.
  Both panels stay usable with ClickHouse down, and probe traffic stays inside
  its Phase 10.5 budget during each injection.
- **A WAF performance envelope** on the reference cell: requests per second and
  latency for each profile and feature, and the saturated resource.
- **An external review** of the challenge tokens and keys, dataset signing,
  tenant isolation, and the bypass corpus.

**Dependencies.** Phase 0, required work in Phases 1 to 10, **Phase 10.5 (mandatory, complete with every checkpoint closed)**, and Phase 12 integration. Conditional capabilities need an explicit admission or deferral decision, not a placeholder implementation.

**Acceptance criteria.**

- Every scenario has a counted expected outcome, measured detection/admission
  result and stated coverage limit. Clean-traffic false positives remain within
  the baseline-derived, ratified phase budget. No promise to stop every attack.
- Each failure matches its documented policy: retain last valid serving state
  where available, honor expiry/revocation, and fail closed when identity or
  recovery material is unavailable. Record degraded capacity and recovery time.
- The sizing guide quotes only numbers from this run.
- The external review is published with its scope, findings, and fixes.

**Verification.** The harness and scenario scripts on staging, each with a
stored record listing the release, the commit, and every result. No unexecuted
test is reported as passed.

**Completion checkpoint, 21 November 2026.**

| Implementation | Documentation | Automated/runtime | Browser |
| --- | --- | --- | --- |
| Existing runner present; full release gate open | Historical records retained; current release record open | Integrated fleet/failure/external review open | Release-matched suite required |

The [30 November qualification session](operations/qualification-session-2026-11-30.md)
records recovery verification, executed tests, failures, and open gates separately.

---

## Phase 12: Request and response rules

**Execution plan.** Priority: P1 to close admitted work; implementation present.

**Ordered stages.** 1. Reconcile the existing four increment records and migrations. 2. Close complete browser, visual and accessibility qualification. 3. Integrate WAF ordering, cache-key/purge, invalid-candidate and rollback evidence on the release.

**Security, resources and failure boundary.** No second engine or repeated table/migration creation. Preserve current bounds and the recorded 50-rules-per-type benchmark comparison. Original visitor and rewritten origin targets must remain unambiguous; blocked/challenged requests cannot be transformed into an allow. Invalid state retains the active generation.

Each stage closes the shared phase gate with the phase-specific tests and
acceptance criteria. Scope not named in this phase is excluded.

**Admission.** The owner admitted this phase on 2026-11-21 independently of
the other WAF phases. Its four increments are now implemented with the
[qualification record](operations/request-rules-qualification-2026-11-21.md).
Close the outstanding browser gate and integrate security/cache regression
evidence; do not restart its migrations or implementation.

**Objective.** Let a domain redirect, rewrite, change headers, and set cache
behavior per request, with the same typed conditions as custom rules, decided
in the cell from the signed snapshot.

**Historical starting point before implementation.** A domain had typed custom rules (block, challenge, log,
allow, skip managed rules) and up to 16 cache path rules that match a path
prefix or suffix and either bypassed the cache or set an edge TTL. The only
redirect was the HTTPS redirect. Nothing rewrote the URL sent to the origin.
Request and response headers could not be set or removed per domain.

**Scope.** One **Rules** tab on the domain page, next to Firewall rules, with one
section per rule type. Every rule has a name, an on/off switch, a priority, and
up to five conditions from the custom-rule condition builder. Only fields that
are known before any detection runs are offered: hostname, path, query string,
method, country, continent, ASN, client IP, user agent, referer, header, cookie,
file extension, and TLS version. Score and detection fields are not offered, so
a rule never makes a request pay for scoring.

1. **Redirect rules.** The cell answers with a redirect and the request never
   reaches the origin. The target is a fixed URL, the same path on another
   host the rule names, or the path with one prefix replaced by another, with
   the query string kept or dropped. The status is 301, 302, 307, or 308. The
   first matching rule wins.
2. **URL rewrite rules.** The path and query string sent to the origin change.
   The visitor's URL does not. The path is set to a fixed value or has a prefix
   replaced. The query string is kept, dropped, or set to a fixed value. The
   first matching rule wins.
3. **Header rules.** Set or remove request headers sent to the origin, and set
   or remove response headers sent to the visitor. Every matching rule applies,
   in priority order. Response headers are applied on cache hits too.
4. **Cache rules.** Bypass the cache, or set the edge TTL, the browser TTL, and
   whether origin cache headers are respected. The first matching rule wins.
   Cache rules replace the cache path rules: each stored path rule becomes a
   cache rule with a `starts with` or `ends with` path condition, through an
   expand and contract migration.

**Presets.** Each type offers presets for common needs. A preset asks for a few
values, writes ordinary rules marked with the preset's name, and replaces its
earlier rules when it is saved again. A preset rule edited by hand becomes an
ordinary rule, as custom-rule presets do today.

- Redirects: www to the apex domain, the apex domain to www, and moving a path
  prefix to a new prefix.
- URL rewrites: removing a path prefix before the origin, and adding one.
- Headers: security response headers (`Strict-Transport-Security`,
  `X-Content-Type-Options`, `Referrer-Policy`, `X-Frame-Options`,
  `Permissions-Policy`), removing origin identity headers (`Server`,
  `X-Powered-By`), and allowing cross-origin use of static files.
- Cache: caching static files by extension for a chosen time, bypassing the
  cache for admin and sign-in paths, and bypassing it when a session cookie is
  present.

**Bounds.** At most 50 rules of each type per domain, five conditions per rule,
ten header operations per rule, and 50 header operations applied per request.
Redirect targets and rewritten paths are at most 2,048 bytes. Header names are
tokens of at most 64 bytes and values are at most 1,024 bytes, with no control
characters. Values are fixed text only: there is no regex, no capture groups,
and no expression language.

**Protected behavior.**

- Rules run after the security stages (custom rules, rate limits, the managed
  WAF, challenges, and the built-in limits), so a redirect or rewrite never lets
  a request skip them. Custom rules and the WAF match the visitor's URL.
- The cache key and URL purge stay on the visitor's URL. Two URLs that rewrite
  to the same origin path are cached separately, and purging the visitor's URL
  removes what the visitor sees. A cache rule's outcome is part of the cache
  policy hash, as a path rule's outcome is today.
- A header rule cannot set or remove `Host`, `Content-Length`,
  `Transfer-Encoding`, `Connection` and the other hop-by-hop headers,
  `Forwarded`, `X-Forwarded-*`, `X-CDN-*`, `X-CDNF-*`, or the headers that
  carry the challenge, security, and diagnostic decisions. A request header
  rule does not change the cache key, and the documentation says so.
- A rewritten path is normalized and must start with `/`. A path that leaves
  the root after normalization (`..`) is refused when the rule is saved and
  again in the cell. The origin's address and Host header never change.
- A redirect target is `http` or `https` with a valid hostname, or a path. A
  rule whose fixed target is the URL it matches is refused when it is saved.
  Response body rewriting stays out of scope.

**Technical direction.** One `request_rules` table holds every type: the domain,
the type, the name, the priority, the switch, the typed conditions, the typed
action, the preset, and a fingerprint. Database constraints check the type, the
priority, and the unique fingerprint. Controllers, form requests, and policies follow the
custom-rule endpoints, with cursor pagination, `Idempotency-Key`, and a `202`
operation for every change. Each change raises the domain revision and is
compiled into the signed snapshot as ordered lists per type. The cell evaluates
them in its access phase with the custom-rule condition matcher, after the
security stages and before the cache key. Response header operations run in the
header filter. Cells ship the evaluator before the control plane sends the new
snapshot field, and a snapshot without the field means no rules. The access log
records the matched rule of each type, so Analytics and Logs can show which
rule acted.

**Dependencies.** No implementation dependency on earlier WAF phases; current
release completion still requires Phase 0 and Phase 11 integration.

**Acceptance criteria.**

- Each type behaves as described on a real cell over IPv4 and IPv6, including
  a cache hit for response headers and a purge of a rewritten URL.
- A blocked or challenged request is never redirected or rewritten.
- A refused rule (a protected header, a looping target, a path outside the
  root, a value over its bound) is refused by the API and the panel with a
  stable error code, and an invalid snapshot never replaces the active one.
- Every stored cache path rule is served the same way after the migration, as
  shown by the cache headers of the same requests before and after.
- The edge cell benchmark in `tests/e2e/edge_cell_benchmark.py`, with 50 rules
  of each type and none matching, costs at most 5% more CPU per cached request
  than with no rules. The measured numbers are recorded in this phase.

**Verification.** Feature tests for each type: the happy path, permissions
(administrator, assigned user, other user), validation of every bound,
idempotency, reorder, and rollback to the previous revision. Contract tests for
the snapshot shape. `tests/e2e/request_rules.py` on real cells. Browser tests
for the Rules tab with visual snapshots and accessibility checks, run with the
antislop and `cdnf-ui-design` delivery gates. The domain-panel guide and the
API reference describe every type and its bounds.

**Completion checkpoint, 21 November 2026.**

| Implementation | Documentation | Automated/runtime | Browser |
| --- | --- | --- | --- |
| Four increments present; preserve migrations | Reference and qualification record present | Historical IPv4/IPv6/runtime/performance passes; integration open | Pending complete suite/visual/axe evidence; current checkpoint does not pass |

The [30 November staging measurement](operations/qualification-session-2026-11-30.md#rule-cpu-measurement-on-staging)
passed the 50-rules-per-type CPU comparison on the spare. Release integration
and the complete browser gate remain open.

---

## Capability decisions and prerequisites

These are capability-fit decisions, not a replacement feature checklist.
**P0** means a demonstrated or exposure-specific production blocker; **P1**
means essential reliability or measured high-value work; **P2** means a useful
conditional capability; **P3** means optional work that can wait. A candidate
row does not authorize implementation, a new dependency or a new service.
Existing commitments above remain visible; optional stages need an explicit
admission/deferral decision before dependent work begins.

| Capability / status | Value and actual behavior | Priority, cost, decision and proof |
| --- | --- | --- |
| Domain overview and administration / Partial qualification | Claims, delegation, assigned users and both panels already manage desired state. | P1: preserve lifecycle/permission paths; Stage 0A proves competing parent/child claims, revocation, deletion and idempotency. No registrar, new hierarchy or dashboard. |
| Authoritative/secondary DNS and DNS analytics / Partial qualification | Hidden primary plus TSIG/catalog secondaries and dnstap/ClickHouse already provide serving/replication/visibility. | P1: finish Stage 0B negative-answer, transfer/expiry, serial, dual-stack and loss/rcode evidence. External multi-provider secondary imports are deferred: conflicting state ownership adds little immediate value. |
| DNSSEC / Missing lifecycle | Authenticating signed answers requires both signing and a valid parent DS chain; it does not encrypt DNS. | P1 feasibility, P2 conditional implementation: first evaluate key ownership/escrow, Geo-DNS and signed transfers; then, if admitted, revisioned signing/DS workflow; finally real validating-resolver tests for rotation, expiry, stale DS, restore, TCP and larger responses. No hand-managed runtime-only keys. Defer if recovery cannot preserve trust without new infrastructure. |
| Secure origin modes / Partial | Server verification authenticates the origin; current HTTP/unverified TLS remain explicit modes. | P1: qualify current semantics and review defaults/custom trust with a migration/rollback plan. Measure handshake/reuse cost with the same trust policy. Never improve latency by disabling certificate or destination checks. Phase 10.5 Stage H sets the creation default to off at the owner's request; stored explicit values are preserved and the limit is documented. |
| Origin client authentication / Missing | A client certificate lets an origin verify the requesting CDN identity; the origin must enforce it to prevent direct bypass. | P2 conditional: first define per-tenant key scope and origin enforcement; then reuse encrypted storage and assigned signed delivery; finally qualify overlap rotation, revoke/expiry, cross-tenant refusal, backup origins and handshake cost. No shared cross-tenant credential or new CA service. Server verification remains required. |
| WAF, custom/managed rules and account protection / Partial | Signature scores, typed policy and basic schema/password/prompt heuristics exist. They do not establish calibrated bot/attack probabilities. | P1: finish Phases 1 to 4/6 and bounded schema checks; P2 conditional JWT. Corpus accuracy, body coverage, memory and failure behavior precede new detections. Keep response scanning limitations explicit. |
| API identity gateway / Missing, Not needed | Management-panel authentication is separate from authenticating applications proxied through the CDN. | Reject a new identity gateway: sessions, callbacks, upstream identity availability and protocol bypass are a separate product. Retain application/origin authentication and policy-based management. |
| Bot signals and AI crawler control / Partial policy building blocks | Typed UA matching exists; real crawler identity requires maintained, verified datasets. robots.txt is advisory, not proof of identity. | P2 conditional after Phases 4/5/7: first establish provenance/freshness; then reuse typed crawler policy and existing analytics; finally qualify spoofed claims, stale ranges, clean crawlers and rollback. Fingerprint/heuristic scoring waits for measured false-positive and operating value. No separate crawler service, monetization or external request-path check. |
| Agent readiness and Markdown responses / Missing, Not needed | Readiness guidance concerns origin content; negotiated HTML conversion changes response bytes, validators and cache variants. | P3: documentation guidance only if requested. Reject runtime HTML-to-Markdown conversion and automatic page rewriting: untrusted parsing and variant costs are unjustified. Origins can serve negotiated content. |
| Cache diagnostics / Partial | HIT/MISS/BYPASS, typed cache policy and purge exist; redacted reasons would make incorrect admission or TTLs easier to diagnose. | P1 correctness, P2 diagnostics through Phases 0B/10: first qualify variants/internal-header trust; then expose bounded no-store/bypass/purge reason metadata; finally test auth/cookies/Vary/rewrite and cross-tenant redaction through runtime/API/UI. Reuse current log line; budget bytes and cardinality. |
| Tiered caching / Missing | An upper cache tier can reduce origin fetches after lower-tier misses. | Defer P3 until measured origin amplification remains costly after current locking/admission. Feasibility must count extra latency, inter-PoP traffic, purge consistency and upper-tier outage. No extra serving dependency without evidence of net value. |
| Persistent object-store cache / Missing, Not needed | An object-store cache adds a further freshness/revalidation/retention layer. | Reject now: new credentials, consistency, egress and recovery obligations. The backup object store does not become a serving cache. |
| HTTP/2, WebSockets and compression / Partial qualification | Existing listeners, origin options and Gzip/Brotli support need streaming/variant and resource evidence. | P1: measure connection reuse, handshake and compression CPU/bytes before tuning. Qualify ETag/Vary/Range/Content-Length and sensitive responses. No new codecs, minification or response-body transformations without benefit. |
| HTTP/3 and gRPC / Missing qualified edge paths | QUIC changes client transport; gRPC requires upstream HTTP/2 and stream/trailer semantics, not merely an HTTP/2 listener. | Defer P3 HTTP/3 and P2 demand-gated gRPC. TCP gateway routing does not automatically support UDP; stream-body WAF limits must be explicit. Admission needs identity/SSRF/resource/timeout design and real dual-stack long-stream/failure tests, not a protocol toggle. |
| Redirect/rewrite/header/cache rules / Partial qualification | Phase 12 already implements bounded typed mutations after security, with protected origin/Host semantics. | P1: close its browser and release gates. No second engine, arbitrary origin override, custom regex or rule language. Measure worst-case misses and rule cardinality without dropping security order. |
| Rule simulation / Partial preview | Validation preview is not execution simulation; historical estimates are only as complete as stored fields. | P2 conditional after Phase 4: first specify unknown fields and trace scope; then reuse one matcher with bounded synthetic input; finally prove trace/runtime agreement. No origin probe from arbitrary simulated input, secret replay or duplicate evaluator. |
| Custom errors / Built-in responses; customer templates missing | A small status-preserving response can improve incident usability without general response rewriting. | Defer P3 until demanded. Bound template bytes, allow no script or remote fetch, preserve status/Retry-After and private/no-store, and prove no shared cached error leaks. Reuse current response handling; no template runtime. |
| Origin failover, health and steering / Partial qualification | Validated primary/backup, hysteresis, hold-down/failback, pool endpoints and Geo-DNS already exist. | P1: qualify active/passive disagreement, both-down, DNS TTL lag, unsafe/partial retries, IPv4/IPv6 and recovery. No arbitrary origin pool, smart-routing service or affinity before existing behavior is proved. Phase 10.5 Stages F and G correct the health states and bound active probing by a budget. |
| Programmable edge routes / Missing, Not needed | Customer code would execute before origin requests; typed rules already address bounded transformations. | Reject code execution, scripts and plugin runtimes: tenant sandboxing, CPU accounting, outbound policy and language lifecycle create a new platform. |
| Log export and live diagnostics / Export present; live stream missing | Existing gzip HTTPS/S3 export has cursor-after-acceptance, retry and retention-gap semantics. Existing ClickHouse logs can support bounded polling. | P1 export/freshness/loss proof through Phases 0B/10; P2 conditional polling before streaming. Bound sessions, queries, retention and redaction; show sampling/drops/lag. No synchronous subscriber or new streaming service, and no exactly-once delivery claim. |
| DDoS and network controls / Partial local protection | Gateway/cell connection, request and incident controls are bounded local defenses; a saturated uplink is outside their capacity. | P1 failure/capacity truth. Reject volumetric-scrubbing claims, new BGP control and machine-learned scoring. Keep the existing Simple Anycast contract; no architecture expansion beyond what the measured capacity supports. |
| Email DNS versus mail forwarding / DNS records present; forwarding missing, Not needed | MX/TXT can describe mail policy; routing/catch-all would receive and deliver messages to verified destinations. | Reject forwarding/catch-all: SMTP queues, abuse, loops, retries and forwarding authentication are a new operational plane. Retain email DNS; bounded SPF/DKIM/DMARC diagnostics only when requested, with no automatic policy rewrites. |
| Image optimization / Byte caching present; transformations missing, Not needed | Decode/resize/transcode creates expensive derived variants. | Reject in this roadmap: decoder vulnerabilities, bombs, source-fetch SSRF and variant explosion lack a demonstrated need. Cache origin-produced variants. |

### Engineering references

Official primary references consulted for the retained engineering decisions:

- [HTTP caching semantics](https://www.rfc-editor.org/rfc/rfc9111.html) for shared
  cache admission, authorization, variants and revalidation; this motivates the
  cache isolation matrix rather than maximizing hit ratio.
- [NGINX proxy module](https://nginx.org/en/docs/http/ngx_http_proxy_module.html)
  for cache locking/revalidation, temporary storage and upstream TLS settings.
  Runtime safety depends on the actual Lua/filter configuration as well.
- [PowerDNS DNSSEC](https://docs.powerdns.com/authoritative/dnssec/index.html)
  and [zone metadata](https://docs.powerdns.com/authoritative/domainmetadata.html)
  for signing/transfer design; backend capability is not a completed key/DS
  lifecycle in CDNFoundry.
- [CRS anomaly scoring](https://coreruleset.org/docs/2-how-crs-works/2-1-anomaly_scoring/)
  for the distinction between detection points and the eventual threshold
  decision. A numeric transformation is not a calibrated probability.
- [TLS 1.3](https://www.rfc-editor.org/rfc/rfc8446.html) for authenticated
  connections and certificate lifecycle reasoning. Client authentication and
  server verification address different directions of trust.

These describe behavior, not a comparative benchmark or proof of this runtime.
No new library or infrastructure requirement follows from a reference.

## Completion

The roadmap is complete when:

- Phase 10.5, Phase 11 and Phase 12 have passed their gates on the same release, and every admitted optional stage with
  them. Deferred candidates are recorded as out of scope, never as implemented or passed.
- Each retained capability has scoped, release-matched verification or an explicit documented limitation. A limitation
  cannot waive an unresolved security, serving, recovery or current UI checkpoint.
- The harness runs in qualification for every release. A release that worsens a recorded false positive rate, detection
  rate, or latency beyond its tolerance fails.
- Every security decision a cell makes can be traced to its rule, signal, or dataset version in the analytics.

## Out of scope unless the owner admits it

Volumetric scrubbing and BGP control (the edge cannot absorb a saturated uplink), machine-learned attack or bot scoring,
third-party CAPTCHA or any outside verification on the request path, synchronous calls between cells or PoPs, custom regex
or an expression language in rules, full CRS response inspection and response body rewriting, customer-uploaded `SecRule`
content, Kubernetes, microservices, Kafka, and a second dashboard or backend. Invoice-grade billing (see
[counter-backed usage](guides/analytics.md#two-measurements-of-one-hour)), including the split of an hour at an ownership
change, is not admitted.
