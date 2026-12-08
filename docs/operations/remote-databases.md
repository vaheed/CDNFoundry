---
title: Remote PostgreSQL for the control or usage database
description: Run the control database, the usage database, or both on a PostgreSQL server you operate, choose it with one Fleet command, and what stays your responsibility.
---

# Remote PostgreSQL for the control or usage database

CDNFoundry runs two PostgreSQL databases. The **control database** holds desired state (domains, DNS, TLS, users). The **usage
database** holds usage and reporting history; by default it is stored in the control database. You choose where each one runs with
`configure-database`, and the choice is one fleet setting, not a per-host edit.

`configure-database` and `move-control-database` are Fleet CLI commands. Fleet web has no form for them; it can only add a
`usage`-role node.

| Target | Modes | Meaning |
| --- | --- | --- |
| `control` | `embedded` (default) | PostgreSQL runs in the control node's bundle. |
| `control` | `remote` | The control plane uses a server you operate. The bundle carries no `control-db` service. |
| `usage` | `auto` (default) | A `usage`-role node if the fleet has one, otherwise the control database. |
| `usage` | `colocated` | Usage stays in the control database, even if control is remote. |
| `usage` | `node` | The fleet's `usage` role node. See [Dedicated usage database](usage-database.md). |
| `usage` | `remote` | A server you operate. A `usage`-role node cannot exist at the same time. |

The four combinations that matter are all supported: both embedded (the default), remote control with colocated usage, embedded
control with remote usage, and both remote.

## Choose a remote server

Fleet installs and operates none of this server: sizing, patching, backups and failover are yours. Create an empty database and a
role that owns it, then:

```text
python3 scripts/cdnfoundry_fleet configure-database --target control --mode remote \
  --host db.example.net --database cdnf --username cdnf --ca-file ./database-ca.pem
python3 scripts/cdnfoundry_fleet set-secret --secret control-db-password --from-file ./control-db-password.txt

python3 scripts/cdnfoundry_fleet configure-database --target usage --mode remote \
  --host usage-db.example.net --ca-file ./database-ca.pem
python3 scripts/cdnfoundry_fleet set-secret --secret usage-db-password --from-file ./usage-db-password.txt

python3 scripts/cdnfoundry_fleet render
```

| Option | Default | Rule |
| --- | --- | --- |
| `--host` | none | A host name or IP address. Loopback, unspecified, link-local and multicast addresses are refused. |
| `--port` | `5432` | 1 to 65535. |
| `--database`, `--username` | `cdnf` for control, `cdnfoundry_usage` for usage | Letters, digits and underscores. |
| `--sslmode` | `verify-full` | `verify-full` or `verify-ca`. An unverified connection is not offered. |
| `--ca-file` | system roots | PEM certificates that sign the server certificate. A file with a private key is refused. `--clear-ca` returns to the system roots. |

Fleet stores only the address, names and the CA certificate. The passwords stay in the vault. Fleet derives `DB_*` or `USAGE_DB_*`
for every control node, mounts the CA at `/run/secrets/control-db-ca.crt` or `/run/secrets/usage-db-ca.crt`, and a value in a
node's `extra_env` still wins. `setup --config` accepts the same settings under `features.databases.control` and
`features.databases.usage`.

For the control database the password is the vault's `control-db-password`. Fleet generates a value when the fleet is created, so
replace it with the password of your remote role before the first render.

Without `--ca-file` the server certificate is checked against the operating system's roots (`sslrootcert=system`, which needs
libpq 16 or later, as in the control image). With it, only those certificates are trusted.

### What the remote role needs

- The control role owns an empty database. It runs the application's migrations.
- Grafana reads the control database through its own read-only role, `cdnf_grafana`. The provisioning step creates that role with
  the control credentials, so the control role needs `CREATEROLE`. Where the provider does not allow it, create `cdnf_grafana` yourself
  with the statements in `docker/grafana/postgres/provision.sql`, or leave monitoring out.
- The server's access list admits the control node's address over TLS (`hostssl`) with `scram-sha-256`. Add the monitoring host
  when monitoring is dedicated.

## Move an existing control database

`configure-database --mode remote` points the control node at the new server and moves nothing. To carry the data across, use the
guided move. It needs backups configured, an empty remote database, and the remote password stored as `control-db-password`.

```text
python3 scripts/cdnfoundry_fleet set-secret --secret control-db-password --from-file ./control-db-password.txt
python3 scripts/cdnfoundry_fleet move-control-database --host db.example.net --database cdnf --username cdnf --ca-file ./database-ca.pem \
  --confirm "MOVE CONTROL DATABASE"
```

| Step | What happens |
| --- | --- |
| Check | From the control node, Fleet connects to the remote database exactly as the application will (TLS, CA, role) and counts its tables. A non-empty database stops the move before anything changes. The password goes on standard input, never in a command line. |
| Stop writers | `web`, `horizon`, `scheduler`, `notifier` and `edge-control` stop. DNS and HTTP traffic do not pass through them, so serving continues from the last published state; panel and API changes wait. |
| Backup | A verified backup is taken. |
| Switch | Fleet saves the remote setting, renders and activates the control node. Its one-shot `migrate` creates the schema in the remote database. |
| Restore | The control plane's own restore loads the backup into the remote database. |
| Compare | Row counts of every table, except the ones the backup and the restore themselves change (`audit_logs`, `operations`, `backups`, cache and queue tables), must match the counts taken before. |
| Start | The writers start. |

If any step after the switch fails, Fleet saves the embedded setting again, activates the control node on it and starts the writers.
The embedded volume is never changed or removed by the move; delete it by hand once you trust the remote server. A control node
that is already remote is not moved again: take a backup and use `restore` against the new server instead.

## What changes

- `configure-database` alone moves no data. Use the guided move above, or restore a backup into the new server first.
- Switching usage between `colocated`, `node` and `remote` moves nothing by itself. Use `cdnf:usage:copy` as described in
  [Move existing history](usage-database.md#move-existing-history).
- The control backup (`cdnf-backup-create`) dumps the control database over the same verified TLS settings, so a remote control
  database is backed up from the control node.
- If the remote server is down, the control plane reports the component as degraded and queued work retries; DNS and HTTP traffic do
  not pass through it. A remote usage database follows the [usage outage behaviour](usage-database.md#when-the-usage-database-is-down).
- Grafana's control-database datasource and its provisioning step use the same CA file and database name, on the control node and on a
  dedicated monitoring host.

## Qualification

`tests/e2e/remote_control_database.py` runs a real TLS PostgreSQL server and the real control image, with the files Fleet rendered:
the full migration over `verify-full`, refusal of system roots and of a plain connection, backup and restore against the remote
server, a move that keeps every table's rows, and Grafana's provisioning and a real Grafana datasource with and without the CA.
The move command's orchestration is covered by `tests/fleet/test_control_actions.py` with a recording transport.

## Limits

- Grafana's usage panels read the usage server through the same read-only role. A remote usage role needs `CREATEROLE`, like the control role.
- There is no failover for a remote server inside Fleet. Use your provider's high availability.
- The run on separate staging hosts, and a guided move on a live fleet over SSH, are not done; the move is qualified by the
  mechanism run above and by tests of its orchestration.
