<!-- The written guide for the cdnf-logs-explorer dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The operational logs of every service, with saved queries per area and filters for service, level, host, and identifiers such as a request, operation, or task ID.

## Reader

On-call engineers and platform administrators.

The dashboard opens with auto-refresh off: its panels run over twenty Loki queries at once, and a reload every 30 seconds would restart them before they finish. Choose **Refresh** to load newer lines, or pick an interval in the list beside it.

## Questions

- What did a service log, at which level?
- Which lines mention one request, operation, task, domain, or edge?
- Which services log errors, and how many?

## Variables

Besides the seven standard variables, the page adds **Service**, **Level**, and **Host** (from Loki labels) and text boxes for **Domain ID**, **Edge ID**, **Cell**, **Request ID**, **Operation ID**, **Task ID**, **Revision**, **Event type**, and **Free text**. The identifier boxes match fields inside the structured log line, not labels, so an empty box matches every line.

The level of a JSON line is its `level` field. A plain-text line gets the level its program writes: `[warn]` or `[error]` in an nginx error log, `level=` or `lvl=` in logfmt (Grafana, Loki, Prometheus), and `ERROR:` or `WARNING:` from PostgreSQL and ClamAV. Any other line is `info`.

## Empty panels

Log panels show **No data** when no line matched in the range. Before reading that as quiet, check **Log volume by level**: if it is empty too, Loki received nothing, and the [Loki outage runbook](../../operations/runbooks.md#loki-or-operational-log-collector-outage) applies. Log panels return at most 200 lines; narrow the range or the filters to see older lines.

## Investigate

**Observation:** an operation in the admin panel failed with a short error.

1. Copy the operation ID from **Operations** in the admin panel.
2. Paste it in **Operation ID** here. **Request and operation correlation** lists every service's lines for it.
3. Read the lines around the failure; a task ID in them can be pasted in **Task ID** to follow the edge side.
4. Follow the [operational error logs runbook](../../operations/runbooks.md#operational-error-logs).
