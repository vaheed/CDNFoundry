#!/usr/bin/env python3
"""Measure accounting counter candidates before enabling a durable serving path.

Runs the existing isolated real-cell and authoritative DNS benchmarks in alternating
baseline/counter order. Full child output stays in the evidence directory. This
qualifies counter cost and bounded edge allocation, not delivery or completeness.
"""

from __future__ import annotations

import argparse
import json
import pathlib
import statistics
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]


def measure(command: list[str], log: pathlib.Path, metric: str) -> dict:
    with log.open("x") as output:
        result = subprocess.run(command, cwd=ROOT, stdout=output, stderr=subprocess.STDOUT, timeout=900, check=False)
    if result.returncode:
        raise RuntimeError(f"counter experiment exited {result.returncode}; diagnostics: {log}")
    rows = []
    for line in log.read_text().splitlines():
        if not line.startswith("{"):
            continue
        row = json.loads(line)
        if metric in row and row.get("label") != "warmup":
            rows.append(row)
    if len(rows) != 1:
        raise RuntimeError(f"expected one measured result in {log}, got {len(rows)}")
    row = rows[0]
    if row.get("errors", 0) or row.get("lost", 0) or row.get("loss_percent", 0):
        raise RuntimeError(f"counter cost run lost requests or queries; diagnostics: {log}")
    return row


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--edge-image", required=True)
    parser.add_argument("--output", type=pathlib.Path, required=True, help="new private evidence directory")
    parser.add_argument("--duration", type=int, default=20)
    parser.add_argument("--repeats", type=int, default=3)
    parser.add_argument("--domains", type=int, default=100)
    parser.add_argument("--dns-qps", type=int, default=10000)
    args = parser.parse_args()
    if not (5 <= args.duration <= 120 and 2 <= args.repeats <= 10 and 1 <= args.domains <= 10000 and 1000 <= args.dns_qps <= 40000):
        parser.error("duration 5..120, repeats 2..10, domains 1..10000 and DNS QPS 1000..40000 are required")
    args.output.mkdir(mode=0o700, parents=True, exist_ok=False)
    image = subprocess.run(["docker", "image", "inspect", "--format={{.Id}}", args.edge_image],
                           text=True, capture_output=True, check=True).stdout.strip()
    summary = {"edge_image": image, "runs": [], "comparisons": [], "qualification": "counter cost only; operational usage"}
    for kind, workers in [("edge", 1), ("edge", 4), ("dns", 0)]:
        metric = "cell_cpu_us_per_request" if kind == "edge" else "dnsdist_cpu_us_per_query"
        groups: dict[bool, list[float]] = {False: [], True: []}
        for repeat in range(args.repeats):
            for enabled in ([False, True] if repeat % 2 == 0 else [True, False]):
                label = f"{kind}-{workers}-{repeat}-{'counter' if enabled else 'baseline'}"
                command = [sys.executable, f"tests/e2e/{'edge_cell' if kind == 'edge' else 'dns'}_benchmark.py",
                           "--label", label, "--duration", str(args.duration)]
                if kind == "edge":
                    command += ["--image", image, "--cpus", "4", "--workers", str(workers), "--hostnames", str(args.domains),
                                "--warmup", "3", "--mmdb-volume", ""]
                else:
                    command += ["--rates", str(args.dns_qps), "--zones", str(args.domains), "--lift-source-limit", "--mmdb-volume", ""]
                if enabled:
                    command.append("--accounting-counters")
                row = measure(command, args.output / f"{label}.log", metric)
                groups[enabled].append(row[metric])
                summary["runs"].append(row)
                print(json.dumps({"run": label, metric: row[metric]}), flush=True)
        baseline, counter = statistics.median(groups[False]), statistics.median(groups[True])
        summary["comparisons"].append({"kind": kind, "workers": workers, "baseline": baseline, "counter": counter,
                                        "cpu_change_percent": round(100 * (counter / baseline - 1), 3),
                                        "metric": metric, "baseline_samples": groups[False], "counter_samples": groups[True]})
        # Persist completed comparisons even if a later experiment fails.
        (args.output / "summary.json").write_text(json.dumps(summary, indent=2) + "\n")
    print(json.dumps({"accounting_counter_cost": "measured", "comparisons": summary["comparisons"], "evidence": str(args.output)}))


if __name__ == "__main__":
    main()
