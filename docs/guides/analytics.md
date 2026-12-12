---
title: Analytics, logs, and usage
description: Read traffic analytics and logs, understand what is masked or missing, and export hourly usage for billing.
---

# Analytics, logs, and usage

<Screenshot name="app-analytics" alt="The domain Analytics page with range and domain filters and an analytics availability message in the seeded test stack." />

This page shows how to read traffic, DNS, and log data for a domain, how the platform protects privacy, and how to export usage. **You need:** access to the domain. Administrators also need the `/admin` panel for platform-wide views.

Edge servers and DNS servers send events to Vector, a log shipper. Vector removes private fields, then writes the events to ClickHouse, a column database for analytics.

```mermaid
flowchart LR
    subgraph Collect["Collect and protect"]
      DNS["DNSdist dnstap"] --> Vector["Vector"]
      Edge["OpenResty JSON"] --> Vector
      Vector --> Redact["Redact + bound"] --> Buffer["Disk buffer"]
    end
    subgraph Store["Store and aggregate"]
      Buffer --> Raw[("ClickHouse raw")] --> Aggregate[("Aggregates")]
    end
    subgraph Consume["Consume"]
      Aggregate --> API["Analytics API"]
      Aggregate --> Rollup["Hourly rollup"] --> PG[("Usage totals")] --> Export["JSON/CSV"]
    end
```

| Data class | What you get |
| --- | --- |
| Raw logs | Scoped to the domain (or to the platform for administrators). One query covers at most 24 hours |
| Aggregates | Summed counts per hour. One query covers at most 90 days |
| Usage | Small hourly rows in PostgreSQL, kept for stable export |
| Client address | Stored in full in raw events for seven days; API, export, and UI reads mask it to the platform prefix. Hourly and daily rollups contain no client address or user agent |
| Sensitive fields | Authorization, cookies, bodies, request query strings, and referrer query strings are removed before storage |
| Ingest authenticity | Vector accepts edge events only with the node secret (HTTP `Authorization`, or the proof every cell adds to its access-log line). Forged events are dropped |

::: warning Analytics is not authoritative
If ClickHouse loses data, some intervals are partial. This never changes DNS,
edge state, security decisions, certificate selection, or serving.
:::

Vector sends events straight to ClickHouse. The control plane only queries
bounded results. It does not receive raw traffic and does not store it in
PostgreSQL.

## When analytics are unavailable

Both panels keep working without ClickHouse. Every page still opens, and each
card or table that needs ClickHouse says its data is unavailable. Analytics and
log API calls answer `503` with the code `analytics_unavailable`; try again
later. DNS and HTTP serving, and the settings you manage, do not depend on it.

## Domain analytics

Open **Analytics and logs** in the domain panel, or call the endpoints under `/api/domains/{domain}/analytics/`. They return:

- summary and time series;
- status codes and cache outcomes;
- [response time](#response-time) percentiles;
- [cache and origin diagnosis](#cache-and-origin);
- countries, hostnames, and top URL paths;
- origin health and edge distribution;
- compression: encoding, delivered and identity bytes, savings ratio, profile, and fallback;
- DNS query aggregates;
- download and upload by edge, cell, and country (`/analytics/volume/edges`, `/cells`, `/countries`). The administrator API adds `/api/admin/analytics/volume/domains`. Download is the response sent to the client and upload is the request received, both counted at the cell. Origin-side traffic is not measured.

### Which hours a range counts

Totals, charts and breakdowns read hourly rollups, so a range counts every whole UTC hour it touches. The start is rounded down to its hour and the end up to the next hour. A range from 22:37 to 22:20 the next day counts 22:00 to 23:00 the next day, and a window from 20:10 to 20:50 counts the hour from 20:00. The page says so under **Time range**: **Totals count every whole UTC hour the range touches.** The API returns the times you asked for as `meta.from` and `meta.to`, and the hours it counted as `meta.effective_from` and `meta.effective_to`, with `meta.resolution` set to `hour`. Raw request logs, paths and top URLs keep the exact times, with `meta.resolution` set to `exact`. The comparison period has the same number of hours, just before. Grafana's traffic panels count the same buckets. The longest range is 90 days in the panel and the API.

### Click to filter

Choosing a row filters the whole page by it. In **Status codes**, **Countries**, **Hostnames** and **Paths** each value is a button; choosing it adds a chip above the summary, and every chip has a button that removes it. **Clear all** removes them together. The filters are kept in the address, so a filtered view can be bookmarked or shared with someone who can see the same domains. A value in the address that is not valid (a status outside 100 to 599, a country that is not two letters, a hostname or path with unexpected characters) is ignored.

Clicking a point on the traffic or responses chart narrows the range to that hour, or to that day on a chart of days, and the range reads **Selected period**. Remove the **Period** chip to go back to the last 24 hours. A selected period is at most 90 days and cannot start before analytics are kept. A chart point can only be chosen with a pointer; the same narrowing is available with the keyboard through the **Time range** and date fields.

Not every number can be narrowed by every filter, and the page says so rather than showing unfiltered numbers as filtered:

| Component | Status | Country | Hostname | Path |
| --- | --- | --- | --- | --- |
| Summary, charts, domains | yes | yes | yes | no |
| Status codes, Countries, Hostnames | yes | yes | yes | no |
| Paths (last 24 hours of the range) | yes | yes | yes | yes |
| DNS queries, DNS breakdown | no | no | no | no |
| Cache and origin, response time, security, recent events, finalized usage | no | no | no | no |

A component that cannot apply an active filter shows a line naming it, such as **Not narrowed by the path filter**, and the DNS total in the summary reads **Not filtered**. Filters narrow only the domains you were already allowed to see.

### Compare with the previous period

**Compare previous period** is on by default. Each total in the summary (requests, bandwidth, cache hit ratio, origin errors and DNS queries) shows its change against the same length of time just before the chosen range, for example `+12.0% vs previous period`. A previous period with no requests shows `No comparable baseline` and never a made-up percentage. When the earlier period is older than the aggregates are kept, or a custom range is invalid, no comparison is shown. If only the earlier period cannot be read, the totals still appear with `Previous period unavailable`. Turn the switch off to skip the second query.

### Alerts for server errors and response time

Notification channels can subscribe to **Server errors jumped** and **Response time jumped**. Every five minutes the platform compares the last five minutes of each domain with the hour before. A server error alert needs the 5xx share to reach the platform threshold (10% by default) and at least double its share in the hour before, over a minimum number of requests. A response time alert needs the P95 to be at least 100% above the hour before and at least 500 ms, with enough timed requests in both periods. Each condition sends one notification and none again while it lasts; it ends after 15 minutes without it. Administrators set the thresholds in [Platform settings](../reference/platform-settings.md#notifications). If ClickHouse is down the check is skipped and serving is unaffected.

**Expected result:** the page opens on **Last 24 hours** for **All domains**, which adds up every domain assigned to you. Pick up to 5,000 domains in **Domains** to narrow it; the search lists only domains you may see. A user with more than 5,000 domains sees the first 5,000 by name, and the summary says so: **The first 5000 of N domains by name. Choose domains in the filter to see the others.**

### Response time

The **Response time** card shows the P50, P95, and P99 of two timings, each with
the number of requests it was measured on. P95 is the time that 95 of every 100
measured requests stayed within.

| Timing | What it covers |
| --- | --- |
| Total time | From the first byte of the request to the last byte of the response at the cell. It includes sending the response to the client, so a large download or a slow client network raises it. |
| Origin time | The origin's response time on the last attempt. Requests answered from cache or refused by the edge have none. |

Requests with no recorded timing are left out, not counted as zero. A response
served in under a millisecond is recorded and counts as 0 ms.

Below the two timings, choose a breakdown by hostname, path, or country, and
whether it shows total or origin time. Groups with the most measured requests
come first, at most 100. Paths are not in the rollups, so that breakdown reads
the request events of at most the last 24 hours of the range, which are kept for
7 days. It first picks the busiest paths with a bounded estimate, then measures
those exactly, so paths with very few requests can differ between two readings.
The other numbers come from the traffic rollups over the whole range.
Percentiles are estimates, and rollup numbers start at a whole hour.

Administrators have the same card on **Traffic analytics**, with a breakdown
by edge and the page's domain and edge filters.

The API serves the same numbers:

- `GET /api/domains/{domain}/analytics/response-time`
- `GET /api/admin/analytics/response-time`, across all domains

Both take `from` and `to`, `by` (`hostname`, `path`, `country`, and for
administrators `edge`), and `order` (`total` or `origin`, which ranks the groups
and leaves out those without that timing). Without `by`, `data` holds one row for
the whole range. Each row has `total_requests`, `total_p50_ms`, `total_p95_ms`,
`total_p99_ms` and the matching `origin_` fields; a percentile is `null` when
nothing was measured. With `by=path` the range is at most 24 hours.

### Cache and origin

The **Cache and origin** card answers why requests reach your origin and why
they fail there. It follows the page's range and domain filters.

| Tab | Table | Covers |
| --- | --- | --- |
| Cache | Cache outcomes, with each result's share and bandwidth. **Not looked up** means the request was answered without consulting the cache. | Whole range |
| Cache | Hostnames with the most misses, bypasses, and expirations | Whole range |
| Cache | Paths that miss or bypass the cache | Last 24 hours of the range |
| Origin | Failures by hostname, with the most common recorded error | Last 24 hours of the range |
| Origin | Error reasons. `502 Bad gateway, then 200` means the first attempt failed and the next one answered. | Last 24 hours of the range |
| Origin | Slowest origins by average response time, with the requests measured | Last 24 hours of the range |
| Origin | Paths with the most 5xx responses | Last 24 hours of the range |

A failure here is a 5xx response or a recorded origin error, so a 5xx the edge
produced itself is counted too and shows no error. Request details are kept for
7 days; for an older range only the whole-range tables have rows. Each table
shows its first 10 rows. Path tables first pick the busiest paths with a bounded
estimate, then count those exactly.

Administrators read the same tables on **Traffic analytics** by choosing
**Cache** or **Origin health** under **Analytics focus**.

The API serves them as
`GET /api/domains/{domain}/analytics/diagnosis?focus=cache` or `focus=origin`,
with optional `from` and `to`. `data` lists the tables, each with `key`, `title`,
and at most 15 `rows`; `meta.events_from` is where the request-detail window
starts.

### Security analytics

The **Security** card on **Analytics and logs** counts every request of the chosen
domains, mitigated or not, so you can see how much of your traffic is attack
traffic and where it comes from.

| Tab | Counts requests by | Source |
| --- | --- | --- |
| Attack score | Band: not scored, 1 to 19, 20 to 39, 40 to 59, 60 to 79, 80 to 99 | Hourly rollup, 400 days |
| Actions | Allowed, blocked, or logged by a rule | Hourly rollup, 400 days |
| Countries | Country | Hourly rollup, 400 days |
| Networks | Autonomous system number | Hourly rollup, 400 days |
| Paths | Path, most mitigated first | Request events, 24 hours of the range, kept 7 days |
| User agents | User agent, most mitigated first | Request events, 24 hours of the range, kept 7 days |

Each row shows the requests, how many were mitigated, and the mitigated share.
Path and user agent have too many values for a rollup, so those two tabs read the
stored request events and cover the last 24 hours of the range.

The API serves the same numbers at
`GET /api/domains/{domain}/analytics/security/{bands|actions|countries|asns|paths|agents}`.
It takes the usual `from` and `to`; paths and agents accept at most 24 hours.

## Request logs

To find single requests, use the [Request logs](./logs.md) page in either panel or the log APIs with typed filters.

## Administrator operations overview

The `/admin` operations overview uses complete hourly ClickHouse aggregates for
requests, transfer, status families, cache, origin errors, average origin
latency, and DNS responses. The URL keeps the quick range, the comparison with
the previous period, and the domain and edge filters. Each KPI opens
**Traffic analytics** with the same range and identifiers.

The overview shows no latency percentiles; read them under
[Response time](#response-time). The aggregate schema has no DNS latency field,
and the overview shows no estimated savings. It never calculates overview figures
from raw event logs.

Lists that rank request paths (top paths, the path tables on **Traffic and
telemetry**, security paths, and blocked paths) first pick the busiest paths with
a bounded estimate and then count those exactly. With very many different paths,
the rarely requested end of a list can differ between two readings.

Aggregate queries accept at most 90 days. Raw request, DNS, error, and security
logs and the unsampled compression view accept at most 24 hours. Logs use
opaque cursor pagination.

Responses label units, the requested range, whether the hour is final, and
whether data is partial. If ClickHouse is down, the API returns HTTP 503 with
`code=analytics_unavailable` and the panel shows the outage. Serving is not affected.
Queries have a one-second connection deadline, a four-second HTTP deadline and
a three-second ClickHouse execution budget. A failed store is remembered for
ten seconds in the existing cache, scoped to its endpoint, database and account,
so other widgets can report the outage without repeating the failed query.
After that window, the next query tests recovery. Failure of the optional cache
does not turn a successful store query into an outage. Stored usage remains
readable from PostgreSQL.

On the administrator telemetry page, the summary, traffic, DNS, compression,
log previews and selected drilldown report query failures in their own sections.
Successful sections remain visible with their data. If every query fails, the
page shows the ClickHouse outage while keeping stored usage and Vector metrics
accessible.

Analytics components in both panels share a four-second ClickHouse deadline
across the queries they issue for one result. A query that uses up its
component's deadline leaves other components eligible to query. Connection
failures and upstream availability responses still use the shared failure
memory.

## Privacy

Vector removes authorization headers, cookies, request bodies, and query strings.
It also limits the length of paths, user agents, referrers, errors, names, and addresses.
Raw events keep the full client address and user agent for seven days.
Views and exports mask client addresses with the platform IPv4 and IPv6 prefix
settings. Long-lived rollups hold neither field.

### DNS log ownership

DNSdist's events carry no domain id. ClickHouse gives each DNS event the domain of
the longest served zone that contains the queried name, as it stores the event
(`served_domain_id`), from the same served-zone list the rollups use. A domain
user sees the queries of their own zone and its subdomains, except names under
another registered domain, which belong to that domain. Events stored before
this column existed are matched with today's list and shown only from the moment
the current domain record was created. A new owner of a name never sees the
previous owner's queries, and a parent zone never sees a child domain's queries.
The DNS totals and breakdowns read the hourly rollup by the same domain id. Hourly
rows stored before the served-zone list existed have no domain id; they count for
the domain whose name equals their zone, from the moment the current domain
record was created.

Raw ClickHouse tables keep data for seven days. Hourly aggregates keep it for 400 days
and daily aggregates for three years. These times are set in the shipped ClickHouse
schema. The platform retention settings describe the policy only: changing them
does not change the schema.

## DNS rollups are keyed by zone, not by name

The long-lived DNS rollups (400 days hourly, three years daily) are keyed by the
**served zone and its domain**, never by the name that was asked. The control plane
publishes the list of served zones to ClickHouse every minute when it changes
(and at least every twelve hours). ClickHouse matches each query name to the
longest served zone that is a suffix of it. A random-subdomain flood against a
zone therefore adds no rows. Queries for names inside no served zone, such as
`REFUSED` queries for someone else's domain, share one unattributed bucket. A
zone added in the last minute or two may fall into that bucket until the next
refresh.

To keep what is being asked visible without keeping every name, each hour and
zone also stores a bounded sketch of its 20 busiest names (`dns_top_names`).
Raw events, with the full name and a masked client address, stay for seven days.

## Usage rollups

After the configured delay, the scheduler finalizes the latest complete hour and
builds every hour it missed since, up to 48 hours per run, so an outage is caught
up without a manual rebuild. `usage_rollups` stores request, DNS, ingress, and
egress counts per domain and hour, with a status. Rows are sparse: a domain with
no traffic in an hour has no row. Rebuilding the same hour gives the same result.

Whether a missing row is a real zero is recorded in `usage_coverage`, one row per
built hour:

| Coverage | Meaning |
| --- | --- |
| `finalized` | The hour was built from telemetry. A domain with no row had no traffic. |
| `incomplete` | The platform had edges but no telemetry arrived for the whole hour, so a missing row is not a zero. The build retries for 24 hours in case late telemetry arrives, then the hour stays incomplete. |
| none | The hour is not built yet, or the analytics store was unavailable. Nothing is stored. |

Each row has a status: `finalized`, `corrected` (a rebuild changed a finalized
hour because telemetry arrived late; the earlier values and the reason are kept
in `corrections`, at most five), or `incomplete` when it sums an hour the
telemetry did not cover. `provisional` is a row that only the counter path has
reached so far, and `reconciled` is a finalized row whose two measurements agree (see
below). Each row
also keeps the `domain_name` and the `owner_user_ids` the domain had when it was
written, so a later owner change or domain deletion does not rewrite history and
rows are not deleted with the domain. An owner change inside one hour is
attributed to the owners at the time that hour is built. `GET .../usage`
returns `meta.coverage` with the hours of the range that are complete,
incomplete and unbuilt; coverage is kept for the hourly retention window only.
Its `last_built_at` timestamp covers only the requested hours. A recent build
outside that range cannot refresh it; a range with no coverage has no build
timestamp. This records the last build, including an incomplete build, rather
than claiming that every hour was successfully finalized.

The **Finalized usage** cards on domain Analytics and administrator Telemetry
read stored totals and coverage from PostgreSQL even when ClickHouse is
unavailable. The domain card counts closed hours inside the selected range
that still have hourly retention. The administrator card reports coverage
over the last 24 closed hours. Both cards retain corrected totals and show
the age of the last coverage build and, when it differs, the last finalized
build. A recorded incomplete interval marks coverage incomplete. Unbuilt hours
inside the retry window are delayed, and older gaps are stale.

When the cell counters have reached the range, both cards add a **Cell counters**
strip: how many hours the counters covered, how many were only partial, and how many
intervals agree with, differ from, or were counted instead of the analytics values.
Each interval in the table carries one state word: Finalized, Reconciled (the counters
cover the hour and agree), Differs (they disagree; the analytics values are kept),
Counted (the analytics path had nothing and the counters supplied the values) or
Corrected (a late report changed it). Without counters the strip is absent and the
state is Finalized.

Usage is an operational measure built from telemetry that is delivered at least
once and can be lost when a buffer is full. It is not an invoice-grade record.

### Two measurements of one hour

Each hourly row can hold two independent measurements. The analytics path (cells,
Vector, ClickHouse) fills `requests`, `bytes_in`, `bytes_out` and `cache_hits`.
The counter path is much smaller: each cell counts requests per domain in fixed
keys and closes UTC-aligned five-minute buckets, its edge agent keeps them in a
durable journal, and the control plane adds them into the `counted_*` columns
(`counted_requests`, `counted_bytes_in`, `counted_bytes_out`,
`counted_cache_hits`, `counted_cache_bytes`, `counted_origin_requests` and
`counted_mitigations`). The counter path never needs ClickHouse and adds no
network call to a request. Both paths use the same definitions: requests are
allowed requests, bytes in are the request length, bytes out are the bytes sent
with headers, and a cache hit is a request answered from the edge cache. The
analytics path reads them from the `edge_usage_hourly` rollup, which counts only
allowed client requests. An hour that ended before that rollup was created (the
upgrade that added it) is read from the general hourly rollup, which also counts
blocked requests, so on such an hour the analytics values can be higher than the
counters by the domain's blocked requests and the row shows Differs.

A producer (one cell process) numbers its buckets from 1 in a generation that
begins when the cell starts. The control plane keeps one ledger row per producer
generation: the last contiguous sequence, the highest one, at most 64 open gaps
and at most 64 lost intervals. A report that arrives twice changes nothing, a
report that arrives late fills its gap, and a bucket the agent never received is
reported as an explicit lost marker. A restart starts a new generation and its
first bucket is partial. Counts for a domain the platform does not know, or for
an hour already summed into a day, are kept as unattributed and are never added
to a domain.

`cdnf:usage:reconcile` runs at minute 35 and judges each ended hour once the
analytics build has run for it (`cdnf:usage:finalize` builds an hour at twenty
past the hour after next). An hour that is still unbuilt two hours after it ends
is judged anyway, as an hour the analytics path has nothing for. Before then the
row stays `provisional`. The
counters **cover** an hour only when every cell that reported has all twelve of
its buckets with no gap, no lost or partial interval, and no enabled edge that was
alive during the hour is silent. The result is stored on each row as
`counter_state` (`complete` or `partial`) and `reconciliation`:

| `reconciliation.state` | Meaning |
| --- | --- |
| `agreed` | The counters cover the hour and every compared value is within 1 percent of the analytics value. A `finalized` row becomes `reconciled`. |
| `disagreed` | The counters cover the hour and a value differs by more than 1 percent. The row keeps its analytics values, records each ratio, and raises the `UsageCountersDisagree` alert. Nothing is resolved silently. |
| `counted` | The counters cover the hour and the analytics path has nothing for it (telemetry was lost, or the build had not run two hours after the hour ended). The counters supply the values and the row says so. The counters do not count DNS queries, so such a row has none; a later analytics build that adds them is recorded as a correction. |
| `partial` | The counters cannot prove the hour. Nothing was compared and no value was filled from them: missing data is never a zero and never an estimate. |

What these measurements do not give you: delivery is at least once and ingestion
is idempotent, so a delivered report is counted once, but loss remains possible
in these windows, which the counters do not close. A cell crash loses up to the
bucket it had open. An agent that crashes between a pull and the durable write
loses one pull. A host that never returns loses what it had not reported.
Requests refused before the cell's request line (a gateway refusal, a connection
dropped early) and DNS queries are not counted. Requests that the cell's per-client
request and connection limiters answer with `503` are recorded as blocked requests with the
reason `client_rate_exceeded` or `client_connections_exceeded` and counted as mitigations;
earlier releases dropped them. DNS usage is not counter-backed:
the `dns_queries` column is analytics-grade. The 1 percent tolerance is a
candidate that has not been ratified, and the counters have not run for the 30
days of reconciliation that billing-grade completeness would need. Usage stays an
operational measure.

To keep the control database small for years, a daily job sums old rows without changing any total: hourly rows
older than 35 days become one row per day, and daily rows older than a year become one row per month. Monthly rows are
kept for good, about 12 rows per domain and year. A summed day or month is final and is never rebuilt. The usage
endpoints return rows of any granularity, so read the `granularity` field.

Use `GET /api/domains/{domain}/usage` for a cursor-paginated list and
`GET /api/domains/{domain}/usage/export` for an export. Administrators have the same
endpoints under `/api/admin/usage`. Add `format=csv` for CSV; JSON is the
default. A range is at most 400 days. A JSON export holds at most 10,000 rows,
identifies the domain by `domain_id`, and puts the contract version and range in
`meta`. A CSV export is streamed with no row limit, names the domain by hostname
in the `domain` column, and carries the contract version in each row. This is
data for an external billing system. CDNFoundry does not do billing.

## Find an attack: the reusable filters

Three log kinds stay separate. **Request logs** are in ClickHouse
(`cdnf.edge_events`, 7 days). **Host and container logs** are in Loki. **Application
audit** is `audit_logs` in PostgreSQL, shown in the panel. Filter request logs by
`hostname`, `domain_id`, `pop`, `edge_id`, `cell`, `country`, `status`,
`cache_status`, `origin_error`, `security_action`, `security_reason`,
`waf_profile`, `waf_action`, `waf_rule_id`, `request_id`, `user_agent`, and
`client_ip`. Examples that work as written (replace the values):

```sql
-- every request the WAF blocked mainly because of one rule, newest first; waf_rule_ids lists every rule that matched
SELECT occurred_at, hostname, path, status, cell, request_id
FROM cdnf.edge_events
WHERE domain_id = 42 AND waf_action = 'block' AND waf_rule_id = 941100
  AND occurred_at > now() - INTERVAL 1 HOUR
ORDER BY occurred_at DESC LIMIT 100;

-- why a domain was refused, by reason, per edge
SELECT edge_id, security_reason, count() AS requests
FROM cdnf.edge_events
WHERE domain_id = 42 AND security_action = 'block' AND occurred_at > now() - INTERVAL 1 HOUR
GROUP BY edge_id, security_reason ORDER BY requests DESC;

-- download and upload by cell
SELECT cell, sum(bytes_sent) AS download, sum(bytes_in) AS upload
FROM cdnf.edge_volume_1m WHERE domain_id = 42 AND interval_start > now() - INTERVAL 1 HOUR
GROUP BY cell;
```

Loki: `{service="edge-agent"} |= "edge_sync_failed"`, `{service="edge-gateway"}`,
and `{host="<node>", service=~"cell-.+"}`. Identifiers are not labels: filter
them from the JSON body, for example `{service=~".+"} |= "<request id>" | json | request_id="<request id>"`.

## Failed TLS handshakes

A handshake refused by a cell (`unknown_sni`, `handshake_rate_exceeded`,
`tls_disabled`, an unusable certificate) is reported by the cell. One refused at
the gateway (`gateway_invalid_hello`, `gateway_unknown_route`,
`gateway_handshake_budget`) is reported by the edge agent, which reads the
gateway's counters about every heartbeat and sends up to 50 events per reason
per report. Both feed `tls_failures_hourly`, so a refusal shows in the rollup
within one heartbeat interval plus the two-second Vector batch. Under a flood
the rollup is a bounded sample; the exact count is the Prometheus series
`cdnfoundry_gateway_tls_handshakes_rejected_by_reason_total` on the gateway.

## Telemetry loss

Vector buffers events on disk when ClickHouse is slow or down. The edge events
sink holds up to 1 GiB. The security-event and DNS sinks hold about 256 MiB each.
Vector retries delivery for up to 300 seconds per request. When a buffer is full, it drops the newest events.
Prometheus alerts on discarded events, delivery errors, and buffer pressure.
DNS and HTTP keep serving.
