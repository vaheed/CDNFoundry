---
title: CDNFoundry roadmap
description: Native adaptive application security, independently updateable WAF engines, distributed learning and safe file uploads, in eight stages.
---

# CDNFoundry roadmap

**Status, 8 December 2026: Stages 1, 5 and 6 in progress; Stages 2 to 4 closed after a no-go for machine learning.** This is the current owner-admitted programme. It replaces the completed
platform assistant roadmap, whose history stays in git. The contract changes below are now in `AGENTS.md`. Work happens on
`dev`, in bounded increments. Commit and push only on owner request.

## Objective

Extend CDNFoundry with a native, production-qualified security stack that retains ModSecurity and OWASP CRS, adds
open-appsec machine-learning detection and adaptive learning, synchronizes learning across authorized PoPs, and protects
file uploads with ClamAV and native validation. Give authorized administrators the ability to update security engines,
rules and models over the air without a manual platform reinstall.

**Priorities:** security first, performance second, simplicity third.

Before implementation, audit the current dev branch and reconcile overlapping requirements with existing functionality.
Do not rewrite working features unnecessarily. Every new capability is optional and disabled by default; existing deployments
and security settings remain functional.

### Contract changes

`AGENTS.md` and this programme disagreed in these places. Its "Application security programme" section settles them.

| Contract rule today | What this programme needs | Before |
| --- | --- | --- |
| Artifacts are derived from PostgreSQL and rebuildable | Learned state cannot be rebuilt; it needs its own backup, retention, restore and deletion rules | Stage 3 |
| No microservices or second backend | A private learning synchronization service and a local scanner, each admitted by name | Stage 4 and Stage 5 |
| No per-domain process, server block or reload | Per-domain learning and policy that stay data-driven, with coalesced reloads | Stage 2 |
| Fleet owns releases, images and signing; the panels never edit infrastructure | Panels record update intent; Fleet still verifies, signs and deploys | Stage 6 |
| Security decisions never pass through Laravel | Unchanged. Add that bounded local inference on edge cells is allowed; the platform assistant stays outside the serving plane | Stage 2 |

### Order and dependencies

- Stage 1 comes first and sets the thresholds that later stages are judged against.
- Stages 2, 3 and 4 depend on each other in that order and all depend on the Stage 2 feasibility decision.
- Stage 5 and the Managed WAF and ClamAV parts of Stage 6 do not depend on ML. They continue if ML is stopped, and the owner may
  schedule them earlier: rule and signature updates are the most time-critical security work here.
- Stages 7 and 8 apply to whatever has passed its gate. A stage may ship in a release with its feature disabled.

### Technology and licensing

| Capability | Technology | License / condition |
| --- | --- | --- |
| Managed WAF | ModSecurity and OWASP CRS | Apache 2.0 |
| Machine Learning WAF | open-appsec core, Attachment and Basic ML Model | Apache 2.0; qualification required |
| Adaptive learning | open-appsec Learning Engine | Apache 2.0 |
| Distributed learning | SmartSync and native CDNFoundry integration | Apache 2.0 |
| SafeUpload | Independent ClamAV daemon and native validation | GPL-2.0 and Apache 2.0 respectively |

- [ ] Preserve the Apache 2.0 license of CDNFoundry and applicable third-party copyright, license, notice and source-distribution obligations.
- [ ] Audit actual pinned dependencies, model artifacts, signatures, images and their redistribution rights. Do not assume a repository license covers every downloadable component.
- [ ] Require no paid subscription, external account, SaaS management service, vendor API key or mandatory runtime cloud connection.
- [ ] Keep all serving, inference, learning, synchronization and file scanning self-hosted and CPU-only. Optional public update downloads must never be a serving dependency.
- [ ] Exclude proprietary/Premium capabilities and the Advanced ML Model from the official release unless their redistribution, commercial use and independent operation are separately verified and owner-admitted. The free Basic model is not automatically production-qualified.
- [ ] Keep Coraza out of scope. Do not introduce a second panel, backend, general plugin runtime or new infrastructure stack unrelated to this programme.

## Stage 1: Managed WAF baseline and security contract

- [x] Audit the existing ModSecurity/CRS build, scoring listener, inline fallback, signed per-domain configuration, service-pool capability checks and rule catalog.
- [x] Preserve the existing Off, Observe, Recommended and High sensitivity profiles (stored as `off`, `monitor`, `balanced`, `strict`), managed rule tuning, scoped exclusions, attack scores, security events, rate limits, challenge and incident controls.
- [x] Preserve request safety checks, trusted-client identity, per-domain resource budgets and rejection of unsupported or incomplete inspection.
- [x] Verify complete entity inspection for HTTP/1.1 content-length and chunked requests, HTTP/2, JSON, XML, multipart, disk-buffered bodies and supported content encodings. Do not introduce a bypass when scoring, parsing or buffering fails.
- [x] Reuse existing telemetry and deployment paths. Preserve bounded redaction, cache behavior, origin validation and last-known-good artifacts.
- [x] Measure WAF Off and existing CRS profiles on the same hardware with realistic cache hits, misses, API bodies and multiple domains. Record RPS, CPU per request, RSS, P50/P95/P99, timeouts, errors, detection accuracy and false positives.
- [ ] Optimize verified bottlenecks without reducing inspection coverage or weakening safeguards; avoid duplicate scoring or repeated body parsing unless explicitly required and measured.
- [x] Before any engine work, write down the numeric acceptance thresholds for later stages (detection rate on a fixed attack corpus, false positives on a fixed benign corpus, added P95/P99 latency, CPU and memory per cell). Version both corpora. Changing a threshold later needs owner approval and a stated reason.
- [x] Make a service pool WAF change safe on a loaded fleet before adding engines. Today it re-reconciles every proxied domain, not only the pool's, on the same queue as customer changes; the operation reports success once the work is queued; and nothing stops an administrator removing WAF capability that domains depend on. Reconcile only affected domains without delaying customer changes, report success only after edges acknowledge, and refuse a change that would leave a domain with no capable pool.
- [x] Establish a versioned security capability and verdict contract for CRS, ML and SafeUpload. Distinguish allowed, detected, blocked, skipped, unsupported, timed out and failed inspection; do not equate unknown with clean.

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
- **Bottleneck:** the second scoring pass now runs only when a log-only rule matched
  ([measured](operations/waf-verification-baseline.md#log-only-single-pass)).
- **Open:** the gate record. One box stays unchecked: only the log-only bottleneck was worked on, and a 1 MiB body still
  completes no request at saturation on Observe or Recommended.

### Completion gate {#stage-1-completion-gate}

- [ ] Record implementation and documentation status, automated and real-runtime regression results, browser status (or justified not applicable), and baseline measurements. All mandatory gates pass before Stage 2.

## Stage 2: Machine Learning WAF

**Closed, 8 December 2026: no-go.** The agent needs the vendor's cloud to start inspecting. See the
[feasibility record](operations/ml-waf-feasibility.md). The items below are not admitted and stay unchecked.

Start with a time-boxed feasibility check and record a go or no-go decision before further integration. It is a no-go if the
Attachment cannot be built against the pinned runtime, the agent needs a cloud connection or unrestricted host IPC, the model
cannot be redistributed, or the Stage 1 thresholds are clearly out of reach. After a no-go, Stages 3 and 4 are closed as not
admitted, and the platform ships no partial ML mode.

- [ ] Qualify the open-appsec Attachment against the exact pinned OpenResty/NGINX and Alpine image, including Lua module ordering, ABI compatibility, worker lifecycle and internal redirects.
- [ ] Integrate a bounded local Nano Agent without a default per-domain process or container. Establish a cell- or edge-scoped placement model through measurement; preserve IPC, tenant and cell isolation. Do not use unrestricted host IPC merely for convenience.
- [ ] Build from pinned, audited sources, using the Basic model only for initial Observe/Learn qualification. No remote inference or general-purpose LLM is involved.
- [ ] Measure how domain count affects policy size, reload time, memory and request cost, and publish the supported number of ML-enabled domains per cell. A domain change must not cause its own reload.
- [ ] Render validated open-appsec policies from authorized desired state and signed edge artifacts; reject unmanaged configuration edits and preserve the last valid state.
- [ ] Add administrator-controlled engine availability per service pool and domain selection only for engines actually qualified and available on its placement targets.
- [ ] Support the engine modes in the table below; keep current CRS behavior as the default for existing domains.
- [ ] Allow domains with different engines in one pool only after measuring how an expensive engine affects its neighbours on the same cell and host; until then, offer ML and Hybrid on separate pools.
- [ ] Before an engine is turned on for a pool or domain, show the affected domains and the expected CPU and memory against measured headroom, and require confirmation when headroom is not enough.
- [ ] Independently represent CRS rule IDs and anomaly points, ML confidence/categories (only where supported), engine versions, and inspection status. Do not invent scores or silently conflate the engines' scales.
- [ ] Apply the native request safety and firewall layers regardless of engine selection. A block by an enforcing engine cannot be undone by an allow from another engine or by cache rules.
- [ ] Keep inspection before cache/origin forwarding, and avoid duplicated inspections unless intentionally using Hybrid mode. Do not buffer or scan large cache responses, HLS segments or downloads by default.
- [ ] Define explicit timeouts, bounded admission, queue sizes, health probes and failure behavior. A blocking engine failure must never silently allow uninspected traffic; use an independently qualified fallback only when it satisfies the configured policy, otherwise reject safely.
- [ ] Prove that local agent crash, restart, overload, incompatible policy, model corruption and disabled functionality cannot silently bypass protection or exhaust general edge resources.

### Required engine modes

| Engine | Initial behavior | Production availability |
| --- | --- | --- |
| Off | Existing native safeguards remain active | Existing behavior |
| Managed WAF | Existing ModSecurity / CRS profiles | Existing behavior |
| ML WAF | Observe / Learn only until qualified | Blocking only after explicit release gate |
| Hybrid | CRS enforcement plus ML observation | Dual enforcement only after qualification |

### Completion gate {#stage-2-completion-gate}

- [ ] Record implementation, operator/user documentation, automated and real-runtime compatibility/security/performance results and browser qualification. Keep unsupported modes disabled and visible as unavailable.

## Stage 3: Adaptive learning

**Closed, 8 December 2026: not admitted**, following the Stage 2 no-go.

- [ ] Configure per-domain learning through the open-appsec engine, using stable identities that include tenant and immutable domain identity rather than only hostnames.
- [ ] Learn endpoint, parameter and behavioral characteristics only within the authorized domain. Prevent shared models or state from leaking information between unrelated domains.
- [ ] Preserve bounded learning state across restarts, rollbacks, cell movement and normal upgrades; verify format compatibility and migration.
- [ ] Expose learning state, maturity, last update, data coverage and health through supported engine interfaces. Distinguish disabled, learning, observing, qualified, paused and failed states.
- [ ] Support authorized pause, resume, reset and deletion, with audit events and explicit confirmation for destructive operations.
- [ ] Evaluate tuning suggestions in Observe mode and require explicit authorized approval for changes that could weaken protection. No automatic allowlist creation from unusual traffic.
- [ ] Measure and protect against training-data poisoning, unusual bursts, deliberate evasion and malicious traffic contaminating learned baselines. Keep unsafe or ambiguous data out of trusted updates where the engine supports it; document and gate unresolved limitations.
- [ ] Verify exactly what learning artifacts contain. Minimize and redact sensitive values; never persist passwords, authorization headers, cookies, plaintext secrets or raw request bodies in shared learning state. Prevent any vendor telemetry or cloud enrollment in standalone mode.
- [ ] Enforce per-domain/cell storage, cardinality, CPU, memory and update-rate bounds; clean up state upon domain deletion.
- [ ] Require representative coverage, a holdout traffic corpus and independently measured detection quality before enabling ML prevention. Time spent learning alone does not establish readiness.

### Completion gate {#stage-3-completion-gate}

- [ ] Record implementation, documentation, automated and real-runtime learning/poisoning/privacy results, and browser qualification. Any unverified protection or isolation remains disabled.

## Stage 4: Distributed learning

**Closed, 8 December 2026: not admitted**, following the Stage 2 no-go.

- [ ] Audit SmartSync, SmartSync Shared Files and any required tuning/storage components. Reuse their supported protocols and data formats when feasible; avoid a custom model-merging implementation unless a genuine need is demonstrated.
- [ ] Integrate a minimal private synchronization service with existing Fleet, Edge Agent and control-plane authorization. Keep Laravel and synchronization entirely outside the synchronous request path.
- [ ] Allow only authorized edges serving the same domain to exchange compatible learning state, using authenticated private transport and explicit tenant/domain scoping.
- [ ] Apply size, concurrency, retention and synchronization bandwidth limits. Use incremental/coalesced updates where supported.
- [ ] Validate artifact identity, schema, version, model compatibility, integrity and provenance before activation. Reject malformed, stale, mis-scoped and replayed state.
- [ ] Test convergence, conflicts, concurrent updates, disconnection, edge movement, domain deletion, model upgrades and rollback. Preserve last-known-good state and continue local serving during synchronization/control outages.
- [ ] Support operator visibility into learning sync freshness, failures, compatibility and authorized targets. Do not copy raw telemetry or unbounded learning history into PostgreSQL.
- [ ] Store only minimal desired-state and operational references in existing control storage; use bounded dedicated learning storage where necessary and document its backup, retention and recovery.
- [ ] Verify that removal or reassignment revokes access, clears obsolete state as appropriate and cannot resurrect deleted learning artifacts.

### Completion gate {#stage-4-completion-gate}

- [ ] Record implementation, documentation, automated and real multi-edge isolation/convergence/recovery tests, and browser qualification. All mandatory gates pass before distributed prevention is offered.

## Stage 5: SafeUpload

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

### Stage 5 checkpoint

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

### Completion gate {#stage-5-completion-gate}

- [ ] Record implementation, documentation, automated and real-runtime scanning/cleanup/security/performance results, and browser qualification. Confirm detected or unscannable protected uploads never reach the origin in blocking mode.

## Stage 6: Administrator-controlled over-the-air security updates

The platform administrator must be able to check, download, validate, schedule, deploy and roll back security updates
from the Admin Panel without manually rebuilding or reinstalling the entire platform. Updates remain optional; no external
vendor account or proprietary update service is required. Fleet retains ownership of infrastructure and signed release deployment.

**Scope (owner, 8 December 2026):** the panel is for security components (ModSecurity, the CRS rules, ClamAV, and open-appsec
if it is ever admitted). The platform as a whole is upgraded only with Compose and Fleet.

### Update coverage

| Update target | Delivery mechanism |
| --- | --- |
| OWASP CRS rules and rule catalog | Versioned, verified, signed rules artifact or compatible signed runtime release |
| ModSecurity core and NGINX connector | Compatible, digest-pinned signed edge runtime image |
| open-appsec engine and Attachment | Compatible, digest-pinned signed edge runtime and agent release |
| open-appsec Basic ML Model and learning schema | Versioned, validated, compatible signed model/runtime artifacts |
| SmartSync and related services | Compatible signed service release |
| ClamAV engine | Compatible, digest-pinned signed scanner release |
| ClamAV signature database | Verified, versioned signature update |

### Update management and supply-chain controls

- [ ] Expose installed, available, staged and desired versions, published changelogs where available, artifact hashes, source, compatibility, release dates and fleet deployment progress to authorized administrators.
- [ ] Provide check for updates, download/stage, preview, approval, schedule, pause/cancel before activation, deploy to canary, promote, and rollback controls. Support manual import of signed update bundles for air-gapped installations.
- [ ] Support optional scheduled checks and explicit opt-in automated updates through administrator policy, approved channels, maintenance windows and bounded rollout. Never force an unreviewed upgrade or silently change protection.
- [x] Preserve signed, digest-pinned Fleet release manifests. The Admin Panel submits authenticated, audited update intent to a supported, narrowly scoped Fleet/agent execution workflow; it never gains raw SSH, Docker socket, arbitrary command execution or a second infrastructure manager.
- [x] Use this approval and execution flow (owner decision, 8 December 2026): the Admin panel only records an update request. The operator reviews it in Fleet, which verifies, signs and deploys as it does today, and Fleet's progress is reported back for the panel to show. Release-signing keys and the Fleet vault are never copied into Laravel or onto edge nodes.
- [ ] Treat external metadata and release notes as untrusted input. Restrict sources to audited upstream or project-approved mirrors; enforce TLS, artifact verification, trusted signing roots, versioned manifests and protection against arbitrary URL access, replay and unauthorized downgrade.
- [ ] Download/build/verify artifacts outside the serving path. Never compile production binaries, mutate running containers, or install unsigned remote code on a live edge. Pin source and dependencies, verify provenance and licenses, generate SBOMs and publish signed compatible artifacts.
- [ ] Validate engine/connector/OpenResty ABI, rules syntax, supported rule IDs, per-domain tuning/exclusions, learning artifact schemas and mixed-version rollout compatibility before activation. Refuse unsupported version combinations.
- [ ] Stage rule-only updates independently when proven safe; if hot activation is unsupported, use normal validated rolling cell replacement. Keep the last valid configuration, rule catalog and engine/model pair together.
- [ ] Dry-run with representative traffic and regression fixtures, canary on a designated staging cell/pool, enforce health and accuracy gates, then roll out in bounded batches. Activate qualified replacement before draining previous targets.
- [ ] Preserve serving continuity, cache, TLS and domain policy. Stop promotion on errors, unhealthy readiness, material detection regressions or agreed performance-budget violations; support rollback to the previous signed compatible release.
- [ ] Record per-edge acknowledgements, revision/digest, actor, update result and drift; alert on failed or stale updates. Display completion only after verified activation, not merely successful download.
- [ ] Test invalid signatures, corrupt artifacts, compromised metadata simulation, incompatible rules/models, connection loss, failed canaries, partial rollouts, rollback and disconnected edges. No unverified artifact must reach execution.

### Stage 6 checkpoint

- **Done:** an administrator requests an update in the panel or API; Fleet lists it, deploys it with its signed manifest and
  rolling upgrade, and reports the release, manifest digest and outcome back, or rejects or rolls it back. The panel shows the
  versions the fleet reports, and failed or stalled deployments raise alerts. See [Security updates](operations/security-updates.md).
- **One component at a time:** `upgrade --request ... --image ...` changes only the managed WAF or upload scanner image of
  the running release, touches only edge hosts, and rolls back the same way. Covered by Fleet tests, not run on real hosts.
  No job publishes rebuilt WAF images yet, and other third-party components cannot be updated on their own.
- **Not built:** checking upstream for new versions, staging and previewing in the panel, scheduling or automatic updates,
  a canary choice in the request, manual import of update bundles, rule-only updates, SBOMs, and linking a request in Fleet web.
- **Not run:** an upgrade and rollback driven by a request on real hosts, and the failure cases listed above.

### Completion gate {#stage-6-completion-gate}

- [ ] Record implementation, administrator/operator documentation, automated and real staging update/rollback/security tests, and browser qualification. Demonstrate the full Admin Panel workflow for each required WAF update target and actual running versions. All mandatory gates pass before production rollout.

## Stage 7: Unified security management and operational resilience

- [ ] Extend the existing Filament admin and domain panels, API, authorization policies and service-pool capabilities. Read the required UI skills before frontend work; use the existing design system, translations and accessibility requirements.
- [ ] Expose protection, learning, SafeUpload and update settings with consistent validation, previews, stable error codes, idempotency, signed revisions and audited operations. Only administrators can approve platform updates or change engine availability; domain users manage only authorized domains and offered capabilities.
- [ ] Reuse existing native firewall, rate limiting, browser challenges, reputation, incident actions and platform rulesets. Do not duplicate these in open-appsec.
- [ ] Integrate bounded, redacted security events into Vector, ClickHouse, Grafana, alerts, notifications and log push using existing schemas or additive migrations. Distinguish engine, version, verdict, failure reason and coverage without leaking sensitive request content.
- [ ] Keep PostgreSQL for minimal desired state, operational summaries and bounded accounting only; ClickHouse remains the source of truth for detailed telemetry. Serving must not depend on analytics availability.
- [ ] Keep all added services private with least privilege, resource limits, health checks, restart policy, mandatory dependencies only when enabled, and tested last-known-good behavior.
- [ ] Maintain capability-aware placement and readiness so domains requiring an engine cannot land on unqualified cells. A disabled optional feature must not increase ordinary request cost materially.
- [ ] Update hardware sizing from measured memory/CPU overhead including multi-domain workloads, per-cell concurrency, upload scans and synchronization. Do not claim unmeasured capacity.
- [ ] Keep public security responses branded generically; no internal engine names, CDNF diagnostics, rule details or sensitive data.

### Completion gate {#stage-7-completion-gate}

- [ ] Record implementation, all operator/user documentation, automated and runtime integration results, and Playwright visual/accessibility/browser qualification. No unfinished UI, fake health state or hidden unsupported capability.

## Stage 8: Production qualification and release

Test locally and on the existing staging infrastructure. Do not perform a fresh installation, reset persistent volumes, damage
live staging domains or run disruptive failure/load scenarios without a safe isolated target or an appropriate maintenance window.

### Required qualification matrix

| Configuration | Required evidence |
| --- | --- |
| WAF Off | Baseline, native safety, cache/origin behavior |
| Managed CRS | Existing rule coverage, compatibility and cost |
| ML Observe / Learn | Detection quality, coverage, maturity and privacy |
| ML Prevent (only if qualified) | Detection accuracy, false positives and explicit failure handling |
| Hybrid | Combined verdict correctness and processing overhead |
| Distributed learning | Multi-PoP convergence, isolation, recovery and revocation |
| SafeUpload | Clean/unsafe/unsupported uploads, overload and cleanup |
| OTA security updates | Each engine/rules/model target, canary, compatibility and rollback |
| All enabled | Combined-load limits and independent failure behavior |

- [ ] Reuse existing isolated tests and real-runtime qualification suites; exercise all new API actions, RBAC, tenant isolation, revision acknowledgements and failure paths.
- [ ] Run relevant automated tests, static/formatting checks, Compose/config/artifact validation, documentation checks and browser tests. Match test scope to the contract; never report a skipped test as passed.
- [ ] Benchmark the configurations on identical hardware, traffic and object sizes, reporting RPS, CPU/request, RAM, P50/P95/P99, tail errors, accuracy and false-positive/negative rates with corpus size and limitations. Use realistic benign traffic and a distinct attack test corpus; verify conclusions against observed origin access.
- [ ] Document unsupported cases, residual risks and concrete acceptance thresholds justified by Stage 1 measurements. Do not lower gates to make tests pass.
- [ ] Validate control, telemetry, scanner, inference and synchronization outages, resource exhaustion, policy corruption and update interruption. Ensure no unintended bypass or unbounded resource growth.
- [ ] Verify upgrade and rollback from the existing release with existing domains, profiles and configuration preserved. Complete third-party license, dependency, provenance and SBOM review.
- [ ] Update README and affected architecture, security, API, deployment, upgrade, troubleshooting, operations and hardware requirements documentation.
- [ ] Produce a sanitized stage qualification report with commit, pinned versions/digests, topology, workload, actual outcomes, limitations and rollback results. Do not publish real customer domains, IPs, credentials, tokens, raw bodies or secrets.

### Completion gate {#stage-8-completion-gate}

- [ ] Record implementation, documentation, automated and real-runtime tests, browser suite status, failed/skipped checks and release readiness independently. No stage is complete with a failed mandatory gate. Keep unqualified blocking features disabled; do not tag or publish a release without owner authorization.

## Deferred scope

Commercial open-appsec security engines and vendor-managed SaaS functionality are excluded. The Advanced model is deferred
pending verified license terms and explicit owner admission. No new WAF engine, GPU training, hosted inference, standalone
third-party dashboard, or unrelated platform feature is admitted by this roadmap.

## Definition of done

A production-qualified, optional, self-hosted security suite preserves the existing ModSecurity/CRS protection and adds
independently qualified ML detection, adaptive per-domain learning, secure cross-PoP learning synchronization, SafeUpload
and administrator-controlled verified over-the-air security updates. All admitted capabilities are integrated into the native
platform with bounded resource use, independent permissions, predictable failure behavior, signed deployment and rollback,
measured security/performance, current documentation and no mandatory commercial or vendor cloud dependency.
