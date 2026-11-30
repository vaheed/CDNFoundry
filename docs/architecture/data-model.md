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
| Analytics and operations | `usage_rollups`, `generated_reports`, `backups`, `fleet_releases`, `fleet_rollouts`, `fleet_rollout_edges`, `control_nodes`, `control_plane_state`, Laravel jobs and failed jobs |
| Product policy | `system_settings`: JSONB groups checked against `core/config/platform.php` |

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
| `usage_rollups` | one row per domain and hour in which it had traffic | sparse: a domain with no traffic has no row, and `usage_coverage` records each hour as final or incomplete. Hours sum into days after 35 days, days into months after a year; about 12 rows per domain and year afterwards |
| `security_events` | edge reports | one row per domain, edge, reason, and hour; deleted after 30 days |
| `audit_logs`, `operations` | actions and jobs | deleted after 365 and 90 days |
| `edge_tasks`, `cache_purges` | purges, tests, rollouts | finished rows deleted after 30 and 90 days |
| `tls_orders`, `acme_challenges` | issuance and renewal | finished orders deleted after 180 days, newest per domain kept |
| `failed_jobs`, `personal_access_tokens`, `idempotency_keys` | failures, tokens, retries | deleted after 90 days, expiry, and one day |
| `edge_revisions` | proxy deploys | bounded history per domain |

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
