---
title: Edge-agent API
description: Reference the private mutual-TLS protocol between CDNFoundry edge agents and the control plane.
---

# Edge-agent API

::: danger Edge identity is one host's credential
Enroll with the one-time token, persist the issued identity, then remove the
bootstrap token. Never clone an agent state volume or reuse one edge identity
on another host.
:::

Edge routes are rooted at `/edge/v1`. They are not part of the customer API.
The dedicated edge-control listener serves them. Only `/register` works without
a client certificate: it needs the one-time bootstrap token and is rate limited.
Every other route needs a valid client certificate whose serial belongs to an
enabled edge.

| Method | Path | Purpose |
| --- | --- | --- |
| `POST` | `/register` | Exchange the edge UUID, one-time token, version, and CSR for an identity |
| `POST` | `/identity/renew` | Exchange a CSR (common name = edge ID) for a renewed identity certificate. It becomes current on its first authenticated use |
| `GET` | `/probes/targets` | List the other PoPs' endpoint addresses to probe on ports 80 and 443 (at most 128) |
| `POST` | `/probes` | Report up to 128 probe results. Results for unknown targets are ignored |
| `POST` | `/heartbeat` | Report sequence, listener readiness, bounded gateway and cell capacity, origin health, and security |
| `GET` | `/gateway/config` | Fetch the listener addresses to bind and the cells behind each one |
| `GET` | `/control-addresses?checksum=` | Fetch the signed list of control-plane addresses. Returns only `unchanged` while the checksum matches |
| `GET` | `/dns/changes?cursor=` | Fetch up to 200 zones that changed on the DNS primary after the cursor, oldest first. A zone that changes again moves to the end. A deleted zone is reported with `deleted: true` |
| `GET` | `/dns/transfer` | Fetch how to pull zones: the primary's address and port, the catalog zone, the TSIG key name, and the TSIG secret sealed to this edge's identity key |
| `GET` | `/origin-policy?checksum=` | Fetch the signed platform origin destination policy (blocked addresses and networks, private allowlist). Returns only `unchanged` while the checksum matches |
| `GET` | `/config/manifest?cursor=` | Fetch up to 500 newer artifact descriptors |
| `GET` | `/config/artifacts/{checksum}` | Fetch one signed encoded artifact |
| `GET` | `/certificates/{certificate}/key` | Fetch a certificate private key sealed to this edge's identity key. The edge must host a domain that uses the certificate, or the route answers `404` |
| `GET` | `/config/full` | Fetch a bounded, signed, gzip recovery snapshot |
| `POST` | `/config/applied` | Acknowledge that a sequence is active |
| `POST` | `/config/rejected` | Record that one domain's artifact was rejected. The reason is a lowercase identifier. An unknown reason is stored as reported and never refused |
| `GET` | `/tasks` | Fetch up to 100 pending or retryable tasks |
| `POST` | `/tasks/{task}/result` | Complete or fail an assigned task |

## Trust

The Nginx edge-control listener accepts a missing client certificate so that
registration can work. It forwards the certificate verification result and
serial to Laravel over the internal FastCGI boundary. Laravel middleware then
checks the certificate, the serial, the edge state, and the identity expiry on
every route except `/register`.

The agent separately verifies the edge-control server against
`EDGE_CONTROL_CA_CERTIFICATE`. Never use the identity CA key as a server key.

## Cell dataset versions

Each cell reports `capacity.dataset_versions.ip_lists` in the heartbeat: one
64-character lowercase SHA-256 fingerprint of all compiled named IP lists
assigned to that cell. The agent computes it when compiling a generation; the
cell reports it from the runtime it actually loaded. Reordering JSON fields or
changing an unrelated setting does not change the fingerprint. Editing or
removing an assigned list does; another cell's lists do not affect it.

The report has one fixed key and contains no list names, entries or customer
addresses. An activated empty list set has its own fingerprint. A missing
report means unreported, not empty or current. Invalid or oversized reports are
refused before stored cell capacity changes. A rejected runtime candidate
leaves the previous active dataset fingerprint in place. These fingerprints
cover named IP lists; platform datasets remain outside the admitted scope. The
[Cells and Service pools inventory](../../operations/cell-inventory.md#named-list-versions)
shows these reports and distinguishes unreported cells from empty assignments.

## Artifact contract

Each descriptor holds the sequence, kind, domain and revision, checksum,
signature, schema version, and minimum and maximum agent version. Agent version
`2.0.0` accepts the current `2.x` compatibility envelope (agent versions 2.0.0 to 2.99.0). It verifies:

1. SHA-256 of canonical encoded payload;
2. Ed25519 signature over the checksum;
3. schema version;
4. version bounds;
5. compiled per-pool runtime structure.

Artifact and full-snapshot downloads also carry a five-minute expiration and
an Ed25519 `delivery_signature` over
`<scope>|<checksum>|<sequence>|<expires_at>`. The scope of an artifact is
`artifact:<kind>:<domain_id>:<revision>`, built from the manifest entry the
agent is applying; the scope of a snapshot is `snapshot`. Because the kind,
domain and revision are signed, a replayed or rewritten manifest entry cannot
relabel a signed payload (for example turn an update into a tombstone), and a
snapshot signature cannot stand in for an artifact signature.

The agent rejects expired or far-future deliveries, sequence mismatches, and
incremental sequences that do not increase. For one domain it accepts only a
strictly greater revision; an equal or lower revision is rejected as
`artifact_revision_replay`. Deploy the updated control plane before the updated
agent, since the agent requires the scoped signature. During a signing-key rotation, `/config/manifest` also returns
a `key_rotation` object with the next public key and an endorsement signed by
the current key. The agent accepts the next key only after it verifies that
endorsement. See [Signing-key rotation](../../operations/signing-key-rotation.md).

The control-address list uses the same delivery signature with the
`control-addresses` scope.

The platform origin destination policy is not part of any domain artifact. The
agent fetches it from `/origin-policy` on every synchronization, verifies its
checksum, signature, and `origin-policy`-scoped delivery signature, stores it,
and injects it into every compiled origin and backup. A change in a pool
address or an origin-safety setting therefore changes only this one document:
no domain is recompiled or re-signed on the control plane. An agent with no
verified policy refuses to activate runtime files; one that holds a policy
keeps it through a control-plane outage or a rejected reply.

Rejected candidates never replace active state.

When gateway mode is configured, the heartbeat `gateway` object reports
readiness, active map revision, listener and route counts, active/accepted/
rejected connections, errors, and rejected candidates. Values are bounded
integers and carry no hostnames or customer data. `listener_ready` is true only
when the gateway is ready and its revision equals the agent's active sequence.

The agent reports `origin_probe_worker` with exactly three booleans: `ready`,
`ipv4`, and `ipv6`. These come from the origin worker's private Unix socket,
not from the agent's own network namespace. The worker checks whether its
namespace has a route for each family without sending a packet or using DNS.
A route does not establish firewall permission or origin health. The agent
limits the reply to 512 bytes and one second; missing, malformed, incomplete,
or unavailable worker replies report all three values as false.

The control plane stores these observations in the edge's typed
`origin_probe_worker_ready`, `origin_probe_ipv4`, `origin_probe_ipv6`, and
`origin_probe_reported_at` fields. An unavailable worker cannot retain usable
family bits. A heartbeat without this object does not refresh an earlier
worker observation. The schema expansion starts existing edges with no worker
evidence. These observations do not themselves change the domain's origin,
serving placement, passive health, or failover state.

Each newly dispatched origin-test task carries `address_family` (`4` or `6`)
inside its signed lease. The complete approved DNS answer set remains in
`addresses`: the worker revalidates every fresh answer, including the other
family, before choosing an address of the assigned family. An absent answer
for that family never falls back to the other family or an empty host. An
already-issued task without the field retains approved-order selection until
its signed lease expires. New dispatch always supplies an explicit family.

Scheduling groups combine the configured region/network label (or continent
fallback) with worker-reported egress families. Representatives require fresh
worker evidence and a compatible family. The same eligibility applies to
confirmation workers. No compatible worker records an unknown, not-monitored
reading; an unobserved group prevents a complete healthy conclusion. Group
identity is retained in the task so later worker changes cannot relabel an
earlier observation. Shared-result fingerprints include the selected family,
so an IPv4 result cannot satisfy an IPv6 interval.

Dual-stack scheduled checks alternate families using independent durable
`origin_probe_primary_family` and `origin_probe_backup_family` cursors on the
DNS record. A committed dispatch retry keeps its assigned family. Intervals
without a compatible worker still advance the cursor, allowing the next
family to run. The cursors are derived scheduling metadata and cannot be set
through ordinary DNS record input. Manual checks choose a supported family
without advancing the scheduled cursor.

Scheduled origin state also contains `regions`, a replacement list of at most
three selected groups plus one confirmation group. Each observed reading has its own server-recorded
time, address family, state, observer and bounded latency/status fields. Unobserved
groups are `unknown` with no observation time. The API derives each reading's age
and staleness from that time and the origin checksum; a recent parent summary
cannot make an old regional observation fresh. This bounded latest state remains
in PostgreSQL and is available without ClickHouse. It is not probe history.

The agent delivers checks only through the worker socket. A missing worker
never causes probing from the agent namespace. The worker checks its own
assigned-family route again before execution; a lost route is reported as
`worker_unavailable`, not an origin fault. Its slots and queue still bound
admission, and public serving does not wait for any probe.

New origin-task leases also bind `record_id`, `origin_role`, `probe_group`,
`probe_signal` (`active` or `manual`) and `origin_checksum` to the assigned
domain and edge. The agent uses those verified values when reporting completed
origin checks directly to Vector. Unsigned outer metadata cannot change the
observation's tenant or configuration identity. Replays, expired tasks and
unavailable or busy workers do not replace completed-origin history; their
unknown state remains in the control-plane reading.

Telemetry uses at most 32 pending observations and one 32-observation batch in
flight. Sending runs in the background with a three-second deadline and no
redirect or agent retry. Queue overflow and failed batches produce bounded
operational drop-count warnings. Task receipts and public serving do not wait
for telemetry. Leases issued before this metadata exists are omitted from
history until their bounded delivery window ends.

Apply the control-plane schema expansion before updating agents. Removing the
new observation columns discards only derived worker evidence, so it requires
agents to stop sending the object first; domain desired state is preserved.
Before removing the family cursors, stop active checks and restore the previous
application code. The cursor expansion can be retried and validates its native
PostgreSQL constraint after the short schema changes have committed.

The control plane records `last_heartbeat_at` for any heartbeat whose required
fields are valid. `noisy_domains` entries (`domain_id`, optional `hostname`,
`reason_code`, `count`, `occurred_at`, and optional `clients`) and `passive_origins` entries are advisory:
an invalid entry, such as an unknown reason code, is dropped and counted rather than
failing the request. The accepted reason codes are the list in
`core/resources/contracts/security-event-reasons.json`, which `tests/contract`
checks against every reason the cell runtime can raise.
`clients` (0 to 1000) is how many distinct clients caused escalating events of the
domain on the cell in the last five minutes, counted up to 16. The control plane
tightens a domain automatically only when it is at least 10, and a cell that omits
it counts as 0. The report is bounded and fair: a cell lists up to 1000 entries, every domain with recent events gets one before any domain gets a second, and the agent sends at most 100 per heartbeat, only entries whose total changed since the control plane last accepted them, the domains reported longest ago first, so 200 noisy domains on one cell are all reported within two heartbeats. The control plane accepts up to 200 entries per heartbeat and counts any beyond that in `advisory_entries_dropped` instead of failing the heartbeat. A cell reports in `capacity.security_domains_dropped` how many active domains did not fit. The same file lists, as `non_escalating`, the reasons that never
count toward a state change.

## Task contract

Current tasks cover origin tests, DNS probes, cache purge, cell
drain, undrain and restart, emergency controls, and runtime upgrades. The agent checks target ownership, sends token-protected
internal control requests, persists drain/emergency state, and reports stable
failure reasons such as `cell_not_found`, `control_request_failed`,
`invalid_cache_purge_task`, `cache_purge_persist_failed`, and
`cache_purge_capacity_exceeded`. Cache purge tasks carry a `purge_id`, which the
cells store as the URL generation.

A `security_overlay` task carries `domain_id`, `domain`, `overlay_sequence`, `state`
(`normal`, `suspected`, `restricted`, or `recovering`), and `limits` (stricter limit
values, or `null`). The agent stores the newest sequence per domain, removes the
overlay on `normal`, refuses a new domain beyond 256 overlays with
`overlay_capacity_exceeded`, and tells every cell. A cell that restarts reports
`overlays_restored: false` until the agent replays the stored overlays to it. Only
the newest pending overlay per domain and edge is kept.

Task receipts are scoped to the authenticated edge and committed transactionally
with their database effects. Concurrent reports serialize on the task and its
operation or purge aggregate. A terminal task is immutable; later reports return
`200` with `data.replayed=true`. A failed purge gets at most five attempts, with
backoff between them; duplicate failure reports during backoff return a replay receipt and
do not consume another attempt. A database failure rolls back the receipt and
its effects so the agent can report it again.

The `postgres-edge-tasks` production qualification check exercises independent
PHP processes against a fresh, isolated PostgreSQL database, including a late
terminal report, simultaneous sibling completion, and competing origin-test
dispatchers. It requires Docker and
host PHP with `pdo_pgsql` and installed application dependencies.

Origin-test delivery checks current domain authorization, active/verified state,
and the selected origin configuration. An obsolete pending probe is omitted
from `/tasks` and receives a failed receipt with `task_cancelled`. Late reports
remain task history but cannot update health for a changed or unauthorized
origin. Dispatch retries retain the operation's initial recipients and progress.
This adds no task wire fields or agent-version requirement.
Updated agents re-resolve origin hostnames before connection and reject answers
outside the task's approved addresses. A new test is required after an answer
changes. HTTPS success reports `tls_result=verified` when verification was
enabled and `unverified` when disabled; failed probes retain the existing
failure-reason protocol. No new task field is required, but the corrected
runtime behavior requires upgrading the agent image.

This protocol is operator-internal. Do not expose it through the normal control
hostname or reuse a user API token.
