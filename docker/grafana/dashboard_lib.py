"""Building blocks for the provisioned Grafana dashboards.

Dashboards are defined in `dashboards.py` with these helpers and written to `dashboards/<folder>/<uid>.json`
by `build_dashboards.py`. The style contract in tests/observability/test_grafana_contract.py is checked on the
written JSON, so a rule broken here fails CI.
"""
from __future__ import annotations

import copy
import re
from typing import Any

DOCS = "https://cdnfoundry.github.io/CDNFoundry/operations/runbooks"

PROM = {"type": "prometheus", "uid": "prometheus"}
CH = {"type": "grafana-clickhouse-datasource", "uid": "clickhouse"}
PG = {"type": "postgres", "uid": "control-db"}
# Usage history lives on its own database when the fleet has a dedicated usage store; the datasource follows that choice.
USAGE_PG = {"type": "postgres", "uid": "usage-db"}
LOKI = {"type": "loki", "uid": "loki"}

# One shared set of thresholds. A panel names the set it uses; the JSON carries the steps.
NEUTRAL = "text"
THRESHOLDS: dict[str, list[dict[str, Any]]] = {
    "neutral": [{"color": NEUTRAL, "value": None}],
    "health": [{"color": "red", "value": None}, {"color": "green", "value": 1}],
    "zero_good": [{"color": "green", "value": None}, {"color": "red", "value": 1}],
    "zero_warn": [{"color": "green", "value": None}, {"color": "orange", "value": 1}],
    "error_percent": [{"color": "green", "value": None}, {"color": "orange", "value": 1}, {"color": "red", "value": 5}],
    "latency_ms": [{"color": "green", "value": None}, {"color": "orange", "value": 300}, {"color": "red", "value": 800}],
    "latency_s": [{"color": "green", "value": None}, {"color": "orange", "value": 0.3}, {"color": "red", "value": 0.8}],
    "utilization": [{"color": "green", "value": None}, {"color": "orange", "value": 70}, {"color": "red", "value": 90}],
    "ratio_utilization": [{"color": "green", "value": None}, {"color": "orange", "value": 0.7}, {"color": "red", "value": 0.9}],
    "hit_percent": [{"color": "orange", "value": None}, {"color": "green", "value": 60}],
    "age_seconds": [{"color": "green", "value": None}, {"color": "orange", "value": 120}, {"color": "red", "value": 600}],
    "flood_ratio": [{"color": "green", "value": None}, {"color": "orange", "value": 2}, {"color": "red", "value": 4}],
    "budget": [{"color": "red", "value": None}, {"color": "orange", "value": 0.25}, {"color": "green", "value": 0.5}],
}

FOLDERS = [
    ("00-overview", "00 Overview", "cdnf-folder-overview"),
    ("10-noc", "10 NOC", "cdnf-folder-noc"),
    ("20-soc", "20 SOC", "cdnf-folder-soc"),
    ("30-platform-admin", "30 Platform Admin", "cdnf-folder-platform"),
    ("40-on-call-slo", "40 On-call & SLO", "cdnf-folder-oncall"),
    ("50-domains", "50 Domains", "cdnf-folder-domains"),
    ("60-business-capacity", "60 Business & Capacity", "cdnf-folder-business"),
    ("90-samples", "90 Samples", "cdnf-folder-samples"),
]

# Table choice by the selected range: the 1-minute rollup for up to 48 hours, hourly for up to 400 days, daily beyond. A
# rollup is used only while it still holds the start of the range (its TTL), so a short range in the past reads the next
# coarser rollup instead of an empty one. Each entry: table, longest range in seconds, retention in hours.
ROLLUPS = [("edge_traffic_1m", 172800, 48), ("edge_traffic_hourly", 34560000, 400 * 24), ("edge_traffic_daily", None, None)]
# Hostname, TLS protocol, and cipher exist only in the hourly and daily rollups.
COARSE_ROLLUPS = ROLLUPS[1:]


def _rollup_conditions(rollups: list) -> list[str]:
    """One condition per rollup, true for exactly one of them: the first that covers the range's length and start."""
    fits = [None if longest is None else f"(dateDiff('second', $__fromTime, $__toTime) BETWEEN 0 AND {longest} AND $__fromTime >= now() - INTERVAL {hours} HOUR)"
            for _, longest, hours in rollups]
    conditions = []
    for index, fit in enumerate(fits):
        earlier = [f"NOT {other}" for other in fits[:index]]
        conditions.append(" AND ".join(earlier + ([fit] if fit else [])) or "1")
    return conditions


def _clickhouse_scope(table: str, hostname: bool) -> str:
    parts = [
        "$__conditionalAll(region IN (${region:singlequote}), $region)",
        "$__conditionalAll(pop IN (${pop:singlequote}), $pop)",
        "$__conditionalAll(edge_id IN (${edge:singlequote}), $edge)",
        "$__conditionalAll(domain_id IN (${domain:csv}), $domain)",
    ]
    if hostname and table != "edge_traffic_1m":
        parts.append("$__conditionalAll(hostname IN (${hostname:singlequote}), $hostname)")
    return " AND ".join(parts)


BUCKET_SECONDS = {"edge_traffic_1m": 60, "edge_traffic_hourly": 3600, "edge_traffic_daily": 86400}


class SeriesSQL(str):
    """SQL whose rows are one series per value of `label`, so the panel names each series by that value."""
    label: str = ""


def traffic_sql(select: str, *, dims: str = "", time: bool = False, where: str = "", hostname: bool = False, coarse: bool = False, order: str = "", limit: int | None = None, per_second: bool = False) -> str:
    """One query over the rollup that matches the selected range. Only one of the three branches returns rows.

    `per_second` divides a count by the time each point covers: the panel interval, or the rollup bucket when the
    interval is shorter than one bucket.
    """
    branches = []
    rollups = COARSE_ROLLUPS if hostname or coarse else ROLLUPS
    for (table, _, _), chosen in zip(rollups, _rollup_conditions(rollups)):
        measure = select
        if per_second:
            expr, alias = select.rsplit(" AS ", 1)
            measure = f"({expr}) / greatest($__interval_s, {BUCKET_SECONDS[table]}) AS {alias}"
        columns = ([ "$__timeInterval(interval_start) AS time" ] if time else []) + ([dims] if dims else []) + [measure]
        dim_group = dims.split(" AS ")[-1] if dims else ""
        group = ", ".join((["time"] if time else []) + ([dim_group] if dim_group else []))
        # A bucket is stamped with its start. A range covers every bucket that overlaps it, the rule the panel and the API
        # use: the start is rounded down to its bucket, and a bucket that starts exactly at the end is not counted.
        bucket = {"edge_traffic_1m": "interval_start >= toStartOfMinute($__fromTime) AND interval_start < $__toTime",
                  "edge_traffic_hourly": "interval_start >= toStartOfHour($__fromTime) AND interval_start < $__toTime",
                  "edge_traffic_daily": "interval_start >= toStartOfDay($__fromTime) AND interval_start < $__toTime"}[table]
        branches.append(
            f"SELECT {', '.join(columns)} FROM cdnf.{table} WHERE {bucket} "
            f"AND {chosen} AND {_clickhouse_scope(table, hostname)}"
            + (f" AND {where}" if where else "") + (f" GROUP BY {group}" if group else "")
        )
    sql = " UNION ALL ".join(branches)
    if order or limit:
        sql = f"SELECT * FROM ({sql})" + (f" ORDER BY {order}" if order else "") + (f" LIMIT {limit}" if limit else "")
    elif time:
        sql = f"SELECT * FROM ({sql}) ORDER BY time"
    return sql


# Stands in for the value mappings from dashboard UID to title; build_dashboards.py fills it once every dashboard exists.
DASHBOARD_TITLES = "@dashboard-titles"


# --- targets ---------------------------------------------------------------------------------------------

def prom(expr: str, legend: str, *, instant: bool = False, ref: str = "A", fmt: str | None = None) -> dict[str, Any]:
    target: dict[str, Any] = {"datasource": PROM, "expr": expr, "legendFormat": legend, "refId": ref, "range": not instant, "instant": instant}
    if fmt:
        target["format"] = fmt
    return target


def ch(sql: str, *, table: bool = False, ref: str = "A") -> dict[str, Any]:
    target = {"datasource": CH, "editorType": "sql", "format": 1 if table else 0, "queryType": "table" if table else "timeSeries", "rawSql": str(sql), "refId": ref}
    if isinstance(sql, SeriesSQL) and sql.label:
        target["_series"] = sql.label
    return target


def pg(sql: str, *, table: bool = True, ref: str = "A", usage: bool = False) -> dict[str, Any]:
    return {"datasource": USAGE_PG if usage else PG, "editorMode": "code", "format": "table" if table else "time_series", "rawQuery": True, "rawSql": sql, "refId": ref}


def loki(expr: str, *, ref: str = "A", instant: bool = False, legend: str | None = None) -> dict[str, Any]:
    target = {"datasource": LOKI, "expr": expr, "queryType": "instant" if instant else "range", "refId": ref}
    if legend:
        target["legendFormat"] = legend
    # A log query returns lines, so it is bounded: 200 lines, not Loki's default of 1,000 long lines per panel. A metric query
    # (a function call over a selector) returns series and needs no bound.
    if not instant and not re.match(r"\s*\w+(\s+by\s*\([^)]*\))?\s*\(", expr):
        target["maxLines"] = 200
    return target


def refs(targets: list[dict[str, Any]]) -> list[dict[str, Any]]:
    for index, target in enumerate(targets):
        target.pop("_series", None)
        target["refId"] = chr(ord("A") + index)
    return targets


# --- panels ----------------------------------------------------------------------------------------------

def _source(targets: list[dict[str, Any]]) -> dict[str, Any]:
    uids = {target["datasource"]["uid"] for target in targets}
    return copy.deepcopy(PROM) if uids == {"prometheus"} else (copy.deepcopy(next(t for t in targets)["datasource"]) if len(uids) == 1 else {"type": "datasource", "uid": "-- Mixed --"})


# Only a request, byte or bit rate can honestly mean "no traffic"; a count of alerts or components cannot.
TRAFFIC_UNITS = {"reqps", "Bps", "bps"}


def empty_text(unit: str, targets: list[dict[str, Any]] | None) -> str:
    """What a panel says when its query succeeded and returned nothing. A failed query is shown by Grafana as an error, never as this text.

    A request, byte or bit rate means no traffic. A Prometheus series that is absent means the exporter is not reporting (an actual zero is
    a value and is shown as 0). A table or time series of stored records means nothing matched. A log query means no line matched.
    """
    if unit in TRAFFIC_UNITS:
        return "No traffic"
    uids = {target["datasource"]["uid"] for target in targets or []}
    if uids == {PROM["uid"]}:
        return "Not reporting"
    if uids == {LOKI["uid"]}:
        return "No matching log lines"
    return "No matching records"


def _defaults(unit: str, threshold: str, decimals: int | None, min_value: float | None = None, max_value: float | None = None, targets: list[dict[str, Any]] | None = None) -> dict[str, Any]:
    empty = empty_text(unit, targets)
    defaults: dict[str, Any] = {
        "unit": unit,
        "color": {"mode": "thresholds"},
        "thresholds": {"mode": "absolute", "steps": copy.deepcopy(THRESHOLDS[threshold])},
        "noValue": empty,
        "mappings": [{"type": "special", "options": {"match": "null+nan", "result": {"text": empty, "color": NEUTRAL}}}],
    }
    if decimals is not None:
        defaults["decimals"] = decimals
    if min_value is not None:
        defaults["min"] = min_value
    if max_value is not None:
        defaults["max"] = max_value
    return defaults


def stat(title: str, description: str, targets: list[dict[str, Any]], unit: str = "short", threshold: str = "neutral", *, w: int = 4, h: int = 4, decimals: int | None = None, text: bool = False, link: str | None = None, idle: str | None = None) -> dict[str, Any]:
    """`idle` names the state where nothing was measured because nothing happened, such as a quantile over no requests."""
    panel = {
        "type": "stat", "title": title, "description": description, "datasource": _source(targets), "targets": refs(targets),
        "gridPos": {"w": w, "h": h, "x": 0, "y": 0},
        "fieldConfig": {"defaults": _defaults(unit, threshold, decimals, targets=targets), "overrides": []},
        "options": {"colorMode": "value", "graphMode": "none", "justifyMode": "center", "textMode": "value", "wideLayout": True,
                    "reduceOptions": {"calcs": ["lastNotNull"], "fields": "/^[^_]/" if text else "", "values": False}},
    }
    if link:
        panel["fieldConfig"]["defaults"]["links"] = [{"title": "Open details", "url": link}]
    return quiet(panel, idle) if idle else panel


def quiet(panel: dict[str, Any], text: str) -> dict[str, Any]:
    """Name the healthy or expected reason a panel has nothing to show, in place of its source's default empty text."""
    panel["fieldConfig"]["defaults"]["noValue"] = text
    panel["fieldConfig"]["defaults"]["mappings"] = [{"type": "special", "options": {"match": "null+nan", "result": {"text": text, "color": NEUTRAL}}}]
    return panel


def timeseries(title: str, description: str, targets: list[dict[str, Any]], unit: str = "short", *, w: int = 12, h: int = 8, stack: bool = False, threshold: str = "neutral", decimals: int | None = None, fill: int = 12, min_value: float | None = None, max_value: float | None = None) -> dict[str, Any]:
    defaults = _defaults(unit, threshold, decimals, min_value, max_value, targets)
    labels = [target["_series"] for target in targets if "_series" in target]
    if len(targets) == 1 and labels:
        # A rollup split arrives as "<measure> <value>"; the value alone is the series name.
        defaults["displayName"] = "${__field.labels.%s}" % labels[0]
    defaults["color"] = {"mode": "palette-classic"}
    defaults["custom"] = {"drawStyle": "line", "lineWidth": 1, "fillOpacity": fill, "showPoints": "never", "spanNulls": True,
                          "stacking": {"mode": "normal" if stack else "none", "group": "A"}, "thresholdsStyle": {"mode": "off"}}
    return {
        "type": "timeseries", "title": title, "description": description, "datasource": _source(targets), "targets": refs(targets),
        "gridPos": {"w": w, "h": h, "x": 0, "y": 0},
        "fieldConfig": {"defaults": defaults, "overrides": []},
        "options": {"legend": {"displayMode": "list", "placement": "bottom", "showLegend": True, "calcs": []}, "tooltip": {"mode": "multi", "sort": "desc"}},
    }


IDENTIFIER_COLUMNS = {"matcher": {"id": "byRegexp", "options": "^(.*_id|rule|domain|asn|id)$"}, "properties": [{"id": "unit", "value": "none"}, {"id": "decimals", "value": 0}]}


def table(title: str, description: str, targets: list[dict[str, Any]], unit: str = "short", *, w: int = 12, h: int = 8, overrides: list[dict[str, Any]] | None = None, transformations: list[dict[str, Any]] | None = None, sort: str | None = None) -> dict[str, Any]:
    defaults = _defaults(unit, "neutral", None, targets=targets)
    defaults["noValue"] = "–"  # a cell the row does not have; the panel's own empty state is the "No data" message of the table
    # An empty cell is a value the row does not have (an alert without a PoP), not data still to come.
    defaults["mappings"] = []
    defaults["custom"] = {"align": "auto", "cellOptions": {"type": "auto"}, "inspect": False}
    panel = {
        "type": "table", "title": title, "description": description, "datasource": _source(targets), "targets": refs(targets),
        "gridPos": {"w": w, "h": h, "x": 0, "y": 0},
        # Identifiers are labels, not quantities: 942100 must not read as "942 K" and a domain id must not read as "4.00 Mil".
        "fieldConfig": {"defaults": defaults, "overrides": [IDENTIFIER_COLUMNS, *(overrides or [])]},
        "options": {"showHeader": True, "cellHeight": "sm", "footer": {"show": False}, **({"sortBy": [{"displayName": sort, "desc": True}]} if sort else {})},
    }
    if transformations:
        panel["transformations"] = transformations
    return panel


def bargauge(title: str, description: str, targets: list[dict[str, Any]], unit: str = "short", threshold: str = "neutral", *, w: int = 12, h: int = 8, max_value: float | None = None, decimals: int | None = None) -> dict[str, Any]:
    return {
        "type": "bargauge", "title": title, "description": description, "datasource": _source(targets), "targets": refs(targets),
        "gridPos": {"w": w, "h": h, "x": 0, "y": 0},
        "fieldConfig": {"defaults": {**_defaults(unit, threshold, decimals, 0, max_value, targets), "color": {"mode": "continuous-BlPu" if threshold == "neutral" else "thresholds"}}, "overrides": []},
        "options": {"displayMode": "gradient", "orientation": "horizontal", "showUnfilled": True, "namePlacement": "auto", "reduceOptions": {"calcs": ["lastNotNull"], "fields": "", "values": True}},
    }


def piechart(title: str, description: str, targets: list[dict[str, Any]], unit: str = "short", *, w: int = 8, h: int = 8) -> dict[str, Any]:
    defaults = _defaults(unit, "neutral", None, targets=targets)
    defaults["color"] = {"mode": "palette-classic"}
    return {
        "type": "piechart", "title": title, "description": description, "datasource": _source(targets), "targets": refs(targets),
        "gridPos": {"w": w, "h": h, "x": 0, "y": 0}, "fieldConfig": {"defaults": defaults, "overrides": []},
        "options": {"pieType": "donut", "legend": {"displayMode": "table", "placement": "right", "showLegend": True, "values": ["value"]}, "reduceOptions": {"calcs": ["lastNotNull"], "fields": "", "values": True}, "tooltip": {"mode": "single"}},
    }


def geomap(title: str, description: str, targets: list[dict[str, Any]], *, w: int = 12, h: int = 10) -> dict[str, Any]:
    return {
        "type": "geomap", "title": title, "description": description, "datasource": _source(targets), "targets": refs(targets),
        "gridPos": {"w": w, "h": h, "x": 0, "y": 0},
        "fieldConfig": {"defaults": {**_defaults("short", "health", None), "unit": "short", "links": [{"title": "Open PoP detail", "url": "/d/cdnf-pop-detail?var-pop=${__data.fields.pop}"}]}, "overrides": []},
        "options": {"view": {"id": "zero", "lat": 20, "lon": 10, "zoom": 1.2, "allLayers": True}, "controls": {"showZoom": True, "mouseWheelZoom": False},
                    "basemap": {"type": "default", "name": "Basemap", "config": {}},
                    "layers": [{"type": "markers", "name": "PoPs", "location": {"mode": "lookup", "lookup": "country", "gazetteer": "public/gazetteer/countries.json"},
                                "config": {"showLegend": True, "style": {"size": {"fixed": 14, "min": 8, "max": 24}, "color": {"field": "healthy", "fixed": "green"}, "opacity": 0.8}}}]},
    }


def logs(title: str, description: str, targets: list[dict[str, Any]], *, w: int = 24, h: int = 10) -> dict[str, Any]:
    return {
        "type": "logs", "title": title, "description": description, "datasource": _source(targets), "targets": refs(targets),
        "gridPos": {"w": w, "h": h, "x": 0, "y": 0}, "fieldConfig": {"defaults": {"unit": "none", "thresholds": {"mode": "absolute", "steps": copy.deepcopy(THRESHOLDS["neutral"])}}, "overrides": []},
        "options": {"showTime": True, "wrapLogMessage": True, "enableLogDetails": True, "sortOrder": "Descending", "dedupStrategy": "none", "prettifyLogMessage": False},
    }


def text(title: str, description: str, content: str, *, w: int = 24, h: int = 3) -> dict[str, Any]:
    return {"type": "text", "title": title, "description": description, "gridPos": {"w": w, "h": h, "x": 0, "y": 0},
            "options": {"mode": "markdown", "content": content}, "fieldConfig": {"defaults": {"unit": "none", "thresholds": {"mode": "absolute", "steps": copy.deepcopy(THRESHOLDS["neutral"])}}, "overrides": []}}


LIBRARY: dict[str, dict[str, Any]] = {}


def shared(uid: str, panel: dict[str, Any], *, w: int | None = None, h: int | None = None) -> dict[str, Any]:
    """Register a panel in Grafana's library and return a reference to it, so a fix changes every dashboard that uses it.

    The model is written to library-panels/<uid>.json and created by the bootstrap job. A dashboard keeps only
    the reference, a title for the layout, and where the panel sits.
    """
    model = state_scope(state_window(copy.deepcopy(panel)))
    model.pop("gridPos", None)
    model.pop("id", None)
    if uid in LIBRARY and LIBRARY[uid] != model:
        raise ValueError(f"library panel {uid} is defined twice with different content")
    LIBRARY[uid] = model
    return {"id": 0, "type": panel["type"], "title": panel["title"], "libraryPanel": {"uid": uid, "name": panel["title"]},
            "gridPos": {"w": w or panel["gridPos"]["w"], "h": h or panel["gridPos"]["h"], "x": 0, "y": 0}}


def row(title: str) -> dict[str, Any]:
    return {"type": "row", "title": title, "collapsed": False, "gridPos": {"w": 24, "h": 1, "x": 0, "y": 0}, "panels": []}


# --- variables --------------------------------------------------------------------------------------------

def _query_var(name: str, label: str, datasource: dict[str, Any], query: str, *, sql: bool = False) -> dict[str, Any]:
    variable: dict[str, Any] = {
        "name": name, "label": label, "type": "query", "datasource": datasource, "query": query, "definition": query if sql else "",
        "includeAll": True, "multi": True, "current": {"selected": True, "text": ["All"], "value": ["$__all"]}, "refresh": 2, "sort": 1,
        "hide": 0, "options": [], "regex": "", "skipUrlSync": False,
    }
    if not sql:
        variable["query"] = {"query": query, "refId": f"var-{name}", "qryType": 1}
        variable["definition"] = query
        variable["allValue"] = ".*"
    return variable


def variables() -> list[dict[str, Any]]:
    """The seven standard variables, in their one fixed order. Every default is All, which aggregates all PoPs."""
    environment = {
        "name": "environment", "label": "Environment", "type": "custom", "query": "production,staging,development", "includeAll": True, "multi": True,
        "current": {"selected": True, "text": ["All"], "value": ["$__all"]}, "allValue": ".*", "hide": 0, "skipUrlSync": False,
        "options": [{"selected": True, "text": "All", "value": "$__all"}] + [{"selected": False, "text": value, "value": value} for value in ("production", "staging", "development")],
    }
    return [
        environment,
        _query_var("region", "Region", PROM, "label_values(cdnf:edge_requests:rate5m, region)"),
        _query_var("pop", "PoP", PROM, 'label_values(cdnf:edge_requests:rate5m{region=~"$region"}, pop)'),
        _query_var("edge", "Edge", PROM, 'label_values(cdnf:edge_requests:rate5m{pop=~"$pop"}, edge)'),
        _query_var("pool", "Pool", PROM, "label_values(cdnfoundry_cell_runtime_state, pool)"),
        _query_var("domain", "Domain", PG, "SELECT id AS __value, name AS __text FROM domains WHERE deleted_at IS NULL ORDER BY name LIMIT 10000", sql=True),
        _query_var("hostname", "Hostname", CH, "SELECT DISTINCT hostname FROM cdnf.edge_traffic_hourly WHERE interval_start > now() - INTERVAL 7 DAY AND hostname != '' ORDER BY hostname LIMIT 2000", sql=True),
    ]


def annotations() -> list[dict[str, Any]]:
    def sql(name: str, color: str, query: str) -> dict[str, Any]:
        return {"name": name, "enable": True, "iconColor": color, "datasource": PG, "target": {"editorMode": "code", "format": "table", "rawQuery": True, "rawSql": query, "refId": "Anno"}}

    return [
        {"builtIn": 1, "datasource": {"type": "grafana", "uid": "-- Grafana --"}, "enable": True, "hide": True, "iconColor": "rgba(0, 211, 255, 1)", "name": "Annotations & Alerts", "type": "dashboard"},
        sql("Fleet rollouts", "blue", "SELECT created_at AS time, 'Fleet rollout ' || status AS text, 'rollout' AS tags FROM grafana_fleet_rollouts WHERE $__timeFilter(created_at) ORDER BY created_at LIMIT 200"),
        sql("Artifact publishes", "purple", "SELECT date_trunc('minute', created_at) AS time, 'Edge artifact published: ' || kind AS text, 'artifact' AS tags FROM grafana_edge_artifacts WHERE $__timeFilter(created_at) GROUP BY 1, kind ORDER BY 1 LIMIT 200"),
        sql("Purges", "orange", "SELECT created_at AS time, 'Cache purge ' || type AS text, 'purge' AS tags FROM grafana_cache_purges WHERE $__timeFilter(created_at) ORDER BY created_at LIMIT 200"),
        sql("Settings changes", "yellow", "SELECT created_at AS time, action AS text, 'settings' AS tags FROM grafana_audit_events WHERE $__timeFilter(created_at) AND (action LIKE 'settings.%' OR action LIKE 'platform.%') ORDER BY created_at LIMIT 200"),
        sql("Emergency mode", "red", "SELECT created_at AS time, 'Emergency mode on for ' || target_type AS text, 'emergency' AS tags FROM grafana_emergency_modes WHERE $__timeFilter(created_at) ORDER BY created_at LIMIT 200"),
        {"name": "Critical alerts", "enable": True, "iconColor": "dark-red", "datasource": PROM, "expr": 'ALERTS{alertstate="firing",severity="critical"}', "step": "60s", "titleFormat": "{{alertname}}", "tagKeys": "team,alertname", "textFormat": "{{summary}}"},
    ]


# --- dashboards -------------------------------------------------------------------------------------------

CHARS_PER_COLUMN = 3.4


def fit_titles(row_panels: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Give each panel in a row the columns its title needs, taking them from the panels that have room to spare."""
    panels = [copy.deepcopy(panel) for panel in row_panels]
    needed = [max(4, -(-int(len(panel["title"]) / CHARS_PER_COLUMN * 10) // 10)) if panel["type"] != "row" else panel["gridPos"]["w"] for panel in panels]
    widths = [panel["gridPos"]["w"] for panel in panels]
    for _ in range(40):
        short = [i for i, (w, n) in enumerate(zip(widths, needed)) if w < n]
        if not short:
            break
        donors = [i for i, (w, n) in enumerate(zip(widths, needed)) if w > max(n, 4)]
        if not donors:
            break
        widths[short[0]] += 1
        widths[max(donors, key=lambda i: widths[i] - needed[i])] -= 1
    for panel, width in zip(panels, widths):
        panel["gridPos"]["w"] = width
    return panels


_LOOK_BACK = re.compile(r"INTERVAL (\d+) (DAY|HOUR|MONTH)")
_OVERRIDE = re.compile(r"^(\d+)([hdw])$")
_STATED = re.compile(r"\d+ (hour|day|week|month)s?|last \d+|always", re.IGNORECASE)


def state_window(panel: dict[str, Any]) -> dict[str, Any]:
    """A panel that ignores the dashboard range (its own time override or a fixed look-back in its query) says which window it shows."""
    if panel.get("type") in ("row", "text"):
        return panel
    queries = " ".join(str(target.get("expr") or target.get("rawSql") or target.get("query") or "") for target in panel.get("targets", []))
    if "$__timeFilter" in queries or _STATED.search(panel.get("description", "")):
        return panel
    window = None
    override = _OVERRIDE.match(str(panel.get("timeFrom", "")))
    if override:
        unit = {"h": "hour", "d": "day", "w": "week"}[override.group(2)]
        window = f"{override.group(1)} {unit}"
    look_back = _LOOK_BACK.search(queries)
    if window is None and look_back:
        window = f"{look_back.group(1)} {look_back.group(2).lower()}"
    if window is not None:
        count = int(window.split()[0])
        panel["description"] = f"{panel.get('description', '').rstrip()} Looks back {window}{'s' if count != 1 else ''}, whatever the dashboard range.".strip()
    return panel


_FILTERS = ("region", "pop", "edge", "pool", "domain", "hostname")
_FILTER_USED = {name: re.compile(r"[\$\{]\{?" + name + r"\b") for name in _FILTERS}


def state_scope(panel: dict[str, Any]) -> dict[str, Any]:
    """A panel whose queries follow none of the dashboard's region, PoP, edge, pool, domain or hostname filters says it is fleet-wide."""
    if panel.get("type") in ("row", "text") or "fleet-wide" in panel.get("description", "").lower():
        return panel
    queries = " ".join(str(target.get("expr") or target.get("rawSql") or target.get("query") or "") for target in panel.get("targets", []))
    if not queries:
        return panel
    followed = [name for name, pattern in _FILTER_USED.items() if pattern.search(queries)]
    if not followed:
        panel["description"] = f"{panel.get('description', '').rstrip()} Fleet-wide: it does not follow the region, PoP, edge, pool, domain or hostname filters.".strip()
    elif len(followed) < len(_FILTERS) and "does not follow" not in panel.get("description", "").lower():
        ignored = [name for name in _FILTERS if name not in followed]
        panel["description"] = f"{panel.get('description', '').rstrip()} Follows the {', '.join(followed)} filter{'s' if len(followed) > 1 else ''}; does not follow {', '.join(ignored)}.".strip()
    return panel


def layout(rows: list[Any]) -> list[dict[str, Any]]:
    """Lay panels out left to right. A list is one row of panels sharing the 24 columns; a dict is a section header."""
    panels: list[dict[str, Any]] = []
    y = 0
    for item in rows:
        if isinstance(item, dict):
            item = copy.deepcopy(item)
            item["gridPos"]["y"] = y
            panels.append(item)
            y += 1
            continue
        height = max(panel["gridPos"]["h"] for panel in item)
        item = fit_titles(item)
        used = sum(panel["gridPos"]["w"] for panel in item)
        if used != 24:
            raise ValueError(f"panels in a row must fill 24 columns, got {used}: {[p['title'] for p in item]}")
        x = 0
        for panel in item:
            panel = state_scope(state_window(copy.deepcopy(panel)))
            panel["gridPos"].update({"x": x, "y": y, "h": height})
            x += panel["gridPos"]["w"]
            panels.append(panel)
        y += height
    for index, panel in enumerate(panels, start=1):
        panel["id"] = index
    return panels


def dashboard(uid: str, title: str, folder_tag: str, description: str, rows: list[Any], *, runbook: str, parent: tuple[str, str] | None = ("cdnf-now", "Now"),
              refresh: str = "30s", time_from: str = "now-6h", tags: list[str] | None = None, kiosk: bool = False, extra_variables: list[dict[str, Any]] | None = None) -> dict[str, Any]:
    links: list[dict[str, Any]] = []
    if parent is not None:
        links.append({"type": "link", "title": f"Parent: {parent[1]}", "url": f"/d/{parent[0]}", "icon": "arrow-up", "targetBlank": False, "keepTime": True, "asDropdown": False, "includeVars": True, "tags": []})
    links.append({"type": "dashboards", "title": "Siblings", "tags": [folder_tag], "asDropdown": True, "includeVars": True, "keepTime": True, "icon": "external link", "url": "", "targetBlank": False})
    links.append({"type": "link", "title": "Runbook", "url": f"{DOCS}#{runbook}", "icon": "doc", "targetBlank": True, "keepTime": False, "asDropdown": False, "includeVars": False, "tags": []})
    template = variables() + (extra_variables or [])
    return {
        "uid": uid, "title": title, "description": description, "tags": ["cdnfoundry", folder_tag] + (tags or []),
        "schemaVersion": 42, "version": 1, "editable": False, "graphTooltip": 1, "fiscalYearStartMonth": 0, "weekStart": "monday", "timezone": "browser",
        "refresh": refresh, "time": {"from": time_from, "to": "now"},
        "timepicker": {"refresh_intervals": ["10s", "30s", "1m", "5m", "15m"], "hidden": False},
        "annotations": {"list": annotations()}, "templating": {"list": template}, "links": links, "panels": layout(rows),
    }
