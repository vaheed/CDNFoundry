#!/usr/bin/env python3
"""Generate the Grafana dashboard reference from the provisioned dashboards and their written guides.

Writes:

- docs/reference/grafana-dashboards.md: the index of every dashboard;
- docs/reference/grafana/<name>.md: one page per dashboard, with its variables and every panel in Grafana's order;
- tests/browser/grafana/documentation-scenes.json: the screenshots each page shows, for the capture spec.

The facts on each page (data source, tables and metrics read, unit, window, filters, empty text, query) come from the
dashboard JSON. What a dashboard is for, how to read it, and how to investigate with it come from the written guide in
docker/grafana/guides/<uid>.md, which must exist for every dashboard and may add a note to any panel by title.

Run without arguments to write the files, or with --check to fail when any of them is out of date.
"""
from __future__ import annotations

import json
import pathlib
import re
import sys

import yaml

ROOT = pathlib.Path(__file__).resolve().parents[2]
GRAFANA = ROOT / "docker/grafana"
GUIDES = GRAFANA / "guides"
INDEX = ROOT / "docs/reference/grafana-dashboards.md"
PAGES = ROOT / "docs/reference/grafana"
SCENES = ROOT / "tests/browser/grafana/documentation-scenes.json"
RULES = ROOT / "docker/prometheus"
RUNBOOKS = "https://cdnfoundry.github.io/CDNFoundry/operations/runbooks"

FOLDERS = {
    "00-overview": ("00 Overview", "cdnf-folder-overview"),
    "10-noc": ("10 NOC", "cdnf-folder-noc"),
    "20-soc": ("20 SOC", "cdnf-folder-soc"),
    "30-platform-admin": ("30 Platform Admin", "cdnf-folder-platform"),
    "40-on-call-slo": ("40 On-call & SLO", "cdnf-folder-oncall"),
    "50-domains": ("50 Domains", "cdnf-folder-domains"),
    "60-business-capacity": ("60 Business & Capacity", "cdnf-folder-business"),
    "90-samples": ("90 Samples", "cdnf-folder-samples"),
}

SOURCES = {
    "prometheus": "Prometheus",
    "clickhouse": "ClickHouse",
    "control-db": "Control database (read-only `grafana_*` views)",
    "usage-db": "Usage database (read-only)",
    "loki": "Loki",
}

UNITS = {
    "reqps": "requests per second",
    "bps": "bits per second",
    "Bps": "bytes per second",
    "ops": "events per second",
    "bytes": "bytes (shown in KiB, MiB, GiB)",
    "percent": "percent (0 to 100)",
    "percentunit": "share from 0 to 1, shown as a percentage",
    "ms": "milliseconds",
    "s": "seconds",
    "µs": "microseconds",
    "d": "days",
    "short": "a plain number",
    "none": "a plain value",
}

KINDS = {
    "stat": "One number",
    "timeseries": "Time series",
    "table": "Table",
    "bargauge": "Bar gauge (ranked list)",
    "piechart": "Donut chart",
    "geomap": "Map",
    "logs": "Log lines",
    "text": "Text",
}

# Measures whose definition the query alone states too tersely. Each pattern explains a ratio's numerator and
# denominator or a percentile's population, in words.
MEASURES = [
    (r"sumIf\(requests, status >= 500\) / nullIf\(sum\(requests\), 0\)",
     "Ratio: requests answered with a status of 500 or above, divided by all requests, both summed from the traffic rollup over the window. With no requests the division has no value and the panel shows its empty text, not 0."),
    (r"sumIf\(requests, cache_status = 'HIT'\) / nullIf\(sum\(requests\), 0\)",
     "Ratio: requests with cache status `HIT`, divided by all requests, summed from the traffic rollup. `MISS`, `EXPIRED`, `BYPASS`, `STALE` and requests that never reached the cache all count in the denominator."),
    (r"sum\(origin_errors\) / nullIf\(sum\(origin_latency_samples\), 0\)",
     "Ratio: origin attempts that failed, divided by origin attempts (requests the edge sent upstream and timed). Cache hits and requests refused at the edge are in neither number."),
    (r"quantilesTDigestMerge\([^)]*\)\(edge_latency_q\)",
     "Percentile: merged from the t-digest quantile states stored with each rollup bucket, over every request in the selection. It is a true percentile of the requests, not an average of per-minute percentiles. Edge time is the whole request as the cell measured it, from the first byte read to the last byte sent."),
    (r"quantilesTDigestMerge\([^)]*\)\(origin_latency_q\)",
     "Percentile: merged from the stored t-digest states of origin response time. Only requests that went to an origin and were timed are in the population; cache hits are not."),
    (r"quantilesTDigestMerge\([^)]*\)\(ttfb_q\)",
     "Percentile: merged from the stored t-digest states of the origin's time to first byte, over requests that went to an origin."),
    (r"histogram_quantile\(",
     "Percentile: estimated by Prometheus from histogram buckets, so it is exact only to the nearest bucket boundary."),
    (r"sumIf\(queries, rcode = '([A-Z]+)'\) / nullIf\(sum\(queries\), 0\)",
     "Ratio: DNS answers with this response code, divided by all answers, from the 1-minute DNS rollup (kept 48 hours)."),
    (r"/ greatest\(\$__interval_s",
     "Rate: each point is the count in its bucket divided by the seconds the point covers (the panel interval, or the rollup bucket when the interval is shorter), so it is a true per-second figure."),
]

FILTERS = ("region", "pop", "edge", "pool", "domain", "hostname")


def meta_description(description: str) -> str:
    """The page's search description: prefixed when it still fits the 160 characters a result snippet shows."""
    text = description.replace(chr(34), chr(39))
    prefixed = f"Grafana dashboard reference: {text}"
    return prefixed if len(prefixed) <= 160 else text


def library_panels() -> dict[str, dict]:
    panels = {}
    for path in (GRAFANA / "library-panels").glob("*.json"):
        data = json.loads(path.read_text(encoding="utf-8"))
        panels[data["uid"]] = data["model"]
    return panels


def dashboards() -> list[tuple[str, dict]]:
    found = []
    for folder in FOLDERS:
        for path in sorted((GRAFANA / "dashboards" / folder).glob("*.json")):
            found.append((folder, json.loads(path.read_text(encoding="utf-8"))))
    return found


def page_name(uid: str) -> str:
    return uid.removeprefix("cdnf-")


def team_access() -> dict[str, list[str]]:
    access = json.loads((GRAFANA / "access.json").read_text(encoding="utf-8"))
    by_folder: dict[str, list[str]] = {}
    for team, grant in access["teams"].items():
        for folder in grant["folders"]:
            by_folder.setdefault(folder, []).append(team)
    return by_folder


def homes() -> dict[str, list[str]]:
    access = json.loads((GRAFANA / "access.json").read_text(encoding="utf-8"))
    found: dict[str, list[str]] = {}
    for team, grant in access["teams"].items():
        found.setdefault(grant["home"], []).append(team)
    found.setdefault(access["default_home"], []).append("the organization")
    return found


def alerts_by_dashboard() -> dict[str, list[dict]]:
    found: dict[str, list[dict]] = {}
    for path in sorted(RULES.glob("*.yml")):
        document = yaml.safe_load(path.read_text(encoding="utf-8"))
        if not isinstance(document, dict):
            continue
        for group in document.get("groups", []):
            for rule in group.get("rules", []):
                if "alert" in rule and rule.get("labels", {}).get("dashboard"):
                    found.setdefault(rule["labels"]["dashboard"], []).append(rule)
    return found


def guide(uid: str) -> dict[str, str]:
    """The written guide, split at its second-level headings."""
    path = GUIDES / f"{uid}.md"
    if not path.is_file():
        raise SystemExit(f"missing dashboard guide: {path.relative_to(ROOT)}")
    sections: dict[str, str] = {}
    current = None
    for line in path.read_text(encoding="utf-8").splitlines():
        heading = re.match(r"^## (.+)$", line)
        if heading:
            current = heading.group(1).strip()
            sections[current] = ""
        elif current is not None:
            sections[current] += line + "\n"
    for required in ("Purpose", "Reader", "Questions", "Empty panels", "Investigate"):
        if not sections.get(required, "").strip():
            raise SystemExit(f"{path.relative_to(ROOT)} needs a non-empty '## {required}' section")
    return {key: value.strip() for key, value in sections.items()}


def flat_panels(dashboard: dict) -> list[dict]:
    panels = []
    for panel in dashboard.get("panels", []):
        panels.append(panel)
        panels.extend(panel.get("panels", []))
    return panels


def resolved(panel: dict, library: dict[str, dict]) -> dict:
    if "libraryPanel" in panel:
        model = dict(library[panel["libraryPanel"]["uid"]])
        model["title"] = panel.get("title") or model.get("title")
        model["gridPos"] = panel["gridPos"]
        model["id"] = panel.get("id")
        model["_library"] = panel["libraryPanel"]["uid"]
        return model
    return panel


def queries(panel: dict) -> list[tuple[str, str]]:
    found = []
    for target in panel.get("targets", []):
        source = (target.get("datasource") or panel.get("datasource") or {}).get("uid", "")
        text = target.get("expr") or target.get("rawSql") or ""
        if text:
            found.append((source, text))
    return found


def instant_only(panel: dict) -> bool:
    """Whether every Prometheus target of the panel asks for the current value only."""
    targets = [target for target in panel.get("targets", []) if (target.get("datasource") or {}).get("uid") == "prometheus"]
    return bool(targets) and all(target.get("instant") and not target.get("range") for target in targets)


def variables_used(text: str, names: list[str]) -> list[str]:
    return [name for name in names if re.search(r"(\$\{?" + re.escape(name) + r"\b)", text)]


def prometheus_metrics(expr: str) -> list[str]:
    stripped = re.sub(r"\{[^}]*\}", "", expr)
    stripped = re.sub(r"\b(by|without|on|ignoring|group_left|group_right)\s*\([^)]*\)", "", stripped)
    stripped = re.sub(r'"[^"]*"', "", stripped)
    names = []
    for token in re.findall(r"[A-Za-z_:][A-Za-z0-9_:]*", stripped):
        if token in {"by", "without", "on", "ignoring", "bool", "and", "or", "unless", "offset", "le", "group_left", "group_right", "inf", "Inf", "NaN"}:
            continue
        end = stripped.find(token)
        following = stripped[end + len(token):].lstrip()[:1]
        if following == "(":
            continue
        if token.startswith("$") or token.isdigit():
            continue
        if token not in names:
            names.append(token)
    return [name for name in names if not re.fullmatch(r"\d+[smhdwy]", name) and name not in {"s", "m", "h", "d", "w", "y"}]


def sql_tables(sql: str) -> list[str]:
    names = []
    for table in re.findall(r"\b(?:FROM|JOIN)\s+([A-Za-z_][A-Za-z0-9_.]*)", sql):
        if table.upper() in {"SELECT"} or table.startswith("("):
            continue
        if table not in names:
            names.append(table)
    return names


def logql_selectors(expr: str) -> list[str]:
    return sorted(set(re.findall(r"\{[^}]*\}", expr)))


def window(panel: dict, items: list[tuple[str, str]]) -> str:
    """The time a panel covers, in words, from its time override and its queries."""
    text = " ".join(query for _, query in items)
    prom = [query for source, query in items if source == "prometheus"]
    look_back = re.search(r"INTERVAL '?(\d+) ?(DAY|HOUR|MONTH|MINUTE)S?'?", text, re.IGNORECASE)
    if panel.get("timeFrom"):
        base = f"always the last {panel['timeFrom']}, whatever range the dashboard shows"
    elif ("$__timeFilter" in text or "$__fromTime" in text) and re.search(r"now\(\) - INTERVAL \d+ (DAY|HOUR)", text):
        count, unit = re.search(r"now\(\) - INTERVAL (\d+) (DAY|HOUR)", text).groups()
        base = f"the selected dashboard range, capped at the last {count} {unit.lower()}{'s' if count != '1' else ''}"
    elif "$__timeFilter" in text or "$__fromTime" in text:
        base = "the selected dashboard range"
    elif re.search(r"toStartOfMonth\(now\(\)\)|date_trunc\('month', now\(\)\)", text):
        base = "the calendar month so far, whatever the dashboard range"
    elif look_back:
        count, unit = look_back.groups()
        base = f"a fixed look-back of {count} {unit.lower()}{'s' if count != '1' else ''}, whatever the dashboard range"
        if "$__timeFilter" in text or "$__fromTime" in text:
            base = "the selected dashboard range"
    elif "cdnf.edge_events" in text and not prom:
        base = "every raw event ClickHouse still holds (raw events are kept 7 days), whatever the dashboard range"
    elif prom and instant_only(panel):
        base = "the current value of each series when the panel loads"
    elif prom and panel.get("type") == "stat":
        base = "the latest value in the selected range"
    elif prom or any(source == "loki" for source, _ in items):
        base = "plotted over the selected range" if panel.get("type") != "logs" else "the selected range, newest lines first, 200 lines at most"
    elif re.search(r"ORDER BY \w+ DESC\s+LIMIT (\d+)", text):
        rows = re.search(r"ORDER BY \w+ DESC\s+LIMIT (\d+)", text).group(1)
        base = "the newest row, whatever the dashboard range" if rows == "1" else f"the newest {rows} rows, whatever the dashboard range"
    else:
        base = "the current state when the panel loads"
    extras = []
    if prom:
        fixed = sorted(set(re.findall(r"\[(\d+[smhd])\]", " ".join(prom))))
        if any(":rate5m" in query for query in prom) or "5m" in fixed:
            extras.append("each value is a 5-minute rate or count")
        others = [value for value in fixed if value != "5m"]
        if others:
            extras.append("counted over " + ", ".join(others))
    return "; ".join([base, *extras])


def unit_text(panel: dict) -> str:
    defaults = panel.get("fieldConfig", {}).get("defaults", {})
    unit = defaults.get("unit") or "short"
    if unit.startswith("suffix:"):
        return f"a number followed by `{unit.split(':', 1)[1].strip()}`"
    return UNITS.get(unit, f"`{unit}`")


def empty_text(panel: dict) -> str:
    defaults = panel.get("fieldConfig", {}).get("defaults", {})
    kind = panel.get("type")
    if kind == "text":
        return ""
    if kind in {"logs"}:
        return "Grafana's own **No data** when no line matches."
    if kind == "table":
        return "Grafana's own **No data** when the query returns no rows. A dash (`–`) in a cell is a value that row does not have."
    if kind == "timeseries":
        note = f"**{defaults.get('noValue')}** when the query returns nothing." if defaults.get("noValue") else "**No data** when the query returns nothing."
        if defaults.get("custom", {}).get("spanNulls"):
            note += " Lines are joined across missing points, so a short gap in the data does not show as a gap."
        return note
    if defaults.get("noValue"):
        return f"**{defaults['noValue']}** when the query returns nothing."
    return "**No data** when the query returns nothing."


def thresholds(panel: dict, has_alerts: bool) -> str:
    defaults = panel.get("fieldConfig", {}).get("defaults", {})
    steps = defaults.get("thresholds", {}).get("steps", [])
    colors = [step for step in steps if step.get("color") not in {"text"}]
    if panel.get("type") in {"timeseries", "logs", "text", "table", "piechart"} or len(colors) < 2:
        return ""
    described = []
    for index, step in enumerate(colors):
        if step.get("value") is None:
            following = colors[index + 1]["value"] if index + 1 < len(colors) else None
            described.append(f"{step['color']} below {following}" if following is not None else step["color"])
        else:
            described.append(f"{step['color']} from {step['value']}")
    return ", ".join(described)


def code_language(source: str) -> str:
    return {"prometheus": "promql", "loki": "logql"}.get(source, "sql")


def explain_measures(items: list[tuple[str, str]]) -> list[str]:
    text = " ".join(query for _, query in items)
    notes = []
    for pattern, note in MEASURES:
        if re.search(pattern, text) and note not in notes:
            notes.append(note)
    return notes


def cell(text: str) -> str:
    return " ".join(str(text).replace("|", "\\|").split())


def bands(dashboard: dict) -> list[tuple[int, int]]:
    """Cut the dashboard into horizontal bands no taller than 22 grid units, at lines no panel crosses."""
    panels = [panel for panel in flat_panels(dashboard) if "gridPos" in panel]
    if not panels:
        return []
    bottom = max(panel["gridPos"]["y"] + panel["gridPos"]["h"] for panel in panels)
    if bottom <= 15:
        return []
    starts = sorted({panel["gridPos"]["y"] for panel in panels} | {bottom})
    cuts = [y for y in starts if all(not (panel["gridPos"]["y"] < y < panel["gridPos"]["y"] + panel["gridPos"]["h"]) for panel in panels)]
    rows = {panel["gridPos"]["y"] for panel in panels if panel.get("type") == "row"}
    result = []
    top = 0
    previous = 0
    for cut in cuts[1:]:
        if (cut - top > 22 and previous > top) or (cut in rows and previous > top and cut - top > 6):
            result.append((top, previous))
            top = previous
        previous = cut
    if previous > top:
        result.append((top, previous))
    # A band of one short line of panels joins the next one when the two still fit one screen.
    merged: list[tuple[int, int]] = []
    for band in result:
        if merged and merged[-1][1] - merged[-1][0] < 6 and band[1] - merged[-1][0] <= 24:
            merged[-1] = (merged[-1][0], band[1])
        else:
            merged.append(band)
    return merged


# Grafana draws one grid unit as 30 pixels plus an 8 pixel gap. A band capture adds 6 pixels above and below its panels, less than the 8 pixel gap, so no neighbour shows.
GRID_UNIT = 38
BAND_PADDING = 6


def band_height(band: tuple[int, int]) -> int:
    return (band[1] - band[0]) * GRID_UNIT - 8 + 2 * BAND_PADDING


def heading_slug(value: str) -> str:
    """The anchor VitePress gives a heading, as tests/docs/check_links.py computes it."""
    value = value.replace("`", "").replace("*", "").replace("_", "").strip().lower()
    value = re.sub(r"[^\w\s-]", "", value)
    return re.sub(r"[\s-]+", "-", value).strip("-")


def unique_heading(title: str, used: set[str], suffix: str = "row") -> str:
    slug = heading_slug(title)
    if slug not in used:
        used.add(slug)
        return title
    candidate = f"{slug}-{suffix}"
    number = 2
    while candidate in used:
        candidate = f"{slug}-{suffix}-{number}"
        number += 1
    used.add(candidate)
    return f"{title} {{#{candidate}}}"


def band_anchor(dashboard: dict, band: tuple[int, int]) -> dict:
    """A drawn panel in the band and its grid row, from which the capture spec finds the band's top in pixels."""
    panel = next(panel for panel in flat_panels(dashboard) if "gridPos" in panel and panel.get("type") != "row" and band[0] <= panel["gridPos"]["y"] < band[1])
    return {"id": panel["id"], "y": panel["gridPos"]["y"]}


def panel_ids_in(dashboard: dict, band: tuple[int, int]) -> list[int]:
    low, high = band
    return [panel["id"] for panel in flat_panels(dashboard) if "gridPos" in panel and low <= panel["gridPos"]["y"] < high]


def render_page(folder: str, dashboard: dict, library: dict, notes: dict[str, str], teams: list[str], home_of: list[str], alerts: list[dict], scene_names: list[str]) -> str:
    uid = dashboard["uid"]
    title = dashboard["title"]
    standard = [variable["name"] for variable in dashboard["templating"]["list"]]
    panels = [resolved(panel, library) for panel in flat_panels(dashboard)]
    row_titles = [panel["title"] for panel in panels if panel.get("type") == "row"]
    note_keys = {key[len("Panel: "):]: value for key, value in notes.items() if key.startswith("Panel: ")}
    titles = {panel.get("title") for panel in panels if panel.get("type") != "row"}
    unknown = [key for key in note_keys if key not in titles]
    if unknown:
        raise SystemExit(f"docker/grafana/guides/{uid}.md has notes for panels that do not exist: {unknown}")

    description = cell(dashboard.get("description") or "")
    # Headings that repeat (a panel named like its row, or like the page) get an explicit unique anchor.
    used_ids = {heading_slug(title), "what-it-is-for", "variables", "panels", "top-of-the-dashboard"}
    lines = [
        "---",
        f"title: {title} dashboard",
        f"description: \"{meta_description(description)}\"",
        "pageClass: cdnf-wide",
        "---",
        "",
        f"# {title}",
        "",
        f"<!-- Generated by scripts/ci/generate_grafana_reference.py from the dashboard JSON and docker/grafana/guides/{uid}.md. Edit those, not this page. -->",
        "",
        description,
        "",
    ]
    runbook = next((link["url"] for link in dashboard.get("links", []) if link.get("title") == "Runbook"), "")
    parent = next((link for link in dashboard.get("links", []) if link.get("title", "").startswith("Parent:")), None)
    facts = [
        ("UID", f"`{uid}`"),
        ("Folder", f"{FOLDERS[folder][0]}"),
        ("Seen by", ", ".join(f"`{team}`" for team in teams) or "no team"),
        ("Home dashboard of", ", ".join(f"`{team}`" if team != "the organization" else team for team in home_of) if home_of else "none"),
        ("Opens with", f"the {dashboard['time']['from'].replace('now-', 'last ')} and refreshes every {dashboard.get('refresh') or 'never'}"),
        ("Links in the header", ", ".join(filter(None, [
            f"[{parent['title']}]({page_name(parent['url'].removeprefix('/d/'))}.md)" if parent else "",
            "Siblings (the other dashboards of the folder)",
            f"[Runbook](../../operations/runbooks.md{runbook.removeprefix(RUNBOOKS)})" if runbook.startswith(RUNBOOKS) else "",
        ]))),
        ("Panels", str(sum(1 for panel in panels if panel.get("type") != "row"))),
    ]
    lines += ["| | |", "| --- | --- |", *[f"| {key} | {value} |" for key, value in facts], ""]

    lines += ["## What it is for", "", notes["Purpose"], "", f"**Who reads it:** {notes['Reader']}", "", "**Questions it answers:**", "", notes["Questions"], ""]
    lines += [f'<Screenshot name="{scene_names[0]}" alt="The {title} dashboard in Grafana, top of the page, with its filters and time range." caption="The top of {title}: the filters, the time range at the right, and the first panels. Seeded development data." :width="1280" :height="800" />', ""]
    if alerts:
        lines += ["**Alerts that open this dashboard:** " + ", ".join(f"`{rule['alert']}`" for rule in sorted(alerts, key=lambda rule: rule["alert"])) + ". See the [alert reference](../alerts.md).", ""]

    lines += ["## Variables", "", "The filters at the top of the dashboard. A panel that does not use a variable ignores it, so check the **Filters** line of a panel before you trust that a filter narrowed it.", ""]
    lines += ["| Variable | Selects | Default | Several values or All | Panels that use it |", "| --- | --- | --- | --- | --- |"]
    for variable in dashboard["templating"]["list"]:
        name = variable["name"]
        query = variable.get("query")
        if isinstance(query, dict):
            query = query.get("query") or f"loki-label:{query.get('label')}"
        selects = {
            "environment": "Production, staging or development. One Grafana serves one environment, so no query uses it today.",
            "region": "Regions that report edge traffic to Prometheus.",
            "pop": "PoPs of the chosen regions that report edge traffic.",
            "edge": "Edges (by ID) of the chosen PoPs.",
            "pool": "Service pools that report cell state.",
            "domain": "Domains from the control database, by name. Queries filter on the domain ID.",
            "hostname": "Hostnames that had traffic in the last 7 days (hourly rollup).",
        }.get(name)
        if selects is None:
            if variable.get("type") == "textbox":
                selects = "Free text you type."
            elif variable.get("type") == "custom":
                selects = "One of: " + ", ".join(f"`{value}`" for value in str(variable.get("query", "")).split(","))
            else:
                selects = f"Values of the Loki label `{query[len('loki-label:'):]}`." if str(query).startswith("loki-label:") else f"Values of `{cell(query or '')}`."
        current = variable.get("current", {})
        default = ", ".join(current.get("text")) if isinstance(current.get("text"), list) else (current.get("text") or "empty")
        several = "Yes, and All" if variable.get("multi") and variable.get("includeAll") else ("Yes" if variable.get("multi") else ("All only" if variable.get("includeAll") else "No"))
        users = [panel["title"] for panel in panels if panel.get("type") != "row" and variables_used(" ".join(text for _, text in queries(panel)), [name])]
        used = "None" if not users else (f"All {len(users)} panels with a query" if len(users) == sum(1 for panel in panels if queries(panel)) else ", ".join(users))
        lines.append(f"| `{name}` ({variable.get('label') or name}) | {cell(selects)} | {cell(default or 'empty')} | {several} | {cell(used)} |")
    lines.append("")
    if notes.get("Variables"):
        lines += [notes["Variables"], ""]

    lines += ["## Panels", "", "Grouped and ordered as on the dashboard. Each entry gives what the panel shows, where its data comes from, and what an empty panel means. Open **Query** to see exactly what Grafana runs.", ""]
    heading = "###"
    band_list = bands(dashboard)
    shown_bands: set[int] = set()
    if row_titles and panels and panels[0].get("type") != "row":
        lines += ["### Top of the dashboard", ""]
        heading = "####"
    for panel in panels:
        kind = panel.get("type")
        if kind == "row":
            lines += [f"### {unique_heading(panel['title'], used_ids)}", ""]
            heading = "####"
            continue
        y = panel["gridPos"]["y"]
        for index, band in enumerate(band_list):
            if index not in shown_bands and band[0] <= y < band[1]:
                shown_bands.add(index)
                lines += [f'<Screenshot name="{scene_names[index + 1]}" alt="{title} panels in Grafana, part {index + 1} of {len(band_list)}." caption="{title}, part {index + 1} of {len(band_list)}, at the default range with seeded development data." :width="1280" :height="{band_height(band)}" />', ""]
        items = queries(panel)
        lines += [f"{heading} {unique_heading(panel['title'], used_ids, suffix='panel')}", ""]
        if panel.get("description"):
            lines += [cell(panel["description"]), ""]
        shown = "One line of text" if kind == "stat" and str(panel.get("options", {}).get("reduceOptions", {}).get("fields", "")).startswith("/^") else KINDS.get(kind, kind)
        facts = [f"- **Shows:** {shown}" + (" (a library panel shared with other dashboards)" if panel.get("_library") else "") + "."]
        if items:
            sources = sorted({source for source, _ in items})
            details = []
            for source in sources:
                texts = [text for item_source, text in items if item_source == source]
                if source == "prometheus":
                    metrics = []
                    for text in texts:
                        metrics += [metric for metric in prometheus_metrics(text) if metric not in metrics]
                    details.append(f"{SOURCES[source]}: " + ", ".join(f"`{metric}`" for metric in metrics[:8]))
                elif source == "loki":
                    selectors = sorted({selector for text in texts for selector in logql_selectors(text)})
                    details.append(f"{SOURCES[source]}: " + ", ".join(f"`{cell(selector)}`" for selector in selectors[:4]))
                else:
                    tables = []
                    for text in texts:
                        tables += [table for table in sql_tables(text) if table not in tables]
                    details.append(f"{SOURCES.get(source, source)}: " + ", ".join(f"`{table}`" for table in tables[:6]))
            facts.append("- **Data:** " + "; ".join(details) + ".")
            facts.append(f"- **Unit:** {unit_text(panel)}.")
            facts.append(f"- **Window:** {window(panel, items)}.")
            followed = variables_used(" ".join(text for _, text in items), [name for name in standard if name != "environment"])
            facts.append("- **Filters:** " + (", ".join(f"`{name}`" for name in followed) if followed else "none (fleet-wide)") + ".")
            empty = empty_text(panel)
            if empty:
                facts.append(f"- **When empty:** {empty}")
            colors = thresholds(panel, bool(alerts))
            if colors:
                facts.append(f"- **Colors:** {colors}. The colors are a reading aid; an alert, not the color, decides whether someone is paged.")
        lines += facts + [""]
        for note in explain_measures(items):
            lines += [note, ""]
        if panel["title"] in note_keys:
            lines += [note_keys[panel["title"]], ""]
        if items:
            lines += ["::: details Query", ""]
            for source, text in items:
                lines += [f"```{code_language(source)}", text.strip(), "```", ""]
            lines += [":::", ""]
        elif kind == "text":
            content = panel.get("options", {}).get("content", "")
            if content:
                lines += ["::: details Panel text", "", "```markdown", content.strip(), "```", "", ":::", ""]

    lines += ["## Zero, missing series, and No data", "", notes["Empty panels"], ""]
    lines += ["## Investigate with this dashboard", "", notes["Investigate"], ""]
    for key, value in notes.items():
        if key in {"Purpose", "Reader", "Questions", "Empty panels", "Investigate", "Variables"} or key.startswith("Panel: "):
            continue
        lines += [f"## {key}", "", value, ""]
    return "\n".join(lines).rstrip() + "\n"


INDEX_HEADER = """---
title: Grafana dashboards reference
description: Every provisioned Grafana dashboard with its UID, folder, teams, refresh, and a reference page for each dashboard and panel. Generated from the dashboard files.
---

# Grafana dashboards reference

<!-- Generated by scripts/ci/generate_grafana_reference.py. Do not edit by hand. -->

CDNFoundry provisions every dashboard below into Grafana. Each has its own page
with its purpose, its variables, every panel in Grafana's order (data source,
unit, window, filters, what an empty panel means, and the query), and a worked
investigation. The pages are generated from the dashboard files and the written
guides next to them, so they match what Grafana shows.

New to Grafana in CDNFoundry? Start with [Using Grafana](../handbook/grafana.md).
To set Grafana up, read the [Grafana operations guide](../operations/grafana.md).
"""


def render_index(entries: list[tuple[str, dict, list[str], int]]) -> str:
    lines = [INDEX_HEADER, f"There are {len(entries)} dashboards with {sum(count for *_, count in entries)} panels.", ""]
    by_folder: dict[str, list] = {}
    for folder, dashboard, teams, count in entries:
        by_folder.setdefault(folder, []).append((dashboard, teams, count))
    for folder, items in by_folder.items():
        label = FOLDERS[folder][0]
        lines += [f"## {label}", "", f"Seen by {', '.join(f'`{team}`' for team in items[0][1])}.", ""]
        lines += ["| Dashboard | What it answers | UID | Panels | Refresh |", "| --- | --- | --- | --- | --- |"]
        for dashboard, _, count in items:
            lines.append(f"| [{dashboard['title']}](grafana/{page_name(dashboard['uid'])}.md) | {cell(dashboard.get('description') or '')} | `{dashboard['uid']}` | {count} | {dashboard.get('refresh') or 'never'} |")
        lines.append("")
    return "\n".join(lines).rstrip() + "\n"


def render_all() -> dict[pathlib.Path, str]:
    library = library_panels()
    access = team_access()
    home = homes()
    alert_map = alerts_by_dashboard()
    outputs: dict[pathlib.Path, str] = {}
    entries = []
    scenes = []
    for folder, dashboard in dashboards():
        uid = dashboard["uid"]
        name = page_name(uid)
        teams = access.get(FOLDERS[folder][1], [])
        band_list = bands(dashboard)
        scene_names = [f"grafana-{name}"] + [f"grafana-{name}-{index}" for index in range(1, len(band_list) + 1)]
        outputs[PAGES / f"{name}.md"] = render_page(folder, dashboard, library, guide(uid), teams, home.get(uid, []), alert_map.get(uid, []), scene_names)
        count = sum(1 for panel in flat_panels(dashboard) if panel.get("type") != "row")
        entries.append((folder, dashboard, teams, count))
        scenes.append({"uid": uid, "overview": scene_names[0], "bands": [{"name": scene_names[index + 1], "top": band[0], "height": band_height(band), "anchor": band_anchor(dashboard, band), "panels": panel_ids_in(dashboard, band)} for index, band in enumerate(band_list)]})
    outputs[INDEX] = render_index(entries)
    outputs[SCENES] = json.dumps(scenes, indent=2) + "\n"
    stray = {path for path in PAGES.glob("*.md")} - set(outputs)
    for path in stray:
        outputs[path] = ""
    return outputs


def main() -> int:
    outputs = render_all()
    if "--check" in sys.argv:
        stale = [path for path, content in outputs.items() if (content == "" and path.exists()) or (content and (not path.is_file() or path.read_text(encoding="utf-8") != content))]
        if stale:
            for path in stale:
                print(f"{path.relative_to(ROOT)} is out of date; run scripts/ci/generate_grafana_reference.py")
            return 1
        print(f"grafana_reference=passed dashboards={len([path for path in outputs if path.parent == PAGES])}")
        return 0
    PAGES.mkdir(parents=True, exist_ok=True)
    for path, content in outputs.items():
        if content == "":
            path.unlink(missing_ok=True)
        else:
            path.write_text(content, encoding="utf-8")
    return 0


if __name__ == "__main__":
    sys.exit(main())
