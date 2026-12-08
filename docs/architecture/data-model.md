---
title: Data model
description: Understand the durable CDNFoundry entities and derived runtime records.
---

# Data model

This page lists the tables CDNFoundry keeps in PostgreSQL, grouped by purpose, and the rules that protect them. The schema is in `core/database/schema/pgsql-schema.sql` plus later migrations.

```mermaid
erDiagram
    USERS ||--o{ DOMAIN_USER : assigned
    DOMAINS ||--o{ DOMAIN_USER : grants
    DOMAINS ||--o{ DNS_RECORDS : owns
    DOMAINS ||--o{ DNS_DEPLOYMENTS : reconciles
    DNS_CLUSTERS ||--o{ DNS_DEPLOYMENTS : receives
    DOMAINS ||--o{ EDGE_REVISIONS : versions
    DOMAINS ||--o{ DOMAIN_EDGE_PLACEMENTS : placed
    EDGE_POOLS ||--o{ EDGE_POOL_ENDPOINTS : participates
    EDGES ||--o{ EDGE_POOL_ENDPOINTS : attaches
    EDGES ||--o{ EDGE_CELLS : runs
    EDGE_REVISIONS ||--o{ EDGE_ARTIFACTS : renders
    EDGES ||--o{ EDGE_TASKS : executes
    DOMAINS ||--o{ TLS_CERTIFICATES : owns
    DOMAINS ||--o{ CACHE_PURGES : requests
    CACHE_PURGES ||--o{ EDGE_TASKS : delivers
    DOMAINS ||--o{ SECURITY_RULES : filters
    DOMAINS ||--o{ REQUEST_RULES : transforms
    DOMAINS ||--o{ USAGE_ROLLUPS : aggregates
    USERS ||--o{ OPERATIONS : initiates
```

| Group | Tables and purpose |
| --- | --- |
| Identity | `users`, `personal_access_tokens`, `personal_access_token_domains`, `domain_user` assignments |
| Audit and request safety | `audit_logs`, `idempotency_keys`, `operations` |
| Domains | `domains`, `domain_name_tombstones` |
| DNS | `dns_records`, `dns_clusters`, `dns_deployments`, `dns_zone_changes`, `platform_dns_settings`, `platform_dns_deployments`, `nameserver_address_probes` |
| Edge | `edge_pools` (kind, routing mode, optional pool-owned Anycast pair), `edge_pool_endpoints` (explicit per-edge participation/readiness and Geo-Unicast pairs), `edges`, `edge_cells`, `domain_edge_placements`, `edge_revisions`, `edge_artifacts`, `edge_tasks`, `domain_edge_cells`, `edge_probe_results` |
| Cache | domain cache fields and `cache_purges` linked to edge tasks |
| Request behavior | `request_rules`: domain-owned redirects, rewrites, header and cache rules, ordered by type and priority; optional preset ownership |
| TLS | `tls_certificates`, `tls_orders`, `acme_accounts`, `acme_challenges` |
| Security | domain security state, `security_rules`, `ip_lists`, `platform_rulesets`, `platform_ruleset_rules`, `platform_ruleset_domains`, `platform_ruleset_enforced_domains`, `waf_exclusions`, `security_events`, `emergency_modes` |
| Analytics and operations | `usage_rollups`, `generated_reports`, `backups`, `fleet_releases`, `fleet_rollouts`, `fleet_rollout_edges`, `update_requests`, `upstream_releases`, `control_nodes`, `control_plane_state`, Laravel jobs and failed jobs |
| Product policy | `system_settings`: JSONB groups checked against `core/config/platform.php` |
| Assistant | `assistant_settings`, `assistant_conversations`, `assistant_turns` |

## PostgreSQL dataset classes

The inventory covers the base PostgreSQL schema and later migrations. A table
in a class can still support another purpose. For example, the panels read
stored accounting totals during a ClickHouse outage.

| Class | Tables | Main write and read paths |
| --- | --- | --- |
| Authoritative configuration | `acme_accounts`, `assistant_settings`, `control_nodes`, `control_plane_state`, `dns_clusters`, `dns_records`, `domain_user`, `domains`, `edge_cells`, `edge_pool_endpoints`, `edge_pools`, `edges`, `ip_lists`, `log_push_destinations`, `notification_channels`, `platform_dns_settings`, `platform_ruleset_domains`, `platform_ruleset_enforced_domains`, `platform_ruleset_rules`, `platform_rulesets`, `request_rules`, `security_rules`, `system_settings`, `tls_certificates`, `users`, `waf_exclusions` | Panel and API mutations, enrollment, certificate issuance and control-plane recovery write the current state. Authorization, planners and runtime renderers read it. |
| Transactional state and delivery history | `acme_challenges`, `backups`, `cache_purges`, `dns_deployments`, `dns_zone_changes`, `domain_edge_cells`, `domain_edge_placements`, `domain_name_tombstones`, `edge_artifacts`, `edge_revisions`, `edge_tasks`, `failed_jobs`, `fleet_releases`, `fleet_rollout_edges`, `fleet_rollouts`, `job_batches`, `jobs`, `migrations`, `notifications`, `operations`, `password_reset_tokens`, `personal_access_token_domains`, `personal_access_tokens`, `platform_dns_deployments`, `tls_orders`, `update_requests`, `upstream_releases` | Reconciliation, delivery, Laravel authentication, notification and queue code write these records. Workers, control-plane APIs, panels and recovery tooling read them. |
| Assistant conversation history | `assistant_conversations`, `assistant_turns` | The panel and reply worker write encrypted conversation content. Access is scoped to the current account and assigned domain. |
| Live security state | `challenge_keys`, `client_reputation`, `emergency_modes`, `rate_mitigations` | Challenge rotation, reputation and rate aggregation, and authorized emergency actions write the latest evidence or decision. Edge agents read the bounded dataset for serving. |
| Accounting summary | `usage_counter_producers`, `usage_counter_unattributed`, `usage_rollups` | The usage builder writes interval aggregates, and counter reports from cells add the counted totals and move each producer's sequence ledger. Usage APIs, exports and both panels read them. |
| Dashboard fallback and export summaries | `generated_reports`, `usage_coverage` | Usage and report jobs record build results and interval coverage. Reports and panel usage cards read them. |
| Temporary coordination | `cache`, `cache_locks`, `client_reputation_reports`, `edge_probe_results`, `idempotency_keys`, `nameserver_address_probes`, `rate_window_reports`, `sessions` | Authenticated edge reports, request idempotency, and Laravel's configured stores write temporary values. Placement, security aggregation and request retries read them. |
| Historical evidence | `audit_logs`, `client_script_sightings`, `security_events` | Authorized mutations, the client-report synchronizer, and edge summaries record evidence. Operators, domain investigations and notifications read it. Script sightings also retain approval state. |

## Growth and retention

Request rules have a unique `(domain_id, type, fingerprint)` constraint and an
index on `(domain_id, type, priority)`. PostgreSQL checks the supported types
and JSON array/object shapes; application validation checks typed conditions,
actions, limits, and protected headers. They are desired state, not an access
log. Enabled rules are compiled into signed edge snapshots. See
[Request rules](../reference/request-rules.md).

Request logs, DNS query logs, and traffic aggregates live only in ClickHouse; PostgreSQL holds desired state and a small
amount of bounded history. Every table that grows with activity has a retention rule and a scheduled job.

| Table | What grows it | Bound |
| --- | --- | --- |
| `assistant_conversations`, `assistant_turns` | assistant questions and replies | 20 conversations per account and 12 turns per conversation. Daily pruning removes up to 100 conversations inactive for 30 days. |
| `usage_rollups` | one row per domain and hour in which it had traffic | sparse: a domain with no traffic has no row, and `usage_coverage` records each hour as final or incomplete. Hours sum into days after 35 days, days into months after a year; about 12 rows per domain and year afterwards |
| `security_events` | edge reports | one row per domain, edge, reason, and hour; deleted after 30 days |
| `audit_logs`, `operations` | actions and jobs | deleted after 365 and 90 days |
| `edge_tasks`, `cache_purges` | purges, tests, rollouts | finished rows deleted after 30 and 90 days |
| `tls_orders`, `acme_challenges` | issuance and renewal | finished orders deleted after 180 days, newest per domain kept |
| `failed_jobs`, `personal_access_tokens`, `idempotency_keys` | failures, tokens, retries | deleted after 90 days, expiry, and one day |
| `edge_revisions` | proxy deploys | bounded history per domain |
| `client_script_sightings` | distinct reported resource, kind and page combinations | at most 1,000 per domain. The synchronizer refreshes existing last-seen timestamps after the cap. |
| `client_reputation_reports` | unique client keys reported by a cell for a domain | one row per edge, cell, domain and client key. Ingest takes at most 50 entries per call. Aggregation deletes reports older than 60 minutes and domains that disabled sharing. |
| `rate_window_reports` | unique rate-window keys reported by a cell | one row per edge, cell, domain, rule, key hash and window. Ingest takes at most 50 entries per call. Reconciliation deletes reports older than 50 hours. |

**Growth audit of the other tables (3 December 2026).** `DatasetClassInventoryTest` fails when a migrated table is missing from the class inventory above or a documented table no longer exists, so a new table cannot ship unclassified. The row bounds below are for the tables that grow with activity and are not in the table above; every other table is configuration that grows with domains, edges, pools or users and has no activity-driven writer.

| Table | What grows it | Bound |
| --- | --- | --- |
| `dns_zone_changes` | zone changes | one row per zone: a change replaces the previous row in one transaction |
| `dns_deployments`, `platform_dns_deployments` | zone and platform deployments | one row per domain and DNS cluster, updated in place |
| `domain_edge_placements`, `domain_edge_cells` | placement and cell assignment | one row per domain, and one per domain, edge and replica; rows go with the domain |
| `edge_artifacts` | signed snapshots | pruned with the derived history of `edge_revisions` |
| `edge_probe_results` | PoP-to-PoP and origin observations | one latest row per observer, target and address |
| `domain_name_tombstones` | deleted domain names | deleted 30 days after their reclaim time |
| `usage_counter_producers` | one row per cell process generation: every cell restart adds a row | one row per producer generation, never per interval or domain; at most 64 open gaps and 64 lost intervals each (check constraints); deleted once the generation closed or stopped reporting longer than the hourly usage retention |
| `usage_counter_unattributed` | counts a cell could not give a domain, one row per hour | one row per hour, deleted with the hourly retention window |
| `backups` | one row per scheduled backup attempt | about one row a day (151 rows over 4.5 months on the development stack). No prune: the growth is negligible, and the row history is what the restore screen lists |
| `job_batches`, `jobs`, `sessions`, `cache`, `cache_locks` | Laravel stores | configured to Valkey; the tables are present for fallback and stay empty in the supported topology |

Two findings from this audit stay open as owner decisions, because the documented behavior keeps pending, running and unacknowledged failed operations without limit:

- **Operations that never finish.** On the development database 3,697 operations had no finish time (3,487 of them `edge.origin_test` rows created between 30 November and 3 December while a migration was pending and the dispatch job failed; the oldest `edge.domain_reconcile` rows date from July). The prune command removes only finished rows, so a job that dies before it records an outcome leaves a row that is never reclaimed. A stale-operation rule (close as failed after a stated age, then prune failed rows) would bound this, and changes the documented retention contract.
- **Space is not returned.** After heavy test churn the development `failed_jobs` table held 5,383 rows in 803 MB (221 MB heap, 556 MB TOAST for exceptions averaging 13 KB, at most 35 KB) and `dns_records` held 1,016 rows in 710 MB (230 MB heap, 479 MB indexes), because deleted rows leave dead space until a table is rewritten. A failure loop at 35 KB a row and three attempts can add about 100 KB a minute for each failing job type, so `failed_jobs` is bounded by the 90-day prune and the failure rate, not by a row count. Production sizing should use measured failure rates; a `VACUUM FULL` or `pg_repack` plan belongs to the PostgreSQL operations runbook and was not run here.

Daily WAL for these tables was not measured.

**Size of the usage table.** Measured on a disposable PostgreSQL 18 with the real migrations, with one row for every hour of 35 days, every day of 330 days and every month of a year for 1,000 domains (1,184,000 rows, the worst case where every domain has traffic every hour): 387 MB, which is 342 bytes a row (243 MB table, 143 MB indexes) and about 0.41 MB a domain. The table grows with the number of domains that have traffic, not with the request rate: a request count of 10 or 10 million is the same row. Expected size, by that measure: about 4 GB for 10,000 and 41 GB for 100,000 domains that all have traffic every hour; domains that have traffic in a tenth of the hours cost about a tenth of the hourly part. Reading one domain's 30 days of hourly rows takes about 20 ms, and the fleet-wide top 20 over the daily rows of 1,000 domains about 250 ms.

Run `python3 tests/e2e/usage_storage_growth.py` from the checkout with the
development images and Composer dependencies already installed. The harness
applies the checkout's migrations to disposable, network-isolated PostgreSQL.
It populates 24 hourly, seven daily and one monthly interval per domain at
100, 10,000 and 100,000 domains. At each scale it compares two fresh inserts
with a tenfold difference in aggregate traffic and verifies the row and
request totals. The output records image IDs, heap and index bytes, total
relation bytes, maximum owner JSON size, insert duration and WAL generated
during each insert. These measurements cover sparse usage rollup inserts.
Daily WAL under a mixed workload, correction and pruning costs, and growth
of other PostgreSQL tables require separate measurements.

Queues, sessions, and the cache are in Redis. Only desired state, certificates, domains, and these bounded tables remain,
so PostgreSQL grows with the number of domains, not with traffic. All IDs of growing tables are `bigint` or UUID.

Domains and DNS records use integer IDs. Edges, operations, tasks, backups,
purges, certificates, orders, and challenges use UUIDs where they cross process
or host boundaries.

## Correctness constraints

PostgreSQL constraints protect these rules: unique domain names, edge identities
and addresses, pool and cell relationships, unique logical DNS records,
increasing edge revisions per domain, artifact content identity, active
deployment relationships, cache purge task delivery, and usage intervals.

A pool's Simple Anycast address is unique to that pool. It cannot also be a
Geo-Unicast endpoint address. Endpoint rows stay separate, so one POP can
degrade or withdraw without changing another POP's state.

JSON and JSONB columns hold only validated structures. Controllers and support
types check the shape of proxy, origin, Geo-DNS, cache, security, operation,
capacity, and platform settings before they are stored.

## Identity and authorization relationships

`users.type` separates administrators from domain users. The `domain_user` table
assigns domains to users. Policies apply it to browser sessions and API tokens
alike. Scoped route binding stops a request from reaching a child record
through another domain's URL.

## Revision relationships

Each domain change raises the domain's desired revision. DNS deployments store
the candidate and active checksums for each cluster. Edge revisions keep the
canonical state and artifacts. Placements and tasks record delivery. A rollback
creates a new, higher revision. It never lowers a sequence number.

## Secret-bearing rows

CDNFoundry encrypts stored secrets that it must read back with the application
key. It stores API tokens as one-way hashes. Status endpoints never show a
one-time bootstrap token or a plaintext API token again.

::: danger Recovery dependency
A PostgreSQL dump alone cannot restore the platform. You also need the
original encryption and signing keys and the externally stored TLS material.
:::

## Derived data

The PowerDNS schema under `docker/postgres/` is migrated separately. A global
DNS reconciliation can rebuild it from the control database. CDNFoundry can
rebuild edge artifacts and snapshots from the desired domain and placement
state. ClickHouse events and aggregates are telemetry, not configuration.

The PostgreSQL view `grafana_domain_operational_metadata` is a derived,
sanitized read model. It exposes no certificate keys, credentials, audit
payloads, or raw customer request data. You can recreate it from the
control-plane tables.
