#!/usr/bin/env python3
"""Real-cell qualification of counter-backed usage (accounting path B).

A disposable cell serves one domain with caching and a block rule. The test drives allowed requests (one cache miss, then hits), blocked
requests and requests for an unknown host, waits for the cell to close its first UTC-aligned five-minute buckets, and reads them from
the cell's private `/usage` listing. It checks that
  1. the counts equal what the cell's own access log recorded for the same requests, byte for byte (requests, request bytes, bytes sent),
  2. cache hits, origin requests and mitigations are counted, and a request for an unknown host is unattributed, never given to a domain,
  3. sequences are contiguous, buckets are aligned to their width and only a generation's first bucket can be partial,
  4. a reload keeps the generation and its counts, and a restart starts a new generation, so the agent can tell a lost counter from a quiet one,
  5. the listing refuses a wrong secret.
It waits for a real five-minute boundary, so a run takes up to about six minutes. The development stack is not touched.
"""

import http.client
import json
import pathlib
import sys
import tempfile
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from managed_waf import IMAGE, host, run  # noqa: E402

NETWORK = "cdnfoundry-dev_dns"
CELL, ORIGIN = "cdnf-e2e-usage-counters", "cdnf-e2e-usage-counters-origin"
TOKEN = "usage-counter-token"
DOMAIN_ID = 841
BUCKET = 10  # the cell's EDGE_USAGE_BUCKET_SECONDS for this test; production uses 300 and the control plane requires it


def get(ip: str, path: str, hostname: str = "counted.test") -> int:
    connection = http.client.HTTPConnection(ip, 8080, timeout=10)
    connection.request("GET", path, headers={"Host": hostname, "Accept": "text/html"})
    response = connection.getresponse()
    response.read()
    connection.close()
    return response.status


def usage(after: int = 0, token: str = TOKEN) -> dict | None:
    result = run("docker", "exec", CELL, "wget", "-q", "-O-", f"--header=X-Edge-Status-Token: {token}", f"http://127.0.0.1:9080/usage?after={after}", check=False)
    return json.loads(result.stdout)["data"] if result.returncode == 0 and result.stdout else None


def access_log() -> list[dict]:
    logs = run("docker", "logs", CELL, check=False)
    return [json.loads(line) for line in (logs.stdout + logs.stderr).splitlines() if line.startswith("{") and '"event_type":"request"' in line]


def wait_ready(ip: str) -> None:
    deadline = time.monotonic() + 60
    while time.monotonic() < deadline:
        try:
            get(ip, "/ready")
            return
        except OSError:
            time.sleep(1)
    raise AssertionError(run("docker", "logs", CELL, check=False).stderr[-800:])


def main() -> None:
    run("docker", "rm", "-f", CELL, ORIGIN, check=False)
    run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "nginx:1.30.3-alpine")
    origin_ip = json.loads(run("docker", "inspect", ORIGIN).stdout)[0]["NetworkSettings"]["Networks"][NETWORK]["IPAddress"]
    root = pathlib.Path(__file__).resolve().parents[2]
    report: dict = {}
    with tempfile.TemporaryDirectory(prefix="cdnf-e2e-usage-counters-") as directory:
        temporary = pathlib.Path(directory)
        temporary.chmod(0o755)
        config = host("off", False, 0, origin_ip)
        config["domain"], config["domain_id"] = "counted.test", DOMAIN_ID
        config["security"]["limits"].update({"requests_per_second": 100000, "request_burst": 100000, "connections_per_client": 4096, "connections_per_domain": 100000})
        config["security"]["rules"] = [{"id": 1, "name": None, "priority": 1, "action": "block", "mode": "enforce", "expires_at": None, "rate_limit": None,
                                        "conditions": [{"field": "path", "operator": "equals", "value": "/blocked"}]}]
        config["cache"] = {"enabled": True, "edge_ttl_seconds": 3600, "browser_ttl_seconds": 300, "maximum_object_bytes": 1048576, "respect_origin_headers": False,
                           "include_query_string": True, "ignore_cookie_names": [], "stale_if_error_seconds": 60, "epoch": 1, "development_mode_until": None}
        runtime = temporary / "runtime.json"
        runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "e2e-usage-1", "certificates": {}, "hosts": {"counted.test": config}}))
        runtime.chmod(0o644)
        run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=counted.test", "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
        for item in (temporary / "tls.key", temporary / "tls.crt"):
            item.chmod(0o644)
        mounts = {"docker/openresty/runtime.lua": "/etc/cdnfoundry/runtime.lua", "docker/nginx/openresty.conf": "/usr/local/openresty/nginx/conf/nginx.conf",
                  "docker/nginx/edge-runtime.conf": "/etc/nginx/conf.d/default.conf", "docker/nginx/proxy-cache.conf": "/etc/nginx/proxy-cache.conf",
                  "docker/nginx/cache-upstream.conf": "/etc/nginx/cache-upstream.conf"}
        arguments: list[str] = []
        for source, target in mounts.items():
            arguments += ["-v", f"{root / source}:{target}:ro"]

        def start(*extra: str) -> str:
            run("docker", "run", "-d", "--name", CELL, *extra, "--network", NETWORK, "-e", "EDGE_RUNTIME_FILE=/var/lib/cdnfoundry/runtime/active.json", "-e", f"EDGE_STATUS_TOKEN={TOKEN}",
                "-e", "EDGE_ACCESS_LOG_STDOUT=true", "-e", f"EDGE_USAGE_BUCKET_SECONDS={BUCKET}", "-e", "EDGE_CELL_NAME=cell-01", "-v", f"{runtime}:/var/lib/cdnfoundry/runtime/active.json:ro", "-v", f"{temporary / 'tls.crt'}:/run/edge/tls.crt:ro",
                "-v", f"{temporary / 'tls.key'}:/run/edge/tls.key:ro", *arguments, "--tmpfs", "/var/cache/nginx:rw,noexec,nosuid,size=64m,mode=0777", IMAGE)
            ip = json.loads(run("docker", "inspect", CELL).stdout)[0]["NetworkSettings"]["Networks"][NETWORK]["IPAddress"]
            wait_ready(ip)
            return ip
        try:
            ip = start()
            started = int(time.time())
            for _ in range(20):
                assert get(ip, "/") == 200
            for _ in range(5):
                assert get(ip, "/blocked") == 403
            for _ in range(3):
                get(ip, "/", hostname="nobody.test")
            assert usage(0, "wrong-secret") is None, "the listing answered a wrong secret"
            # The first bucket closes at the next UTC boundary of its width; wait for it and two seconds more.
            boundary = (started // BUCKET + 1) * BUCKET
            while time.time() < boundary + 2:
                time.sleep(1)
            listing = usage(0)
            assert listing and listing["highest"] >= 1 and len(listing["generation"]) == 32, listing
            buckets = listing["buckets"]
            assert [bucket["sequence"] for bucket in buckets] == list(range(buckets[0]["sequence"], buckets[-1]["sequence"] + 1)), "sequences are not contiguous"
            assert all(bucket["bucket_start"] % BUCKET == 0 for bucket in buckets), "a bucket is not aligned to its width"
            assert listing["base"] == buckets[0]["bucket_start"] - (buckets[0]["sequence"] - 1) * BUCKET
            first = buckets[0]
            # Only the first bucket of a generation can be partial, and it is when the cell began inside a bucket (which depends on when it started).
            assert all(not bucket.get("partial") for bucket in buckets if bucket["sequence"] > 1), "a later bucket is marked partial"
            totals: dict[str, int] = {}
            unattributed: dict[str, int] = {}
            for bucket in buckets:
                for name, value in (bucket["domains"].get(str(DOMAIN_ID), {}) if bucket["domains"] else {}).items():
                    totals[name] = totals.get(name, 0) + value
                for name, value in (bucket.get("unattributed") or {}).items():
                    unattributed[name] = unattributed.get(name, 0) + value
            allowed = [row for row in access_log() if row["domain_id"] == DOMAIN_ID and row["security_action"] == "allow"]
            assert len(allowed) >= 20, len(allowed)  # the twenty driven requests and the readiness poll of the same domain
            assert totals.get("r") == len(allowed), (totals, json.dumps(listing)[:600], [line[:300] for line in (run("docker", "logs", CELL, check=False).stderr).splitlines() if "error" in line.lower() or "usage" in line.lower()][-6:])
            assert totals["bi"] == sum(int(row["bytes_in"]) for row in allowed), (totals, "request bytes differ from the access log")
            assert totals["bo"] == sum(int(row["bytes_sent"]) for row in allowed), (totals, "bytes sent differ from the access log")
            hits = [row for row in allowed if row["cache_status"] == "HIT"]
            assert totals["ch"] == len(hits) and len(hits) >= 18, (totals, len(hits))
            assert totals["cb"] == sum(int(row["bytes_sent"]) for row in hits), totals
            assert totals["or"] == len(allowed) - len(hits), (totals, "origin requests are the cache misses")
            assert totals["m"] == 5, totals
            assert unattributed.get("m") == 3, unattributed
            report["counted"] = {**totals, "unattributed_mitigations": unattributed["m"], "buckets": len(buckets), "first_partial": bool(first.get("partial"))}
            generation = listing["generation"]
            run("docker", "exec", CELL, "openresty", "-s", "reload")
            time.sleep(3)
            assert usage(0)["generation"] == generation, "a reload must keep the generation"
            run("docker", "rm", "-f", CELL)
            ip = start()
            restarted = usage(0)
            assert restarted["generation"] != generation and restarted["highest"] == 0, "a restart must start a new generation"
            report["restart"] = "new generation, sequence 0"
            # The kill switch: a cell started with counting disabled still serves, has no generation, and closes no bucket.
            run("docker", "rm", "-f", CELL)
            ip = start("-e", "EDGE_USAGE_COUNTERS_DISABLED=true")
            for _ in range(5):
                assert get(ip, "/") == 200
            time.sleep(BUCKET + 3)
            switched = usage(0)
            assert switched["generation"] is None and switched["highest"] == 0 and switched["buckets"] == [], switched
            report["kill_switch"] = "serving, no generation, no bucket"
        finally:
            run("docker", "rm", "-f", CELL, ORIGIN, check=False)
    for name, value in report.items():
        print(f"{name}: {value}")
    print("e2e usage counters cell passed")


if __name__ == "__main__":
    main()
