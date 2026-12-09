<!-- The written guide for the cdnf-query-samples dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Worked examples of the three query languages the dashboards use (PromQL, ClickHouse SQL, and LogQL), each in a panel that runs, to copy into Explore.

## Reader

Anyone who writes their own query.

## Questions

- How do I ask Prometheus, ClickHouse, or Loki a common question?
- Which tables and metrics answer it?

## Empty panels

Each sample behaves like the dashboard panel it imitates. **Who triggered a WAF rule** is empty unless the WAF matched a request in the last 7 days.

## Investigate

**Observation:** you want the hostnames with the most bytes yesterday.

1. Open **Top domains by egress** and choose **Explore** from its menu. The query opens in Explore with the same data source.
2. Set the time range to yesterday and run it.
3. Change `bytes_sent` to `requests` to rank by requests instead.

## Panel: Error rate by status

Known defect: the panel description says it runs `sum by (status_class) (cdnf:edge_requests:rate5m{status_class="5xx"})` and answers "the rate of each 5xx status". The query it actually runs is `sum by (status_class) (cdnf:edge_requests:rate5m{status_class=~"4xx|5xx"})`: one line for all 4xx responses and one for all 5xx responses, not one per status code. Read it as the rate of client errors and server errors.
