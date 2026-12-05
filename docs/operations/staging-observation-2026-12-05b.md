---
title: Staging observation, read-only, 5 December 2026 (evening)
description: What a read-only look at the three-host staging fleet on release 2.2.2 showed about the Docker socket proxy, usage reconciliation and storage, and why the rows that need new code could not run.
---

# Staging observation, read-only, 5 December 2026 (evening)

Addresses, hostnames and credentials are masked; raw output stays in the untracked `.stage` directory. The fleet is the
three-host staging fleet (one control node, two PoPs) on release 2.2.2. Nothing was restarted, changed or deployed in this
pass: every command was a read. Domain numbers are database ids.

| Gate | Status |
| --- | --- |
| Implementation | Not applicable: no platform behavior changed by this pass. |
| Documentation | This page and the roadmap rows it touches. |
| Automated and runtime qualification | Reads only. The local drill `tests/e2e/docker_socket_proxy.py` was re-run and passed (8 of 8 allowed, 35 of 35 refused). |
| Browser suite | Not applicable here. |

## Why the new-code rows did not run

Fleet deploys only digest-pinned release manifests whose images come from the public registry by tag. The dedicated usage
database, `configure-database` and the guided control database move exist only in the checkout and in no published image, so
rows B1, B4, the staging move of the control database, and the upgrade and rollback rows of C4 cannot run until the owner
publishes a release candidate. Fleet's own SSH key is also not accepted on the three hosts, so the Fleet CLI cannot act on them.
These rows stay open and are named as external blockers.

## C3: the Docker socket proxy on the running staging stack (finding, open until deployed)

The staging proxy is the stock upstream image with the coarse `CONTAINERS`, `EVENTS`, `PING` and `VERSION` switches on, on an
internal network with no published port. From the log collector container, which sits on that network, one request per
endpoint returned:

| Request | Staging (2.2.2) | Required |
| --- | --- | --- |
| `GET /containers/json` | 200 | allowed |
| `GET /containers/<id>/logs` | 200 | allowed |
| `GET /events` | 200 | allowed |
| `GET /_ping` | 200 | allowed |
| `GET /containers/<id>/json` (inspect, returns the environment) | **200** | refused |
| `GET /containers/<id>/archive`, `/export`, `/stats` | 403 | refused |
| `GET /info`, `GET /images/json` | 403 | refused |

The inspect endpoint returns a container's environment, so any process on that network can read it. The checkout already
carries the smaller GET-only allowlist and its drill, which refuses inspect; staging still runs the older proxy. **Severity
high on staging, fixed in the checkout, not yet retested on staging** because it needs a release.

## A11: usage reconciliation on live traffic

Live traffic on staging is low: tens of requests an hour outside the load tests. Over the 27 hours from 4 December 13:00 to 5 December 16:00 UTC the usage counters plus mitigations equal the
request events in 24 hours. Three hours differ: +5 requests (counters above events, 8,973 events), +1 (10,972 events) and
-140 in the hour the counter state still read partial (5,956 events, 2.4 percent of that hour). Over all 27 hours the counters
hold 27,980 against 28,120 events (0.5 percent below). Over the same hours the analytics rollup of domain 2 exceeded both by
10 requests an hour. The cause is known: release 2.2.2 stores origin probe events in the request event table and counts them
in the traffic rollup, and the checkout already routes them to their own table (the Vector unit test
`origin_probes_do_not_enter_traffic_counters`). The 1 percent tolerance is **not** ratified by this pass: 30 days of
reconciliation did not run.

## A10: storage

| Item | Value |
| --- | --- |
| Control database | 128 MB; the largest tables are DNS records (32 MB, 6 live rows, mostly TOAST and index), edge artifacts (29 MB) and edge revisions (14 MB). |
| Dead tuples | Under the autovacuum threshold for the small tables, so their space is not yet reused. A bloat observation, not a defect at this size. |
| ClickHouse | `edge_events` 5.4 MiB for 188,788 rows from 28 November; `dns_events` 3.9 MiB; every rollup under 1 MiB. |
| WAL | 8.4 GB written since the cluster began; a per-day figure under a mixed workload was not measured. |

The dense 100,000-domain retention case and the ClickHouse outage timing of both panels on real data were not run.

## Not verified

Rows A1 to A8, C2 and C4 on staging, Phase 11 attack and failure scenarios, and 30 days of reconciliation were not run in this
pass.
