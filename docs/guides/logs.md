---
title: Request logs
description: Find stored requests with typed filters, narrow a time window from the outcome chart, and read the same logs from the API.
---

# Request logs

This page shows how to find the requests behind a problem. **You need:** access to the domain. Administrators use `/admin` to search every domain.

Open **Request logs** under **Observe** in either panel. The page reads the request events that edges stored in ClickHouse. It has no live mode. To receive events as they happen, use [log push](./log-push.md). DNS queries are not on this page; read them in [Analytics](./analytics.md) or through the DNS log API.

## Choose the window

Choose a **Time range**: the last 15 minutes, hour, 6 hours or 24 hours, or **Custom times**. One query covers at most 24 hours, and events are kept for 7 days. Relative ranges end when you opened the page; **Refresh** moves the end to now. Administrators can leave **Domain** on **All domains**. Domain users see their assigned domains only; a user with more than 100 domains sees the first 100 until they choose one.

## Read the outcomes

The **Outcomes** chart puts every matching request in exactly one group:

| Outcome | Requests it holds |
| --- | --- |
| Served from cache | Cache status `HIT`, `STALE`, `UPDATING` or `REVALIDATED` |
| Served by origin | Everything else that reached the origin, including origin errors |
| Blocked | Refused by a security decision, whatever the cache status |
| Answered by the edge | None of the above, for example a redirect the edge made itself |

Choose a bar to narrow the window to that bar.

## Filter

Choose **Add filter**, then a field, an operator and a value. All filters must match. There is no OR and no query language. You can use at most 10 filters, and a value holds at most 512 characters. The time range, domain and filters are part of the page address, so you can send the link to another person who may see the same domain.

| Group | Fields (API name) |
| --- | --- |
| Request | `hostname`, `path`, `method`, `request_id`, `scheme`, `protocol`, `tls_version`, `referrer` |
| Client | `client_ip`, `country`, `continent`, `asn`, `ip_version`, `user_agent`, `client_key` |
| Response | `status`, `outcome`, `response_time_ms`, `bytes_sent`, `compression` |
| Cache | `cache_status` |
| Origin | `origin_error`, `origin_time_ms`, `origin_role` |
| Security | `security_action`, `security_reason`, `security_rule`, `waf_action`, `waf_rule_id`, `attack_score`, `upload_verdict`, `tls_error` |
| Administrators only | `domain_id`, `edge`, `cell`, `pop`, `region` |

| Operator (API name) | Meaning |
| --- | --- |
| `equals`, `not_equals` | The value is, or is not, exactly this |
| `contains`, `not_contains` | The text holds, or does not hold, this part. Case is ignored |
| `starts_with` | The text begins with this. Case matters |
| `at_least`, `at_most` | The number is this much or more, or less |

Each field allows only the operators that make sense for it. A request with no recorded timing or attack score never matches a filter on that number.

### Client addresses stay masked

`client_ip` matches the masked network that the logs show, set by the platform IPv4 and IPv6 prefix settings. An address or a narrower prefix is widened to that network, so a filter cannot be used to find the hidden part of an address. A wider prefix works as you enter it.

## Read a request

Choose a row to see every stored field you may see. Fields without a value are listed by name under the others. **Columns** picks the optional columns for your session; phones show the time, request and status. **Older** and **Newer** move 50 requests at a time. Edge, cell, point of presence and region names are shown to administrators only.

If ClickHouse is down or a query exceeds its limits, the chart and the table say that analytics is unavailable. Serving is not affected. Choose a shorter window or one domain and try again. Over **All domains**, a very large 24-hour window can reach the query row limit.

## Use the API

The log endpoints accept the same filters:

- `GET /api/domains/{domain}/logs/{requests|dns|errors|security}`
- `GET /api/admin/logs/{requests|errors|security|edges}`

Send each filter as three query parameters, numbered from 0:

```bash
curl --get "https://panel.example.com/api/domains/1/logs/requests" \
  --header "Authorization: Bearer $TOKEN" \
  --data-urlencode "filters[0][field]=status" \
  --data-urlencode "filters[0][operator]=at_least" \
  --data-urlencode "filters[0][value]=500" \
  --data-urlencode "filters[1][field]=path" \
  --data-urlencode "filters[1][operator]=starts_with" \
  --data-urlencode "filters[1][value]=/checkout"
```

`from`, `to` and `cursor` work as before, and a page holds 100 events. `meta.filters` returns the filters as they were applied, including a widened client network. An unknown field, operator or value returns HTTP 422. An unavailable store returns HTTP 503 with `code=analytics_unavailable`.

The DNS stream has its own fields: `qname`, `zone`, `qtype`, `rcode`, `client_ip`, `country`, `continent`, `asn`, and `dns_cluster` for administrators. Responses to domain users leave out `edge_id` and `dns_cluster`.
