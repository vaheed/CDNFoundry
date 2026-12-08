#!/usr/bin/env python3
"""A quiet PoP keeps its Prometheus series.

Runs the real Vector with the exporter settings of docker/vector/vector.yaml, sends five events, then goes quiet while a real
Prometheus scrapes it. Every scrape must add a sample, so a rate reads zero instead of disappearing. It creates its own
containers and network and removes them; it touches no running stack.
"""

import json
import pathlib
import re
import subprocess
import tempfile
import time
import urllib.parse
import uuid

import yaml

ROOT = pathlib.Path(__file__).resolve().parents[2]
SERIES = "cdnf_edge_request_duration_seconds_count"


def docker(*args: str) -> str:
    return subprocess.run(["docker", *args], check=True, capture_output=True, text=True, timeout=300).stdout


def image(service: str) -> str:
    return yaml.safe_load((ROOT / "compose.prod.yml").read_text())["services"][service]["image"]


def main() -> None:
    sink = yaml.safe_load((ROOT / "docker/vector/vector.yaml").read_text())["sinks"]["prometheus"]
    name = f"cdnf-idle-metrics-{uuid.uuid4().hex[:8]}"
    vector, prometheus = f"{name}-vector", f"{name}-prometheus"
    config = {
        "sources": {"burst": {"type": "demo_logs", "format": "shuffle", "lines": ["x"], "count": 5, "interval": 1}, "internal": {"type": "internal_metrics"}},
        "transforms": {
            "events": {"type": "remap", "inputs": ["burst"], "source": ".request_seconds = 0.2"},
            "metrics": {"type": "log_to_metric", "inputs": ["events"], "metrics": [{"type": "histogram", "field": "request_seconds", "name": SERIES.removesuffix("_count")}]},
        },
        # internal_metrics keeps Vector running after the five events.
        "sinks": {"prometheus": {**sink, "inputs": ["metrics"]}, "idle": {"type": "blackhole", "inputs": ["internal"]}},
    }
    scrape = {"global": {"scrape_interval": "2s"}, "scrape_configs": [{"job_name": "vector", "static_configs": [{"targets": [f"{vector}:9598"]}]}]}
    with tempfile.TemporaryDirectory() as directory:
        root = pathlib.Path(directory)
        root.chmod(0o755)
        for filename, document in (("vector.yaml", config), ("prometheus.yml", scrape)):
            (root / filename).write_text(yaml.safe_dump(document))
            (root / filename).chmod(0o644)
        try:
            docker("network", "create", name)
            docker("run", "-d", "--name", prometheus, "--network", name, "-v", f"{root}/prometheus.yml:/etc/prometheus/prometheus.yml:ro", image("prometheus"))
            docker("run", "-d", "--name", vector, "--network", name, "-v", f"{root}/vector.yaml:/etc/vector/vector.yaml:ro", image("vector"), "--config", "/etc/vector/vector.yaml")

            def query(expression: str) -> list:
                url = "http://localhost:9090/api/v1/query?query=" + urllib.parse.quote(expression)
                return json.loads(docker("exec", prometheus, "wget", "-qO-", url))["data"]["result"]

            deadline = time.monotonic() + 60
            while not (found := query(SERIES)) or found[0]["value"][1] != "5":
                assert time.monotonic() < deadline, f"the five events never reached Prometheus: {found}"
                time.sleep(1)
            time.sleep(20)
            exposed = docker("exec", prometheus, "wget", "-qO-", f"http://{vector}:9598/metrics")
            line = next(line for line in exposed.splitlines() if line.startswith(SERIES))
            assert re.fullmatch(rf"{SERIES}(\{{[^}}]*\}})? 5", line), f"the sample carries its own time: {line}"
            samples = query(f"count_over_time({SERIES}[12s])")
            assert samples and int(samples[0]["value"][1]) >= 4, f"a quiet series stopped gaining samples: {samples}"
            rate = query(f"rate({SERIES}[12s])")
            assert rate and float(rate[0]["value"][1]) == 0, f"a quiet series must read zero, not disappear: {rate}"
        finally:
            for container in (vector, prometheus):
                subprocess.run(["docker", "rm", "-f", container], capture_output=True)
            subprocess.run(["docker", "network", "rm", name], capture_output=True)
    print("e2e vector idle metrics qualification passed")


if __name__ == "__main__":
    main()
