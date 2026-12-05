---
title: Findings backlog
description: Every finding of the release validation programme with its severity, root cause, fix, regression test and retest state.
---

# Findings backlog

Severity is critical, high, medium or low. **Retest** says where the fix was checked: *local* is a disposable stack or the real
cell image in a container; *staging* needs a release candidate on the staging fleet, which does not exist yet, so no fix below
has a staging retest. Addresses and names are masked.

| # | Finding | Severity | Root cause | Fix | Regression test | Retest |
| --- | --- | --- | --- | --- | --- | --- |
| 1 | Administrator telemetry page answered 500 | high | Inline `@php(...)` and `@if ($x = ...)` in the log rows were a Blade syntax error | Plain `@php` blocks | `OpsDashboardTest`, `analytics-security.spec.ts` | Local, passed |
| 2 | A log panel returned 5.25 MB | medium | Loki log queries had no line limit | `maxLines: 200` on log queries | `panel-values.spec.ts` byte budget | Local, passed |
| 3 | Per-client limiter refusals were not recorded | medium | The limiter answered before the domain was resolved | Domain resolved first; refusal recorded as a mitigation | `limiter_refusals_recorded.py` | Local, passed; staging open |
| 4 | Maximum request duration not enforced | medium | The limit was stored, never applied | `408 request_duration_exceeded` | `request_duration_enforced.py` | Local, passed; staging open |
| 5 | `request_duration_exceeded` missing from the reasons contract | medium | The reason was added to the cell, not to the shared contract | Added to `security-event-reasons.json` | `test_security_event_reasons.py`, `test_metrics_contract.py` | Local, passed |
| 6 | `429 client_temporarily_blocked` had no `Retry-After` | low | The containment path set no wait time | Seconds left on the block | `client_containment.py` | Local, passed on a rebuilt cell image; staging open |
| 7 | `TelemetryEventsRejected` fired on known line shapes | medium | Shape drops and forged-line drops shared one component the alert reads | `framed_edge_syslog` for shapes; `decoded_edge_syslog` for proofs | Vector unit tests, `TelemetryRejectionAlertTest` | Local, passed; staging open |
| 8 | Docker socket proxy on staging returns container inspection | high | Staging runs the stock proxy from release 2.2.2 | The checkout carries the GET-only allowlist | `docker_socket_proxy.py` | Local, passed (8 of 8 allowed, 35 of 35 refused); staging open |
| 9 | Origin probe events counted as traffic in the analytics rollup | low | 2.2.2 stored them in the request event table | Routed to their own table in the checkout | Vector test `origin_probes_do_not_enter_traffic_counters` | Local, passed; staging open |
| 10 | Pending and running operations kept without limit | medium | No stale rule | Stale after 3 days, failed rows pruned after 14 days | `SecurityEventRetentionTest` | Local, passed (SQLite only) |
| 11 | Six commands have no test naming them (the two API route groups gained tests) | low | Coverage gap, see the [feature matrix](feature-matrix.md) | Open | Open | Open |
| 12 | Security events for a domain are mostly repeated identical platform blocks | low | One client repeating a refused method fills the table with identical rows | Open, an owner choice between grouping repeats and showing more columns | Open | Open |
| 13 | Country, network and client address empty on requests refused early | low | The client and its geography were resolved after the method, size and quarantine refusals, so those events carried country ZZ and no address (all 81 `invalid_method` rows of one staging domain) | Resolved before the first refusal in the cell's access phase | `edge_security.py` (fails on the old runtime, passes on the new) | Local, passed; staging open |
| 14 | PostgreSQL stores 32 MB for 6 DNS record rows | low | Dead tuples under the autovacuum threshold hold TOAST and index space | Observation at a 128 MB database; no change | Not applicable | Not applicable |
| 15 | The custom rules drill raised a TypeError | low | The solver gained a difficulty argument and the drill was not updated | The drill reads the difficulty from the seed | `custom_rules.py` | Local, passed |
| 16 | The limiter refusal drill failed one run in four | low | A fixed two second wait for a buffered log | Waits for every flood line, up to 20 seconds | `limiter_refusals_recorded.py` | Local, passed 5 of 5 after the change; one in four before, so the cause is likely but not proven |

No confirmed critical finding is open. Findings 11 and 12 are open and low. Findings 3, 4, 6 to 9 and 13 are fixed in the checkout
and unconfirmed on staging.
