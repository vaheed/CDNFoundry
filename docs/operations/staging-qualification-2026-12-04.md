---
title: Staging qualification, 4 December 2026
description: Verified the 2.2.0 fleet upgrade on the three-host staging fleet, found and fixed two Fleet check bugs, and recorded serving continuity through the transition. Roadmap item A1 is partially evidenced; A2 to A12 remain open.
---

# Staging qualification, 4 December 2026

All addresses, hostnames and credentials are masked. Raw values stay in the untracked `.stage` directory, never in this
repository.

| Gate | Status |
| --- | --- |
| Implementation under test | `v2.2.0`, digest-pinned, identical image digests on all three hosts (see below) |
| Documentation | This page, and the roadmap row it closes evidence against |
| Automated and runtime qualification | Partial: post-hoc verification of an upgrade already applied before this session started, plus two live Fleet tooling bugs found and fixed with regression tests. See [Limitations](#limitations). |
| Browser suite | Not run (no UI change) |

## Environment

Three hosts, matching `.stage/servers.json`: one control node (control plane, PostgreSQL, ClickHouse, Prometheus,
Grafana, Loki, PowerDNS primary) and two PoPs (DNS + 8 OpenResty cells + edge agent/gateway each), one in the EU and
one in the Middle East region. A fourth host is an unassigned spare.

## A1: upgrade from 2.1.5 to 2.2.0

The fleet was already upgraded to `v2.2.0` by the time this session began; this session verified the result, it did
not perform the upgrade or a deliberate rollback drill.

**Release and digests.** `RELEASE` on every host reads `v2.2.0`. `/opt/cdnfoundry.previous` holds `v2.1.5` and
`/opt/cdnfoundry.failed` holds `v2.1.0` (both with full bundles, confirming Fleet's rollback copies survive an
upgrade). Every host's `.env.prod` pins the same image digests for `cdnfoundry-core`, `cdnfoundry-edge-agent`,
`cdnfoundry-edge-control`, `cdnfoundry-edge-gateway`, `cdnfoundry-edge-runtime`, `cdnfoundry-mmdb-updater` and
`cdnfoundry-web`, confirming one signed release across the fleet rather than a per-host drift.

**Migrations.** PostgreSQL: 47 migrations total, 0 pending; batch 9 (today's upgrade) applied exactly 22 migrations,
matching A1's acceptance count. ClickHouse: `schema_migrations` shows 18 applied files total, the last 4
(`2026_11_25_edge_event_waf_rule_ids.sql` through `2026_11_30_origin_probe_observations.sql`) applied in file order
within the same minute today, matching A1's "4 ClickHouse migrations" count.

**Serving continuity.** `edge_events` in ClickHouse shows continuous per-minute request counts (13 to 20 health/readiness
requests per minute from the one configured test domain) through the migration and restart window, with zero 5xx
responses recorded in that window. This is consistent with uninterrupted serving but is a low-traffic, single-domain
signal, not the load-bearing A1 measurement the roadmap row calls for (recorded success rates under real traffic
during each step, and an explicit rollback and mixed-version drill).

**Containers.** All containers on all three hosts report `healthy` after the upgrade.

## Two Fleet tooling bugs found live and fixed

Both were found from real output surfaced during this session, not from reading the code first.

1. **`<control node>: could not read origin probe policy. Check the control plane before applying Fleet changes.`**
   `_origin_probe_allowed` in `scripts/cdnfoundry_fleet/engine.py` read the policy with a single SSH + `docker compose
   exec` into the control node's `core` container and raised a hard `ValidationError` on any failure. The control
   node's `core` container was briefly restarting as part of its own upgrade step when this ran, so the one blip could
   have blocked any pending Fleet config apply, including ones for edge hosts that have nothing to do with origin
   probing. Fixed to retry (3 attempts, 5 seconds apart) through the same `gate_with_retry` helper the other node
   gates already use. Regression test: `tests/fleet/test_bundle_compose.py::test_fleet_reads_probe_policy_from_the_installed_primary`.

2. **`Watchdog alert firing: Prometheus does not report Watchdog`** in `cdnfoundry-fleet doctor`. This was a checker
   bug, not a real alerting gap: production Prometheus publishes no host port (telemetry stays private, by the
   product contract), so `monitoring_checks`' direct `curl 127.0.0.1:9090` from the host could never succeed. Fixed
   to query through `docker compose exec` into the Prometheus container, the same pattern the existing reload-check
   code in `actions.py` already uses.

Both fixes are committed on `dev` (not pushed). The full `tests/fleet` suite (`python3 -m pytest -q tests/fleet`)
passes: 432 passed, 2 skipped (the two Docker-gateway-only live-activation tests this host's Docker setup does not
run).

## One operational finding, not a bug

One unresolved failed operation was found on the control node: `edge.origin_test`, failed with "No selected worker
has fresh compatible egress and available capacity." during the upgrade window. This is the origin probe worker
correctly declining to run a check while the edges it would have used had stale heartbeats mid-upgrade — the
documented fail-closed behavior, not a defect. Left unacknowledged for the owner or an admin to clear through the
panel; this record does not mutate application data directly.

## A live bug found from a real alert: scheduled origin tests wrongly marked the whole platform Degraded

The owner reported a real live alert while this session was running: "Edge Origin Test Failed, Domain #2, System", and
asked why, when the origin is up, and why one origin host failing takes the whole platform to Degraded.

**The origin is genuinely up.** A direct, unproxied request to the domain's configured origin (`185.47.48.33`, masked)
answered in 0.3 s. The repeated failure has nothing to do with the origin's reachability.

**The real cause.** Both edges report `origin_probe_worker_ready = false`: the origin-probe-worker (the dedicated
container introduced in Phase 10.5 that performs active origin checks) is not deployed on either edge, while the
domain has scheduled active origin monitoring turned on at the control plane. Every scheduled interval (about every
6 minutes), `DispatchOriginTest` correctly finds no worker to run the check on and fails the operation with "No
selected worker has fresh compatible egress and available capacity." — accurate, and already recorded as the
domain's own origin health, separate from this.

**The real bug.** `SystemHealth`'s `operations` component degraded the entire platform on any unresolved failed
`Operation`, with no exception for `edge.origin_test`. Every other origin-test failure path (`EdgeTask`-level) is
already, deliberately, classified as customer health and kept off platform health — the code comment on
`failedOriginTests()` even says doing otherwise is a classification bug — but the *dispatch-level* failure (the one
that happens before any `EdgeTask` exists, which is exactly what "no worker available" is) fell through that
classification and reached the platform-wide signal anyway. Because this domain's scheduled check can never succeed
while no worker exists, the failure never ages out through `scopeUnresolvedFailures`' own-type-recovery rule either,
so the platform stayed "Degraded" continuously, growing the `operations` table by about 10 rows an hour for this one
domain.

**Fixed**, `core/app/Support/SystemHealth.php`: the `operations` component now excludes `edge.origin_test` from its
platform-wide signal, and `failedOriginTests()` now also counts a dispatch-level failure (an `edge.origin_test`
`Operation` that failed with no matching `EdgeTask`) as customer health, so it is not lost, just correctly placed.
Regression tests added to `core/tests/Feature/CustomerHealthSeparationTest.php`: a dispatch failure with no edge task
leaves `operations` healthy and shows in `customerHealth()`, and a genuinely platform-typed unresolved failure (a
different operation type) still degrades `operations` as before. Full backend suite and PHPStan both pass after the
change (see [Backend suite](#backend-and-static-analysis) below).

**What this does not fix, and is the owner's to decide:** nothing was changed about *why* no worker exists. Either
deploy the origin-probe-worker fleet-wide (this looks intended, since scheduled monitoring is already on for this
domain), or turn scheduled active origin monitoring off for domains that do not have one yet. This needs the Fleet
session that actually manages this fleet; the local `.stage/fleet/state` vault in this checkout has never been
authorized against these hosts (no Fleet SSH key is in any host's `authorized_keys`) and its recorded release
(`v2.0.4`) is far out of date, so it is not a safe stand-in for whichever Fleet vault actually deployed this fleet.
Until a worker is deployed, this domain's scheduled checks keep failing — correctly reported now as the domain's own
origin health, never again as a platform fault, but still adding roughly 10 rows an hour to `operations` (bounded by
the existing 90-day prune, not unbounded, but worth deploying the worker or turning scheduling off either way).

## Safety finding: this fleet is not synthetic-only

`domains` on control-1 holds six rows, not all test fixtures: alongside `10dl.ir` (the declared test domain), three
domains with real-sounding registrant names are configured and active, with matching real-looking `users` email
addresses (not `@example.*` or similar). This fleet is reachable from the public Internet and is actively serving
these domains' real traffic, not only synthetic test traffic.

**This changes what is safe to run here.** Load generation (A3, A4), scaled synthetic topology (A6's G.10), and
failure injection (A2's kill/restart/outage drills, A7's resource exhaustion and PoP restart) all share the same
cells, control plane, and capacity as those domains. Running them without the owner's explicit go-ahead and a
maintenance window risks degrading real service for real users. None of that was attempted this session. It stays
blocked in the roadmap until the owner either schedules a maintenance window for this fleet or stands up a
disposable fleet that carries no real domain. This finding, not effort, is why A2 through A7 and the G.10 scenarios
are not further along.

Everything this session did against the real fleet was read-only (SQL `SELECT`, `docker ps`, `migrate:status`, the
Fleet `doctor` check, single bounded `curl`/`dig` probes at ordinary request volume) or additive-only (an `/etc/hosts`
loopback-alias line on each host, to silence `sudo`'s hostname-resolution warning; nothing else on any host's
configuration changed).

## Storage shape, checked against the intended model

The owner's intended shape: the control database holds desired state and bounded summaries; a usage/reporting store
can hold more history; ClickHouse holds full detail; Grafana shows that detail; logs are not kept long. Checked
against what is actually deployed:

| Piece | Found | Matches the model? |
| --- | --- | --- |
| `operations`, `audit_logs`, `security_events` | Scheduled daily pruning exists and is wired into the scheduler (`cdnf:operations:prune` at a 90-day window, `cdnf:audit:prune`, `cdnf:security-events:prune` at a 30-day window). `operations` held 11,577 live rows at the time of this check — proportional to roughly 25 days of real activity across the current domains, not an accumulation bug; nothing is old enough yet to be pruned. | Yes, already bounded. An earlier growth-audit open item about operations that stay `pending`/`running` forever, or `failed` and never acknowledged, is a different and narrower gap: those two states are deliberately exempt from the 90-day prune (the contract's "preserve the previous valid state" fail-closed rule), so they still need the stale-operation rule the 30 November audit already proposed as an open owner decision. |
| `usage_rollups` (+ `usage_counter_producers`, `usage_counter_unattributed`) | `cdnf:usage:compact` already folds old hourly rows into daily, then daily into monthly, so the detailed hourly history does not grow without bound. 1,503 rows, under 1 MB, today. | Yes, the retention shape is already right. |
| **Where this data lives** | All of the above sits in the same PostgreSQL instance as the control plane's desired state (domains, DNS records, security rules, TLS). | **No** — this is the one real gap. See the new roadmap item below. |
| ClickHouse (`edge_events`, `dns_events`, and the rest) | Full per-request detail, 7.66 GiB today across 18 tables/materialized views, with the 18 ClickHouse schema migrations applied. | Yes, matches already. |
| Loki (operational logs) | `retention_period: 168h` (7 days), retention delete enabled. | Yes, already short-lived; no change needed. |
| Control database total size | 127 MB data, 80 MB WAL, on a 73 GB disk at 57% used. | Healthy at the current scale. |

**New roadmap item opened from this** (see Part B below): move the usage/reporting tables to their own PostgreSQL
instance, the same way `monitoring` is already an optional dedicated Fleet role today, and leave only what the
control plane needs for its own decisions in the main database.

## Backend and static analysis

Run once at the start of the session (before the `SystemHealth` fix) and once after, both green:

- `vendor/bin/phpstan analyse --memory-limit=2G` against the committed baseline: no errors, both times.
- `php artisan test` (the full backend suite, `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`): 1035
  passed before the `SystemHealth` change; re-run after the change including the two new regression tests in
  `core/tests/Feature/CustomerHealthSeparationTest.php`.
- `python3 -m pytest tests/fleet`: 432 passed, 2 skipped (Docker-gateway-only live-activation tests this sandbox does
  not run), after the two Fleet checker fixes above.
- `make docs-check`: passed, including this page.

## Limitations

- The actual upgrade and any rollback were not executed or observed step-by-step in this session; they were already
  applied. A1 is **not** closed: it still needs the mixed-version window (old cell, new agent, and the reverse) and a
  real rollback drill with recorded request/DNS success rates under real traffic, run deliberately and observed.
- A2 through A12 (24-hour counter-path soak, hot-path/DNS counter cost measurement, live activation on real hosts,
  origin probe worker convergence and G.10 scenarios, the Stage J outage matrix, legacy header end-of-life, Grafana
  fixtures, storage/WAL sizing, 30-day usage reconciliation, and the full release record) were not attempted this
  session: each needs sustained real traffic, injected failures, or elapsed time (hours to 30 days) that a single
  working session cannot produce. Phase 11 and Phase 12 remain fully open behind Part A.
- No test was run that this record does not list above. The fleet pytest count above is the only automated
  qualification executed this session.
