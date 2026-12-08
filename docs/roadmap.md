---
title: CDNFoundry roadmap
description: A measured managed WAF, safe file uploads and administrator-requested security updates, in five stages.
---

# CDNFoundry roadmap

**Status, 8 December 2026: Stages 1, 2 and 3 in progress.** This is the current owner-admitted programme. It replaces the completed
platform assistant roadmap, whose history stays in git. The contract changes below are in `AGENTS.md`. Work happens on
`dev`, in bounded increments. Commit and push only on owner request.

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
- **Open:** the gate record.

### Completion gate {#stage-1-completion-gate}

- [ ] Record implementation and documentation status, automated and real-runtime regression results, browser status (or justified not applicable), and baseline measurements. All mandatory gates pass before release.

## Stage 2: SafeUpload

- [ ] Deploy ClamAV as an optional independent, resource-bounded local scanning service using the existing Fleet release model. Keep its socket private; do not expose an unauthenticated public scanner.
- [x] Integrate native streaming-safe/bounded file validation and `clamd` scanning without adding a default per-domain service.
- [x] Support multipart uploads and explicitly configured raw binary upload endpoints; identify unsupported upload formats rather than claiming coverage. Files split across several requests (resumable and chunked-upload protocols, object-storage multipart) cannot be judged per request: reject them on protected endpoints in Block mode and report them as unsupported.
- [x] Inspect complete files before transmitting any protected upload body to the origin in blocking mode. Ensure multipart requests are not partially forwarded before all required file verdicts are available.
- [x] Check file signatures, detected MIME type, extensions, prohibited executable formats, configured allow/deny lists, individual and aggregate size limits and maximum file count.
- [x] Bound archive nesting, decompressed size, expansion ratio, temporary storage, concurrent scans, queue lengths, scan duration and per-domain admission. Handle encrypted archives, malformed uploads and unscannable files explicitly.
- [x] Provide Off, Observe and Block modes with scoped endpoint/method settings. Define deterministic behavior for unsupported types, oversized files, scanner failures, stale signatures, disk exhaustion and timeouts; protected blocking uploads must fail safely rather than bypass scanning.
- [ ] Keep temporary files private, with safe random names and guaranteed cleanup on success, failure, disconnect and restart; do not log or permanently retain uploaded contents.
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
- **Open:** the gate record.
- **Unchecked boxes:** the scanner has not been deployed by Fleet on a real host, and temporary files are private and
  removed, but Nginx numbers them instead of naming them randomly.

### Completion gate {#stage-2-completion-gate}

- [ ] Record implementation, documentation, automated and real-runtime scanning/cleanup/security/performance results, and browser qualification. Confirm detected or unscannable protected uploads never reach the origin in blocking mode.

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
- [ ] Download/build/verify artifacts outside the serving path. Never compile production binaries, mutate running containers, or install unsigned remote code on a live edge. Pin source and dependencies, verify provenance and licenses, generate SBOMs and publish signed compatible artifacts.
- [x] Validate engine/connector/OpenResty ABI, rules syntax, supported rule IDs, per-domain tuning/exclusions and mixed-version rollout compatibility before activation. Refuse unsupported version combinations.
- [x] Stage rule-only updates independently when proven safe; if hot activation is unsupported, use normal validated rolling cell replacement. Keep the last valid configuration, rule catalog and engine pair together.
- [ ] Dry-run with representative traffic and regression fixtures, canary on a designated staging cell/pool, enforce health and accuracy gates, then roll out in bounded batches. Activate qualified replacement before draining previous targets.
- [ ] Preserve serving continuity, cache, TLS and domain policy. Stop promotion on errors, unhealthy readiness, material detection regressions or agreed performance-budget violations; support rollback to the previous signed compatible release.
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
- **Unchecked, not run:** the Component images workflow has not run on GitHub, so no signed component image or SBOM has
  been published. No update, canary or rollback has run on real hosts, so serving continuity and promotion stops are
  covered by Fleet tests only. Accuracy gates run in the workflow, not on the canary host.

### Completion gate {#stage-3-completion-gate}

- [ ] Record implementation, administrator/operator documentation, automated and real staging update/rollback/security tests, and browser qualification. Demonstrate the full Admin Panel workflow for each required WAF update target and actual running versions. All mandatory gates pass before production rollout.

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
- **Open:** the gate record.

### Completion gate {#stage-4-completion-gate}

- [ ] Record implementation, all operator/user documentation, automated and runtime integration results, and Playwright visual/accessibility/browser qualification. No unfinished UI, fake health state or hidden unsupported capability.

## Stage 5: Production qualification and release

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

- [ ] Reuse existing isolated tests and real-runtime qualification suites; exercise all new API actions, RBAC, tenant isolation, revision acknowledgements and failure paths.
- [ ] Run relevant automated tests, static/formatting checks, Compose/config/artifact validation, documentation checks and browser tests. Match test scope to the contract; never report a skipped test as passed.
- [ ] Benchmark the configurations on identical hardware, traffic and object sizes, reporting RPS, CPU/request, RAM, P50/P95/P99, tail errors, accuracy and false-positive/negative rates with corpus size and limitations. Use realistic benign traffic and a distinct attack test corpus; verify conclusions against observed origin access.
- [x] Document unsupported cases, residual risks and concrete acceptance thresholds justified by Stage 1 measurements. Do not lower gates to make tests pass.
- [ ] Validate control, telemetry and scanner outages, resource exhaustion, policy corruption and update interruption. Ensure no unintended bypass or unbounded resource growth.
- [ ] Verify upgrade and rollback from the existing release with existing domains, profiles and configuration preserved. Complete third-party license, dependency, provenance and SBOM review.
- [ ] Update README and affected architecture, security, API, deployment, upgrade, troubleshooting, operations and hardware requirements documentation.
- [ ] Produce a sanitized stage qualification report with commit, pinned versions/digests, topology, workload, actual outcomes, limitations and rollback results. Do not publish real customer domains, IPs, credentials, tokens, raw bodies or secrets.

### Completion gate {#stage-5-completion-gate}

- [ ] Record implementation, documentation, automated and real-runtime tests, browser suite status, failed/skipped checks and release readiness independently. No stage is complete with a failed mandatory gate. Keep unqualified blocking features disabled; do not tag or publish a release without owner authorization.

## Deferred scope

Scheduled or automatic updates, and staging or previewing an update in the panel (owner, 8 December 2026: the panel only
records a request and Fleet deploys it, so these would add a second control path for little gain).

Machine learning detection in any form, until a candidate passes the
[thresholds](operations/security-acceptance-thresholds.md) in a new owner-admitted proposal. No new WAF engine, standalone
third-party dashboard, or unrelated platform feature is admitted by this roadmap.

## Definition of done

A production-qualified, optional, self-hosted security suite keeps the existing ModSecurity/CRS protection and adds SafeUpload
and administrator-requested verified security updates. All admitted capabilities are integrated into the native platform with
bounded resource use, independent permissions, predictable failure behavior, signed deployment and rollback, measured
security and performance, current documentation and no mandatory commercial or vendor cloud dependency.
