#!/usr/bin/env python3
"""The benchmark gate: measure a baseline commit and the working tree on this host, interleaved, and fail on a regression.

    python3 tests/benchmarks/bench_check.py                       # baseline: origin/dev, five runs per side and case
    python3 tests/benchmarks/bench_check.py --baseline HEAD~3 --runs 7 --case hit
    python3 tests/benchmarks/bench_check.py --self-test           # the gate arithmetic on synthetic runs, no Docker

Both sides build the edge-runtime image from their own source (the baseline from a temporary git worktree) and run the
same cell benchmark (tests/e2e/edge_cell_benchmark.py) in turn: baseline, candidate, baseline, candidate, ... so a slow
minute on the host hits both. Per case and metric the gate compares medians and fails only when the candidate is worse by
more than the larger of 10 % and twice the baseline's spread (benchlib.gate). The raw result goes to storage/benchmarks/
(outside git); --update-baseline also writes the sanitized candidate result to tests/benchmarks/baselines/.

Run it on the benchmark host named in docs/development/testing.md, never on a shared CI runner.
"""
from __future__ import annotations

import argparse
import json
import pathlib
import random
import subprocess
import sys
import tempfile
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import benchlib  # noqa: E402

ROOT = benchlib.ROOT
HARNESS = "edge_cell"
HARNESS_VERSION = 1
BASELINE_IMAGE = "cdnfoundry/edge-runtime:bench-baseline"
CANDIDATE_IMAGE = "cdnfoundry/edge-runtime:bench-candidate"
DEFAULT_RUNS = 7
# Each case is one row of the audit's cell table. Metrics: CPU per request (lower is better) and requests per second.
CASES = {
    "hit": ["--waf", "off", "--cpus", "1", "--connections", "32", "--pin"],
    "miss": ["--waf", "off", "--cpus", "1", "--connections", "16", "--no-cache", "--pin"],
    "hit-rules": ["--waf", "off", "--cpus", "1", "--connections", "32", "--request-rules", "50", "--security-rules", "50", "--pin"],
    "hit-waf": ["--waf", "balanced", "--cpus", "1", "--connections", "32", "--pin"],
}
METRICS = {"cell_cpu_us_per_request": True, "rps": False}  # name -> lower is better


def build(image: str, source: pathlib.Path) -> None:
    subprocess.run(["docker", "build", "-q", "-f", "docker/openresty/Dockerfile", "-t", image, "."], cwd=source, check=True,
                   capture_output=True)


def build_baseline(reference: str) -> None:
    with tempfile.TemporaryDirectory(prefix="cdnf-bench-baseline-") as directory:
        worktree = pathlib.Path(directory) / "tree"
        subprocess.run(["git", "-C", str(ROOT), "worktree", "add", "--detach", str(worktree), reference], check=True, capture_output=True)
        try:
            build(BASELINE_IMAGE, worktree)
        finally:
            subprocess.run(["git", "-C", str(ROOT), "worktree", "remove", "--force", str(worktree)], check=False, capture_output=True)


def measure(image: str, arguments: list[str], duration: int) -> dict:
    command = [sys.executable, str(ROOT / "tests/e2e/edge_cell_benchmark.py"), "--image", image, "--duration", str(duration), *arguments]
    output = subprocess.run(command, check=True, capture_output=True, text=True, timeout=duration + 600).stdout
    line = [item for item in output.splitlines() if item.startswith("{")][-1]
    data = json.loads(line)
    if data["errors"] or data["status_errors"]:
        raise RuntimeError(f"the benchmark had errors: {data['errors']} errors, {data['status_errors']} bad statuses")
    return {name: data[name] for name in METRICS}


def self_test() -> int:
    """Ten gate runs of an unchanged series pass; a candidate with 15 % more CPU per request fails."""
    generator = random.Random(20261210)

    def series(centre: float) -> list[float]:
        return [centre * (1 + generator.gauss(0, 0.015)) for _ in range(benchlib.MINIMUM_RUNS)]

    unchanged = [benchlib.gate(series(400.0), series(400.0))["passed"] for _ in range(10)]
    regressed = benchlib.gate(series(400.0), series(460.0))["passed"]
    print(json.dumps({"unchanged_passed": sum(unchanged), "regressed_15_percent_passed": regressed}))
    return 0 if all(unchanged) and not regressed else 1


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--baseline", default="origin/dev", help="git reference of the baseline (default origin/dev)")
    parser.add_argument("--runs", type=int, default=DEFAULT_RUNS, help="runs of each side per case (default %(default)s)")
    parser.add_argument("--duration", type=int, default=20)
    parser.add_argument("--case", action="append", choices=sorted(CASES), help="run only these cases (default hit and miss)")
    parser.add_argument("--skip-build", action="store_true", help="reuse the two images already built")
    parser.add_argument("--update-baseline", action="store_true", help="write the sanitized candidate result to tests/benchmarks/baselines")
    parser.add_argument("--self-test", action="store_true")
    args = parser.parse_args()
    if args.self_test:
        return self_test()
    if args.runs < benchlib.MINIMUM_RUNS:
        parser.error(f"--runs must be at least {benchlib.MINIMUM_RUNS}")
    cases = args.case or ["hit", "miss"]
    if not args.skip_build:
        build_baseline(args.baseline)
        build(CANDIDATE_IMAGE, ROOT)
    report: dict[str, dict] = {}
    candidate_runs: dict[str, list[dict]] = {}
    failed = False
    for case in cases:
        baseline_runs: list[dict] = []
        candidate_runs[case] = []
        for _ in range(args.runs):
            baseline_runs.append(measure(BASELINE_IMAGE, CASES[case], args.duration))
            candidate_runs[case].append(measure(CANDIDATE_IMAGE, CASES[case], args.duration))
        report[case] = {}
        for metric, lower_is_better in METRICS.items():
            verdict = benchlib.gate([run[metric] for run in baseline_runs], [run[metric] for run in candidate_runs[case]], lower_is_better)
            report[case][metric] = verdict
            failed = failed or not verdict["passed"]
            print(json.dumps({"case": case, "metric": metric, **verdict}, sort_keys=True), flush=True)
        raw = benchlib.result(HARNESS, HARNESS_VERSION, {"case": case, "arguments": CASES[case], "duration_s": args.duration},
                              candidate_runs[case], image=CANDIDATE_IMAGE)
        raw["baseline"] = {"reference": args.baseline, "runs": baseline_runs, "verdicts": report[case]}
        stamp = time.strftime("%Y%m%dT%H%M%S")
        path = benchlib.write_raw(raw, f"{HARNESS}-{case}-{stamp}")
        print(f"raw result: {path.relative_to(ROOT)}", file=sys.stderr)
        if args.update_baseline:
            benchlib.BASELINE_DIRECTORY.mkdir(parents=True, exist_ok=True)
            clean = benchlib.sanitize({key: value for key, value in raw.items() if key != "baseline"})
            (benchlib.BASELINE_DIRECTORY / f"{HARNESS}-{case}.json").write_text(json.dumps(clean, indent=2, sort_keys=True) + "\n")
    print(json.dumps({"bench_check": "failed" if failed else "passed", "cases": cases, "runs": args.runs}))
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
