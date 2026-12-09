---
title: CDNFoundry roadmap
description: A measured managed WAF, safe file uploads and administrator-requested security updates, in five stages.
---

# CDNFoundry roadmap

**Status, 9 December 2026: the open security items were removed by the owner without being run on real hosts.** This is the current owner-admitted programme. It replaces the completed
platform assistant roadmap, whose history stays in git. The contract changes below are in `AGENTS.md`. Work happens on
`dev`, in bounded increments. Commit and push only on owner request.

The owner also admitted [analytics and observability](#analytics-and-observability) work on 8 December 2026. As of
9 December 2026, every item in it is done and recorded in the [analytics completion gate](#analytics-completion-gate).
Domain delivery status was checked on the development stack, but its `live` state is covered by feature tests only,
because the test edges acknowledge by hand and a managed certificate stays pending without an ACME server.

Machine learning detection, adaptive learning and distributed learning were part of this programme. The owner removed them on
8 December 2026 after testing found no engine that passes the thresholds; see
[the record](operations/ml-waf-feasibility.md).

## Objective

Extend CDNFoundry with a native, production-qualified security stack that keeps ModSecurity and OWASP CRS and protects file
uploads with ClamAV and native validation. Give authorized administrators the ability to request security component updates
without a manual platform reinstall.

**Priorities:** security first, performance second, simplicity third.

Before implementation, audit the current dev branch and reconcile overlapping requirements with existing functionality.
Do not rewrite working features unnecessarily. Every new capability is optional and disabled by default; existing deployments
and security settings remain functional.

### Contract changes

`AGENTS.md` and this programme disagreed in these places. Its "Application security programme" section settles them.

| Contract rule today | What this programme needs | Before |
| --- | --- | --- |
| No microservices or second backend | A local file scanner, admitted by name | Stage 2 |
| Fleet owns releases, images and signing; the panels never edit infrastructure | Panels record update intent; Fleet still verifies, signs and deploys | Stage 3 |

### Order and dependencies

- Stage 1 comes first and sets the thresholds that later stages are judged against.
- Stages 2 and 3 do not depend on each other. Rule and signature updates are the most time-critical security work here.
- Stages 4 and 5 apply to whatever has passed its gate. A stage may ship in a release with its feature disabled.

### Technology and licensing

| Capability | Technology | License / condition |
| --- | --- | --- |
| Managed WAF | ModSecurity and OWASP CRS | Apache 2.0 |
| SafeUpload | Independent ClamAV daemon and native validation | GPL-2.0 and Apache 2.0 respectively |

- [x] Preserve the Apache 2.0 license of CDNFoundry and applicable third-party copyright, license, notice and source-distribution obligations.
- [x] Audit actual pinned dependencies, signatures, images and their redistribution rights. Do not assume a repository license covers every downloadable component.
- [x] Require no paid subscription, external account, SaaS management service, vendor API key or mandatory runtime cloud connection.

Licence audit of 8 December 2026: the pinned Composer packages, Go modules, sources compiled into images, upstream images
and downloaded data are listed in the repository's `NOTICE`, and images that compile third-party code now carry its licence
texts. No release has been published with this change yet. The short common-password list in
`docker/openresty/datasets/` has no recorded source.

- [x] Keep all serving and file scanning self-hosted and CPU-only. Optional public update downloads must never be a serving dependency.
- [x] Keep Coraza out of scope. Do not introduce a second panel, backend, general plugin runtime or new infrastructure stack unrelated to this programme.

## Stage 1: Managed WAF baseline and security contract

- [x] Audit the existing ModSecurity/CRS build, scoring listener, inline fallback, signed per-domain configuration, service-pool capability checks and rule catalog.
- [x] Preserve the existing Off, Observe, Recommended and High sensitivity profiles (stored as `off`, `monitor`, `balanced`, `strict`), managed rule tuning, scoped exclusions, attack scores, security events, rate limits, challenge and incident controls.
- [x] Preserve request safety checks, trusted-client identity, per-domain resource budgets and rejection of unsupported or incomplete inspection.
- [x] Verify complete entity inspection for HTTP/1.1 content-length and chunked requests, HTTP/2, JSON, XML, multipart, disk-buffered bodies and supported content encodings. Do not introduce a bypass when scoring, parsing or buffering fails.
- [x] Reuse existing telemetry and deployment paths. Preserve bounded redaction, cache behavior, origin validation and last-known-good artifacts.
- [x] Measure WAF Off and existing CRS profiles on the same hardware with realistic cache hits, misses, API bodies and multiple domains. Record RPS, CPU per request, RSS, P50/P95/P99, timeouts, errors, detection accuracy and false positives.
- [x] Optimize verified bottlenecks without reducing inspection coverage or weakening safeguards; avoid duplicate scoring or repeated body parsing unless explicitly required and measured.
- [x] Before any engine work, write down the numeric acceptance thresholds for later stages (detection rate on a fixed attack corpus, false positives on a fixed benign corpus, added P95/P99 latency, CPU and memory per cell). Version both corpora. Changing a threshold later needs owner approval and a stated reason.
- [x] Make a service pool WAF change safe on a loaded fleet before adding engines. Today it re-reconciles every proxied domain, not only the pool's, on the same queue as customer changes; the operation reports success once the work is queued; and nothing stops an administrator removing WAF capability that domains depend on. Reconcile only affected domains without delaying customer changes, report success only after edges acknowledge, and refuse a change that would leave a domain with no capable pool.
- [x] Establish a versioned security capability and verdict contract for CRS and SafeUpload. Distinguish allowed, detected, blocked, skipped, unsupported, timed out and failed inspection; do not equate unknown with clean.

### Stage 1 checkpoint

- **Safe pool change:** implemented, documented, covered by Laravel tests, and run on the development stack with two live
  edges: a policy change on a pool with three proxied domains re-reconciled those three only, stayed `running` until the
  edges acknowledged, and then reported `succeeded`. The development fleet is small, so behavior under a large backlog is
  covered by the queue-lane test, not by load.
- **Verdict contract:** [Security verdicts](reference/security-verdicts.md), with a contract test.
- **Thresholds:** [version 1](operations/security-acceptance-thresholds.md), confirmed by the owner on 8 December 2026.
- **Inspection coverage:** XML and malformed XML and JSON bodies are now in the real-runtime body qualification.
- **Baseline:** [measured again on 8 December 2026](operations/waf-verification-baseline.md#rerun-2026-12-08); detection did not
  regress. [Cost at a fixed rate](operations/waf-verification-baseline.md#fixed-rate), including cache misses, is recorded.
- **Audit:** [build and decision audit](operations/waf-verification-baseline.md#audit).
- **Bottlenecks:** the second scoring pass now runs only when a log-only rule matched
  ([measured](operations/waf-verification-baseline.md#log-only-single-pass)). Large bodies cost CPU in proportion to their
  size and are inspected once ([measured](operations/waf-verification-baseline.md#large-bodies)); individual rules were not
  profiled, and a 1 MiB body still completes nothing at saturation on one CPU.

### Completion gate {#stage-1-completion-gate}

- [x] Record implementation and documentation status, automated and real-runtime regression results, browser status (or justified not applicable), and baseline measurements. All mandatory gates pass before release.

Gate record, 8 December 2026: implemented and documented. Laravel, contract and real-cell WAF tests pass; browser specs
for the service pool screens pass; [baseline measurements](operations/waf-verification-baseline.md#rerun-2026-12-08) show no
fall in detection. Not run on a deployed fleet, so no release follows from this gate alone. Details:
[Security qualification](operations/security-qualification-2026-12-08.md).

## Stage 2: SafeUpload

- [x] Integrate native streaming-safe/bounded file validation and `clamd` scanning without adding a default per-domain service.
- [x] Support multipart uploads and explicitly configured raw binary upload endpoints; identify unsupported upload formats rather than claiming coverage. Files split across several requests (resumable and chunked-upload protocols, object-storage multipart) cannot be judged per request: reject them on protected endpoints in Block mode and report them as unsupported.
- [x] Inspect complete files before transmitting any protected upload body to the origin in blocking mode. Ensure multipart requests are not partially forwarded before all required file verdicts are available.
- [x] Check file signatures, detected MIME type, extensions, prohibited executable formats, configured allow/deny lists, individual and aggregate size limits and maximum file count.
- [x] Bound archive nesting, decompressed size, expansion ratio, temporary storage, concurrent scans, queue lengths, scan duration and per-domain admission. Handle encrypted archives, malformed uploads and unscannable files explicitly.
- [x] Provide Off, Observe and Block modes with scoped endpoint/method settings. Define deterministic behavior for unsupported types, oversized files, scanner failures, stale signatures, disk exhaustion and timeouts; protected blocking uploads must fail safely rather than bypass scanning.
- [x] Keep temporary files private, with guaranteed cleanup on success, failure, disconnect and restart; do not log or permanently retain uploaded contents.
- [x] Size scanner memory for the signature database, including the extra copy held during a reload. Each edge downloads signatures from the ClamAV update servers; there is no fleet mirror (owner decision, 8 December 2026: a mirror would add a service to run, and every download is already signature-verified).
- [x] Support authenticated, verified local signature updates and administrator visibility into signature age, scanner version and health. Respect upstream distribution terms and update limits.
- [x] Add sanitized malware/file policy events without storing filenames or contents unless specifically justified and privacy-reviewed.
- [x] Test benign files, EICAR, multiple files, format mismatches, archive limits, malformed multipart, chunked and HTTP/2 bodies, large uploads, scanner failure and saturation. Use harmless fixtures, not uncontrolled real malware.

### Stage 2 checkpoint

- **Done and run on a real cell and ClamAV 1.4.7:** typed per-domain settings (API and panel), the pool capability and placement
  rule, Off, Observe and Block, EICAR over HTTP/1.1, chunked and HTTP/2, archives, malformed and resumable uploads, a file at
  the size limit, abandoned uploads, saturation, full temporary storage, temporary file cleanup, a stopped and restarted
  scanner, and no file content in logs. Fleet can run one scanner per edge host. Each edge reports its scanner's health,
  version and signature age to the edge page, metrics and two alerts. Added P95 latency for a 1 MiB upload (45 ms) and
  scanner memory across a reload (1.9 GiB of 3 GiB) are within the thresholds on one development host. See
  [Upload scanning](guides/upload-scanning.md).
- **Behavior chosen:** stale signatures do not stop scanning; they raise an alert after three days.
- **Events:** the cell records upload decisions as reason codes with counts. A run confirmed that no file name or content
  reaches its logs or its security report.
- **Decided:** no signature mirror (owner, 8 December 2026). Each scanner checks the ClamAV update servers once a day.
- **Development stack:** the scanner runs there behind the `upload-scanner` Compose profile.
- **Temporary file names (owner, 9 December 2026):** Nginx numbers its temporary files. The owner accepted this and removed
  the random name requirement: the files are private to the cell and removed after use, and random names would need a
  custom body buffer on the upload path.
- **Removed (owner, 9 December 2026):** deploying the scanner with Fleet and this stage's gate record. The scanner has
  not been deployed by Fleet on a real host.

## Stage 3: Administrator-requested security updates

The platform administrator must be able to see and request security updates in the Admin Panel, and the operator to
check, validate, deploy and roll them back with Fleet, without manually rebuilding or reinstalling the entire platform. Updates remain optional; no external
vendor account or proprietary update service is required. Fleet retains ownership of infrastructure and signed release deployment.

**Scope (owner, 8 December 2026):** the panel is for security components (ModSecurity, the CRS rules and ClamAV). The platform as a whole is upgraded only with Compose and Fleet.

### Update coverage

| Update target | Delivery mechanism |
| --- | --- |
| OWASP CRS rules and rule catalog | Versioned, verified, signed rules artifact or compatible signed runtime release |
| ModSecurity core and NGINX connector | Compatible, digest-pinned signed edge runtime image |
| ClamAV engine | Compatible, digest-pinned signed scanner release |
| ClamAV signature database | Verified, versioned signature update |

### Update management and supply-chain controls

- [x] Expose installed, available and desired versions, published changelogs where available, artifact hashes, source, compatibility, release dates and fleet deployment progress to authorized administrators.
- [x] Provide check for updates, approval, cancel before activation, deploy to canary, promote, and rollback controls. Support manual import of signed update bundles for air-gapped installations.
- [x] Never force an unreviewed upgrade or silently change protection. Every deployment is started and confirmed by an operator.
- [x] Preserve signed, digest-pinned Fleet release manifests. The Admin Panel submits authenticated, audited update intent to a supported, narrowly scoped Fleet/agent execution workflow; it never gains raw SSH, Docker socket, arbitrary command execution or a second infrastructure manager.
- [x] Use this approval and execution flow (owner decision, 8 December 2026): the Admin panel only records an update request. The operator reviews it in Fleet, which verifies, signs and deploys as it does today, and Fleet's progress is reported back for the panel to show. Release-signing keys and the Fleet vault are never copied into Laravel or onto edge nodes.
- [x] Treat external metadata and release notes as untrusted input. Restrict sources to audited upstream or project-approved mirrors; enforce TLS, artifact verification, trusted signing roots, versioned manifests and protection against arbitrary URL access, replay and unauthorized downgrade.
- [x] Validate engine/connector/OpenResty ABI, rules syntax, supported rule IDs, per-domain tuning/exclusions and mixed-version rollout compatibility before activation. Refuse unsupported version combinations.
- [x] Stage rule-only updates independently when proven safe; if hot activation is unsupported, use normal validated rolling cell replacement. Keep the last valid configuration, rule catalog and engine pair together.
- [x] Record per-edge acknowledgements, revision/digest, actor, update result and drift; alert on failed or stale updates. Display completion only after verified activation, not merely successful download.
- [x] Test invalid signatures, corrupt artifacts, compromised metadata simulation, incompatible rules, connection loss, failed canaries, partial rollouts, rollback and disconnected edges. No unverified artifact must reach execution.

### Stage 3 checkpoint

- **Done:** an administrator requests an update in the panel or API; Fleet lists it, deploys it with its signed manifest and
  rolling upgrade, and reports the release, image, manifest digest and each host's outcome back, or rejects or rolls it
  back. Failed or stalled deployments raise alerts. See [Security updates](operations/security-updates.md).
- **Check, canary, offline:** `updates check` records the newest upstream releases for the panel, `upgrade --canary` holds
  after one host until it is promoted or rolled back, and `--image-archive` serves hosts without registry access. An
  archive is trusted because it matches the digest the operator pinned; there is no separate signed bundle format.
- **Preflight:** each host refuses an older engine or rule set, a WAF image built from another release, a missing tunable
  rule, or a config the image rejects. Run against real local images.
- **One component at a time:** only the managed WAF or upload scanner image changes. Other third-party components move
  with a platform release. Fleet web cannot link a request.
- **Compatibility:** the panel and API list what an update image must match. Whether a given image does is proven by each
  host at preflight, not before.
- **Removed (owner, 9 December 2026):** publishing component images, the canary and rollback run on real hosts, and
  this stage's gate record. Not run: the Component images workflow has not run on GitHub, so no signed component image or SBOM has
  been published. No update, canary or rollback has run on real hosts, so serving continuity and promotion stops are
  covered by Fleet tests only. Accuracy gates run in the workflow, not on the canary host.

## Stage 4: Unified security management and operational resilience

- [x] Extend the existing Filament admin and domain panels, API, authorization policies and service-pool capabilities. Read the required UI skills before frontend work; use the existing design system, translations and accessibility requirements.
- [x] Expose protection, SafeUpload and update settings with consistent validation, previews, stable error codes, idempotency, signed revisions and audited operations. Only administrators can approve platform updates or change engine availability; domain users manage only authorized domains and offered capabilities.
- [x] Reuse existing native firewall, rate limiting, browser challenges, reputation, incident actions and platform rulesets. Do not duplicate them.
- [x] Integrate bounded, redacted security events into Vector, ClickHouse, Grafana, alerts, notifications and log push using existing schemas or additive migrations. Distinguish engine, version, verdict, failure reason and coverage without leaking sensitive request content.
- [x] Keep PostgreSQL for minimal desired state, operational summaries and bounded accounting only; ClickHouse remains the source of truth for detailed telemetry. Serving must not depend on analytics availability.
- [x] Keep all added services private with least privilege, resource limits, health checks, restart policy, mandatory dependencies only when enabled, and tested last-known-good behavior.
- [x] Maintain capability-aware placement and readiness so domains requiring an engine cannot land on unqualified cells. A disabled optional feature must not increase ordinary request cost materially.
- [x] Update hardware sizing from measured memory/CPU overhead including multi-domain workloads, per-cell concurrency and upload scans. Do not claim unmeasured capacity.
- [x] Keep public security responses branded generically; no internal engine names, CDNF diagnostics, rule details or sensitive data.

### Stage 4 checkpoint

- **Panels, API and settings:** reviewed. SafeUpload has no preview call; Observe mode shows its effect first. Update
  requests have none, because the owner deferred previews in the panel.
- **Security events:** edge events carry the inspecting rule set and engine and the upload verdict, reason and scanner
  version. Checked on real cells and ClickHouse up to the log fields, log push and the WAF dashboard query.
- **Placement:** a domain that needs the managed WAF or upload scanning is placed only on a pool that offers it (Laravel
  tests). The pool capability is the operator's statement.
- **Cost when off:** within 3% of v2.4.1 for a cached GET, a miss and a 4 KiB POST
  ([measured](operations/waf-verification-baseline.md#disabled-features)).
- **Sizing:** multi-domain and concurrent upload cost is in [Upload scanning](guides/upload-scanning.md#cost) and
  [Hardware requirements](operations/hardware-requirements.md). More than one scanner CPU was not measured.

### Completion gate {#stage-4-completion-gate}

- [x] Record implementation, all operator/user documentation, automated and runtime integration results, and Playwright visual/accessibility/browser qualification. No unfinished UI, fake health state or hidden unsupported capability.

Gate record, 8 December 2026: implemented and documented for operators and users. Laravel, runtime and outage tests pass,
and the browser specs for every changed screen pass (161 passed, 3 skipped). The scanner has not been deployed by Fleet on
a real host (Stage 2). Details: [Security qualification](operations/security-qualification-2026-12-08.md).

## Stage 5: Production qualification and release

The owner removed the upgrade and rollback check, the staging report and this stage's gate on 9 December 2026. None of
them has run, so nothing here says the security programme is release ready; the
[qualification report](operations/security-qualification-2026-12-08.md) lists what was run.

Test locally and on the existing staging infrastructure. Do not perform a fresh installation, reset persistent volumes, damage
live staging domains or run disruptive failure/load scenarios without a safe isolated target or an appropriate maintenance window.

### Required qualification matrix

| Configuration | Required evidence |
| --- | --- |
| WAF Off | Baseline, native safety, cache/origin behavior |
| Managed CRS | Existing rule coverage, compatibility and cost |
| SafeUpload | Clean/unsafe/unsupported uploads, overload and cleanup |
| OTA security updates | Each engine and rules target, canary, compatibility and rollback |
| All enabled | Combined-load limits and independent failure behavior |

- [x] Reuse existing isolated tests and real-runtime qualification suites; exercise all new API actions, RBAC, tenant isolation, revision acknowledgements and failure paths.
- [x] Run relevant automated tests, static/formatting checks, Compose/config/artifact validation, documentation checks and browser tests. Match test scope to the contract; never report a skipped test as passed.
- [x] Benchmark the configurations on identical hardware, traffic and object sizes, reporting RPS, CPU/request, RAM, P50/P95/P99, tail errors, accuracy and false-positive/negative rates with corpus size and limitations. Use realistic benign traffic and a distinct attack test corpus; verify conclusions against observed origin access.
- [x] Document unsupported cases, residual risks and concrete acceptance thresholds justified by Stage 1 measurements. Do not lower gates to make tests pass.
- [x] Validate control, telemetry and scanner outages, resource exhaustion, policy corruption and update interruption. Ensure no unintended bypass or unbounded resource growth.
- [x] Update README and affected architecture, security, API, deployment, upgrade, troubleshooting, operations and hardware requirements documentation.

## Follow-on work

Added on 8 December 2026 from a platform review. It does not block a release of the security programme. Items are in
priority order and each ships on its own.

### Cache admission limits

- [x] Reproduce on a real cell, then count only requests that can store a new object. Cache hits, bypasses and uncacheable
  methods also spent the domain's per-second admission budget, so a busy domain could stop storing new objects.
- [x] Apply the tighter of the pool cache profile limit and the domain security limit. The profile value always won, so the
  `cache_admissions_per_second` setting and its incident and quarantine values had no effect.
- [x] Skip the admission and variant counters on requests that bypass the cache, and measure the CPU difference.

Done on 9 December 2026: both faults were reproduced on a real cell and `tests/e2e/cache_admission.py` covers the three
items. Behavior is in [Cache](guides/cache.md#when-a-new-object-is-stored). Because the security limit profiles stop at 50
a second, a Large pool now stores at most 50 new objects per domain each second on one cell. The CPU difference was not
resolved: six alternating rounds of bypassed POSTs on a one-CPU cell gave medians of 1,192 µs per request before and
1,243 µs after, inside a spread of 1,038 to 1,461 µs on a shared development host.

### Dashboard correctness

- [x] Check the main number of each cache, origin, traffic, security and usage dashboard against a value computed from the
  seed data.
- [x] Add the four panels that have no fixture entry: three on Usage and billing and the upload scanning panel on WAF.
- [x] Define the origin failure ratio: failed origin requests divided by the requests the edge sent to an origin and timed.

Done on 9 December 2026 on the development stack: the headline checks and row bands of the six dashboards pass
(`tests/browser/grafana/panel-values.spec.ts`), and the alert rule has a unit test. Usage month to date is compared with
the hourly rollup because raw events are kept for seven days.

### Domain delivery status

- [x] Show on the domain page and API whether the latest change is live: desired and applied revision, edges still
  pending, certificate state, the failing step and the next action. Reuse existing operations and acknowledgements.

Done on 9 December 2026: the **Latest change** card and `GET /api/domains/{domain}/delivery-status` have feature and
browser tests. `tests/e2e/edge_distribution.py` checks them on the running development stack: the status is pending with
the edge step pending before any edge acknowledges, then reports DNS live and an applied edge revision with no failing
step. The test edges acknowledge one revision by hand and a managed certificate stays pending without an ACME server, so
the overall `live` state is covered by the feature tests, not by that run.

### Cache decision explanation

- [x] For a given URL and method, show the matched cache rule, the effective cache key inputs and why the response would
  or would not be stored. Use the same key vectors as the runtime and label the result as a prediction.

Done on 9 December 2026: **Explain cache decision** on the domain page and `GET /api/domains/{domain}/cache/explain`. The
key comes from the same `CacheKey` as purge; the admission rules are a PHP port of the runtime's, so the result is
labelled a prediction. `CacheDecisionExplanationTest` and the browser spec `cache-explanation.spec.ts` pass. The
prediction was compared with a live cell on 9 December 2026: `tests/e2e/cache_decision_parity.py` runs 17 requests
and 2 key pairs from `core/tests/Fixtures/cache_decision_cases.json` on a real cell, and `CacheDecisionExplanationTest`
checks the prediction against the same file, so both must give the recorded outcome. All matched. The cases cover method,
cookies, Authorization and Range, origin headers, status TTLs, cache rules and the query policy; development mode and
lifetimes in seconds are covered by the feature tests only.

## Analytics and observability

Admitted by the owner on 8 December 2026. It is separate from the security programme and does not block its release. The
goal is that both panels answer why a site is slow or failing, not only how much traffic it had.

Rules for every item:

- Improve the existing Analytics, Telemetry and overview pages. The Logs page below is the only new page.
- Domain users and administrators share the same components. Users see only their assigned domains and never edge, cell or
  internal names in the new views. Comparing edges, pools and domains is for administrators.
- Queries keep today's bounds: raw events at most 24 hours per query and kept 7 days, masked client addresses, a deadline
  per component, and an outage message that never affects serving.
- No query language, no SQL entry, no new datastore and no telemetry stream through Laravel.

The first three items come first, in this order.

### Response time

- [x] Show P50, P95 and P99 of total response time and origin response time, with the number of requests measured, from
  the existing rollups over the selected range. Paths are not in the rollups, so the path breakdown reads at most 24 hours
  of raw events.
- [x] Break them down by hostname, path and country, and for administrators by edge.
- [x] Say in the panel that total time includes sending the response to the client. Leave out rows with no recorded timing
  instead of counting them as zero.
- [x] Offer the same numbers from the domain and administrator analytics APIs.
- [x] Measure the queries on a seeded high-volume dataset and keep them inside the component deadline.

Done on 8 December 2026 and merged into `dev` on 9 December 2026. The query timing run on a seeded ClickHouse and the
Playwright specs passed before the merge; the Laravel tests and static analysis passed again after it. See
[Analytics](guides/analytics.md).

### Origin and cache diagnosis for domain users

Administrators already have these views on Telemetry.

- [x] Give domain users origin failures by hostname, origin error reasons, slowest origins and failed paths.
- [x] Give them cache outcomes, and the hostnames and paths that most often miss or bypass the cache.
- [x] Reuse the existing administrator queries with the user's domain scope, and test that no other domain's rows appear.

Done on 9 December 2026 as the **Cache and origin** card on the domain Analytics page, using the administrator focus queries.
The same tables moved the cache breakdown there, so cache outcomes appear once. `tests/e2e/analytics_diagnosis.py` checks
the numbers on a real ClickHouse, and `tests/browser/specs/analytics-diagnosis.spec.ts` passes its visual and
accessibility checks.

### Click to filter

- [x] Choosing a status code, country, hostname or path filters the whole page. Active filters are visible, removable and
  kept in the URL.
- [x] Choosing a point on a chart narrows the time range to it. This needs a range with hours, not only dates.
- [x] A component that cannot apply a filter, such as an hourly total filtered by path, says so and never shows
  unfiltered numbers as filtered.

Done on 9 December 2026. `AnalyticsClickFilterTest` covers the filters, invalid values and the notices;
`tests/e2e/click_filters.py` checks the narrowing against seeded values on a real ClickHouse; the browser spec
`analytics-click-filters.spec.ts` passes its visual and accessibility checks. A chart point can only be chosen with a
pointer; the time range fields give the keyboard the same narrowing. See [Click to filter](guides/analytics.md#click-to-filter).

### Logs page

- [x] One Logs page in each panel with typed filters (field, operator, value) grouped by request, client, response, cache,
  origin and security.
- [x] A chart of outcomes (blocked, served from cache, served by origin) that narrows the range.
- [x] Rows that expand to every stored field the viewer may see, a column picker, and cursor paging.
- [x] The log APIs accept the same typed filters.

The page has no live mode (owner, 9 December 2026). Anyone who needs a live stream uses log push.

Done on 9 December 2026: the page is **Request logs** in both panels, and the chart also counts requests the edge answered
itself so that its totals add up. The feature tests, the filter check against seeded events on ClickHouse and the
Playwright visual and accessibility checks passed. See [Request logs](guides/logs.md).

### Comparison and alerts

- [x] Compare the domain Analytics numbers with the previous period, as the administrator overview does.
- [x] Alert on a jump in server errors or in response time through the existing notifications, with a minimum request
  count and no repeat while the condition lasts. Origin error and security mitigation alerts already exist.

Done on 9 December 2026 on the development stack: the summary on the domain Analytics page compares each total with the previous period, and `cdnf:notifications:traffic-jumps` notifies on server error and response time jumps. `TrafficJumpAlertTest` and `AnalyticsComparisonTest` pass, and `tests/e2e/traffic_jumps.py` checks the jump query and the previous-period summary against seeded values on a real ClickHouse.

### Completion gate {#analytics-completion-gate}

- [x] For each item record implementation, documentation, automated tests including tenant isolation, a real ClickHouse
  check of the numbers against seeded values, and Playwright visual and accessibility results.

Recorded on 9 December 2026, separately for each result:

| Item | Implementation and docs | Automated tests | Real ClickHouse | Browser |
| --- | --- | --- | --- | --- |
| Diagnosis, logs, response time | done, guides updated | feature tests | `analytics_diagnosis.py` and the response time and log checks | specs pass |
| Comparison and alerts | done, guide updated | `AnalyticsComparisonTest`, `TrafficJumpAlertTest` | `traffic_jumps.py` | the summary renders in `domain-dashboard.spec.ts`; the comparison line has no snapshot |
| Click to filter | done, guide updated | `AnalyticsClickFilterTest`, including a domain the user is not assigned to never being queried | `click_filters.py` | `analytics-click-filters.spec.ts`, visual and accessibility |

Limits: the browser suite answers the hourly rollup from a stand-in, so the numbers there prove the wiring, not the
queries. A chart point is pointer-only. The full browser suite was not run, only the specs that cover the changed screens.

## Deferred scope

Scheduled or automatic updates, and staging or previewing an update in the panel (owner, 8 December 2026: the panel only
records a request and Fleet deploys it, so these would add a second control path for little gain).

Machine learning detection in any form, until a candidate passes the
[thresholds](operations/security-acceptance-thresholds.md) in a new owner-admitted proposal. No new WAF engine, standalone
third-party dashboard, or platform feature beyond the follow-on work and the analytics and observability work above is
admitted by this roadmap.

Bot scoring, shared reputation enforcement and an interactive CAPTCHA. Reputation stays in shadow mode: two cells on one
edge and a single domain can currently band a client, so any proposal to act on a band must first require independent
edges and domains and measured false positives.

Origin shield, HTTP/3, and a rewrite of the documentation site or of all dashboards.

## Definition of done

An optional, self-hosted security suite keeps the existing ModSecurity/CRS protection and adds SafeUpload
and administrator-requested verified security updates. All admitted capabilities are integrated into the native platform with
bounded resource use, independent permissions, predictable failure behavior, signed deployment and rollback, measured
security and performance, current documentation and no mandatory commercial or vendor cloud dependency.
