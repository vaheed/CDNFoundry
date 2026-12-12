# CDNFoundry implementation contract

[The roadmap](docs/roadmap.md) tracks owner-approved features and fixes. Work proceeds on the `dev` branch in bounded increments. This file and the current documentation are the product contract. Build a small, production-grade private CDN with predictable failure behavior, bounded resource use, and low operational complexity. Stop when an implementation idea conflicts with this file or the documented behavior.

Every frontend stage (panels, fleet web, topology view, documentation site styling, screenshots, and UI copy) is built and reviewed with the vendored antislop skill, the single file `.agents/skills/antislop/SKILL.md`, together with `cdnf-ui-design`. Agents load it before touching frontend files and report its Delivery Gate result. antislop filters generic AI output; the CDNFoundry design system and this contract stay the source of direction.

Project skills in `.agents/skills/` (linked as `.claude/skills/`) give the file paths, commands, tests, and known traps for each area; start with `cdnf-codebase-map`. They apply this contract and never override it. See [docs/development/coding-agents.md](docs/development/coding-agents.md).

## Codex workflow

Choose a reasonable, reversible approach and keep working through implementation and verification without asking routine questions. Retry recoverable failures and complete independent work when a required permission or environment is unavailable. Report assumptions and open gates in the final response. Session permissions still apply.

## Product invariants

- One Laravel modular monolith is the control plane. Filament provides both panels, using the CDNFoundry theme and the patterns in `docs/development/frontend.md`. No screen uses Filament's default theme, and no second frontend is added.
- PostgreSQL owns desired state. PowerDNS data, edge snapshots, artifacts, and aggregates are derived and rebuildable.
- DNS and HTTP traffic, security decisions, certificate selection, and raw telemetry never pass through Laravel.
- A ClickHouse outage never takes the control plane down. Panel pages still load, and only the parts that need ClickHouse say the data is unavailable. Analytics and log APIs answer 503 `analytics_unavailable`, never 500. Panel and API code reads ClickHouse through `AnalyticsStore` and handles `AnalyticsUnavailableException`; `AnalyticsOutageTest` opens every screen with ClickHouse down.
- External side effects are asynchronous, revisioned, idempotent, coalesced, and preserve the previous valid state.
- Scale by adding workers, DNS capacity, ClickHouse capacity, edge nodes, and bounded OpenResty cells.
- Never create a default per-domain process, container, worker, timer, Nginx server block, cache directory, or reload.

## Scope and architecture

Implement only documented behavior or work the owner explicitly admits. Do not add microservices, Kafka, Kubernetes requirements, CQRS, event sourcing, GraphQL, custom RBAC, reseller or billing hierarchies, plugin runtimes, custom expression languages, multiple dashboards, or a second backend/frontend.

The Fleet tool (`scripts/cdnfoundry_fleet`) owns infrastructure: hosts, roles, containers, releases, certificates, backups, and HA. It has a CLI and a local web page that run the same engine actions; the local web binds to `127.0.0.1` only. That web page is part of the Fleet tool, not a second dashboard or backend, and it never edits CDN state. Domains, DNS records, pools, TLS, WAF, and users stay in the Filament panels and PostgreSQL. Fleet deploys only digest-pinned release manifests that it builds from the checkout and the published images and signs with its own vault key (or that an operator signs with a pinned key), and never changes an image or config on a host outside a release.

Use standard Laravel controllers, form requests, API resources, policies, Eloquent models, jobs, commands, events, notifications, Scheduler, and Horizon. Normal CRUD belongs in controllers and Eloquent. Do not create repository wrappers, manager/service layers for ordinary CRUD, empty abstractions, or interface/implementation pairs without a genuine second implementation or external boundary.

Synchronous external effects and synchronous deployment work are forbidden.

Use descriptive production names. Never put roadmap phase numbers, `V2`, `New`, `Final`, or similar lifecycle labels in production code or filenames.

## Application security programme

The owner admitted the [security programme](docs/operations/security-and-analytics-programme-record.md). These rules extend or narrow the rest of this file only for that programme; each capability is optional, disabled by default, and ships disabled until its roadmap gate passes.

- One private service is admitted by name: a local ClamAV scanner. It is not a second backend or panel, it is not public, and it adds no default per-domain process.
- Security policy stays data-driven. Reloads are coalesced; one domain change never causes its own reload or server block.
- Machine learning detection is not admitted. It needs a new owner decision and must pass the [security acceptance thresholds](docs/operations/security-acceptance-thresholds.md).
- Security decisions never pass through Laravel, and the platform assistant stays outside the serving plane.
- Panels may record security update intent. Fleet alone verifies, signs, and deploys; panels never get SSH, the Docker socket, command execution, or signing keys.

## API and authorization

- Administrator access is `users.type = admin`; domain users see only assigned domains.
- Browser sessions and API tokens use the same policies and policy-aware route binding.
- Lists use cursor pagination. Bulk inputs have explicit item and payload limits.
- Mutations support `Idempotency-Key`; reuse with different input returns conflict.
- External or long work returns `202 Accepted` with an operation ID.
- Errors use stable machine-readable codes. Secrets are displayed only at their allowed one-time boundary.

## Runtime changes

For PowerDNS, edge, TLS, cache, security, and purge work: authorize; validate typed input; transactionally write desired state and increment its revision; commit; dispatch one unique job; skip obsolete work; render deterministically; checksum and validate; activate atomically; verify and acknowledge; record success/failure; retain previous valid state. HTTP requests never wait for runtime mutation. Global work is bounded and chunked, and bulk work cannot starve interactive/runtime lanes.

DNSdist is the only public authoritative DNS endpoint. PowerDNS stays private. Validate zone boundaries, Punycode, types, values, TTLs, CNAME rules, duplicates, A/AAAA parity, and monotonic serials. Never remove an active zone before validating its replacement. Runtime DNS never calls Laravel or an external GeoIP API. PowerAdmin is diagnostic and its edits are drift.

One proxied hostname has one explicitly validated origin. Reject loopback, link-local, metadata, multicast, internal platform, edge-service, and proxy-loop destinations and revalidate resolution before connection. Normalize forwarding and hop-by-hop headers. Bound connections, retries, timeouts, headers, bodies, cache admission, and temporary storage.

All OpenResty cells run one data-driven runtime and receive only assigned domains/certificates. Stable placement supports shared, quarantine, and exceptional dedicated cells. Activate a target before draining a source. Invalid bundles never replace active bundles. Protection remains bounded per client/domain/cell and does not claim volumetric scrubbing when the uplink is saturated.

Use DNS-01 only when a hostname first becomes proxied; do not issue for DNS-only domains or create fake records. Validate uploaded keys, chains, names, and expiry; encrypt private keys; spread renewal; preserve valid certificates.

Cache lookup and URL purge share one deterministic key. Full purge increments an epoch rather than scanning disk. Telemetry goes from Vector directly to ClickHouse with bounded buffers, retention, queries, and redaction; failure must never stop serving.

## Operations, data, and secrets

Keep internal services private. Compose files define networks, volumes, health checks, restart behavior, limits, and explicit migrations. Never commit or print production secrets, customer data, tokens, certificate keys, encryption keys, or signing keys. Recovery requires application encryption/signing keys and externally stored TLS material as well as PostgreSQL.

Use production-safe migrations and expand/contract for mixed-version fields. Add database constraints that protect correctness. JSONB accepts only validated typed structures. PowerDNS runtime migrations remain separate.

## Documentation

The documentation is part of the product contract. A change is not complete while any page describes the old behavior. Every change to code, configuration, Compose, a panel screen, an API, a CLI command, a setting, a limit, a Grafana dashboard, or an alert updates the pages that describe it in the same branch, as its own `docs:` commit next to the change (or in the same commit when it is a one-line correction). A change with no documentation impact says so, with the reason, in the report.

- **Find every affected page.** Search `docs/`, `README.md`, and the generator inputs for the changed label, route, setting key, metric, command, or error code before you call the work done. Fix every hit, not only the obvious page.
- **Each fact has one home.** Screens belong to the handbooks (`docs/handbook/`: the Domain User handbook, the Admin handbook, and Using Grafana). Procedures belong to `docs/guides/` and `docs/operations/`. Field-by-field facts belong to `docs/reference/`. Confirmed failure modes belong to `docs/troubleshooting/`. Other pages link to the home instead of repeating it.
- **Handbook pages follow the screen.** A new or changed panel page, tab, action, menu entry, column, field, or status updates its handbook page: the **Where** path, **Who** can open it and under which condition, what it shows, the numbered workflow, how the reader can tell the change took effect, and its screenshot. Use the labels exactly as the screen shows them. A screen or button shown only under a condition lists that condition, and the "A page, tab, or button is missing" table in `docs/troubleshooting/by-symptom.md` stays complete.
- **Generated pages are never edited by hand.** Run the generator and commit its output: `scripts/ci/generate_grafana_reference.py` (dashboards, from the dashboard JSON and `docker/grafana/guides/<uid>.md`, which must explain any new or renamed panel), `scripts/ci/generate_alert_reference.py`, `scripts/ci/generate_fleet_cli_reference.py`, and `scripts/ci/generate_release_index.py`.
- **Screenshots come only from the capture specs.** After a change to a documented screen, run the spec that covers it with `CDNF_BROWSER_UPDATE_DOCS=1` (`tests/browser/specs/docs-handbook.spec.ts` for the panels, `tests/browser/grafana/docs-screenshots.spec.ts` for Grafana, the Fleet docs spec for Fleet), in both themes, and check the images and the inventory the handbook spec writes. Never edit, crop, or mask an image by hand, never use staging or production data in one, and never publish a mockup. A screen that cannot be captured is described from the code and the missing capture is stated on the page and in the report.
- **Write from the code, not from memory.** Check every claim against the code, the tests, and the rendered screen. Document only admitted, existing behavior. Cite a threshold only when an alert, objective, or setting defines it. A defect found while documenting is recorded and reported, not described as intended behavior.
- **Style.** Plain English, task first, short sentences, no em dashes, no roadmap phase numbers. Follow `docs/contributing/documentation.md` and keep real domains, addresses, hostnames, and credentials out of every page and image.
- **Gate.** `make docs-check` passes before every commit that touches documentation, generated pages, or screenshots, and before every push. Report which pages changed and the result of the check.

## Tests and change discipline

Before coding, identify the documented requirement, durable state, external effects, rollback, bounds, permissions, and real tests. Cover happy path, permissions, validation, idempotency, retry/failure, rollback/last-valid-state, IPv4/IPv6, and real runtime behavior where applicable. Do not replace runtime qualification with mocks.

Browser qualification is agent-owned and uses Playwright under `tests/browser`. Agents run it only against development, test, and staging stacks with seeded test data and generated test credentials, never against production or with real customer data. A UI change is complete only when its browser tests, visual snapshots, and accessibility checks pass.

Non-UI end-to-end and real-runtime qualification is agent-owned and uses Python under `tests/e2e`. It may exercise HTTP APIs, queues, databases, Compose services, DNS, TLS, restarts, and runtime state, Rendered UI is tested in `tests/browser`, not in `tests/e2e`.

Before completion run relevant tests (the browser specs that cover any UI change), formatting/static checks, Compose validation, artifact validation, and documentation updates.

Match the test size to the change. For a small or local change, run only the specs, test files, or e2e scripts that cover what changed, plus the checks that apply (formatting, static analysis, documentation). Run the full PHP suite or every e2e script only when the change can reach beyond its own area: shared components, themes or layout, migrations, dependency or image upgrades, a release, or the pre-pull-request gate the owner asks for.

The full browser suite (`tests/browser/run.sh` with no spec named) runs only when a pull request into `main` is wanted. At any other time, including after changes to shared components, themes, or layout, run only the specs that cover the changed screens. Say in the report which tests were run and which were left out, and never report a skipped test as passed. Report files changed, behavior, tests actually executed, migrations/operations, the browser suite results, and limitations. Never report an unexecuted test as passed.

Commit history is part of the contract. Work is committed in several small, logical commits, never one commit for a whole phase or increment. Each commit holds one concern (for example: contract or documentation, database or model change, backend behavior, UI, runtime or Compose, tests, generated artifacts), builds on its own, and carries the tests that belong to it. Use Conventional Commit messages (`feat:`, `fix:`, `test:`, `docs:`, `refactor:`, `chore:`) that say what changed and why, in the repository's existing style. Commit under the repository owner's configured identity and add no tool or agent attribution lines or mentions. Commit every finished change as you go, in logical commits, without waiting to be asked, so the working tree never holds finished work that is not committed. Push only when the owner asks, and never rewrite shared history.

Before every push, run and pass:

- Multiple commits: the pushed work is split into several small logical commits as described above. Never push a single commit that bundles a whole phase, increment, or unrelated concerns.
- Static analysis: `docker compose -f compose.dev.yml -f compose.test.yml run --rm --no-deps core vendor/bin/phpstan analyse --memory-limit=2G --no-progress` passes against the committed baseline. Do not grow `core/phpstan-baseline.neon` to hide new errors; fix them.
- Documentation checks: `make docs-check` passes.

Report the result of each check. A failing check blocks the push; report it rather than pushing around it.

Every release tag is a signed annotated tag that GitHub shows as **Verified**. Create it with `git tag -s vX.Y.Z -m "CDNFoundry vX.Y.Z"` on the merge commit in `main`, using the owner's registered signing key, never `git tag -a` or a lightweight tag. Check it with `git tag -v vX.Y.Z` before pushing it, and after pushing confirm that `gh api repos/CDNFoundry/CDNFoundry/git/tags/<tag object SHA>` reports `verification.verified: true`. The `publish-images` CI job refuses an unverified tag, so no images or GitHub release are published from it. Never move or re-sign a pushed tag; an unverified release is replaced by a new signed patch release.

Before opening a pull request into `main`, update the root `README.md` so every section (the introduction, What you get, Pick your setup, Install with Fleet web, Read the docs, Report a bug or contribute, License, and any section added later) matches the behavior being merged. Rewrite outdated sections, add sections for new user-facing capability, and remove statements that are no longer true. The README update is its own `docs:` commit on the branch before the pull request is opened.

An owner-admitted increment is complete after implementation, current operator and user documentation, passing agent-owned automated and real-runtime tests, and passing browser tests where applicable. Record implementation, documentation, automated and runtime qualification, and browser results separately. An unavailable UI fails the current checkpoint.

Development PostgreSQL and named Compose volumes persist across increments. Never remove volumes, run destructive database refreshes, or run `RefreshDatabase` tests against PostgreSQL. Laravel tests must fail closed unless `APP_ENV=testing`, `DB_CONNECTION=sqlite`, and `DB_DATABASE=:memory:` are effective. Use the supported isolated test command and verify its effective database before any test capable of migrations or truncation. The browser suite uses its own disposable database, never the persistent development database.
