---
title: Managed web application firewall
description: Turn on the managed OWASP CRS firewall for a domain, start in Observe mode, move to blocking, and recover when it misfires.
---

# Managed web application firewall

A web application firewall (WAF) inspects each request for common application
attacks, such as SQL injection. CDNFoundry runs the OWASP Core Rule Set (CRS)
inside every edge cell that offers it. This page shows how to offer the WAF on
a pool, choose a level for a domain, and handle false positives.

**You need:** an administrator account to offer the WAF on a pool, and update
rights on the domain to choose its level.

::: warning Observe before blocking
Start a new workload with **Observe**. Review the security events for false
positives, then move to **Recommended**. **High sensitivity** is more likely to
block legitimate traffic.
:::

## How the pieces fit

Two settings decide whether the WAF runs for a domain.

| Setting | Who sets it | Question it answers |
| --- | --- | --- |
| **Offer managed WAF protection** on a service pool | Administrator | Where can the WAF run? |
| **Web application firewall (WAF)** on a domain | Domain owner | What should the WAF do for this site? |

CDNFoundry pins the WAF release (ModSecurity 3.0.17, its Nginx connector, and
CRS 4.30.0) inside the immutable OpenResty image. Cells never download rules at
run time. Customers cannot upload rules or write `SecRule` lines.

**Under attack mode** is a separate, temporary control. While it is on, the WAF
runs in blocking mode at high sensitivity whatever level you chose here, together
with tighter limits and a browser challenge. When it ends, your own level applies
again. See [Incident response](incident-response.md).

## Change a pool that is in use

Saving a pool's WAF setting, capacity, cache profile, or compression profile reconciles only the domains that pool serves,
plus domains still waiting for a placement it can give them. The work runs on the `bulk_maintenance` queue, so it does not
queue ahead of a domain owner's own change.

The operation stays **running** until the edges serve the new revision of every affected domain. It fails after 30 minutes
if some do not; those domains keep their previous configuration. Check edge and cell health, then retry the operation.

You cannot turn off **Offer managed WAF protection** while domains use the WAF and no other pool can host them. The API
returns `409 waf_capability_in_use` with the number of domains. Turn their WAF off, or add a WAF-capable shared pool, first.

## 1. Offer the WAF on a pool

<DocTabs :labels="['Admin panel']">
<template #tab-1>

Open **Infrastructure → Service pools**, edit the pool, and turn on **Offer
managed WAF protection**. Turn it on only after the pool's cells run the WAF
image. The form shows the release CDNFoundry already pinned. There is no version
or canary field to fill.

</template>
</DocTabs>

**Expected result:** the pool is saved. No domain changes, because every domain
stays Off until its owner chooses a level.

## 2. Choose a level for a domain

| Panel choice | API value | What happens |
| --- | --- | --- |
| Off | `off` | CRS is disabled. Platform request-safety and abuse limits stay active. |
| Observe | `monitor` | CRS runs in detection-only mode. It never blocks because of an anomaly. |
| Recommended | `balanced` | CRS blocks when its inbound anomaly score reaches 5. |
| High sensitivity | `strict` | CRS uses paranoia level 2 and blocks at score 3. Expect more false positives. |

<DocTabs :labels="['Domain panel', 'API']">
<template #tab-1>

Open the domain, choose **Web application firewall (WAF)**, pick a **Protection
level**, and save. Start with **Observe**.

</template>
<template #tab-2>

```sh
curl -X PATCH "$CDNF_URL/api/domains/$DOMAIN_ID/waf" \
  -H "Authorization: Bearer $CDNF_TOKEN" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" \
  -d '{"profile": "monitor"}'
```

</template>
</DocTabs>

**Expected result:** the domain revision increases and CDNFoundry queues a
signed deployment. The new target activates before the old one drains. Check
the domain's operation until the edges report the new revision.

**If it fails:** the API answers `409` with `waf_capable_pool_unavailable`, and
the panel shows **WAF protection is unavailable**. No enabled shared pool offers
the WAF yet. Nothing changed. Ask an administrator to do step 1. CDNFoundry never
accepts a level it cannot run, and never places the domain on a runtime without
the WAF.

## Adjust the managed rules

The [managed WAF reference](../reference/waf.md) explains every adjustment with examples.

A protection level is a good start. When a level blocks something it should not,
or you want to watch a rule before it counts, adjust the managed rules for the
domain. Adjustments sit on top of the level and never turn an Off domain on.

<DocTabs :labels="['Domain panel', 'API']">
<template #tab-1>

Open the domain, choose **Web application firewall (WAF)**, and open **Adjust
managed rules**. It shows the pinned ruleset and offers a paranoia level, an
anomaly threshold, categories to turn off, single rules to turn off, and rules to
log only. Rule pickers search by number or by name.

</template>
<template #tab-2>

```sh
curl -X PATCH "$CDNF_URL/api/domains/$DOMAIN_ID/waf" \
  -H "Authorization: Bearer $CDNF_TOKEN" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" \
  -d '{"tuning": {"paranoia_level": 2, "inbound_threshold": 8,
       "disabled_categories": ["xss"], "disabled_rules": [942100], "log_only_rules": [913100]}}'
```

`GET /api/domains/$DOMAIN_ID/waf/rules` lists the adjustable rules with their
state for the domain (`enabled`, `disabled`, or `log_only`). It takes `category`,
`search`, and a `cursor`. Send `"tuning": null` to clear every adjustment. The
`tuning` object replaces the earlier one as a whole, and a request without it
keeps what is saved.

</template>
</DocTabs>

| Adjustment | Effect |
| --- | --- |
| Paranoia level (1 to 4) | Replaces the level's own paranoia. Higher levels add stricter rules and more false positives. |
| Anomaly threshold (1 to 100) | The score at which a request is blocked. Each matched rule adds 2 to 5 points. |
| Turn off a category | Every rule of the category stops running: method, scanner, protocol, protocol attacks, multipart, file inclusion, remote inclusion, command injection, PHP, generic injection, cross-site scripting, SQL injection, session fixation, Java. |
| Turn off a rule | The rule never runs for this domain. Up to 100 rules. |
| Log only | The rule still runs but never counts toward blocking or the attack score. When one matches, the domain records a `waf_rule_logged` security event. |

Rule numbers come from the catalog of the pinned ruleset, and anything else is
refused. A rule cannot be both disabled and log only. Rules that only gate
paranoia levels or evaluate the final score are not adjustable. The ruleset
version in the panel and in `GET .../waf` is the version the cells run: it ships
inside the image, and cells never download rules.

Log only is exact about whether a rule matched, not about which one. The event
says that a log-only rule matched on a request; the domain knows which rules it
listed. A request that one of the log-only rules matches is scored twice; other requests are scored once.

::: warning What changed for inspection
A request normally has one scoring pass with the domain's adjustments applied.
Log-only adjustments need the two scoring passes described above. After a
successful scoring result, the cache location skips its own additional
inspection of that request. Responses are not inspected: the managed WAF covers
requests. The cell switches inline inspection off only after the scoring step
returned a score for the complete request. If scoring is unavailable, the cell
inspects the request inline with the level's unadjusted defaults instead and
records `scoring_failed`.
:::

## Request bodies

The cell reads the request body from Nginx, after it decodes the transport
framing, and sends that decoded body to the scoring step. Whether a body exists
never depends on a `Content-Length` header, so these all give the same decision
for the same entity:

| Request | How the body arrives |
| --- | --- |
| HTTP/1.1 with `Content-Length` | Read as declared. A body shorter than its declared length is unreadable. |
| HTTP/1.1 with `Transfer-Encoding: chunked` | The decoded entity is scored, never the chunk framing. |
| HTTP/2 (TLS or cleartext) | The body of the stream is scored. HTTP/2 has no chunked encoding and usually no `Content-Length`. |

The scoring step receives the whole body with its own correct length. Nginx
keeps a small body in memory and spools a larger one to a temporary file. The cell
reads both, up to the domain's body limit (1 MiB for Observe and Balanced, 256 KiB for
Strict, and never more than 1 MiB). The limit applies with or without a
`Content-Length`. Nginx's own 8 MiB request limit still bounds what is buffered
before the cell checks the WAF limit. Request bodies are not written to any log.

A request is inspected only when its body, or the absence of a body, is known
in full. Every other case is an explicit result, never a clean one:

| Result | Blocking levels (Balanced, Strict) | Observe |
| --- | --- | --- |
| No body, or an empty body | Scored on its headers and address. Recorded as `no_body`. | Same |
| Whole body scored | Blocked at the threshold. Recorded as `inspected`. | Forwarded, recorded as `inspected` with its score |
| Body over the limit | `413`, reason `waf_body_limit`, recorded as `exceeded` | Forwarded and recorded as `exceeded`; it has no score |
| Body unreadable or cut off | `400`, reason `waf_body_unreadable`, recorded as `unreadable` | Forwarded and recorded as `unreadable` |
| Compressed body (`Content-Encoding` other than `identity`) | `415`, reason `waf_body_encoding`, recorded as `unsupported_enc` | Forwarded and recorded as `unsupported_enc` |
| Scoring step failed or answered with something that is not a score | Inspected inline instead, with the level's unadjusted defaults. Tuning, log-only rules and scoped exclusions do not apply to it. Recorded as `scoring_failed`, with a `waf_inspection_failed` security event, counted by the `WafScoringFailing` alert. | Same, detection only |

The managed WAF scores the entity as the origin will read it, and a compressed
body is not that entity. Clients that upload compressed request bodies to a domain
on a blocking level get `415`; use Observe or send the body uncompressed. The
engine parses URL-encoded forms, JSON, and multipart bodies by their
`Content-Type`.

A client cannot change any of this. The cell overwrites the internal WAF mode,
threshold, and paranoia headers on every request, drops a client-supplied
rule-removal header before scoring, and removes the internal headers before the
request reaches the origin.

## 3. Review detections, then tighten

Check the domain's security events for expected detections and false positives.
Move to **Recommended** when they look right. Use **High sensitivity** only
after you test the application.

Responses to blocked requests are a controlled HTTP status. They never show
matched data or rule text. Paths, parameter values, bodies, matched data, and raw
ModSecurity messages never reach responses or CDNFoundry telemetry. Platform
body admission can show `waf_body_limit`, `waf_body_unreadable`, or
`waf_body_encoding`.

## Handle a false positive

Turn off the rule that fired, or set it to log only, in
[Adjust the managed rules](#adjust-the-managed-rules). Per-target exclusions are
unavailable. Creating one returns `409` with
`waf_exclusions_unavailable`, and the domain screen has no create action.
Libmodsecurity cannot safely remove one chosen rule for one target. An earlier
design switched the whole request to monitor mode, and an attacker could add a
literal parameter name to bypass CRS.

To stop a rule or category only where it does not fit, use a
[scoped exclusion](../reference/waf.md#scoped-exclusions): it applies to a path prefix, a method, or both, and nothing else.

Exclusions saved earlier stay visible and can be deleted, but the edge artifact
always carries an empty list. The domain page shows the **WAF exclusions** tab
only while such exclusions exist. To handle a false positive, choose **Observe** for
the domain, or ask an administrator to adjust the platform ruleset.

## Telemetry

The Nginx request event records the selected level, the transaction outcome, the
body-limit outcome, and a numeric exclusion ID. `waf_action` is `monitor` for
detection-only domains, `pass` for an inspected request that was allowed, and
`block` when the engine denied it. A blocked request also records
`security_action=block`, `security_reason=waf_block`, and the anomaly points it
reached as `waf_score`. `waf_rule_ids` lists up to eight CRS rules that
matched, in match order, and `waf_rule_id` is the one that best names the
block: the first match outside protocol enforcement. Only rule numbers are
recorded, never matched data. A rule's category is the first three digits of its
number. When the scoring listener fails, the inline engine decides, and the
event then names `949110` (the CRS blocking evaluation) because no matching rule
is available. Blocks
appear in the domain's security log and in the **Security** view of analytics,
and count as `waf` in security-class panels. A domain's own WAF blocks do not
move it toward a restricted state; see [Security](security.md).

 A separate minimal ModSecurity
audit record uses parts `A`, `H`, and `Z` only. It leaves out request headers,
cookies, authorization values, bodies, and query strings. CRS rule logging is
suppressed, and only bounded anomaly and intervention evidence is kept.
Telemetry is best effort and never takes part in serving.

Before you deploy Vector for the first time, apply the additive ClickHouse
migration:

```sh
docker compose --env-file .env.prod -f compose.prod.yml exec -T clickhouse \
  clickhouse-client --multiquery < docker/clickhouse/migrations/2026_07_29_add_managed_waf_telemetry.sql
```

## Failure behavior

- Laravel rejects unknown levels. Invalid runtime JSON leaves the cell's last
  valid in-memory state active.
- Missing CRS files, an unavailable module, or a CRS start-up error fail the WAF
  cell at start. Readiness then keeps domains off that cell.
- A ModSecurity error during one transaction keeps Nginx's module result and
  appears as a cell error. Operators remove an unhealthy WAF cell from placement.
  CDNFoundry does not bypass inspection silently.
- ClickHouse or analytics failures fail open. Serving continues, and the bounded
  Vector buffer drops the newest events when full.
- Losing the control plane does not change the loaded signed level.
- A WAF image change uses the normal bounded edge release and rollback. If the
  candidate fails validation or acknowledgement, the active cell and signed
  artifact stay as they were.

Platform safety checks are not WAF signatures. They keep enforcing host
identity, method, header, and body bounds, trusted-client parsing, rate and
connection limits, origin SSRF and loop protection, and malformed JSON handling,
even when the WAF is Off.
