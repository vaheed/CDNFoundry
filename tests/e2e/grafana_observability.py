#!/usr/bin/env python3
"""Qualify Grafana through its HTTP API: health, data sources, provisioning, access, and every panel query.

Every target is run against its real data source. A second pass uses the seeded
region, PoP and domain on panels with those variables. GRAFANA_EXPECT_DATA=1
requires nonempty results for the unfiltered queries on a seeded stack.
"""

from __future__ import annotations

import argparse
import base64
import concurrent.futures
import json
import os
import pathlib
import re
import sys
import time
import urllib.error
import urllib.request
from dataclasses import dataclass

ROOT = pathlib.Path(__file__).resolve().parents[2]
GRAFANA = ROOT / "docker" / "grafana"
BASE = os.environ.get("GRAFANA_URL", "http://127.0.0.1:3000")
AUTH = "Basic " + base64.b64encode(f"{os.environ.get('GRAFANA_ADMIN_USER', 'admin')}:{os.environ.get('GRAFANA_ADMIN_PASSWORD', 'cdnf-grafana-dev-only')}".encode()).decode()
EXPECT_DATA = os.environ.get("GRAFANA_EXPECT_DATA") == "1"
RANGES = {"15m": 900, "6h": 21600, "7d": 604800, "30d": 2592000}
SEEDED_FILTERS = {"region": "eu", "pop": "seed-fra", "domain": "9001"}
CONDITIONAL_ALL = re.compile(r"\$__conditionalAll\(([^()]*(?:\([^()]*\)[^()]*)*?),\s*\$(\w+)\)")
VARIABLE = re.compile(r"\$\{(\w+)(?::(\w+))?\}|\$(?!_)([a-zA-Z]\w*)")
sys.path.insert(0, str(GRAFANA))
ACCESS = json.loads((GRAFANA / "access.json").read_text())


def call(method: str, path: str, body: dict | None = None, *, authenticated: bool = True) -> dict | list:
    request = urllib.request.Request(BASE + path, method=method, data=None if body is None else json.dumps(body).encode(), headers={"Content-Type": "application/json", **({"Authorization": AUTH} if authenticated else {})})
    try:
        with urllib.request.urlopen(request, timeout=90) as response:
            return json.loads(response.read() or b"null")
    except urllib.error.HTTPError as error:
        body = error.read().decode()
        if path == "/api/ds/query":
            try:
                messages = [row["error"] for row in json.loads(body).get("results", {}).values() if row.get("error")]
            except json.JSONDecodeError:
                messages = []
            if messages:
                body = "; ".join(messages)
        detail = body if len(body) <= 400 else f"{body[:150]} ... {body[-240:]}"
        raise AssertionError(f"{method} {path} -> {error.code}: {detail}") from error


def wait_healthy() -> None:
    deadline = time.monotonic() + 180
    error = "not attempted"
    while time.monotonic() < deadline:
        try:
            if call("GET", "/api/health", authenticated=False).get("database") == "ok":
                return
        except (AssertionError, OSError, json.JSONDecodeError) as exception:
            error = str(exception)
        time.sleep(2)
    raise AssertionError(f"Grafana did not become healthy within 180 seconds: {error}")


def interpolate(text: str, kind: str, filtered: bool = False) -> str:
    selected = SEEDED_FILTERS if filtered else {}
    text = CONDITIONAL_ALL.sub(lambda match: match[1] if match[2] in selected else "1=1", text)
    text = re.sub(r"\b\w+ IN \(\$\{(\w+):csv\}\)", lambda match: match[0] if match[1] in selected else "1=1", text)
    wildcard = ".+" if kind == "loki" else ".*"
    defaults = dict.fromkeys(("environment", "region", "pop", "edge", "pool", "domain", "hostname", "alertname", "service", "level", "host", "slo"), wildcard)
    defaults.update(dict.fromkeys(("cell", "operation_id", "task_id", "revision", "event_type", "free_text"), ""))
    defaults.update(rule_id="942100" if EXPECT_DATA else "0", request_id="cdnf-seed-request-0001" if EXPECT_DATA else "none")
    if kind == "loki":
        # These variables are text boxes in Logs Explorer. Their queries already
        # include wildcards around the input and the empty default matches all.
        defaults.update(domain="", edge="", request_id="")

    def replace(match: re.Match) -> str:
        name = match[1] or match[3]
        value = selected.get(name, defaults.get(name))
        if value is None:
            raise ValueError(f"No dashboard fixture value for {name}")
        if match[2] == "singlequote":
            return f"'{value}'"
        return value

    return VARIABLE.sub(replace, text)


def dashboards() -> list[dict]:
    return [json.loads(path.read_text()) for path in sorted((GRAFANA / "dashboards").rglob("*.json"))]


@dataclass(frozen=True)
class PanelQuery:
    dashboard: str
    panel: str
    target: dict
    range_name: str
    seconds: int
    filtered: bool = False

    @property
    def name(self) -> str:
        return f"{self.dashboard}/{self.panel}/{self.target['refId']}"


def rows(result: dict) -> int:
    count = 0
    for frame in result.get("frames", []):
        values = frame.get("data", {}).get("values", [])
        count += len(values[0]) if values else 0
    return count


def run_target(item: PanelQuery) -> dict:
    kind = item.target["datasource"]["uid"]
    # Grafana picks the interval from the range and the number of points the panel can draw, so a seven day range steps in ten minutes, not one.
    query = {**item.target, "intervalMs": max(60000, item.seconds), "maxDataPoints": 1000}
    for key in ("rawSql", "expr"):
        if key in query:
            query[key] = interpolate(query[key], kind, item.filtered)
    now = int(time.time() * 1000)
    started = time.perf_counter()
    error = ""
    row_count = 0
    try:
        response = call("POST", "/api/ds/query", {"queries": [query], "from": str(now - item.seconds * 1000), "to": str(now)})
        result = response.get("results", {}).get(query["refId"])
        if result is None:
            error = "missing result"
        else:
            row_count = rows(result)
            error = result.get("error", "")
            if not error and EXPECT_DATA and not item.filtered and row_count == 0 and kind != "loki":
                error = "no data"
    except (AssertionError, OSError) as exception:
        error = str(exception)[:420]
    return {
        "dashboard": item.dashboard, "query": item.name, "datasource": kind,
        "range": item.range_name, "filtered": item.filtered, "rows_returned": row_count,
        "elapsed_ms": round((time.perf_counter() - started) * 1000, 2), "error": error,
    }


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--evidence", type=pathlib.Path, help="new file for the provisioned inventory and query measurements")
    args = parser.parse_args()
    wait_healthy()
    clickhouse = call("GET", "/api/datasources/uid/clickhouse").get("jsonData", {})
    assert clickhouse.get("dialTimeout") == "5" and clickhouse.get("queryTimeout") == "30", clickhouse
    for uid in ("prometheus", "clickhouse", "control-db", "loki", "alertmanager"):
        body = call("GET", f"/api/datasources/uid/{uid}/health") if uid != "alertmanager" else {"status": "OK"}
        assert body.get("status") in ("OK", "Success"), f"datasource {uid} unhealthy: {body}"

    expected = {dashboard["uid"] for dashboard in dashboards()}
    deadline = time.monotonic() + 150
    while True:
        provisioned = {row["uid"] for row in call("GET", "/api/search?type=dash-db")}
        if (expected <= provisioned and not {"cdnf-system-command-center", "cdnf-domain-command-center"} & provisioned) or time.monotonic() > deadline:
            break
        time.sleep(5)
    missing = expected - provisioned
    assert not missing, f"dashboards that did not provision (a missing library panel or a bad query model): {sorted(missing)}"
    assert not {"cdnf-system-command-center", "cdnf-domain-command-center"} & provisioned, "the retired dashboards are still provisioned"

    folders = {folder["uid"]: folder["title"] for folder in call("GET", "/api/folders")}
    for uid in {uid for team in ACCESS["teams"].values() for uid in team["folders"]}:
        assert uid in folders, f"folder {uid} missing"
    teams = {team["name"] for team in call("GET", "/api/teams/search")["teams"]}
    assert set(ACCESS["teams"]) <= teams, f"teams missing: {set(ACCESS['teams']) - teams}"
    assert {"NOC wall", "SOC wall"} <= {playlist["name"] for playlist in call("GET", "/api/playlists")}

    checks: list[PanelQuery] = []
    inventory = {}
    libraries = {}
    for uid in sorted(expected):
        provisioned = call("GET", f"/api/dashboards/uid/{uid}")
        dashboard = provisioned["dashboard"]
        inventory[uid] = {"folder_uid": provisioned["meta"].get("folderUid"), "dashboard": dashboard}
        ranges = {name: seconds for name, seconds in RANGES.items() if EXPECT_DATA or name in ("6h", "7d")}
        default = re.fullmatch(r"now-(\d+)([mhd])", dashboard["time"]["from"])
        assert default and dashboard["time"]["to"] == "now", f"Unsupported default range for {uid}"
        default_name = "".join(default.groups())
        ranges[default_name] = int(default[1]) * {"m": 60, "h": 3600, "d": 86400}[default[2]]
        for panel in dashboard["panels"]:
            if panel["type"] == "row":
                continue
            model = panel
            if "libraryPanel" in panel:
                library_uid = panel["libraryPanel"]["uid"]
                if library_uid not in libraries:
                    libraries[library_uid] = call("GET", f"/api/library-elements/{library_uid}")["result"]["model"]
                model = libraries[library_uid]
            for target in model.get("targets", []):
                kind = target["datasource"]["uid"]
                for range_name, seconds in ranges.items():
                    checks.append(PanelQuery(uid, model["title"], target, range_name, seconds))
                if any(interpolate(target[key], kind) != interpolate(target[key], kind, filtered=True)
                       for key in ("expr", "rawSql") if key in target):
                    checks.append(PanelQuery(uid, model["title"], target, default_name, ranges[default_name], filtered=True))
    # An operator opens one log dashboard at a time. Avoid submitting all of
    # the seven-day searches concurrently with the other dashboards.
    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as executor:
        results = list(executor.map(run_target, (check for check in checks if check.target["datasource"]["uid"] != "loki")))
    results.extend(run_target(check) for check in checks if check.target["datasource"]["uid"] == "loki")
    if args.evidence:
        descriptor = os.open(args.evidence, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, "w", encoding="utf-8") as output:
            json.dump({"folders": folders, "dashboard_access_policy": ACCESS, "dashboards": inventory,
                       "library_panels": libraries, "selected_variables": SEEDED_FILTERS, "queries": results}, output, indent=2)
            output.write("\n")
    failures = {(row["query"], row["range"], row["filtered"], row["error"]) for row in results if row["error"]}
    if failures:
        for title, range_name, filtered, error in sorted(failures)[:60]:
            print(f"FAIL {title} ({range_name}, filtered={filtered}): {error}", file=sys.stderr)
        raise AssertionError(f"{len(failures)} panel query failures across {len(checks)} checks")
    print(f"Grafana provisioning, access, and {len(checks)} panel queries are healthy")


if __name__ == "__main__":
    main()
