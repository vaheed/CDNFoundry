#!/usr/bin/env python3
"""SafeUpload cost against the acceptance thresholds: added latency for a 1 MiB upload and scanner memory across a
signature reload, with the production CPU and memory limits of the scanner and one CPU for the cell.

With `--waf balanced` the protected domains also run the blocking managed WAF, so one run each with `off` and `balanced`
covers WAF Off, managed CRS, upload scanning and both together on the same objects. The path `/upload` is scanned and
`/other` is not.

The cell, scanner and origin are throwaway containers on a test network. Results depend on the host, so they are recorded
with it rather than treated as a capacity claim.
"""

import argparse
import json
import os
import pathlib
import statistics
import subprocess
import sys
import tempfile
import time
from concurrent.futures import ThreadPoolExecutor

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import safe_upload as upload  # noqa: E402
import waf_body_inspection as body  # noqa: E402
from managed_waf import NETWORK, host, run  # noqa: E402

ADDED_P95_LIMIT_SECONDS = 0.25
SAMPLES = 200
# One file; the whole multipart body stays inside the 1 MiB that the managed WAF inspects on Recommended.
FILE_BYTES = 1_000_000
# Spread over many protected domains, at, and above, the cell's bound of eight scans at a time.
DOMAINS = 20
CONCURRENCY = (1, 4, 8, 16)


def send(ip: str, path: str, payload: pathlib.Path, hostname: str = "block.waf.test") -> tuple[int, float]:
    result = subprocess.run(["curl", "-s", "-o", "/dev/null", "-w", "%{http_code} %{time_total}", "--max-time", "60", "--http1.1",
                             "--resolve", f"{hostname}:8080:{ip}", "-H", "User-Agent: CDNFoundry-WAF-Test/1.0",
                             "-H", f"Content-Type: {upload.BOUNDARY}", "--data-binary", f"@{payload}",
                             f"http://{hostname}:8080{path}"], capture_output=True, text=True, check=False)
    status, seconds = result.stdout.split()
    if status == "000":
        print(f"no answer for {path} on {hostname}: curl exit {result.returncode} after {seconds} s", file=sys.stderr, flush=True)
    return int(status), float(seconds)


def percentiles(values: list[float]) -> dict:
    cuts = statistics.quantiles(values, n=100)
    return {"p50_ms": round(cuts[49] * 1000, 1), "p95_ms": round(cuts[94] * 1000, 1), "p99_ms": round(cuts[98] * 1000, 1)}


def memory(container: str, name: str) -> int:
    return int(run("docker", "exec", container, "cat", f"/sys/fs/cgroup/{name}").stdout)


def cpu_seconds(container: str) -> float:
    stat = run("docker", "exec", container, "cat", "/sys/fs/cgroup/cpu.stat").stdout
    return int(stat.split("usage_usec ", 1)[1].split()[0]) / 1_000_000


def concurrent_uploads(ip: str, payload: pathlib.Path) -> list[dict]:
    """The same upload from several clients at once, each to a different protected domain."""
    levels = []
    for clients in CONCURRENCY:
        cell_before, scanner_before, started = cpu_seconds(upload.CELL), cpu_seconds(upload.SCANNER), time.monotonic()
        with ThreadPoolExecutor(max_workers=clients) as pool:
            results = list(pool.map(lambda n: send(ip, "/upload", payload, f"protect{n % DOMAINS}.waf.test"), range(SAMPLES)))
        elapsed = time.monotonic() - started
        accepted = [seconds for status, seconds in results if status == 200]
        assert all(status in (200, 503) for status, _ in results), sorted({status for status, _ in results})
        levels.append({"clients": clients, "uploads": len(results), "refused_busy": len(results) - len(accepted),
                       "accepted_per_second": round(len(accepted) / elapsed, 1), **percentiles(accepted),
                       "cell_cpu_cores": round((cpu_seconds(upload.CELL) - cell_before) / elapsed, 2),
                       "scanner_cpu_cores": round((cpu_seconds(upload.SCANNER) - scanner_before) / elapsed, 2),
                       "cell_memory_peak_bytes": memory(upload.CELL, "memory.peak")})
    return levels


def cost(ip: str, path: str, payload: pathlib.Path) -> dict:
    """CPU for each request on one path, one at a time."""
    cell_before, scanner_before = cpu_seconds(upload.CELL), cpu_seconds(upload.SCANNER)
    for _ in range(SAMPLES):
        assert send(ip, path, payload)[0] == 200
    return {"cell_cpu_ms_per_request": round((cpu_seconds(upload.CELL) - cell_before) * 1000 / SAMPLES, 1),
            "scanner_cpu_ms_per_request": round((cpu_seconds(upload.SCANNER) - scanner_before) * 1000 / SAMPLES, 1)}


def scanner_loss_with_waf(ip: str, payload: pathlib.Path) -> dict:
    """Each engine keeps its own answer when the scanner is gone: uploads are refused, the WAF still blocks and still forwards."""
    attack = "/other?q=%3Cscript%3Ealert(1)%3C%2Fscript%3E"
    before = send(ip, attack, payload)[0]
    run("docker", "stop", upload.SCANNER)
    result = {"attack_with_scanner": before, "upload_without_scanner": send(ip, "/upload", payload)[0],
              "attack_without_scanner": send(ip, attack, payload)[0], "unprotected_path_without_scanner": send(ip, "/other", payload)[0]}
    assert result == {"attack_with_scanner": 403, "upload_without_scanner": 503, "attack_without_scanner": 403,
                      "unprotected_path_without_scanner": 200}, result
    return result


def reload_during_uploads(ip: str, payload: pathlib.Path) -> dict:
    """Reloads the signature database while uploads keep arriving, until scanning works again, and records the gap."""
    for _ in range(3):
        assert send(ip, "/upload", payload)[0] == 200
    started = time.monotonic()
    run("docker", "exec", upload.SCANNER, "clamdscan", "--reload")
    results: list[tuple[float, int, float]] = []
    accepted_after_refusal = 0
    while time.monotonic() - started < 240 and accepted_after_refusal < 5:
        at = time.monotonic() - started
        status, seconds = send(ip, "/upload", payload)
        results.append((at, status, seconds))
        if status == 200 and any(code != 200 for _, code, _ in results):
            accepted_after_refusal += 1
        elif status == 200 and at > 90:
            break
        time.sleep(0.5)
    refused = [at for at, status, _ in results if status != 200]
    log = run("docker", "logs", upload.SCANNER).stdout
    return {"uploads": len(results), "refused": len(refused), "scanning_unavailable_s": round(max(refused) - min(refused), 1) if refused else 0,
            "resumed_after_s": round(next((at for at, status, _ in results if status == 200 and refused and at > max(refused)), 0), 1),
            "slowest_s": round(max(seconds for _, _, seconds in results), 1),
            "reload_log": [line.split(" -> ", 1)[-1] for line in log.splitlines() if "eload" in line or "ctivat" in line][-6:]}


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=pathlib.Path)
    parser.add_argument("--waf", choices=("off", "balanced"), default="off", help="managed WAF of the protected domains")
    arguments = parser.parse_args()
    names = [upload.CELL, upload.SCANNER, body.ORIGIN]
    run("docker", "rm", "-f", *names, check=False)
    run("docker", "volume", "rm", upload.SOCKETS, check=False)
    try:
        with tempfile.TemporaryDirectory(prefix="cdnf-e2e-upload-cost-") as directory:
            report = measure(pathlib.Path(directory), arguments.waf)
    finally:
        run("docker", "rm", "-f", *names, check=False)
        run("docker", "volume", "rm", upload.SOCKETS, check=False)
    print(json.dumps(report, indent=2))
    if arguments.output:
        arguments.output.write_text(json.dumps(report, indent=2) + "\n")
    assert report["added_p95_ms"] <= ADDED_P95_LIMIT_SECONDS * 1000, "the added P95 latency is over the threshold"
    assert report["reload"]["refused"] == 0, "uploads were refused while the signatures reloaded"
    assert report["scanner"]["restarts"] == 0 and not report["scanner"]["oom_killed"], "the scanner was restarted"
    print("safe_upload_performance=passed")


def measure(temporary: pathlib.Path, waf: str) -> dict:
    temporary.chmod(0o755)
    (temporary / "origin.py").write_text(body.ORIGIN_SOURCE.replace('"body": data.decode("latin1"), ', ""))
    run("docker", "run", "-d", "--name", body.ORIGIN, "--network", NETWORK, "-v", f"{temporary / 'origin.py'}:/origin.py:ro",
        "python:3.13-alpine3.22", "python", "/origin.py")
    policy = {"mode": "block", "endpoints": [{"path_prefix": "/upload", "methods": ["POST"], "raw": False}], "max_files": 3,
              "max_file_bytes": 4194304, "max_total_bytes": 6291456, "denied_extensions": ["exe"], "allowed_extensions": [],
              "deny_executables": True}
    profile = host(waf, waf != "off", 0 if waf == "off" else 1048576, body.address(body.ORIGIN))
    entry = {**profile, "domain": "block.waf.test", "safe_upload": policy}
    entry["security"].setdefault("limits", {})["maximum_request_body_size"] = 8388608
    # The measurement repeats one client far faster than the default request rate allows.
    entry["security"]["limits"].update({"requests_per_second_per_client": 100000, "requests_per_minute_per_client": 6000000})
    runtime = temporary / "runtime.json"
    runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "e2e-upload-cost", "certificates": {},
                                   # The readiness probe of start_cell asks for off.waf.test.
                                   "hosts": {"block.waf.test": entry, "off.waf.test": host("off", False, 0, body.address(body.ORIGIN)),
                                             **{f"protect{n}.waf.test": {**entry, "domain": f"protect{n}.waf.test", "domain_id": 200 + n}
                                                for n in range(DOMAINS)}}}))
    run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=waf.test",
        "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
    for file in temporary.iterdir():
        file.chmod(0o644)
    payload = temporary / "payload.bin"
    payload.write_bytes(upload.form(("data.bin", b"\0" + os.urandom(FILE_BYTES - 1))))
    upload.start_scanner()
    run("docker", "update", "--cpus", "1", "--memory", "3g", "--memory-swap", "3g", upload.SCANNER)
    ip = body.start_cell(upload.CELL, runtime, temporary, volumes=(f"{upload.SOCKETS}:/run/clamav",),
                         options=("--cpus", "1", "--memory", "512m", "--tmpfs", upload.TEMPORARY.format("64m")))
    timings = {"/upload": [], "/other": []}
    for index in range(SAMPLES):
        # Alternated, so both see the same host conditions.
        for path in ("/upload", "/other") if index % 2 else ("/other", "/upload"):
            status, seconds = send(ip, path, payload)
            assert status == 200, (path, status)
            timings[path].append(seconds)
    scanned, plain = percentiles(timings["/upload"]), percentiles(timings["/other"])
    idle = memory(upload.SCANNER, "memory.current")
    costs = {"not_scanned": cost(ip, "/other", payload), "scanned": cost(ip, "/upload", payload)}
    concurrent = concurrent_uploads(ip, payload)
    reload = reload_during_uploads(ip, payload)
    inspected = json.loads(run("docker", "inspect", upload.SCANNER).stdout)[0]
    report = {
        "waf": waf, "cost": costs, "cell_memory_peak_bytes": memory(upload.CELL, "memory.peak"),
        "samples": SAMPLES, "payload_bytes": payload.stat().st_size, "host_cpus": os.cpu_count(),
        "not_scanned": plain, "scanned": scanned, "added_p95_ms": round(scanned["p95_ms"] - plain["p95_ms"], 1),
        "scanner": {"memory_limit_bytes": inspected["HostConfig"]["Memory"], "memory_idle_bytes": idle,
                    "memory_peak_bytes": memory(upload.SCANNER, "memory.peak"), "restarts": inspected["RestartCount"],
                    "oom_killed": inspected["State"]["OOMKilled"]},
        "reload": reload, "domains": DOMAINS, "concurrent": concurrent,
    }
    # Last, because it stops the scanner.
    return {**report, "scanner_loss": scanner_loss_with_waf(ip, payload) if waf != "off" else None}


if __name__ == "__main__":
    main()
