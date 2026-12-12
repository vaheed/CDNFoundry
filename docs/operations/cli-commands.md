---
title: CDNFoundry CLI commands
description: Complete reference for CDNFoundry-owned Artisan commands and their schedules.
---

# CDNFoundry CLI commands

::: danger Confirm the target environment
Before a production command, verify the exact release, Compose files,
environment file, host role, and database endpoint. Never paste secrets into
command arguments or run maintenance commands against an assumed context.
:::

These are the Artisan commands CDNFoundry adds. Most run by themselves on the scheduler. You run the others by hand. Run commands from the Laravel application directory, or through the repository's `core` Docker Compose service. List only CDNFoundry commands with:

```sh
php artisan list cdnf
docker compose -f compose.dev.yml run --rm core php artisan list cdnf
```

View the authoritative arguments and options for any command with:

```sh
php artisan help cdnf:<area>:<action>
docker compose -f compose.dev.yml run --rm core php artisan help cdnf:<area>:<action>
```

Commands that enqueue work return before asynchronous runtime changes finish.
Run production examples with `docker compose --env-file .env.prod -f
compose.prod.yml exec core php artisan ...` against an already-running `core`
service.

## Administration

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:admin:create {--name=} {--email=}` | Prompts for a password and creates an administrator plus an audit event. Fails on invalid or duplicate input; avoid supplying passwords in shell arguments or history. | No |

```sh
docker compose -f compose.dev.yml run --rm core php artisan cdnf:admin:create --name="Operations Admin" --email="admin@example.test"
```

## API

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:api:openapi {--check}` | Generates the route-derived OpenAPI contract and endpoint catalog. `--check` makes no changes and fails when committed artifacts are stale; without it, the command rewrites generated documentation. | No |

```sh
docker compose -f compose.dev.yml run --rm core php artisan cdnf:api:openapi --check
```

## Audit

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:operations:prune {--batch=5000}` | First closes a bounded batch of operations still pending or running after 3 days as failed with the code `operation_stale`. Then permanently deletes one bounded batch of finished operations older than `operation_retention_days`, and failed operations 14 days after they finished, acknowledged or not. | Daily at 03:30 |
| `cdnf:history:prune {--batch=5000}` | Permanently deletes one bounded batch each of finished edge tasks, finished cache purges, finished certificate orders (never the newest of a domain), and domain-name holds 30 days past their reclaim date. | Daily at 03:35 |
| `cdnf:log-exports:prune` | Deletes request log export files past their 24 hour retention and partial files left by an export that did not finish, and marks those exports as no longer available. | Hourly |
| `cdnf:usage:compact {--periods=40}` | Sums hourly usage older than `usage_hourly_retention_days` into daily rows, and daily usage older than `usage_daily_retention_days` into monthly rows. Totals are unchanged and each period is one transaction. | Daily at 03:45 |
| `cdnf:telemetry:enforce-disk-budget` | Reads free space on the ClickHouse disk. When it is under `disk_minimum_free_percent`, drops whole partitions, oldest first, until free space is 5 points above the minimum, at most 100 per run. Order: ClickHouse's own logs, raw events and 1-minute rollups, hourly rollups, then daily rollups. Today's raw events and the current and previous month of every rollup are never dropped. Each drop is logged as `telemetry_partition_dropped`. | Every five minutes |
| `cdnf:usage:copy {--verify} {--chunk=1000}` | Copies the usage tables from the control database to the dedicated usage database in chunks and verifies row counts and totals. With `--verify` it only compares both databases and changes nothing. Rerunning it is safe. | No |
| `cdnf:updates {action} {id?} {--status=} {--release=} {--manifest=} {--detail=} {--ruleset=} {--image=} {--hosts=} {--data=}` | Used by Fleet. `list` prints the unfinished security update requests as JSON; `report` records what Fleet did with one; `available` records the newest upstream releases Fleet read. It never deploys anything. | No |
| `cdnf:usage:migrate` | Migrates the dedicated usage database when `USAGE_DB_HOST` is set; with usage on the control database it reports that there is nothing to migrate. | No |
| `cdnf:security-events:prune {--batch=5000}` | Permanently deletes one bounded batch of security events older than `security_event_retention_days`. | Daily at 03:20 |
| `cdnf:audit:prune {--batch=1000}` | Permanently deletes one bounded batch of audit events beyond configured retention. Increase the batch cautiously because deletion load grows with it. | Daily at 03:10 |

## Backups

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:backups:create {--wait}` | Creates backup and operation records, then queues an encrypted PostgreSQL Restic backup. `--wait` executes the job in the foreground and waits for repository acknowledgement. Fails if the repository is not configured. | Daily at 01:30 when configured |
| `cdnf:backups:maintain {task}` | `prune` forgets snapshots beyond the retention window (14 daily, 8 weekly, 6 monthly by default) and reclaims their space; `check` runs `restic check` on the repository. Each queues an operation. Fails if the repository is not configured. | `prune` daily at 04:10, `check` Sundays at 05:00, when configured |
| `cdnf:backups:restore {operation?} {--snapshot=}` | Restores a control backup. Give the UUID of a successful restore-preflight operation, or `--snapshot=<Restic snapshot ID>` to restore into an empty database on a fresh node (not both). Destructive. Refuses to run unless `BACKUP_RESTORE_ALLOWED=true` is set in that one container. Enters maintenance mode, runs migrations, queues reconciliation, and leaves maintenance mode active if recovery fails. | No |
| `cdnf:backups:restore-usage {snapshot=latest}` | Restores the dedicated usage database from its own `cdnfoundry-usage` snapshot (a Restic snapshot ID, or the newest by default), then runs `cdnf:usage:migrate`. Refuses a database whose `usage_rollups` already holds rows and never connects to the control database. Destructive. Refuses to run unless `BACKUP_RESTORE_ALLOWED=true` is set in that one container. | No |

```sh
docker compose --env-file .env.prod -f compose.prod.yml exec core php artisan cdnf:backups:create --wait
docker compose --env-file .env.prod -f compose.prod.yml exec core php artisan cdnf:backups:restore 6f9619ff-8b86-d011-b42d-00c04fc964ff
```

## Control plane high availability

These commands serve the optional two-node control plane. The operator normally
runs them through `cdnfoundry-fleet control ...` (see
[Control-plane high availability](./control-plane-high-availability.md)), not by hand.

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:control:guard` | Exits non-zero unless this node may run application services: PostgreSQL is the writable primary, this node is the recorded active node, and no reachable peer reports a higher epoch. The `horizon` and `scheduler` containers run it before starting. | At container start |
| `cdnf:control:enforce` | Asks Horizon to terminate when this node has been replaced, so the restart fails the start guard. | Every minute |
| `cdnf:control:observe` | On the active node, records whether the standby is streaming PostgreSQL, its replay lag, and whether the Valkey replica is linked. Skips on a single node. | Every minute |
| `cdnf:control:status` | Prints `ha` (`none`, `ready`, or `degraded`), the reasons, the epoch, the address list, and the fencing state as JSON. | No |
| `cdnf:edges:enroll {name} {--country=} {--continent=} {--ipv4=} {--ipv6=}` | Registers a PoP, assigns every cell slot to the default shared pool, optionally adds its public service addresses, and prints its edge ID, pool ID, endpoint ID, and one-time bootstrap token as JSON. Needs valid country and continent codes and an enabled shared pool. Fleet runs it when a PoP is added. | On PoP setup |
| `cdnf:control:fingerprints` | Prints a keyed fingerprint of each shared control secret as JSON. Never prints a value. | No |
| `cdnf:control:manage {action}` | Changes high availability state in one transaction. `addresses --addresses=A,B` sets the ordered control addresses every edge dials (at most two); `record --name --role --address [--fingerprints --lag --valkey-linked]` records a node report (`--role` is `active` or `standby`); `promote --name` increments the epoch and records the node as active; `remove-standby` drops the standby and its address. | No |

## Development review

| Command | What it does | Schedule |
| --- | --- | --- |
| `cdnf:development:review {--user-id=} {--inspect} {--remove}` | Manages two labelled local-only review domains without DNS, routing or certificates. Use [the review fixture script](../development/review-fixtures.md) to refresh and clean synthetic telemetry too. Refuses environments other than local. | Manual, development only |

## DNS and domains

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:dns:deprovision-due` | Dispatches at most 1,000 due DNS-zone deprovision jobs in chunks of 100. It does not wait for PowerDNS changes. | Every minute |
| `cdnf:dns:identity:seed {values}` | Stores the first platform DNS identity from a JSON object with every identity field, validates it, and queues its deployment. An identity that already exists is never changed. Fleet runs it after it installs the control node. | On control install |
| `cdnf:dns:register-primary {--api-url=} {--transfer-endpoint=} {--nameserver=*} {--location=}` | Registers the private PowerDNS primary as a DNS cluster (API key from `PDNS_API_KEY`), queues its connection test, and enables it once healthy when no other primary is enabled. Running it again updates the key and endpoint and adds no second cluster. Fleet runs it after it installs the control node. | On control install |
| `cdnf:dns:repair-drift {--limit=}` | Checks up to `--limit` DNS deployments (at most 1,000), oldest check first. Without `--limit` it checks enough to reach every deployment once a day: the number of deployments divided by 288, at least 100 and at most 1,000. It reports the age of the oldest check as `cdnfoundry_sweep_cycle_seconds{sweep="dns_drift"}`. It compares the zone each DNS target serves with the deployed record sets, and the deployed record sets with the current desired state, and queues one coalesced reconcile for every difference or failed deployment. An unreachable target is not drift. | Every 5 minutes |
| `cdnf:client-reputation:aggregate` | Adds up the offending-client reports of the last five minutes for domains that opted in, updates the shadow reputation bands with their hourly decay, and deletes reports older than an hour and bands older than seven days. It prints `clients_banded`. | Every minute |
| `cdnf:rate-limits:aggregate` | Adds up the latest per-cell counts that edges reported for 1 hour and 24 hour `shared` rate rules, records a mitigation for each key at or over its rule's threshold (at most 100 per domain), and deletes reports older than 50 hours. It prints `mitigations_added`. | Every minute |
| `cdnf:challenge-keys:maintain` | Creates the first challenge key when none exists, replaces the active key after 30 days (the old key keeps verifying for 2 hours), retires previous keys whose overlap is over, and deletes keys retired more than 90 days ago. It prints `rotated`, `retired` and `pruned`. | Every 5 minutes |
| `cdnf:analytics:publish-zones` | Publishes the served zones (name and domain id of every active or pending-verification domain) to ClickHouse as one snapshot, so DNS telemetry rolls up by zone. It writes only when the list changed, and at least every 12 hours; `--force` writes anyway. It does nothing when `CLICKHOUSE_ZONES_PASSWORD` is unset. | Every minute |
| `cdnf:domains:dispatch-nameserver-checks {--limit=100}` | Queues the due scheduled nameserver checks, at most `--limit` (default 100, at most 500) per run, oldest due first. A pending domain is checked on a backoff, an active domain every `active_check_hours`. A check that never finishes is queued again after 15 minutes. | Every minute |
| `cdnf:domains:dispatch-registration-checks {--limit=50}` | Queues the due registration expiry lookups for verified domains, at most `--limit` (default 50, at most 200) per run, spread three seconds apart. | Every 5 minutes |
| `cdnf:domains:expire-claims` | Retires at most 500 unverified claims older than seven days; runtime deletion remains asynchronous. | Every minute |
| `cdnf:domains:finalize-deprovisioning {--limit=100}` | Dispatches finalization for due retired domains after runtime tombstones are safe. The effective limit is clamped to 1–1,000. | Every minute |

## Edge

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:edge:complete-placement-drains {--limit=100}` | Promotes ready target pools after DNS drain, advances desired revisions, records audit events, and queues edge reconciliation. Limit is clamped to 1–1,000. | Every minute |
| `cdnf:edge:dispatch-origin-checks {--limit=100}` | Dispatches a jittered, bounded batch of explicitly enabled origin checks. Limit is clamped to 1–500 and at most five checks are selected per domain. Each run reads at most 2,000 checked records and starts after the record where the last run stopped, so every checked origin is reached in turn. The time one full pass takes is `cdnfoundry_sweep_cycle_seconds{sweep="origin_checks"}`. | Every minute |
| `cdnf:edge:expire-origin-probes {--limit=100}` | Expires unanswered origin probe leases as worker failures, preserving origin health as unknown. Limit is clamped to 1–500. | Every minute |
| `cdnf:client-security:sync-scripts` | For each active domain with client-side security, reads the script and connection reports from ClickHouse since two minutes before the previous run started (at most the last 30 minutes, and the full 30 minutes when the previous start is unknown), records each page and origin once, approves what first appears inside the baseline window, and queues one `client_script.new` notification per domain for the rest. | Every minute |
| `cdnf:notifications:security-mitigations` | For each active domain with a security alert, sums the blocked, challenged, and rate-limited requests the edges reported over the alert's period and queues one `security.mitigations_high` notification when the threshold is reached, then waits an hour for that domain. Reads stored security events only. | Every minute |
| `cdnf:notifications:origin-errors` | Reads the one-minute traffic rollup and queues one `origin.errors_high` notification for each domain whose origin errors reach the platform threshold over five minutes, then waits an hour for that domain. Reads telemetry only; stores nothing. | Every five minutes |
| `cdnf:notifications:traffic-jumps` | Reads the one-minute traffic rollup and queues one `server.errors_high` or `response_time.high` notification for each domain whose 5xx share or P95 response time over five minutes jumped against the hour before, above the platform minimums. It sends none again while the condition lasts. Reads telemetry only. | Every five minutes |
| `cdnf:security:expire-incidents {--limit=200}` | Ends incident profiles whose time is up, in a bounded batch, and sends the end overlay. | Every minute |
| `cdnf:log-push:dispatch` | Queues one bounded push on the `log-push` lane for each active destination that is due, while the administrator switch is on. Retrying destinations wait for their backoff. It stores nothing. | Every minute |
| `cdnf:edge:prune-revisions {--limit=100000} {--seconds=600}` | Permanently removes expired derived edge revisions and artifacts while retaining active and rollback-protected state. One run deletes at most `--limit` revisions (1 to 1,000,000) and stops after `--seconds` (1 to 3,600). It visits domains in order and the next run starts after the last domain it reached, so every domain is reached in turn. The time one full pass takes is `cdnfoundry_sweep_cycle_seconds{sweep="revision_prune"}`. | Daily at 02:30 |
| `cdnf:scheduler:check {--max-age=150}` | Exits non-zero unless the scheduler recorded its heartbeat within the allowed seconds. Used as the scheduler container health check. | Every 30 seconds by Compose |
| `cdnf:edge:promote-placements {--chunk=100} {--chunks=50}` | Promotes deploying placements whose healthy PoPs have acknowledged (the quorum), paging through every deploying placement in chunks. A PoP that has not acknowledged within the promotion grace window stops counting and catches up on its own. | Every minute |
| `cdnf:edge:reconcile-stale-placements {--limit=100}` | Requeues interrupted stale placement deployments so they converge. Limit is clamped to 1–1,000. | Every minute |

```sh
docker compose -f compose.dev.yml run --rm core php artisan cdnf:edge:reconcile-stale-placements --limit=50
```

## Service health

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:health:publish` | Samples existing system and queue checks once, then caches only public component names and states for the status page. It performs no runtime mutation. | Every minute |

## Platform settings

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:platform:settings:show {group?} {--json}` | Reads PostgreSQL-backed settings, descriptions, defaults, and active values. Supply an optional group; `--json` emits machine-readable output. | No |
| `cdnf:platform:settings:set {group} {values}` | Validates a JSON object, updates one setting group and revision, and queues runtime reconciliation when required. Quote JSON to prevent shell expansion. | No |

```sh
docker compose -f compose.dev.yml run --rm core php artisan cdnf:platform:settings:show dns_lifecycle --json
docker compose -f compose.dev.yml run --rm core php artisan cdnf:platform:settings:set dns_lifecycle '{"deprovision_delay_days":14}'
```

## Security and WAF

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:security:reconcile-readiness {--limit=100}` | Expires emergency controls and advances quiet domains through bounded security recovery, producing reconciliation work. Limit is clamped to 1–1,000. | Every minute |
| `cdnf:waf:expire-exclusions {--limit=100}` | Permanently removes due managed-WAF exclusions in bounded domain batches, increments revisions, records audit events, and queues signed edge artifacts. Limit is clamped to 1–1,000. | Every minute |

## TLS

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:system:components` | Prints control plane component and queue health as JSON. `cdnfoundry-fleet doctor` reads it. | On demand |
| `cdnf:tls:dispatch-maintenance {--limit=500} {--orders-only}` | Cleans expired ACME challenges, advances a shared bounded domain sweep for managed-certificate maintenance, and publishes administrator expiry/failure alerts. `--orders-only` runs only the order and challenge part. Limit is clamped to 1–2,000; scan progress advances only after dispatch and resets after each fixed domain-ID range. | Hourly; with `--orders-only` every 5 minutes |

## Usage

| Command and syntax | Purpose and effects | Scheduled |
| --- | --- | --- |
| `cdnf:assistant:publish-usage` | Publishes platform-wide counts and reserved tokens for up to six completed UTC days to ClickHouse. With the control writer unconfigured, it exits without publishing. | Daily at 04:35 UTC |
| `cdnf:usage:finalize` | Dispatches idempotent builds for every UTC usage hour that has no coverage record, up to 48 hours per run, and retries incomplete hours of the last 24 hours. It does not wait for ClickHouse aggregation. | Hourly at minute 20 |
| `cdnf:usage:reconcile {--hours=48}` | Judges each ended usage hour once `cdnf:usage:finalize` has built it, or two hours after it ends when no build has run: records whether the cells' counters cover the hour, compares them with the analytics totals within 1 percent, marks agreeing rows `reconciled` and records disagreements, and prunes ledger rows older than `usage_hourly_retention_days`. It never fills a value from an incomplete hour. | Hourly at minute 35 |
| `cdnf:reports:build {kind} [--period=]` | `kind` is `usage` or `operations`. `--period` is `YYYY-MM` for usage and `YYYY-Www` for operations. Builds the monthly usage report or weekly operations report from rollups as CSV and PDF, and records each file with its checksum. A period that has not finished is refused. | Usage on the 2nd at 03:40 UTC; operations Mondays at 06:00 UTC |

## Scheduler

All command schedules use overlap prevention. Every scheduled task also runs only on the writable active control node (`onOneServer` plus the fence check), so a standby or a returning old node repeats nothing. The scheduler also runs framework
or internal non-command work, which is intentionally not renamed here.

| Scheduled command | Frequency | Purpose |
| --- | --- | --- |
| `cdnf:dns:deprovision-due` | Every minute | Queue due DNS removals |
| `cdnf:dns:repair-drift` | Every 5 minutes | Repair DNS zones that differ from desired state |
| `cdnf:client-reputation:aggregate` | Every minute | Update shadow client reputation bands |
| `cdnf:rate-limits:aggregate` | Every minute | Add up long-window rate counts across cells |
| `cdnf:challenge-keys:maintain` | Every 5 minutes | Rotate and retire the pool-wide challenge keys |
| `cdnf:analytics:publish-zones` | Every minute | Keep the served-zone list that DNS rollups use current |
| `cdnf:domains:expire-claims` | Every minute | Deprovision at most 500 expired unverified claims; preserve verified ownership. |
| `cdnf:domains:finalize-deprovisioning` | Every minute | Finalize safe domain retirement |
| `cdnf:edge:complete-placement-drains` | Every minute | Complete ready placement drains |
| `cdnf:edge:promote-placements` | Every minute | Promote placements by quorum |
| `cdnf:edge:reconcile-stale-placements` | Every minute | Retry stale placements |
| `cdnf:edge:dispatch-origin-checks` | Every minute | Queue due opt-in origin checks |
| `cdnf:edge:expire-origin-probes` | Every minute | Expire unanswered origin probe leases |
| `cdnf:client-security:sync-scripts` | Every minute | Record browser-reported scripts and notify on new ones |
| `cdnf:notifications:security-mitigations` | Every minute | Notify when a domain's mitigated requests reach its alert |
| `cdnf:notifications:origin-errors` | Every five minutes | Notify on origin error spikes |
| `cdnf:notifications:traffic-jumps` | Every five minutes | Notify on server error and response time jumps |
| `cdnf:telemetry:enforce-disk-budget` | Every five minutes | Drop the oldest telemetry when the ClickHouse disk runs low |
| `cdnf:security:expire-incidents` | Every minute | End finished incident profiles |
| `cdnf:log-push:dispatch` | Every minute | Queue due log pushes |
| `cdnf:log-exports:prune` | Hourly | Delete expired request log export files |
| `cdnf:edge:prune-revisions` | Daily at 02:30 | Remove expired derived revision history |
| `cdnf:health:publish` | Every minute | Refresh the sanitized public status page snapshot |
| `cdnf:tls:dispatch-maintenance` | Hourly | Maintain managed certificates and alerts |
| `cdnf:tls:dispatch-maintenance --orders-only` | Every 5 minutes | Advance certificate orders and challenges |
| `cdnf:security:reconcile-readiness` | Every minute | Advance bounded security recovery |
| `cdnf:waf:expire-exclusions` | Every minute | Remove due WAF exclusions |
| `cdnf:usage:finalize` | Hourly at minute 20 | Queue the finalized usage hour |
| `cdnf:usage:reconcile` | Hourly at minute 35 | Reconcile the counter and analytics usage paths |
| `cdnf:reports:build usage` | Monthly on the 2nd at 03:40 | Build last month's usage report |
| `cdnf:reports:build operations` | Mondays at 06:00 | Build last week's operations report |
| `cdnf:audit:prune` | Daily at 03:10 | Delete one expired audit batch |
| `cdnf:security-events:prune` | Daily at 03:20 | Delete one expired security event batch |
| `cdnf:operations:prune` | Daily at 03:30 | Close stale operations and delete one batch of expired ones |
| `cdnf:backups:create` | Daily at 01:30 when configured | Queue the control-plane backup |
| `cdnf:backups:maintain prune` | Daily at 04:10 when configured | Apply backup retention |
| `cdnf:backups:maintain check` | Sundays at 05:00 when configured | Verify the backup repository |
| `cdnf:control:enforce` | Every minute | Stop Horizon on a node that a promotion replaced |
| `cdnf:control:observe` | Every minute | Record standby replication lag and Valkey link |

Laravel's `horizon:snapshot` runs every five minutes, `model:prune` runs hourly,
`queue:prune-failed --hours=2160` runs daily at 03:50 and
`sanctum:prune-expired --hours=24` runs daily at 03:55. They remain unchanged
because they are not CDNFoundry-owned commands.
