"""Shared result format, sanitizer and regression gate for the CDNFoundry benchmark harnesses.

Every harness reports the same document: the harness name and version, the commit, the image digest, the host profile
(CPU model, cores, kernel, Docker version), the parameters, and every run's value of every metric. Raw results stay
outside git (under storage/benchmarks/). Only sanitized results go into tests/benchmarks/baselines/.

The gate compares a baseline and a candidate measured on the same host, interleaved, with at least five runs each. It
fails only when the candidate's median is worse than the baseline's by more than the larger of 10 % and twice the
baseline's own spread, so ordinary run-to-run noise never fails a change. The spread is the interquartile range, so
one disturbed run cannot widen the threshold until a real regression passes.
"""
from __future__ import annotations

import ipaddress
import json
import os
import pathlib
import platform
import re
import statistics
import subprocess
from typing import Any, Iterable

SCHEMA_VERSION = 1
ROOT = pathlib.Path(__file__).resolve().parents[2]
RAW_DIRECTORY = ROOT / "storage" / "benchmarks"
BASELINE_DIRECTORY = ROOT / "tests" / "benchmarks" / "baselines"
MINIMUM_RUNS = 5
MINIMUM_THRESHOLD = 0.10

# Names that are safe in a committed result: reserved test and documentation names.
SAFE_SUFFIXES = (".test", ".example", ".invalid", ".localhost", "example.com", "example.net", "example.org")
HOSTNAME = re.compile(r"(?<![/\w.-])(?=[a-z0-9-]{1,63}\.)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\b", re.IGNORECASE)
IPV4 = re.compile(r"\b(?:\d{1,3}\.){3}\d{1,3}\b")
IPV6 = re.compile(r"(?<![\w:.])[0-9a-f]*:[0-9a-f:]*:[0-9a-f:.]*(?![\w:])", re.IGNORECASE)  # checked with ipaddress before use
ABSOLUTE_PATH = re.compile(r"(?<![\w.])/(?:root|home|tmp|var|srv|opt|mnt|Users)/[^\s\"']*")
# Values in a result that are not addresses even though they look like one: versions such as 6.8.0 and image digests.
VERSION_KEYS = {"kernel", "docker", "version", "harness_version", "edge_image_id", "image", "commit", "cpu_model"}


def _run(*command: str) -> str:
    try:
        return subprocess.run(command, check=True, capture_output=True, text=True, timeout=30).stdout.strip()
    except (OSError, subprocess.SubprocessError):
        return ""


def cpu_model() -> str:
    try:
        for line in pathlib.Path("/proc/cpuinfo").read_text().splitlines():
            if line.startswith("model name"):
                return line.split(":", 1)[1].strip()
    except OSError:
        pass
    return platform.processor() or "unknown"


def environment(image: str = "") -> dict[str, Any]:
    """The host profile a result was measured on. It names hardware and software versions, never the host."""
    digest = _run("docker", "image", "inspect", "--format", "{{.Id}}", image) if image else ""
    return {
        "commit": _run("git", "-C", str(ROOT), "rev-parse", "HEAD"),
        "image_digest": digest,
        "cpu_model": cpu_model(),
        "logical_cpus": os.cpu_count() or 0,
        "kernel": platform.release(),
        "docker": _run("docker", "version", "--format", "{{.Server.Version}}"),
    }


def result(harness: str, version: int, parameters: dict[str, Any], runs: list[dict[str, float]], image: str = "",
           environment_values: dict[str, Any] | None = None) -> dict[str, Any]:
    """One harness result in the shared format. `runs` holds one mapping of metric name to value per run."""
    if not runs:
        raise ValueError("a result needs at least one run")
    metrics = sorted({name for run in runs for name in run})
    return {
        "schema_version": SCHEMA_VERSION,
        "harness": harness,
        "harness_version": version,
        "environment": environment_values if environment_values is not None else environment(image),
        "parameters": parameters,
        "runs": [{name: run.get(name) for name in metrics} for run in runs],
    }


def validate(document: dict[str, Any]) -> list[str]:
    """Problems with a result's shape; an empty list means it is valid."""
    problems = []
    if document.get("schema_version") != SCHEMA_VERSION:
        problems.append("schema_version must be %d" % SCHEMA_VERSION)
    for key, kind in (("harness", str), ("harness_version", int), ("environment", dict), ("parameters", dict), ("runs", list)):
        if not isinstance(document.get(key), kind):
            problems.append(f"{key} is missing or not a {kind.__name__}")
    for name in ("commit", "cpu_model", "logical_cpus", "kernel", "docker"):
        if isinstance(document.get("environment"), dict) and name not in document["environment"]:
            problems.append(f"environment.{name} is missing")
    runs = document.get("runs")
    if isinstance(runs, list):
        if not runs:
            problems.append("runs is empty")
        for index, run in enumerate(runs):
            if not isinstance(run, dict) or not all(isinstance(value, (int, float)) or value is None for value in run.values()):
                problems.append(f"run {index} is not a mapping of metric to number")
    return problems


def _safe_hostname(name: str) -> bool:
    lowered = name.lower().rstrip(".")
    return lowered.endswith(SAFE_SUFFIXES) or lowered in {"localhost"}


def _scrub(text: str) -> str:
    text = ABSOLUTE_PATH.sub("<path>", text)
    for match in set(IPV4.findall(text)):
        try:
            ipaddress.ip_address(match)
        except ValueError:
            continue
        text = text.replace(match, "<address>")
    for match in set(m.group(0) for m in IPV6.finditer(text)):
        try:
            ipaddress.ip_address(match)
        except ValueError:
            continue
        text = text.replace(match, "<address>")
    return HOSTNAME.sub(lambda m: m.group(0) if _safe_hostname(m.group(0)) else "<host>", text)


def sanitize(value: Any, key: str = "") -> Any:
    """A copy with addresses, host names and local paths replaced. Version strings and digests are kept as they are."""
    if isinstance(value, dict):
        return {name: sanitize(item, name) for name, item in value.items()}
    if isinstance(value, list):
        return [sanitize(item, key) for item in value]
    if isinstance(value, str) and key not in VERSION_KEYS:
        return _scrub(value)
    return value


def leaks(value: Any, key: str = "", where: str = "") -> list[str]:
    """Where a result still names an address, a host or a local path. Values are never echoed."""
    found: list[str] = []
    if isinstance(value, dict):
        for name, item in value.items():
            found += leaks(item, name, f"{where}.{name}" if where else name)
    elif isinstance(value, list):
        for index, item in enumerate(value):
            found += leaks(item, key, f"{where}[{index}]")
    elif isinstance(value, str) and key not in VERSION_KEYS and _scrub(value) != value:
        found.append(where or "<root>")
    return found


def median(values: Iterable[float]) -> float:
    return statistics.median(list(values))


def spread(values: list[float]) -> float:
    """Run-to-run spread as a share of the median: the interquartile range (the middle half of the runs) / median."""
    middle = median(values)
    if not middle or len(values) < 2:
        return 0.0
    quartiles = statistics.quantiles(values, n=4, method="inclusive")
    return (quartiles[2] - quartiles[0]) / middle


def gate(baseline: list[float], candidate: list[float], lower_is_better: bool = True) -> dict[str, Any]:
    """Compare two interleaved series of one metric. Fails only on a change worse than max(10 %, 2 x baseline spread)."""
    if len(baseline) < MINIMUM_RUNS or len(candidate) < MINIMUM_RUNS:
        raise ValueError(f"the gate needs at least {MINIMUM_RUNS} runs of each side")
    base, cand = median(baseline), median(candidate)
    threshold = max(MINIMUM_THRESHOLD, 2 * spread(baseline))
    change = (cand - base) / base if base else 0.0
    worse = change if lower_is_better else -change
    return {
        "baseline_median": base,
        "candidate_median": cand,
        "change": round(change, 4),
        "threshold": round(threshold, 4),
        "baseline_spread": round(spread(baseline), 4),
        "passed": worse <= threshold,
    }


def write_raw(document: dict[str, Any], name: str) -> pathlib.Path:
    RAW_DIRECTORY.mkdir(parents=True, exist_ok=True)
    path = RAW_DIRECTORY / f"{name}.json"
    path.write_text(json.dumps(document, indent=2, sort_keys=True) + "\n")
    return path
