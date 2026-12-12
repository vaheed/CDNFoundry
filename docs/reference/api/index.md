---
title: API conventions
description: Authenticate to the CDNFoundry API and handle pagination, idempotency, operations, and responses.
---

# API conventions

::: warning Retry mutations safely
Do not retry a mutation without the same UUID `Idempotency-Key` and identical
input. A timeout can occur after the server commits desired state.
:::

## OpenAPI contract for your release {#openapi}

Use the contract that matches the release you run. The panel menu shows the
installed version at the bottom.

| You want | Contract |
| --- | --- |
| The latest release | [OpenAPI 3.1 for v2.6.3](https://raw.githubusercontent.com/CDNFoundry/CDNFoundry/v2.6.3/docs/public/openapi.json) |
| An older release | The same address with your tag in place of `v2.6.3` |
| Unreleased work | [The `dev` branch contract](https://raw.githubusercontent.com/CDNFoundry/CDNFoundry/dev/docs/public/openapi.json), which can differ from any release |

The control API is rooted at `/api`. The admin and domain panels use the same
access rules, so a user can do through the API only what the panels allow.
The [endpoint catalog](endpoints.md) is generated from the Laravel route list of
the checkout these pages were built from. Errors are described in
[API errors](errors.md). To follow one change from a limited token to the edge,
do the [API walkthrough](walkthrough.md).

To browse every operation with its summary, parameters, request fields and response
fields, open the [API reference](explorer.md). It renders the contract these pages were
built with, in the documentation site itself, and sends no requests.

The generated contract reads request fields and query parameters from each
operation's validation rules and response fields from its API resource. A field
computed at run time is not listed, and nested settings objects accept more keys
than the contract names. Use the feature guides for typed payload examples and
validation limits. For redirects, rewrites, headers, cache rules, ordering, and
presets, start with [Request rules](../../guides/request-rules.md) and its
[API shapes](../request-rules.md#api).

## Authentication

Log in to get a bearer token. `POST /api/auth/login` accepts `email`,
`password`, and an optional `device_name`. If the account uses two-factor
login, also send `otp`. Without it the API answers `401 otp_required`.
The response shows the plaintext token once. Store it then.

```sh
curl --fail --request POST \
  --header "Content-Type: application/json" \
  --data '{"email":"user@example.com","password":"correct horse battery staple","device_name":"automation"}' \
  https://control.example.com/api/auth/login
```

Send later requests with `Authorization: Bearer TOKEN`. `POST /api/auth/logout`
revokes the current token. Manage personal access tokens through
`/api/me/tokens`. Each user may hold at most 50 tokens across login, the API,
and the panel. Revoke an old token before you create another.

A same-origin browser request can use the signed-in panel session instead.
Laravel Sanctum accepts the session only from configured stateful origins.
The same account and domain rules apply, and every change needs a CSRF token.
For a session request, `POST /api/auth/logout` ends that browser session and
rotates its CSRF token. A bearer-token logout revokes only that token.

Four endpoints need no login: `/health`, `/ready`, `/nameservers`, and
`/auth/login`. Administrator endpoints also require an administrator account
(`users.type=admin`). A domain user sees only the domains assigned to them.

## Response envelopes

Successful JSON responses normally contain:

```json
{
  "data": {},
  "meta": {},
  "links": {}
}
```

A resource collection uses Laravel's resource envelope instead. Export
endpoints return JSON, CSV, or BIND text, as the feature guide describes.

## Cursor pagination

Lists use opaque cursor pagination. Pass the returned cursor as `?cursor=...`.
Do not build or decode a cursor yourself, because its format can change.

Where the cursor appears depends on which envelope the endpoint uses. Read both
places rather than assuming one:

```json
{
  "data": [],
  "links": { "next": "https://control.example.com/api/domains?cursor=..." },
  "meta": { "per_page": 50, "next_cursor": "...", "prev_cursor": null }
}
```

A resource collection, such as `GET /api/domains`, puts the next page in
`links.next` and the cursor in `meta.next_cursor`.

```json
{
  "data": {
    "data": [],
    "per_page": 100,
    "next_cursor": "...",
    "next_page_url": "https://control.example.com/api/admin/edges?cursor=...",
    "prev_cursor": null,
    "prev_page_url": null
  }
}
```

Several operational administrator lists return the paginator inside `data`
instead: the rows are `data.data` and the next page is `data.next_cursor` or
`data.next_page_url`, with no top-level `links`. These are the edge, edge pool,
edge deployment, edge cell, platform ruleset, fleet rollout, report, usage,
WAF, domain security rule and client script lists.

## Idempotency

Mutations marked in the endpoint catalog accept an `Idempotency-Key` header.
The key must be a UUID. A key that is not a UUID returns `422 invalid_idempotency_key`.

Repeat the same method, path, query string, and body within 24 hours. The API
returns the recorded JSON response and the header `Idempotency-Replayed: true`.
The same key with different input returns `409 idempotency_conflict`.

The change and its replay record commit in one PostgreSQL transaction. If a
request with the same key is still running, you get `409 idempotency_busy`.
Retry the same request after the first one finishes. If a worker dies before
commit, both are rolled back. Queued jobs start only after the commit.

Access rules run before a replay. A user whose domain assignment was removed
cannot read an older cached response. Receipts and replayed responses leave out
one-time tokens.

A domain user can read an operation that belongs to a domain they can still
access. Removing the assignment also removes access to older operation input
and results. Only administrators can read global operations and the operation
history.

```sh
curl --fail --request POST \
  --header "Authorization: Bearer ${CDNF_TOKEN}" \
  --header "Idempotency-Key: 34cf14b2-d732-4a66-a360-0ef86d08b7b5" \
  --header "Content-Type: application/json" \
  --data '{"name":"example.com"}' \
  https://control.example.com/api/domains
```

## Asynchronous operations

External, global, or long work returns HTTP 202 with an `operation_id`. This
covers cache settings, cache purges, Geo-DNS changes, pool and endpoint
changes, cell actions, fleet rollouts, and failed-job retries. A purge also
returns the same ID as `data.operation_id`. A rollout's operation stays
`running` while the rollout is running, paused, or rolling back. Poll the
operation:

```sh
curl --fail \
  --header "Authorization: Bearer ${CDNF_TOKEN}" \
  "https://control.example.com/api/operations/${OPERATION_ID}"
```

An operation is `pending`, `running`, `succeeded`, or `failed`. A `succeeded`
operation means the control plane finished its part. When you need to know that
a domain's latest change is live, read its delivery status; for one edge task,
use the task's own status endpoint.

### Delivery status

`GET /api/domains/{domain}/delivery-status` answers from stored state and changes
nothing. It works with a `read` token and before the nameservers are verified.

```json
{
  "data": {
    "domain_id": 7,
    "state": "pending",
    "desired_revision": 12,
    "applied_revision": 11,
    "revision_changed_at": "2026-12-09T10:15:00+00:00",
    "failing_step": null,
    "next_action": { "code": "wait", "message": "No action needed while the change spreads." },
    "dns": { "state": "live", "applied_revision": 12, "targets": 2, "current_targets": 2, "reason": null },
    "edge": { "state": "pending", "applied_revision": 11, "edges": 3, "pending_edges": 1, "reason": null },
    "certificate": { "state": "active", "mode": "managed", "expires_at": "2027-02-07T00:00:00+00:00", "renewal_failing": false, "reason": null }
  }
}
```

| Field | Values |
| --- | --- |
| `state` | `live`, `pending`, `failed`, `waiting_for_verification`, `waiting_for_activation`, `disabled`, `deprovisioning` |
| `failing_step` | `dns`, `edge`, `certificate`, or null |
| `dns.state`, `edge.state` | `live`, `pending`, `failed`, `not_required` |
| `certificate.state` | `active`, `pending`, `failed`, `not_required` |
| `dns.reason` | `no_dns_cluster`, `publish_failed`, `records_rejected`, or null |
| `edge.reason` | `deployment_failed`, `edge_rejected`, or null |
| `certificate.reason` | `not_yet_ordered`, `issuing`, `issuance_failed`, `authority_refused`, `certificate_missing`, `certificate_expired`, `hostname_not_covered`, or null |
| `next_action.code` | `wait`, `verify_nameservers`, `activate_domain`, `review_dns_records`, `upload_certificate`, `allow_certificate_authority`, `contact_administrator`; for administrators also `enable_dns_cluster`, `reconcile_dns`, `retry_deployment`, `renew_certificate`, `check_edges` |

`applied_revision` is the newest revision known to be served, and null when
nothing has been applied. A `disabled` or `deprovisioning` domain keeps its last
DNS zone on purpose, so only `edge` is checked. Administrators also receive
`dns.errors` (cluster and message), `edge.error`, `edge.waiting` (the first 50
edges that have not acknowledged, with their names), and `certificate.error`.
Domain users never receive edge, cell, pool, or cluster names here.

## Rates and payloads

Login, account requests, bulk requests, origin tests, edge registration, and
edge-agent traffic each have their own rate limit. Most limits are
[platform settings](../platform-settings.md). A request over the limit gets
`429` with a `Retry-After` header. [Limits](../limits.md) lists payload limits.

## Route binding and permissions

A record, purge, rule, or operation cannot be used through another domain's
URL. A nested resource that belongs elsewhere, or that you may not access,
normally returns 404 or 403 and shows no content.
