<!-- The written guide for the cdnf-request-trace dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Follows one request ID from the edge log line through its timings, cache result, and security result to the operational log lines that mention it.

## Reader

On-call engineers and support, with a request ID from a customer, a response header, or a log line.

## Questions

- Where and when was this request served, and with what status?
- How long did the edge and the origin take?
- Was it a cache hit, and did a security rule act?
- Which services logged something about it?

## Variables

The extra **Request ID** variable is a text box and starts empty, so every panel is empty until you paste an ID. A request ID in a log line on another dashboard opens this one with the ID filled in.

## Empty panels

The edge panels look back 7 days in raw events, whatever range you choose. An empty **Edge log** with an ID filled in means the request is older than 7 days, was never logged (for example a request refused before it was parsed), or the ID is mistyped. **Operational logs for the request** is often empty for an ordinary request: only requests that caused something worth logging appear there.

## Investigate

**Observation:** a customer sends a response with request ID `9f2c…` and status 502.

1. Paste the ID in **Request ID**.
2. **Edge log** shows the PoP, edge, hostname, status, and cache status; **Origin time** shows how long the origin took.
3. A 502 with an origin time at the timeout limit means the origin did not answer in time.
4. Check [Origin health](origin-health.md) for the same hostname and time.
