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
