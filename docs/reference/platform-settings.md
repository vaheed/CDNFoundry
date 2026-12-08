---
title: Platform settings reference
description: Reference every PostgreSQL-backed CDNFoundry platform policy field, default, and bound.
---

# Platform settings reference

<Screenshot name="admin-platform-settings" alt="The Platform settings page in the admin panel." />

::: warning Settings are durable product policy
These values live in PostgreSQL, are audited, and may queue global runtime
reconciliation. An environment variable does not replace a setting, and a
runtime change is incomplete until affected targets acknowledge it.
:::

Platform settings are groups of typed fields. The groups and their limits are
defined in `core/config/platform.php`. CDNFoundry stores the values in the
`system_settings` table in PostgreSQL and checks every value against its bounds
before saving. Only administrators can change them.

You can manage them in three ways:

- The admin panel page at `/admin/platform-settings`.
- The API at `/api/admin/system/settings`. Use `GET` to read and `PATCH` to change.
- The commands `cdnf:platform:settings:show` and `cdnf:platform:settings:set`.

Updating `edge_runtime`, `origin_safety`, or `proxy_defaults` queues an
asynchronous global edge reconcile operation. Other groups apply to later
requests or scheduled work. They do not rewrite every domain.

Each table below lists the field name used in the API and commands, the default,
and the allowed range. Ranges are inclusive. The API group names are `display`,
`operations`, `telemetry`, `observability`, `dns_lifecycle`, `domain_monitoring`, `notifications`, `log_push`, `revision_history`,
`rate_limits`, `edge_runtime`, `origin_safety`, and `proxy_defaults`.

The platform DNS zone and its nameservers have their own settings endpoint,
`/api/admin/system/settings/dns`. This page does not cover it.

## Assistant provider

Open **Governance → Assistant settings** in the admin panel. The assistant and
both role switches start disabled. Enter one OpenAI-compatible HTTPS base URL,
including its API path such as `/v1`, in **Endpoint URL**. Enter the model ID
and API key, then save. Leave the key blank on later saves to keep the key for
the same endpoint. Private services may accept connections without an API key.

**Test saved connection** queues a synthetic prompt on Horizon's dedicated
`assistant` queue. The test sends no domain data and stores only status and
latency. A successful test of the current provider configuration is required
before enabling the assistant. Public inference also requires the external
data-sharing switch. Changes to the endpoint, model, key, or timeout require a
new test.

The endpoint must implement the OpenAI-compatible `POST /chat/completions`
API relative to the configured base URL. For a public endpoint, the worker
checks that every DNS answer is public and pins TLS to a validated address.
For a private endpoint, enter its exact RFC1918 IPv4 or IPv6 unique-local
address in **Private IP address**. The worker verifies the certificate for the configured hostname and
declines redirects in both cases. There is no default inference URL.

Administrators upgrading from environment-based configuration must save the
endpoint in the panel. Saving the same URL and address retains its API key.
An endpoint change
requires a new test and clears the previous API key unless a replacement is
entered. Administrators can turn off the assistant if the configured URL
becomes unavailable.

To qualify a real model without changing a deployed platform, run
`python3 tests/e2e/assistant_live_provider.py --endpoint BASE_URL --model MODEL_ID --conversation`.
For private inference, pass `--private-address IP`. The test uses disposable SQLite
and Valkey and reports status and latency. Supply the test key through
`CDNF_ASSISTANT_TEST_API_KEY` in the process environment.

### Conversation qualification

Open **Account → Assistant** after enabling the assistant and your role under
**Governance → Assistant settings**. To exercise both panel
roles with synthetic accounts and a disposable SQLite database, run
`CDNF_BROWSER_ASSISTANT=true tests/browser/run.sh assistant.spec.ts`.
Use the conversation page for documentation. Choose an assigned domain in the
assistant, open **Ask assistant** from its domain page, or name the domain when
asking for live diagnostics. A named domain is checked against your permissions
before the assistant loads its data. Administrators also have a platform health
topic. Besides service states it holds totals across every domain for the last 24 complete UTC hours and the 24 before:
requests, bytes sent, cache hits, 4xx and 5xx responses, origin errors, and the average origin response time. It names no
domain and holds no percentiles or per-edge figures. Those totals are sent to the configured model with the rest of the
evidence. The selected topic supplies context for short or
general questions. If another available topic is a clearer match, the panel
suggests switching. If the assistant needs more information, it offers an
example for the selected topic. Use the example to fill the question field,
or edit and retry a failed question from the transcript. Replies format
paragraphs, lists, and emphasis after validation. A priority question asks for
one first check. A question about a specific health category uses that category's
evidence. Comparisons require observations for both periods. Certificate-expiry
replies show the remaining full days and the expiry timestamp in UTC.
For four supported ambiguous phrases
about upstream availability, upstream response time, request timeouts or service
responsiveness, the worker sends the configured model only the fixed phrase and
selected topic. A recognized classification allows a reply for that topic. If the result is
unclear, the panel asks you to specify the resource or behavior. Classification
and the reply share the same timeout and budget. Each reply uses fresh evidence. Traffic investigations combine scoped
traffic totals, observed 502 responses, cache misses and expirations with recent
origin-health states. When traffic data is unavailable,
the reply can still report origin health and explain the gap. Aggregates cannot
identify the cause or status of an individual request.

| Topic | Evidence available | Limits |
| --- | --- | --- |
| Documentation | Versioned excerpts from the installed guides and reference | The caller's role controls the page list. |
| Domain health | Verification, deployment revision, TLS expiry, cache and compression, DNS summaries, origin health, security profiles, rules, log push and notification availability | The worker checks access to the selected domain. Only the first 20 DNS records are summarized. |
| Domain traffic | Request, DNS, cache, origin error and security aggregates | The 24-hour window uses complete UTC hours. When ClickHouse is unavailable, the panel can report partial traffic totals from hourly accounting. |
| Platform health | Published health categories, edge and DNS inventory counts, up to 20 edge IDs with pressured cells, drift, failed operations, backup status and the latest operations report period | Administrators only. Stale snapshots are unavailable. |

Questions and prior answers remain in encrypted conversation history. The
worker sends versioned documentation excerpts or bounded summaries of the
selected resource to the configured provider. It omits live domain and DNS
record names, raw logs, DNS values, origin addresses and credential fields.
The documentation search omits passages containing recognizable credential
patterns and direct instructions to override scope.
Each turn is checked against the actor's current access before inference and
before publication. Each account can keep up to 20 conversations with 12 turns
each. Users can delete their own conversations. The daily history job deletes
up to 100 conversations inactive for more than 30 days.

Individual edge, cell, location and pool diagnostics, deployment and backup
records, customer records and settings are available through the existing
administrator workflows. The assistant shows advisory conditions reported by
platform monitoring or the selected domain's origin, certificate and security
checks. When a healthy proxied origin is reported and caching is disabled, the
panel suggests reviewing eligible routes. The certificate advisory uses the
configured expiry alert window. Administrators also see reported capacity
pressure and the latest available operations report period.

On a verified active domain, the qualification page can preview a full cache
purge or a firewall rule that logs requests with a specified path prefix.
Each preview shows the domain and impact. Confirmation expires after five
minutes or when the domain revision, cache epoch or provider settings change.
Changes use the platform's existing delivery operations and show their status.
The panel distinguishes a saved rule with unconfirmed edge delivery from a
deployed rule. A full purge advances the cache epoch and cannot be undone. To
roll back a monitoring rule, open the domain's **Firewall** tab and delete the
rule for the requested path prefix.

The administrator settings page shows UTC-day reserved request and token
budgets, failed or cancelled requests, connection test duration, and the latest
completed reply duration from queue entry to completion. The scheduler records
platform-wide counts and reserved tokens for completed UTC days in the
[ClickHouse usage rollup](telemetry-schema.md#assistant-usage). PostgreSQL
receipts enforce current budgets independently of rollup availability.
Run `python3 tests/e2e/assistant_provider.py --queue` for a disposable HTTPS
transport and queue check. Run `python3 tests/e2e/assistant_traffic_outage.py`
to check traffic isolation, outage fallback, and usage rollup recovery on
disposable ClickHouse and PostgreSQL. Use the live-provider command above to qualify a specific model. From a running
development checkout with its provider configured, run
`tests/browser/run-assistant-live.sh` to submit synthetic questions through
both panels and the assistant queue.

| Limit | Default | Allowed |
| --- | --- | --- |
| Request timeout | 15 seconds | 3–30 seconds |
| Requests per UTC day | 100 | 1–10,000 |
| Requests per user per UTC day | 10 | 1 up to the daily request limit |
| Tokens per UTC day | 100,000 | 1,024–10,000,000 |

Connection probes reserve 1,024 tokens against the daily budget. Queued
conversation replies reserve 12,288 tokens and share the same request and
per-user limits. Production panel conversations remain gated until release
qualification.

## Display

| Field | Default | Allowed |
| --- | --- | --- |
| `timezone` | `UTC` | IANA timezone, such as `Asia/Tehran` |

The administrator picks one display timezone for both panels. It applies to
date and time fields, tables, charts, and analytics views. API timestamps,
exports, and database values stay in UTC. Changing this group is audited and
queues no edge operation. It does not change the timezone of an external Grafana.

## Operations

| Field | Default | Allowed |
| --- | --- | --- |
| `audit_retention_days` | 365 | 30–3,650 |
| `security_event_retention_days` | 30 | 7–365 |
| `operation_retention_days` | 90 | 7–3,650 |
| `usage_hourly_retention_days` | 35 | 8–380 |
| `usage_daily_retention_days` | 365 | 90–3,650 |
| `edge_task_retention_days` | 30 | 7–365 |
| `cache_purge_retention_days` | 90 | 7–730 |
| `tls_order_retention_days` | 180 | 30–1,095 |
| `scheduler_stale_seconds` | 180 | 60–3,600 |
| `clock_drift_warning_seconds` | 5 | 1–300 |
| `backup_stale_hours` | 26 | 1–168 |
| `failed_operations_window_minutes` | 60 | 5–1,440 |

- `audit_retention_days`: a daily job deletes audit events older than this, in small batches.
- `security_event_retention_days`: a daily job deletes edge-reported security events older than this. The control plane keeps one row per domain, edge, reason, and hour, so a flood of reports cannot grow the table faster than that.
- `operation_retention_days`: a daily job deletes finished operations older than this. Pending and running operations, and failed operations nobody has acknowledged, are kept.
- `usage_hourly_retention_days`, `usage_daily_retention_days`: a daily job sums hourly usage into days, and days into months, after these periods. Totals are unchanged.
- `edge_task_retention_days`, `cache_purge_retention_days`: a daily job deletes succeeded and failed edge tasks, and finished cache purges with their URL lists, older than these. Pending and running ones are kept.
- `tls_order_retention_days`: a daily job deletes finished certificate orders and their challenges older than this. The newest order of every domain is kept, and certificates are never deleted.
- `scheduler_stale_seconds`: health turns degraded when the scheduler heartbeat is older than this.
- `clock_drift_warning_seconds`: the largest host clock offset that monitoring and qualification accept.
- `backup_stale_hours`: the largest accepted age of the newest verified off-host control database backup.
- `failed_operations_window_minutes`: how long a failed operation counts toward the `cdnfoundry_operations_failed_recent` gauge and the `CDNFoundryFailedOperations` alert. The alert resolves once the last failure is older than the window.

## Telemetry

| Field | Default | Allowed |
| --- | --- | --- |
| `raw_retention_days` | 7 | 1–30 |
| `one_minute_retention_hours` | 48 | 12–168 |
| `hourly_retention_days` | 400 | 30–730 |
| `daily_retention_days` | 1,095 | 365–3,650 |
| `prometheus_retention_days` | 30 | 7–365 |
| `loki_retention_days` | 14 | 1–90 |
| `finalization_delay_minutes` | 15 | 5–1,440 |
| `ipv4_mask_bits` | 24 | 8–32 |
| `ipv6_mask_bits` | 48 | 16–64 |

The masking and finalization fields are active application policy.
`finalization_delay_minutes` labels intervals newer than the delay as
provisional. The mask fields set how many leading bits of a client address stay
visible in normal views and exports.

The shipped ClickHouse schema has fixed TTLs (time-to-live deletion rules).
Changing a retention value does not migrate ClickHouse tables, Prometheus, or
Loki. Each default below matches the shipped schema and Compose files, and a
contract test fails if they drift.

### Retention tiers

| Tier | Holds | Retention | Setting |
| --- | --- | --- | --- |
| Raw events | Every request, security, TLS, and DNS event | 7 days | `raw_retention_days` |
| 1-minute rollup | Live and NOC panels, split by PoP, protocol, and status | 48 hours | `one_minute_retention_hours` |
| Hourly rollup | Traffic with latency quantiles, 5-minute usage for billing | 400 days | `hourly_retention_days` |
| Daily rollup | The same traffic at day resolution | 3 years | `daily_retention_days` |
| Prometheus | Metrics, recorded SLO and dashboard series | 30 days | `prometheus_retention_days` |
| Loki | Operational logs | 14 days | `loki_retention_days` |

The 5-minute usage rollup (`edge_usage_5m`) is kept as long as the hourly
rollup, because 95th-percentile billing needs every 5-minute interval of a
month.

## Observability links

| Field | Default | Allowed |
| --- | --- | --- |
| `grafana_explore_url` | empty | absolute `http` or `https` URL, up to 2,048 characters, or empty |

The admin panel uses this URL for the **Live Logs** link. When it is empty,
CDNFoundry falls back to the `GRAFANA_EXPLORE_URL` environment variable, see the
[configuration reference](configuration.md). The link never takes part in
serving traffic.

## DNS lifecycle

| Field | Default | Allowed |
| --- | --- | --- |
| `deprovision_delay_days` | 7 | 1–365 |
| `domain_reclaim_cooldown_days` | 7 | 1–365 |

- `deprovision_delay_days`: a disabled domain keeps serving its last valid DNS and edge state for this long. Removal then starts asynchronously.
- `domain_reclaim_cooldown_days`: a fully removed domain name stays reserved for this long before another account can claim it.

## Domain monitoring

| Field | Default | Allowed |
| --- | --- | --- |
| `nameserver_enforcement` | on | on or off |
| `active_check_hours` | 12 | 1–24 |
| `mismatch_confirmations` | 3 | 1–10 |
| `confirmation_spacing_minutes` | 60 | 5–720 |
| `registration_check_days` | 7 | 1–30 |
| `registration_warning_days` | 30 | 1–90 |

- `nameserver_enforcement`: when on, an active domain whose nameservers changed is un-verified. When off, the change is only recorded in the audit log and the domain stays active.
- `active_check_hours`: how often each active domain's delegation is re-checked.
- `mismatch_confirmations` and `confirmation_spacing_minutes`: the number of consecutive checks that must show a different delegation, and the time between them, before a domain is un-verified. A failed lookup never counts.
- `registration_check_days`: how often each registration expiry is looked up. A domain within the warning window is checked daily.
- `registration_warning_days`: panels highlight an expiry inside this window, and users get a reminder when it starts and again at 14, 7, 1, and 0 days.

## Notifications

| Field | Default | Allowed |
| --- | --- | --- |
| `domain_user_channels` | off | on or off |
| `max_channels_per_user` | 5 | 1–20 |
| `max_platform_channels` | 20 | 1–100 |
| `channel_messages_per_minute` | 6 | 1–60 |
| `pause_after_failures` | 10 | 3–100 |
| `origin_error_percent` | 20 | 1–100 |
| `origin_error_min_requests` | 100 | 10–100,000 |

- `domain_user_channels`: lets domain users add Telegram, Discord, and Slack channels for their assigned domains. When turned off, user channels stop sending within a minute and are kept.
- `channel_messages_per_minute`: further events inside the minute are merged into one digest message.
- `pause_after_failures`: a channel whose deliveries fail this many times in a row is paused until its owner resumes it.
- `origin_error_percent` and `origin_error_min_requests`: a domain whose origin errors reach this share of at least this many requests over five minutes sends one notification, then waits an hour. See [Notifications](../guides/notifications.md).

## Log push

| Field | Default | Allowed |
| --- | --- | --- |
| `domain_user_log_push` | off | on or off |
| `max_destinations_per_domain` | 2 | 1–5 |
| `max_destinations` | 2,000 | 1–20,000 |
| `batch_rows` | 5,000 | 100–50,000 |
| `max_batches_per_run` | 5 | 1–20 |
| `failure_notify_after` | 5 | 1–100 |

- `domain_user_log_push`: lets domain users push the logs of their own domains to an endpoint they control. When turned off, every push stops within a minute and the destinations are kept. Central platform logs are not affected. See [Log push](../guides/log-push.md).
- `max_destinations`: bounds the worker time spent each minute across all domains.
- `batch_rows` and `max_batches_per_run`: one delivery carries at most this many rows, and a destination that is behind sends at most this many deliveries a minute, so it catches up over several minutes.
- `failure_notify_after`: a destination that fails this many deliveries in a row sends one "log push failing" notification.

## Revision history

| Field | Default | Allowed |
| --- | --- | --- |
| `retention_days` | 1 | 1–365 |
| `minimum_revisions_per_domain` | 10 | 2–100 |

CDNFoundry keeps every validated edge revision from the last `retention_days`
days. It also always keeps the newest `minimum_revisions_per_domain` revisions of
each domain as rollback points. Revision numbers keep rising and are never reused.

## API rate limits

Each limit applies per identity, counted over one minute unless the name says
`per_hour`. A user or API token is one identity. `login_per_minute` counts per
source IP address and account name. `edge_registrations_per_hour` counts per
source IP address.

| Field | Default per identity | Allowed |
| --- | --- | --- |
| `login_per_minute` | 10 | 1–1,000 |
| `account_reads_per_minute` | 600 | 1–10,000 |
| `account_mutations_per_minute` | 240 | 1–5,000 |
| `bulk_per_minute` | 12 | 1–1,000 |
| `origin_tests_per_minute` | 20 | 1–1,000 |
| `edge_registrations_per_hour` | 10 | 1–1,000 |
| `edge_agent_per_minute` | 600 | 1–10,000 |

## Edge runtime

| Field | Default | Allowed |
| --- | --- | --- |
| `heartbeat_fresh_seconds` | 45 | 10–300 |
| `placement_drain_seconds` | 300 | 30–86,400 |
| `promotion_quorum_percent` | 100 | 1–100 |
| `promotion_grace_seconds` | 120 | 30–3,600 |
| `probe_min_vantage_points` | 2 | 2–20 |
| `probe_result_max_age_seconds` | 180 | 30–3,600 |
| `max_domain_artifact_bytes` | 2,097,152 | 65,536–16,777,216 |

- `heartbeat_fresh_seconds`: an edge is routable only while its last authenticated heartbeat is this recent.
- `placement_drain_seconds`: the minimum overlap after a new placement is active before the old one may drain.
- `promotion_quorum_percent`: the share of healthy PoPs that must acknowledge a placement before it is promoted. At least one must always acknowledge.
- `promotion_grace_seconds`: a PoP that has not acknowledged after this long in deploying counts as lagging. It stops counting toward the quorum and catches up on its own.
- `probe_min_vantage_points`: how many other PoPs must report on a PoP before failed probes can withdraw it from DNS. A fleet with fewer never withdraws a PoP on probes.
- `probe_result_max_age_seconds`: a probe result older than this no longer counts.
- `max_domain_artifact_bytes`: the hard size limit for one per-domain edge artifact before signing.

Existing rows may still contain the older telemetry quorum, maximum-age, and
future-skew values. Current workers ignore those three stored fields. Updates
keep them for mixed-version compatibility, and the API does not accept them as
new input. Other unknown stored fields still fail validation.

## Origin safety

| Field | Default | Allowed |
| --- | --- | --- |
| `private_origin_allowlist` | empty | up to 128 private IPv4/IPv6 CIDRs |
| `blocked_origin_networks` | empty | up to 128 IPv4/IPv6 CIDRs |
| `blocked_origin_addresses` | empty | up to 128 IPv4/IPv6 addresses |

Both the control plane and the edge agent apply these lists after DNS
resolution. The allowlist cannot override the rejection of unspecified,
loopback, link-local, metadata, multicast, reserved, platform, edge-service, or
proxy-loop destinations. The blocked lists add to the built-in rules.

## Proxy defaults

| Field | Default | Allowed |
| --- | --- | --- |
| `enabled` | true | boolean |
| `redirect_https` | false | boolean |
| `http_versions` | `1.1`, `2` | one or both |
| `retry_count` | 0 | 0–2 |
| `diagnostic_response_headers` | false | boolean |

`enabled`, `redirect_https`, `http_versions`, and `retry_count` are copied into the
edge snapshot only when a domain has no explicit value of its own. `retry_count`
applies to failed idempotent origin connections.

`diagnostic_response_headers` is the platform default for diagnostic headers. A
domain chooses **Inherit** (the default), **On** or **Off** in its Proxy defaults,
and **Send public response headers** in the Public response headers group is
the master switch: turning it off suppresses public and diagnostic headers for every domain. The result is one decision per domain, carried
in the signed snapshot. When it is on, the response carries `cdnf-diag-origin-status`
(the HTTP status the origin returned); when it is off, that header is suppressed.
The `Server` header stays suppressed in both cases. The origin role, its transitions, errors and the security reason
are never sent in a header: they stay in the authenticated interfaces and the edge
log. A new domain inherits, and an existing platform value that was on stays on as
the default. A rollback restores the domain's previous choice. Changing a value
queues a global edge reconciliation, so it reaches every edge as one signed revision.
The `Server` header never shows a version, whatever the setting.

## Active origin monitoring

| Field | Default | Allowed |
| --- | --- | --- |
| `enabled` | false | boolean |
| `minimum_interval_seconds` | 60 | 30–3600 |
| `max_representatives` | 3 | 1–5 |
| `manual_tests_when_off` | false | boolean |
| `domain_probes_per_minute` | 300 | 1–10,000 |
| `account_probes_per_minute` | 300 | 1–100,000 |
| `worker_slot_seconds_per_minute` | 240 | 10–3,600 |

Active monitoring is the scheduled health check of a proxied origin. It is off for a new installation. An upgrade
turns it on only when a proxied origin already had a scheduled check, so the upgrade changes no behavior; an
administrator can turn it off at any time.

`enabled` is a platform switch that overrides every domain and origin setting. When it is off, no check is
scheduled, every queued or running check is stopped in the same transaction, no probe leaves an edge, and each
origin shows its active signal as **Health check disabled**. A domain's own switch works only while the platform
allows it. Passive failure detection and runtime failover are not affected: an unhealthy passive report is still
shown, and traffic still fails over.

A manual origin test is refused while monitoring is off unless `manual_tests_when_off` is on. `minimum_interval_seconds`
is a floor: an origin that asks for a shorter interval is checked at the floor. `max_representatives` and
`domain_probes_per_minute` bound the checks of one origin and of one domain. Independently of the settings, one destination (an address and a port) receives at most 8 probes a minute, confirmations included, however many domains or records point at it, and a manual test of an origin is refused for 30 seconds after the last one.

`account_probes_per_minute` bounds the probes of all the domains one account is assigned to, so adding domains adds no probe capacity. `worker_slot_seconds_per_minute` is the probe time one edge worker may be given in a minute: a probe is charged its measured time (at least half a second), and a failing or unanswered probe is charged the full 5-second timeout, so the default 240 allows 48 dead origins a minute. A worker over its budget is skipped and another worker of the same reachability group takes the probe. Probes that test the same thing (same address and port, host header, SNI, scheme, TLS policy and health path, from the same reachability groups) are one probe: a scheduled check that finds a result no older than the minimum interval copies its facts (reachable or not, from which groups, how fast) to its own record instead of probing again, and it does not copy which edge probed. A manual test is never merged. The agent runs a probe task once: a task id it already ran is answered as replayed, without contacting the origin.

## Public response headers

| Field | Default | Allowed |
| --- | --- | --- |
| `enabled` | true | boolean |
| `prefix` | `cdnf-` | lowercase words joined by hyphens, ending in a hyphen, at most 24 characters |
| `show_pop_location` | false | boolean; send the serving PoP country code |

With the default prefix a proxied response carries up to four short headers:

| Header | Value |
| --- | --- |
| `cdnf-ray` | The reference of this request: 32 hexadecimal characters, new for every response (a cache hit included) and equal to the `request_id` stored in the edge log. Quote it to find the request. |
| `cdnf-cache-status` | The cache decision: `HIT`, `MISS`, `EXPIRED`, `STALE`, `REVALIDATED`, `UPDATING` or `BYPASS`. Not sent on a response the edge itself refuses. |
| `cdnf-pop` | The serving PoP country code, such as `DE`, when `show_pop_location` is enabled. Each PoP uses its own configured country; no private infrastructure name is sent. |
| `cdnf-mitigated` | `1`, only on a response the edge itself refused. It names no rule and no reason. |

No address, host name, cell, version, revision, rule detail or credential appears
in any of them. The edge removes every header under the prefix that a client, an
origin or a response rule supplies, so a visitor cannot be shown a forged value,
and a response rule cannot name a header under the prefix. This holds while the
headers are switched off as well. The prefix must not start a name that HTTP, a
cache, a browser policy, authentication, cookies or the platform own (`x-`,
`content-`, `cache-`, `set-`, `sec-` and similar), and the internal control
namespace is fixed and cannot be chosen.

Changing a field queues a global edge reconciliation and reaches every cell in one
signed revision, without a restart. A cell that still runs a snapshot without these
fields sends no public header and removes nothing, so during a rolling change the
old behavior stays until the cell receives the new revision. The earlier
`X-CDNF-Cache`, `X-CDNF-Origin`, `X-CDNF-Origin-Transition`, `X-CDNF-Error` and
`X-CDNF-Security-Reason` response headers are gone from every response of a cell that
runs the new snapshot: read `cdnf-cache-status`, and use the operations and request
views for the origin role and errors.

## API examples

A `PATCH` of `edge_runtime`, `origin_safety`, or `proxy_defaults` returns
`202 Accepted` with an operation ID you can follow. Send a new `Idempotency-Key` for each change.

Read all groups:

```sh
curl --fail \
  --header "Authorization: Bearer ${CDNF_TOKEN}" \
  https://control.example.com/api/admin/system/settings
```

Update one group:

```sh
curl --fail --request PATCH \
  --header "Authorization: Bearer ${CDNF_TOKEN}" \
  --header "Idempotency-Key: 8d90bd25-afcb-40df-89e1-61087b85ca91" \
  --header "Content-Type: application/json" \
  --data '{"values":{"heartbeat_fresh_seconds":45}}' \
  https://control.example.com/api/admin/system/settings/edge_runtime
```

The header-controls migration preserves an existing disabled or forced-off policy
by disabling the master switch. It retires the fleet-wide text label and leaves
location visibility off. When proxied records exist, migration queues a bounded
global reconciliation after commit. Subsequent changes through the admin panel
or API also queue signed artifacts; do not edit runtime files. Changing
a PoP country also queues a bounded reconciliation of its assigned domains.
