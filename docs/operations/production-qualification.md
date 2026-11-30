---
title: Production qualification
description: Run the qualification runner, collect owner evidence from real infrastructure, rehearse failures, and decide whether a release passes.
---

# Production qualification

This page shows how to qualify a release before you run it in production. You run the automated checks, add evidence from real infrastructure, rehearse failures, and read the report's decision.

**You need:** the persistent development stack running and migrated, a production-like test environment (see [Required environment](#required-environment)), and the release you want to qualify.

::: danger Qualification requires real infrastructure
Compose validation and local tests cannot prove registrar delegation, external
routing, provider firewalls, NAT mappings, IPv6 reachability, real certificates,
or multi-vantage behavior. Record live evidence before approving production.
:::

A release is qualified only when one report records every automated, real-runtime, external-traffic, installer, load, and browser check as passed. A skipped check that applies blocks the release. A failed check fails it. The runner never turns a missing external environment into a pass.

## Control-plane high availability

The report records `ha` as `none` or `ready`. For `none`, it adds a warning: a single control node is supported, but losing it stops the API, the panels, and deployments until you restore. `ha: none` never fails or blocks a release.

For a topology that runs a standby, pass `--ha ready` or set `CDNF_QUALIFY_HA=ready`. The `control-ha` check then runs `tests/e2e/control_ha.py` against a real two-node stack. It adds a standby to a running installation, kills the active node, and promotes the standby. It proves the old node is refused while the other serves, rejoins it, switches over, and removes the standby.

## Required environment

Use a disposable production-like environment with:

- two POPs and at least one edge in each POP;
- exactly eight installed cell slots on each edge;
- a shared pool with at least three cells on each edge;
- separate dual-stack reserved and quarantine pool endpoints;
- Geo-Unicast endpoints and, where routing is approved, one Simple Anycast pool;
- persistent cache with Gzip and Brotli, a backup origin, and managed WAF;
- a healthy comparison domain and pool throughout every failure exercise;
- real IPv4 and IPv6 paths, or an explicitly recorded blocked IPv6 result.

Record host CPU, memory, storage, network capacity, operating system, Docker
version, component image digests, topology, dataset, concurrency, latency,
throughput, saturation point, recovery time, and accepted operating limit.
Documentation addresses and `.test` names do not qualify public traffic.

## Automated and real-runtime run

Start and migrate the persistent development topology. Never remove its named
volumes. List the bounded checks before running:

```sh
python3 tests/e2e/production_qualification.py --list
make dev-production-qualification
```

The default report is
`storage/qualification/production-qualification.json`; individual logs are in
the adjacent `production-qualification/` directory. Use `--only ID` for a
focused rerun and repeat it to select several checks. A focused report marks
every unselected check `not_run`, so it cannot become release evidence by
accident. `--continue-on-failure` completes independent checks after a failure.

The runner covers:

- Compose, production override, OpenAPI, docs, Laravel, and Go contracts;
- isolated origin-probe DNS, HTTP/TLS, destination safety and required private IPv6;
- disposable PostgreSQL origin-worker observation constraints, rollback and re-expansion;
- uploaded certificate chain admission, real OpenResty TLS failure and valid-certificate restoration;
- OpenResty origin address exclusions, complete A/AAAA sets, bounded DNS retries/TCP, IPv4/IPv6 HTTP/TLS, restart and last-valid runtime-file behavior;
- gateway Host/SNI routing, invalid candidates, restart, and last-valid state;
- the bounded eight-slot inventory and cell isolation;
- cumulative DNS, TLS, cache, purge, compression, origin, WAF, telemetry outage,
  placement, movement, drain, quarantine, and rollback behavior;
- the bounded domain/change dataset, recovery, upgrade compatibility,
  throughput, and MMDB provider outage;
- the complete Playwright browser matrix, visual snapshots, and accessibility
  checks, using generated credentials and the disposable SQLite database.

Keep the generated report and logs in an access-controlled evidence store.
They may contain local topology identifiers. Review and sanitize before sharing.

## Owner evidence

Coding agents run the browser suite against development, test, and staging
stacks only. They do not operate public routing or infer that a local container
topology proves public traffic. Run the browser suite (`tests/browser`) and
include its results, then provide one structured, sanitized JSON evidence file for each owner-operated
check. A nonempty file alone is rejected:

```sh
export CDNF_QUALIFY_ENVIRONMENT_ID=starter-qualification-01
export CDNF_QUALIFY_EXTERNAL_IP_EVIDENCE=/absolute/path/ipv4-ipv6.json
export CDNF_QUALIFY_ANYCAST_EVIDENCE=/absolute/path/anycast.json
export CDNF_QUALIFY_EXTERNAL_LOAD_EVIDENCE=/absolute/path/load.json
export CDNF_QUALIFY_FLEET_INSTALLER_EVIDENCE=/absolute/path/fleet.json
export CDNF_QUALIFY_SECURITY_REVIEW_EVIDENCE=/absolute/path/security-review.json
make dev-production-qualification
```

Use `python3 tests/e2e/production_qualification.py --source-identity` to obtain
`commit` and `source_sha256` for the exact checkout, including local edits and
untracked implementation. Evidence must match both values and the explicit
`CDNF_QUALIFY_ENVIRONMENT_ID`. A source change during a run blocks qualification.

Each evidence object requires `schema: 1`, `check_id` (the runner identifier),
`commit`, `source_sha256`, `environment_id`, `operator`, `topology`, a timezone
qualified `recorded_at`, `images` (a nonempty list of tested digest references),
`measurements` (an object), and `outcome` (`passed`, `failed`, `blocked`, or
`not_run`). Each of the 1–1000 `steps` records `action`, `expected`, `actual`, and
`outcome`. No failed or missing step can establish a pass. Files are limited to
1 MiB. Keep sanitized logs and artifact links with the evidence in the protected
store; do not include secrets or customer data.

Set `kind` to `executed_check` only for recorded command execution; every step
then requires an integer `exit_code`, with zero for passed steps. Set `kind` to
`operator_attestation` for manual work. The report explicitly identifies that
attestation and its operator; it does not describe it as execution by the runner.
Structured evidence is an attributable operator assertion, not a cryptographic
proof of execution. Review its accompanying artifacts before approving release.

The `browser` check executes `tests/browser/run.sh`; an owner attestation cannot
replace the browser, snapshot, or accessibility results. Run the complete matrix
without concurrent local Fleet, network, or container mutations.

The `external-review` check requires an independent review of the tested source,
images, and topology. In addition to the common evidence fields, include
`measurements.review`:

```json
{
  "reviewer": "Independent reviewer or organization",
  "independent": true,
  "report": "Location of the published, sanitized report",
  "scope": [
    "challenge_tokens_and_keys",
    "dataset_signing",
    "tenant_isolation",
    "bypass_corpus"
  ],
  "findings": []
}
```

Each finding requires a unique `id`, a boolean `release_blocking`, a `status`
(`open`, `fixed`, or `accepted`), and a `resolution`. Fixed and accepted findings
need a nonempty resolution. A passing review requires every release blocker to
be fixed; accepting a release blocker does not pass this gate. Use an empty
findings list only when the reviewer reports no findings. Missing review
evidence leaves the release blocked, even when the automated checks pass.

The report uses schema 2. It includes source identity, environment identity,
source stability, command exit codes and evidence kind. Replace any old evidence file that is only nonempty with the records described above. Partial and early-stopped runs
list every remaining check as `not_run`.

Install the pinned Python test dependencies with
`python3 -m pip install -r tests/fleet/requirements.txt` in an isolated Python
environment. Fleet pytest and negative qualification-tool fixtures are required
in CI and the production runner; `make fleet-test` and
`make qualification-tools-check` run them independently.

For an environment without approved Anycast routing, record the Anycast check
as `blocked`; do not set its evidence variable and do not claim final release
qualification. Product scope must be changed explicitly if that requirement is
removed.

## Failure exercises

### Owner staging sequence for Phases 0 to 10

After local implementation, run these steps in order on one signed release
candidate. Keep generated test tenants separate from customer data and retain
logs, commit, image digests, topology, address families, counts, durations and
failure/recovery results. Keep every unexecuted check open in the roadmap.

1. **Prepare and verify.** Preserve PostgreSQL, application encryption/signing
   keys, externally stored TLS material and a previous signed release. Verify
   backups by restoring to an isolated replacement. Validate the candidate's
   artifacts, configuration, evidence bundle and browser results.
2. **DNS and cache foundations.** Run authoritative DNS records, negative
   answers, UDP truncation/TCP fallback, IPv4/IPv6, replacement serials and
   control/queue outage recovery. Exercise cache methods, authentication,
   cookies, Vary/encoding, ranges, validators, stale responses, concurrent
   fills, object limits, temporary storage pressure and purge-key parity.
3. **Distribution and rollback.** Check assigned versus unassigned domains and
   certificates, replay/expiry/stale acknowledgements, resolved versus current
   rejection evidence, per-PoP public location and master-header precedence,
   target-before-source movement, corrupt candidates, drift and last valid state. Keep independent
   HTTP/S and DNS comparison traffic running during each failure.
4. **Client fairness and limits.** Repeat the single-client and 500-client
   escalation case, million-key IPv4/IPv6 pressure and 200-domain heartbeat
   rotation. Measure healthy-tenant thresholds, shared-memory exhaustion and
   bounded degradation. Run the timed multi-PoP long-window aggregation,
   mitigation publication, clock/queue delay and overlay-expiry chain.
5. **Policy and datasets.** Change and revoke named lists and rules. Compare
   active cell fingerprints, shadow decisions, rule expiry and rollback while
   control is unavailable. Do not enable optional platform datasets without
   separate admission and a documented update/revocation source.
6. **Challenge and application protection.** Prove challenge pool-key overlap,
   rotation/retirement, cross-PoP tokens, replay and prefix binding. Repeat schema
   and JWT positive/negative cases, key retirement and redaction with IPv4/IPv6.
   Measure representative detection, false positives and p95/p99 cost. Keep
   shadow reputation visibly shadow-only and deferred classifiers unavailable.
7. **Telemetry and user evidence.** Compare independent request counts with
   traces, paging, episodes, per-episode alerts and false-positive candidates.
   Exercise loss, duplicates, lag, disk-buffer limits and ClickHouse outage;
   serving must continue. Run the complete panel suite with visual and
   accessibility checks against disposable seeded state.
8. **HA and host budgets.** Run both address families through standby creation,
   replication, fencing, promotion, rejoin, switchover and key mismatch. Measure
   the full recorded topology at cold start, steady load, burst, soak,
   saturation and recovery, with control, DNS, cells and telemetry competing
   for the actual host limits. Retain recovery headroom measurements.
9. **Release gate.** Upgrade from the retained signed release, run comparison
   traffic, deliberately fail a canary, roll back, restore and reconcile on a
   replacement host. Record implementation, documentation, automated/runtime
   and browser results separately. Only passing mandatory gates close Phases
   0–10; the subsequent admitted roadmap work remains separate.

### Owner staging sequence before Phase 11

The owner will run staging qualification after the remaining implementation in
[the roadmap](../roadmap.md)
is present. This list does not close those implementation checkpoints. Use
generated test credentials and seeded domains; retain the previous signed
release and recovery keys outside the fleet. Record the same commit, image
digests, topology and address families for every step.

On the seeded development stack, run the Grafana harness with
`--clickhouse-cost` and a new `--evidence` path to measure one default-range
refresh per dashboard. Each ClickHouse target is matched to its completed
query log entry by a unique SQL marker. The report includes rows and bytes
read, backend duration and peak memory. The command uses the development
ClickHouse container's existing credentials for the query log and grants
Grafana no additional permissions.

```bash
evidence_dir=$(mktemp -d)
python3 tests/e2e/grafana_observability.py --clickhouse-cost --evidence "$evidence_dir/grafana-cost.json"
```

1. **Narrow Fleet activation (E).** Keep HTTP, HTTPS and DNS comparison traffic
   running over IPv4 and IPv6. Apply an identical bundle, an allowlist edit, a
   dashboard edit, a Prometheus rule edit and a change to one service. Record
   container IDs, start times and restart counts before and after. Only the
   planned service may change. Exercise Loki, DNSdist, PowerDNS and ClickHouse
   restarts, each migration/provisioning tool, and a deliberately failed narrow
   step followed by file rollback. Preserve migration state; never reverse SQL
   or remove volumes to make a retry pass.
2. **Origin probes (G).** Supply real region/network labels and origin-facing
   address families. Check the platform switch, worker deployment and stop,
   primary/backup origins, invalid and expired leases, worker restart, queue
   saturation, synchronized startup, representative loss and at least 100
   edges. Run `tests/e2e/origin_probes.py`, `origin_probe_worker.py` and
   `edge_cell_benchmark.py` with the documented options. Record probe budgets,
   worker CPU/RSS/PIDs and serving headroom; worker failure must not become an
   unhealthy-origin verdict. Check per-region latest state and historical
   observations once their implementation is present.
3. **Storage and accounting (B).** Measure rows, indexes, JSON and WAL at 100,
   10,000 and 100,000 seeded domains. Repeat at ten times the request rate.
   Compare independent edge/DNS counts with ClickHouse and stored summaries;
   exercise gaps, late delivery, duplicate delivery, corrections, ownership
   changes, finalization and backup/restore. Stop ClickHouse and verify both
   panels retain management, stored totals, age and completeness states within
   their query budgets. Do not treat usage as invoice-grade without passing the
   independent reconciliation experiments.
4. **Observability (A).** Populate the deterministic expected-value fixtures,
   run `python3 tests/e2e/grafana_observability.py --evidence /tmp/cdnf-grafana-qualification.json`
   with a new output path, and compare every panel and filter. The evidence
   contains the provisioned dashboard and library models, default-range
   queries, seeded filter queries, Grafana response times, and result row
   counts. Record backend query costs and budgets separately. Capture the
   seven-day Loki searches and the rendered dashboards, including unavailable
   and stale states.
5. **Edge pages and headers (C/D).** Run the anonymous-page and public-header
   fixtures, capture the 503 page and exercise stale `HEAD`. Remove legacy
   header names only after inventory proves that no old cell remains.
6. **Failure isolation (J and earlier foundations).** Run signed-artifact,
   assignment, replay, stale-acknowledgement, drift, security-dataset and
   telemetry-buffer tests. Repeat the outage matrix below with the control
   plane, queue, telemetry and a PoP unavailable. Include WAF, challenge, JWT,
   address-list, rate-limit, reputation and overlay expiry/revocation guarantees.
   Complete the remaining Phase 0 DNS, cache, HA and resource-budget matrix.
7. **Integrated gate (K).** Run the complete agent-owned browser suite with
   visual and accessibility checks on the same candidate. Upgrade from the
   previous signed release, roll back on real staging hosts, then run the
   production-like integrated load, recovery and accounting experiments. Keep
   separate implementation, documentation, automated/runtime and browser
   results in the roadmap. Phase 11 starts only when every mandatory earlier
   checkpoint passes; unexecuted checks stay open.

### Outage and recovery matrix

Keep comparison traffic running while each exercise is performed:

1. submit invalid gateway, cell, and WAF candidates and confirm the active
   checksum and traffic remain unchanged;
2. move a domain target-first, fail target readiness, and confirm the source
   remains active; then complete movement and drain;
3. stop the control plane, queue, Vector, and ClickHouse in controlled windows;
   confirm DNS and edge traffic continue and telemetry recovers within bounds;
4. saturate one cell and confirm unrelated pools and cells continue serving;
5. fail the fleet canary, confirm automatic pause, then roll back through the
   fixed-purpose installer with no dynamic slot creation;
6. restore on a clean replacement host with the recovery secret set, create a
   fresh queue, reconcile all derived DNS/edge/TLS/purge/usage state, and
   requalify traffic before returning service.

Stop an exercise when the healthy comparison route fails. Preserve logs and the
last-valid artifact; do not continue destructive fault injection through an
unexplained isolation failure.

## Release decision

The JSON report uses only:

- `passed`: every check passed and links evidence;
- `failed`: at least one executed check failed;
- `blocked`: nothing failed, but at least one check was not run.

Release notes must quote measured results from the report, state topology and
hardware, distinguish local from public evidence, and list limitations. Do not
claim volumetric DDoS scrubbing, general BGP management, HTTP/3, or an origin shield. The current architecture provides bounded application-layer
controls and continues serving only while the edge host, network, and upstream
capacity remain available.

Supply-chain qualification covers only CDNFoundry-built images. Upstream Compose
images are outside that scope and are not scanned by this project. The release
image gate fails on High/Critical or end-of-life findings and retains complete
JSON/table reports; no separate dependency scan substitutes for
coverage. The `postgres-claims` check also exercises concurrent durable edge
acknowledgements and idempotency process-death recovery on its disposable database.

The `fleet-pdns` agent check runs `python3 tests/e2e/fleet_pdns.py` as root with
Docker, Compose, Python and the Fleet requirements installed. It uses a unique
Compose project and PostgreSQL tmpfs to qualify generated secret permissions,
actual PowerDNS startup, password rotation, concurrency rejection and recovery
after a database-only password change. It never removes existing data volumes.
GeoIP, public DNS, enrollment and full multi-host installation are separate gates.
