---
title: Dedicated usage database
description: Store usage and reporting history on its own PostgreSQL server, keep the control database small, and what the panels and API do while that server is down.
---

# Dedicated usage database

By default CDNFoundry keeps usage history in the control database, beside domains, DNS records and TLS state. The usage tables
are bounded: hourly rows become daily rows after the hourly retention window and daily rows become monthly rows after the
daily window. For a large fleet you can move them to a separate PostgreSQL server so that reporting history never competes
with desired state.

Nothing changes unless you set `USAGE_DB_HOST`. A single-node install keeps usage on the control database.

## What moves

| Table | Holds |
| --- | --- |
| `usage_rollups` | Hourly, daily and monthly totals per domain, with the domain name and owners recorded when the row was written |
| `usage_coverage` | Which hours were built and whether the telemetry for them was complete |
| `usage_counter_producers` | The cell counter ledger: one row per cell generation |
| `usage_counter_unattributed` | Counts for domains the platform does not know |

Everything else stays on the control database: domains, DNS, security rules, TLS, `operations`, `audit_logs` and
`security_events`. ClickHouse keeps the per-request detail.

The usage database holds no foreign key to the control database, because a foreign key cannot cross servers. A usage row
carries its own domain name and owner IDs. The ledger rows of a deleted edge are removed by the daily `cdnf:usage:reconcile`
run instead of by a cascade, on every install.

## Configure it

Create an empty PostgreSQL database and a role that owns it, reachable from the control node over a private network with TLS.
Then set these values on the control node.

| Variable | Default | Meaning |
| --- | --- | --- |
| `USAGE_DB_HOST` | empty | The usage server. Empty keeps usage on the control database. |
| `USAGE_DB_PORT` | `5432` | Its port. |
| `USAGE_DB_DATABASE` | `cdnfoundry_usage` | Its database. |
| `USAGE_DB_USERNAME` | `cdnfoundry_usage` | Its role. |
| `USAGE_DB_PASSWORD` | empty | Its password. With Fleet, store it as the node secret `usage-db-password`. |
| `USAGE_DB_SSLMODE` | `verify-full` | The TLS mode. |

With Fleet, put the non-secret values in the control node's `extra_env` and the password in the vault:

```text
python3 scripts/cdnfoundry_fleet set-secret --secret usage-db-password --node control-1 --from-file ./usage-db-password.txt
```

Fleet writes the password to the bundle's `.env.prod` and leaves every `USAGE_DB_*` value out of a bundle that does not use a
dedicated database. This release does not add a Fleet role that installs the usage PostgreSQL server for you: you provide the
server, and Fleet only connects to it. Backups, restore drills and high availability of that server are yours until a Fleet
`usage` role exists.

The one-shot `migrate` service runs `php artisan migrate --force` for the control database and then
`php artisan cdnf:usage:migrate`, which migrates the usage database with the migrations in `database/migrations/usage` and does
nothing when no dedicated database is set.

## Move existing history

`cdnf:usage:copy` copies the four tables from the control database to the usage database in bounded chunks and then compares
row counts and totals. It reads the control database and writes only the usage database, so the application keeps running.

1. Create the usage database and run `php artisan cdnf:usage:migrate` with `USAGE_DB_HOST` set. Do not restart the application yet.
2. Run `php artisan cdnf:usage:copy`. It reports the rows copied per table and whether the totals are equal. Run it again to catch up.
3. Restart the control services with `USAGE_DB_HOST` set. New usage is written to the usage database.
4. Run `php artisan cdnf:usage:copy` once more. A row is matched by its natural key, and a row already on the usage database is replaced only by a source row that was updated later, so this pass never overwrites newer data.
5. Run `php artisan cdnf:usage:copy --verify` to compare counts and totals again.

Limit: usage rows that changed on the control database in the seconds before the restart can be a few counts behind on the
usage database after step 4, because a counter row updated on both sides keeps the newer side. The comparison in step 5 names
any difference, and `cdnf:usage:reconcile` judges the affected hours again from the cell counters. The old tables on the
control database are not dropped by the copy. Drop them yourself, after you have checked the result, with a reviewed migration.

## When the usage database is down

Usage is reporting, not serving. A failure of the usage database never stops DNS, HTTP, TLS, the control plane or the rest of a
page.

| Where | Behavior |
| --- | --- |
| Domain page, usage section | Shows "Usage is unavailable"; every other section shows current control-plane data. |
| Administrator telemetry page | The finalized usage section shows the same state. |
| API `GET /api/domains/{domain}/usage` and the usage exports | Return `503` with the code `usage_unavailable`. |
| Health | The `usage` component is `degraded` with the reason `usage_database_unreachable`. |
| Metrics | `cdnfoundry_usage_database_up` is `0` and the usage coverage metrics are omitted. |
| Hourly build and counter reports | The job fails and retries; the edge agent re-sends counter reports, and a gap is recorded as a gap, never as zero. |

After a failure the control plane does not try the usage database again for five seconds, so a page never waits once per query.
The first query after the database returns recovers it without a restart.

## Tests

`tests/Feature/DedicatedUsageDatabaseTest.php` runs the usage tables on a second database connection and checks routing, both
panel states, the API code, health, metrics, the ledger prune and the copy. The Fleet bundle is covered in `tests/fleet`.
These tests run on SQLite. They do not replace a restore drill or a copy against real PostgreSQL servers, which are listed as
open on the [roadmap](../roadmap.md).
