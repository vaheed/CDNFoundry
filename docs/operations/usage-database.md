---
title: Dedicated usage database
description: Store usage and reporting history on its own PostgreSQL server, keep the control database small, and what the panels and API do while that server is down.
---

# Dedicated usage database

By default CDNFoundry keeps usage history in the control database, beside domains, DNS records and TLS state. The usage tables
are bounded: hourly rows become daily rows after the hourly retention window and daily rows become monthly rows after the
daily window. For a large fleet you can move them to a separate PostgreSQL server so that reporting history never competes
with desired state.

To use a server you operate for usage, the control database or both, see [Remote PostgreSQL](remote-databases.md).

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
| `USAGE_DB_PASSWORD` | empty | Its password. With the Fleet `usage` role it is generated for you. |
| `USAGE_DB_SSLMODE` | `verify-full` | The TLS mode. |

### With the Fleet `usage` role

Add one node with the role `usage`, from the command line below or with the add-host form in Fleet web. Fleet installs
PostgreSQL on it and wires the control nodes to it; you set no `USAGE_DB_*` value. Adding the node moves no existing
history; see [Move existing history](#move-existing-history).

```text
python3 scripts/cdnfoundry_fleet add-node --node usage-1 --role usage --region eu --location fra --hostname usage-1.example.net --public-ipv4 203.0.113.30 --bind-ipv4 203.0.113.30
```

What the bundle of a usage node contains, and what the bundles of the control nodes get:

| Part | Behavior |
| --- | --- |
| Service | Only `usage-db`, the same pinned PostgreSQL image as the control database, with a 2 GiB memory limit and its own volume. |
| TLS | The server uses the node's fleet certificate, which is signed by the fleet CA, with TLS 1.2 or later. A plain connection is refused. |
| Access | `pg_hba.conf` lists the addresses of the enabled control nodes with `hostssl` and `scram-sha-256`, and nothing else. |
| Firewall | The node's `firewall.sh` admits port 5432 only from fleet addresses. |
| Password | Fleet generates the node secret `usage-db-password`. The control bundles read the same value, so it exists in one place. Rotate it with `rotate-secret`, then render and activate the usage node and then the control nodes. |
| Control bundles | `USAGE_DB_HOST` is the usage node's public IPv4 address, which is in its certificate, `USAGE_DB_SSLMODE` is `verify-full`, and the fleet CA is mounted into the control containers. A value you set in `extra_env` wins. |
| Start order | The usage node starts before the control plane, because the control node's one-shot `migrate` also migrates the usage database. |

A fleet can have one usage node. If you run your own PostgreSQL instead, set the `USAGE_DB_*` values in the control node's
`extra_env` and store the password as the control node's `usage-db-password` secret:

```text
python3 scripts/cdnfoundry_fleet set-secret --secret usage-db-password --node control-1 --from-file ./usage-db-password.txt
```

Fleet writes the password to the bundle's `.env.prod` and leaves every `USAGE_DB_*` value out of a bundle that does not use a
dedicated database.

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

## Grafana

The usage panels of the *Usage and billing* dashboard read the `usage-db` datasource. With usage in the control database it points at
the control database. With a dedicated usage database, Fleet points it at that server and the provisioning step creates the same
read-only role there (`cdnf_grafana`), with access to one view, `grafana_usage_rollups`, and to nothing else. The usage store
migration defines that view, so a usage database that was migrated before this view existed gets it from the next
`cdnf:usage:migrate`. The usage node's access list admits the role from the control nodes and the monitoring host.

## Backup and restore

The control backup run (`cdnf-backup-create`) writes a second snapshot for the usage database when `USAGE_DB_HOST` is set. It is
tagged `cdnfoundry-usage`, is encrypted in the same repository, and follows the same retention. The two snapshots are
independent:

- A usage restore needs only the usage snapshot. On an empty or freshly migrated usage database run, in the one-off maintenance container with `BACKUP_RESTORE_ALLOWED=true`:

  ```text
  php artisan cdnf:backups:restore-usage
  ```

  It restores the newest usage snapshot, or the one you name, and then runs `cdnf:usage:migrate`. It refuses a database whose
  `usage_rollups` already holds rows, and it never connects to the control database.
- A control restore (`cdnf:backups:restore`) needs nothing from the usage server.
- A failed usage dump does not stop the control backup, because the control backup is the one recovery depends on. It is written
  to the log as an error, `the usage database was not backed up`. Check for a `cdnfoundry-usage` snapshot after every backup
  until an alert covers it.

Recovery needs the usage server's own password and the fleet CA, which Fleet keeps in its vault, beside the other keys.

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

`tests/e2e/usage_database_role.py` renders a usage bundle with Fleet and runs it on the real PostgreSQL image: a plain connection, an
unlisted client address, a wrong password and a client without the fleet CA are all refused, and the control image's
`cdnf:usage:migrate` creates the tables over `verify-full`. `tests/e2e/usage_backup_restore.py` runs the backup and restore drill
described above on two real PostgreSQL servers.

`tests/Feature/DedicatedUsageDatabaseTest.php` runs the usage tables on a second database connection and checks routing, both
panel states, the API code, health, metrics, the ledger prune and the copy. The Fleet bundle is covered in `tests/fleet`.
The PHP tests run on SQLite. The role and the backup drill ran on one development host. A run on separate staging hosts, with the
copy of real history and the measured downtime, is still open; see the [findings backlog](validation/findings.md).
