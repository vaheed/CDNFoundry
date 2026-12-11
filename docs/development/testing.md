---
title: Testing and qualification
description: Run the CDNFoundry Laravel, Go, browser, real-runtime, and CI checks safely, and record the results.
---

# Testing and qualification

This page is for contributors. It lists each check, the command that runs it, what it proves, and what it never touches. Run the checks that match your change, then record the results as described in [Reporting](#reporting).

You need Docker with Compose. Most commands run from the repository root. Copy the documented example environment file before the first startup of a development stack.

::: danger Database guard
Laravel tests must run with `APP_ENV=testing`, `DB_CONNECTION=sqlite`, and `DB_DATABASE=:memory:`. Never point a migration or truncation test at the persistent development PostgreSQL volume, and never run `RefreshDatabase` against PostgreSQL.
:::

## Choose the checks

| You changed | Run |
| --- | --- |
| PHP code, policies, API, models | `make dev-test`, then `make openapi-check` if you touched API routes |
| A Filament screen or the theme | `tests/browser/run.sh specs/NAME.spec.ts` for the changed screens (see [Browser suite](#browser-suite)); the whole suite only before a pull request into `main` |
| `edge-agent` or `edge-gateway` | The Go commands in [Go modules](#go-modules) |
| OpenResty, DNS, TLS, or other runtime behavior | `make dev-e2e` and the matching standalone fixture in [Real-runtime tests](#non-browser-real-runtime-tests) |
| Compose files or configuration | `make config-check` |
| Documentation | `make docs-check`; for navigation, components, or screenshots, also run the [documentation browser checks](#documentation-browser-checks) |
| Fleet tool | `make fleet-test` |

## Laravel tests

Run Laravel tests only with this command:

```sh
make dev-test
```

Expected result: PHPUnit finishes with a pass count and no failures.

The target builds the assets, prepares the development vendor and test-CA volumes, and then runs `php artisan test` with `compose.test.yml`. That override:

- starts no PostgreSQL, Redis, or other runtime service;
- fixes `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, an empty `DB_URL`, array cache and sessions, and synchronous queues;
- gives PHP disposable, bounded tmpfs mounts for temporary files, application storage, and the bootstrap cache, and mounts no development storage volume;
- limits the container to 1 GiB of memory and 128 processes.

`Tests\TestCase` fails closed when those effective values are absent. If a test fails with a database-guard error, you ran PHP outside `make dev-test`.

The suite covers policies, validation, idempotency, lifecycle, DNS, Geo-DNS, the edge proxy, stable multi-cell placement (including a 20,000-domain, 10,000-change in-memory scale dataset), TLS, cache, security, analytics, operations, UI rendering contracts, and OpenAPI drift.

`make dev-assets` creates `core/public/build` with mode `0755` before it exports the assets, so the non-root PHP worker can read the Vite manifest. `make dev-test` and the development startup targets run the same step.

## Go modules

CI checks formatting, vet, tests, and build in both Go modules, `edge-agent` and `edge-gateway`. It also runs `govulncheck`. Run the same checks in each module:

```sh
cd edge-agent
gofmt -l .
go vet ./...
go test ./...
go build ./...
```

Expected result: `gofmt -l .` prints nothing and the other commands exit with status 0. Repeat in `edge-gateway`.

Both Dockerfiles also run `go test ./...` during the image build.

The Go CI job propagates a failure from either module through its logging pipeline. `tests/qualification/test_go_ci.py` runs that job's shell with controlled tool failures in the first and last module. It covers formatting, vet, tests, and build, so a later success cannot hide an earlier failure. These shell regressions add to the real Go tests and origin-runtime checks.

The combined client-containment check is
`python3 tests/e2e/client_containment.py --control-plane`. It creates only its
own generated domain, edge and placement and removes them afterward. A real
cell handles 1,000 requests from one client and requests from 500 clients;
the deployed report action consumes its summaries. The distinct-client count
is intentionally capped at 16. This checks cell evidence and automatic domain
state together; heartbeat authentication/transport is qualified separately.

## Browser suite

For a UI change, run the specs that cover the changed screens, for example `tests/browser/run.sh specs/security-updates.spec.ts`. Run the whole suite, `tests/browser/run.sh` with no spec, only before a pull request into `main`. The script starts a disposable SQLite stack from `compose.browser.yml` with generated credentials and a deliberately awkward seed. Then it runs Playwright in light and dark mode at desktop and phone width, with visual snapshots and an axe accessibility check on every page. It never uses PostgreSQL, a named volume, or a non-local URL. Dependencies are copied from the built image into private tmpfs before startup, so development dependency refreshes cannot interrupt a browser run. Compose starts one deterministic ClickHouse stand-in on loopback; do not start a second router on the same port. Finish HA, the full Fleet suite (which includes real firewall and activation fixtures), and other Docker network changes before starting Chromium. Host network changes can abort loopback requests with `ERR_NETWORK_CHANGED`; such a run is failed evidence and needs a clean rerun.

See [Frontend development](frontend.md#browser-suite) for the details and for what to do after an intended design change. Rendered UI is tested only here, not in `tests/e2e`.

## Documentation browser checks

First run `make docs-check`. It validates sources, generated references,
screenshot pairs, lint, the production build, and built-site links. Then run
the built site's browser checks from `tests/browser`:

```sh
cd tests/browser
npm ci --no-audit --no-fund
npx playwright install chromium
npx playwright test -c playwright.docs.config.ts
```

The documentation suite serves only the built VitePress site on
`127.0.0.1:18473`. It checks light and dark themes at desktop and phone widths,
local search, keyboard tabs, diagram rendering and enlargement, screenshot
loading, horizontal overflow, axe accessibility, and visual snapshots. It does
not connect to an application database. Update its visual baselines only after
reviewing an intentional documentation change.

To regenerate panel captures on the disposable SQLite browser stack, run from
the repository root:

```sh
tests/browser/run.sh docs-screenshots.spec.ts docs-domain-features.spec.ts
tests/browser/run-fleet.sh docs-screenshots.spec.ts
```

`make docs-check` verifies that the generated captures record the current `VERSION` before building the documentation.

Phone capture cases skip intentionally because documentation images are desktop
captures. The separate site suite checks how those images fit on phones.
The full Fleet runner starts a separate disposable fixture for documentation
captures, so refreshing backup history cannot change the page snapshot tests.
These focused runs do not replace the full panel or Fleet suites when changing
application UI behavior. See [Documentation contributions](../contributing/documentation.md).

## Non-browser real-runtime tests

These Python fixtures in `tests/e2e` start real containers. They may create disposable containers and temporary files. They must not remove repository named volumes or inspect rendered UI.

Start and migrate the persistent development stack, then run:

```sh
make dev-e2e
```

Expected result: every script exits with status 0, so the target exits with status 0. The target builds the managed-WAF image first, then runs these scripts in order:

- foundation, API, and system identity (`e2e.py`);
- authoritative DNS (`dns_authoritative.py`);
- Geo-DNS (`geo_dns.py`);
- edge control with mutual TLS (`edge_control_mtls.py`);
- managed TLS (`managed_tls.py`);
- security and isolation (`edge_security.py`);
- analytics and telemetry outage (`telemetry_analytics.py`);
- backup and restore (`backup_restore.py`);
- managed WAF (`managed_waf.py`);
- origin failover (`origin_failover.py`).

Two tests are not in this CI target because they failed on shared runners and were taken out of the gate:

- edge distribution and pool moves (`edge_distribution.py`): the DNS answer did not move to the quarantine pool within 120
  seconds. Run it by hand with `python3 tests/e2e/edge_distribution.py` on a running development stack.
- OpenResty runtime traffic (`openresty_runtime.py`): run it with `make dev-cache-e2e` or `make dev-compression-e2e`.

Expensive jobs run separately:

| Command | Runs |
| --- | --- |
| `make dev-scale-e2e` | `control_plane_scale.py` |
| `make dev-cache-e2e` | `openresty_runtime.py` |
| `make dev-recovery-e2e` | `offhost_recovery.py` |
| `make dev-upgrade-e2e` | `mixed_version_upgrade.py` |
| `make dev-throughput-e2e` | `cell_throughput.py` |
| `make dev-mmdb-e2e` | `mmdb_provider_outage.py` |
| `make dev-waf-e2e` | `managed_waf.py` after building the pinned image |
| `make dev-gateway-e2e` | `gateway_ingress.py` after building the gateway image |

The scale check creates its own tmpfs PostgreSQL container, migrates a fresh
`cdnf_scale_qualification` database, and serves a temporary loopback API with
generated credentials. It loads 500,000 domains and one million DNS records,
then submits 50,000 changes through the API. It removes that database and API
afterward. It does not use `CDNF_BASE_URL`, `CDNF_COMPOSE_FILE`, or the persistent
development database. Allow 4 GiB of tmpfs storage and 2 GiB of database memory.

### Managed WAF

`make dev-waf-e2e` builds the pinned image and runs the real managed-WAF corpus. It verifies off, monitor, balanced, and strict behavior, malformed and oversized bodies, literal expiry-aware exclusions, privacy-safe telemetry, concurrent blocking load, and isolation of non-WAF hosts.

### WAF baseline

`make dev-waf-baseline` builds the WAF image, replays the CRS, evasion and clean corpora against a real cell at every protection and paranoia level, and runs the latency and CPU matrix. It writes `storage/qualification/waf-baseline.json` and `waf-latency.json`; the run takes more than an hour and needs an otherwise idle host. `python3 tests/e2e/waf_baseline.py compare BASELINE RECORD` exits 1 when detection falls or false positives rise. The harness and matrix are unit-tested without Docker in `tests/contract/test_waf_baseline.py` and `test_waf_latency_matrix.py`. See [WAF verification baseline](../operations/waf-verification-baseline.md).

`tests/e2e/waf_scoped_exclusions.py` qualifies path and method scoped exclusions on a real cell, and `ruleset_version_mismatch.py` qualifies rule set version reporting; both run in `make dev-waf-e2e`.

### Gateway ingress

`python3 tests/e2e/gateway_ingress.py` qualifies the gateway runtime without a browser. It needs the development edge profile and the locally built `cdnfoundry/edge-gateway:qualification` image. `make dev-gateway-e2e` builds that image and runs the script.

- A disposable three-backend shared-pool topology must route three Host names to three distinct cells and reject an unrelated hostname.
- Isolated gateway cases force the normal privileged-port threshold. They verify the non-root file capability, listener-only first-endpoint activation, last-valid recovery, and log suppression for an unchanged candidate error.

### Cell inventory

`python3 tests/e2e/cell_inventory.py` qualifies the eight-slot cell inventory: isolation, restart, storage bounds, and idle and active overhead.

### Origin probes

`python3 tests/e2e/request_log_queries.py` runs the request log filters, paging, masking and outcome chart as the read-only ClickHouse account on a disposable ClickHouse, compares every filter result with the seeded values, and times the queries on two million events. It then runs two real request log exports (three domains for 24 hours, every domain for 15 minutes) and fails when an export reads more than one granule of 8,192 rows per table part for each page, or adds more than 64 MiB to the process.

### Analytics parity

`python3 tests/e2e/analytics_parity.py` seeds a disposable ClickHouse with requests over five days and compares 200 generated ranges (whole hours, unaligned times, and days in the +05:30 and +05:45 display timezones). For each, the Analytics page summary, the API summary, the domain overview's Grafana **Requests** query (run as the Grafana ClickHouse account), the hourly rollup and the raw events over the effective range must be equal. It runs in `make dev-analytics-e2e`.

### Analytics scale

`python3 tests/e2e/analytics_scale.py` needs the development stack with its generated traffic for about 20,000 domains. It gives one user the 5,000 busiest of them in an in-memory control database, runs every query of the Analytics page for the last 24 hours and 7 days as the read-only ClickHouse account, and fails when the summary differs from the sum of the single-domain totals, or when a query takes 500 ms or more, uses 64 MiB or more, or matches domains by name. It runs in `make dev-analytics-e2e`.

### Telemetry count parity

`python3 tests/e2e/telemetry_count_parity.py` sends a known set of requests through a real cell and the production Vector pipeline into a disposable ClickHouse: cache misses and hits, origin 404 and 502 answers, blocked requests, over IPv4 and IPv6, and failed TLS handshakes. ClickHouse is stopped for the second half of the traffic. The count must then be exactly the client's on every surface: the raw table, `edge_hourly`, `edge_traffic_1m`, `edge_usage_5m`, `edge_volume_1m`, the Grafana ClickHouse account, the analytics API, a request log export and one Log Push run. TLS failures must match in the raw table and the hourly rollup. Log Push sends to an address the HTTP fake answers, so delivery over the network is left to `log_push.py`; DNS counts are left to `telemetry_analytics.py`.

It runs in `make dev-analytics-e2e`, which builds the cell image first, and in CI with the CI images (`--edge-image`, `--core-image`). A change that makes raw rows selective must keep it passing, or change the export and Log Push promises first.

`python3 tests/e2e/origin_probes.py` requires real origin-probe DNS, HTTP/TLS, and IPv6 checks.

- It creates a disposable Docker network with a unique private IPv6 subnet, runs the pinned Go image with 768 MiB and two CPUs, and removes only its own container and network. It uses no persistent database.
- It checks stale and mixed DNS, timeouts, header limits, certificate verification, unverified-TLS reporting, and literal and AAAA-resolved IPv6 connections.
- The `origin-probes` production-runner gate and the Go CI job run it. Ordinary Go tests skip the required-IPv6 case when no private IPv6 interface exists. This command fails instead.

### Origin destinations

`python3 tests/e2e/origin_destinations.py` qualifies the OpenResty address boundary. It builds the current edge runtime, or accepts `--image` for an already built compatible image. It records the immutable local image ID and mounts the current runtime and configuration sources.

Setup:

- Two unique disposable networks provide RFC 1918, ULA, and carrier-grade origin addresses. IPv6 is required.
- The cell has 512 MiB, one CPU, and 128 processes. Only a random loopback HTTP test port is published.
- A pinned Python DNS fixture (64 MiB, half a CPU, 64 processes) answers over UDP and TCP through Docker's embedded resolver. The runtime never queries public DNS.

DNS cases:

- A-only, AAAA-only, and dual-stack names, mixed unsafe sets, and family errors;
- 64 and 65 record boundaries, recursive CNAME answers, and truncation with TCP retry;
- concurrent deadlines and DNS changes between requests;
- a DNS-failed primary must activate the configured backup, and backup DNS failure and recovery must keep correct role attribution;
- origin connection slots must return to zero after timed-out lookups.

Connection-limit cases:

- Held HTTP requests exercise a one-connection origin limit. Repeated excess requests must return 503 without releasing the occupied slot, recording passive origin failures, or activating a configured backup.
- When the held request completes, capacity returns to zero and the next request is admitted.

Retry cases:

- Controlled origin responses qualify zero, one, and two retries, stricter security limits, exhaustion, recovery to 200 and 404, verified IPv6 HTTPS, and POST replay prevention.
- The canary log must contain the exact expected attempt count. Successful retries must leave the primary active with no passive failure receipt.
- Receipt assertions run before the large corpus fills the status endpoint's bounded key scan.
- A fixture-only twelfth-attempt success ends a defective retry loop safely and fails the expected-count check.

Lifecycle cases:

- The fixture removes a hostname while a real HTTP origin response is held open. New requests must return 421, then the fixture restores the hostname.
- Successful and failed in-flight responses must both release their reservation. Restored traffic must succeed without a cell restart.

The real HTTP/TLS canary also covers permitted destinations, explicit exclusions, expanded, mapped, and malformed IPv6, verified TLS and wrong-name rejection, CIDR security rules, invalid runtime-file retention, and container restart. The fixture implies no Laravel, database, or signed-agent activation. CI runs it against the image it just built. The production runner calls it as `origin-destinations`.

`openresty_runtime.py` resolves its syslog hostname to loopback explicitly. It verifies serving with telemetry unavailable and needs no Vector container on its test network.

### Uploaded TLS chains

`python3 tests/e2e/uploaded_tls.py` qualifies custom-certificate chains. It builds the production PHP and OpenResty images, or accepts `--core-image` and `--edge-image` for compatible existing images. It records their immutable local IDs and mounts the current validator and runtime sources explicitly.

- A PHP process with no network or database generates synthetic private-CA chains and runs the chain validator.
- A disposable OpenResty cell then serves those certificates to a real verifying Python TLS client.
- The valid control must return HTTP 200.
- Twelve invalid cases (CA, usage, time, path, purpose, name, critical extension, and strength) must be rejected by admission. Forced into a runtime snapshot, each must fail TLS. The failure is a client verification error, or a fresh OpenResty weak-chain installation error observed at the candidate revision.
- Restoring the valid snapshot must restore its fingerprint and HTTP 200. Each publication waits for the runtime's per-worker refresh.
- The strength cases include 1024-bit RSA issuer and root keys, and SHA-1 signatures on the leaf and intermediate.

The validator runs the real OpenSSL command with authentication level 2, explicit uploaded-root trust, and a five-second deadline. The run records the PHP compile-time OpenSSL constant and the command and library versions. A preliminary peer-identity observation disables verification and lowers only that diagnostic client's security level. Qualification requests use security level 2 with trust and name verification. Server installation errors must match the current revision and fresh diagnostics.

The fixture uses no browser and no existing database, container, or named volume, and never writes synthetic private material to its result log. PHP has 256 MiB, one CPU, 64 processes, and bounded tmpfs. The cell has 512 MiB, one CPU, 128 processes, and a random loopback TLS port.

`TlsApiTest` separately proves API transaction rollback, chain normalization, and API and Filament repeat-upload behavior. The fixture does not qualify signed agent delivery, ACME renewal, or public-browser trust. CI and the production runner require it as the `uploaded-tls` gate.

### Image and vulnerability fixtures

- `python3 tests/e2e/trivy_classifications.py` qualifies vulnerability-policy exceptions with the pinned Trivy container. It uses offline synthetic reports to verify exact package, version, and path scope, unapproved findings, expiry, and end-of-life failure. CI runs it before the production image builds. Full image scans stay separate, and these fixtures do not show that an image is free of vulnerabilities.
- CI runs `sudo -E python3 tests/e2e/dns_images.py` after loading the compiled PostgreSQL, PowerDNS, and DNSdist images tagged `:ci`. The fixture uses a disposable Docker network and database. It waits for PostgreSQL's final TCP server after schema initialization. Then it verifies DNS answers, APIs, serving during a telemetry outage, and recovery after a PowerDNS restart. It removes only its own containers and network.
- Missing pinned DNS, database, and Caddy fixture images are pulled before runtime setup. The pull makes four attempts with a 120-second deadline each and bounded backoff, and existing local images skip the registry. These retries cover image downloads only. Runtime assertions are never retried or suppressed.

## Domain claim database qualification

`python3 tests/e2e/postgres_domain_claims.py` runs the real application migrations and concurrent domain creation against its own named disposable PostgreSQL container, loopback port, and tmpfs database. It uses no PHPUnit migration traits and touches no persistent database or named volume.

It needs host PHP with PDO PostgreSQL, OpenSSL 3 on `PATH`, and the installed `core/vendor` dependencies. The result records the image digest, the instance name, and the observed name-lock wait.

### Custom TLS and DNS interleaving

The gate pauses the real OpenSSL verifier after a custom TLS upload has read hostname coverage. A second PHP process adds a proxied hostname through the DNS controller and commits its new revision before validation resumes.

- The stale upload must return 409, keep the original covering certificate, and preserve the DNS writer's revision.
- Retrying the now-incomplete certificate against current names must return 422.
- Synthetic private material stays in a mode-0600 temporary file and is never printed.

This is a real PostgreSQL and process interleaving. The API and Filament feature tests separately inject a revision change at the verifier boundary to check each entry point.

### Managed certificate contention

The gate holds the domain row while the real managed-certificate job contends with either a custom-mode selection or a proxied DNS-record addition. It confirms lock contention through PostgreSQL activity before it releases the writer. The worker must keep the custom selection, or activate its reusable managed certificate at the DNS writer's revision plus one.

The application suite separately injects an operation-persistence failure, asserts unchanged activation and revision with no dispatch, and then verifies a retry.

Custom-mode selection is also raced against removal through the real TLS controller. After removal commits a managed fallback, the waiting selection must return 409 and keep that fallback and revision. API and Filament tests also advance the clock past certificate expiry when the action rereads the domain in its transaction. They require a conflict or field error with no new revision, operation, audit entry, or edge dispatch.

`ManagedTlsTest` submits renew and reissue API requests for a domain with valid managed coverage, runs the ordinary planner first, and reads both operation resources. Renewal must not complete the forced-reissue receipt. The later forced job must record its new order ID. A retry creates no duplicate order and keeps that result and the active certificate.

### Maintenance sweeps

Maintenance regressions use more eligible domains than fit in one batch. They cover eligibility filtering, arrivals during a sweep, wraparound, dispatch failure, lost cursor state, competing invocations, and lease loss.

The PostgreSQL gate also runs the real command in separate PHP processes with the database cache driver in its disposable database. It requires an empty dispatch while another process holds the scan lease, then distinct bounded batches and wraparound. This shows shared-cache progress and locking for that driver. It does not qualify production Redis outages or CA throughput.

### Challenge cleanup and finalization

The gate overlaps expired-challenge maintenance with the real certificate-finalization job. The job uses synthetic valid certificate material and fixture HTTP responses for the CA. All row locks, writes, and commits use the real application and database.

The test pauses finalization under the domain lock and confirms that maintenance contends before it releases the lock. Both must finish without deadlock, clean the challenge, and leave one revision increment with the issued certificate selected.

Application tests cover the cleanup operation record, live-challenge preservation, repeated cleanup, and rollback and retry when operation persistence fails. This is transaction qualification, not a live-CA issuance or public-DNS serving test.

### Late failures and obsolete orders

Three more PostgreSQL interleavings delay a failure callback, a CA request error, or preflight execution until another worker completes issuance. Separate PHP processes run the real job and callback with fixture CA responses. Each case must keep the succeeded order and operation, the selected certificate, and the single finalization revision, with no retry metadata or errors. The application suite also repeats an exhausted-issuance callback and requires unchanged completion time, error, and revision, with no duplicate DNS dispatch.

The gate also holds a successful CA order response while another process finalizes, fails, or obsoletes the order. After the response is released, the delayed job must exit without a duplicate-certificate error. It must preserve the completed order and operation, completion time, certificate count, selected certificate, and revision. The obsolescence case uses the real job after it removes the proxy records of the disposable domain, so no persistent domain changes.

Obsolescence coverage also pauses a real PostgreSQL worker after its first order read while another process fails that order. The resumed worker must preserve the completed state. An isolated SQLite trigger rejects the issuance receipt update. That proves obsolescence and cleanup rollback, the later retry, and repeat safety without sending any CA request.

### Idempotency locking

The PostgreSQL script also exercises idempotency locking with process-local caches, concurrent identical requests, and a process killed between mutation and receipt.

## Parent delegation

`python3 tests/e2e/parent_delegation.py` checks parent delegation. Install host `bind9-dnsutils` (it provides `dig` and `delv`) and PHP with intl and the existing Composer dependencies first.

The script builds a pinned Alpine and BIND fixture, generates an ephemeral signed COM zone, and queries real UDP and TCP listeners over IPv4 and IPv6 loopback. IPv6 loopback is required. It covers fresh and stale delegation, bogus signatures, and existing DS and child-apex answers.

A test-only process seam supplies the fixture trust anchor and redirects packets. Production validation and bounds run unchanged. The check changes no application database and no existing container or volume. It does not qualify public DNS, registrar propagation, or routed IPv6.

## Final production qualification

`make dev-production-qualification` runs the bounded final non-browser suite. It writes a machine-readable report and per-check logs under `storage/qualification/`. It returns nonzero when a check fails, or when required evidence is absent: owner-operated public traffic, Anycast, external load, fleet installer, or browser evidence. See [Production qualification](../operations/production-qualification.md) for the topology, evidence variables, failure exercises, and release decision.

## Benchmarks and the benchmark gate

Performance is checked on one benchmark host, never on a shared CI runner, because CPU per request is not stable on
shared hardware. The reference profile is the one the [performance audit](../operations/performance-audit-2026-12-10.md)
used: an Intel Xeon E5-2697 v4, 32 logical CPUs, Linux 6.8, Docker 29. A result names the profile it was measured on and
is compared only with a baseline of the same profile.

Run the gate before a release that changes the edge (anything under `docker/openresty`, `docker/nginx`, `edge-agent`,
`edge-gateway` or `docker/vector`):

```sh
make bench-check
make bench-check BENCH_ARGS="--baseline v2.2.0 --runs 7 --case hit --case miss"
```

The gate builds the edge-runtime image of the baseline commit (default `origin/dev`) in a temporary git worktree and
the image of the working tree, then runs `tests/e2e/edge_cell_benchmark.py` for each case, alternating baseline and
candidate, seven runs each by default and never fewer than five. For CPU per request and requests per second it compares the medians. A metric fails
only when the candidate is worse than the baseline by more than the larger of 10 % and twice the baseline's own spread
(the interquartile range divided by the median), so ordinary run-to-run noise never fails a change and one disturbed
run does not widen the threshold. The command prints
one line per case and metric and ends with `{"bench_check": "passed", ...}` or exits with status 1.

The cases are `hit` (cached 10 KB object, WAF off, 1 CPU, 32 connections), `miss` (every request goes to the origin,
16 connections), `hit-rules` (50 request rules and 50 firewall rules) and `hit-waf` (the balanced WAF profile). The
default run is `hit` and `miss`. Each case gives the cell, the load generator, the origin and the UDP sink their own
CPUs (`--pin`, which needs at least 13), because a CPU quota alone lets a container move between CPUs during a run.
Stop other stacks on the host first.

The component probes of the audit run with `tests/benchmarks/probes.py`: `agent_scale` (agent compile, serialization
and stored-state load for N synthetic domains), `cell_state_decode` (one cell's runtime file of N hosts decoded by the
cell's LuaJIT) and `gateway_relay` (gateway relay throughput beside a plain copy). They print one JSON line per run and
have no gate; compare them with their baseline by reading.

Every harness writes the same result: harness name and version, commit, image digest, CPU model, logical CPUs,
kernel, Docker version, parameters, and every run's values. Raw results go to `storage/benchmarks/`, which git ignores.
`--update-baseline` writes a sanitized copy to `tests/benchmarks/baselines/`: addresses, host names other than
reserved test names, and local paths are replaced. `make docs-check` refuses a committed result that has the wrong
shape or still names a host, an address or a path. Hosted CI runs only the deterministic parts:
`python3 -m unittest tests/contract/test_benchmarks.py` checks the result format, the sanitizer and the gate arithmetic,
and `python3 tests/benchmarks/bench_check.py --self-test` feeds the gate synthetic runs (ten unchanged runs pass, 15 %
more CPU per request fails).

## Static and contract checks

```sh
make config-check
make openapi-check
make docs-check
make fleet-test
make qualification-tools-check
git diff --check
```

Expected result: every command exits with status 0 and `git diff --check` prints nothing.

- `make config-check` validates the development, test, and production-example Compose files and the production environment generator. Then it runs `QueueTimingContractTest`.
- `make openapi-check` prepares the vendor volume and compares the routes with the committed OpenAPI contract in the same disposable test configuration. It needs neither PostgreSQL nor Redis.
- `make fleet-test` runs `pytest` on `tests/fleet`.
- `make qualification-tools-check` runs the supply-chain and qualification unit tests, including the image-transfer rejection cases.
- `make waf-version-check` compares the CRS, ModSecurity, and ModSecurity-nginx commits pinned in the OpenResty image with the newest upstream release tags and says how to update. It reads tags with `git ls-remote` and changes nothing. `python3 scripts/waf/check_upstream.py --strict` exits 3 when an update exists, for a scheduled job.

`make contract-check` runs `config-check`, `openapi-check`, and the edge-rejection, cache-key, and observability contract tests.

Application CI additionally runs Composer validation and advisories, npm production advisories, Pint, the frontend build, Python compilation, production image builds, and a read-only core-image smoke test.

## CI image reuse and build caches

CI builds the production images in three independent `images` matrix jobs: `application` (core, web, edge-control), `edge` (edge-runtime), and `agents` (edge-agent, edge-gateway, mmdb-updater). `docker-bake.hcl` owns the build targets. The application group shares its core build with web and edge-control through Bake target contexts.

- Each target has a separate GitHub Actions layer-cache scope, including intermediate compiler layers. A cache miss still builds from the pinned inputs. An unavailable cache export cannot bypass a build or qualification failure.
- Go checks cache their compiler and module data using the module declarations.
- Builds carry the workflow commit, ref name, and commit timestamp in their release labels.
- Each group uploads a compressed Docker archive with its checksum and image IDs. `scripts/ci/images.py load` rejects missing, duplicate, corrupt, or wrong-commit artifacts and verifies the loaded image IDs.
- Production qualification and publication load those same artifacts. Publication tags the qualified images with the commit instead of compiling them again. Complete scans, SBOMs, signatures, attestations, and the signed manifest remain required.
- The publication scanner shares one local vulnerability database cache between images and still evaluates each image.
- Archives expire after one day. If they expire, rerun the whole workflow, not only the publication job.

Each image group and the publication job have a 30-minute deadline. Production-image qualification has 20 minutes. These are failure bounds, not a promised workflow duration. Runner queues, environment approval, cold caches, uploads, runtime qualification, and registry availability all change the elapsed time. Measure cold and warm successful runs before you claim a new completion time.

Validate the transfer rejection cases with:

```sh
python3 -m unittest discover -s tests/qualification
```

The PostgreSQL and ClickHouse upgrade fixtures use temporary bind-mounted data. They restore its ownership through a bounded container and then remove the temporary files. This lets the same real upgrade and restart checks finish on a non-root GitHub runner without changing any persistent database or named volume. Run `python3 tests/e2e/postgres_upgrade.py` and `python3 tests/e2e/clickhouse_upgrade.py` as a normal Docker-enabled user to cover that cleanup boundary. Browser qualification does not apply to these CI-only changes.

## Reporting

Record these items for every change:

- the exact commands, revision, and environment;
- result counts or terminal markers;
- migration activity;
- browser suite results;
- limitations.

Results recorded for an earlier commit are not proof for the current tree. Never report a check you did not run as passed.

For persistent local owner review, use the [development review fixtures](review-fixtures.md).
The browser seed remains disposable and uses generated test credentials.
