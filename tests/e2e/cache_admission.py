#!/usr/bin/env python3
"""Real-cell qualification of the cache admission limits.

A cell runs the current runtime and configuration files. The test checks that:
  1. only a request that can store a new object spends the domain's per-second admission budget: hits, bypasses, uncacheable
     methods and responses the origin forbids to cache leave it untouched,
  2. the tighter of the pool cache profile limit and the domain security limit applies, and so does a tighter overlay limit,
  3. a bypassed request counts toward neither the admission requests of a key nor the variants of a resource.
"""

import http.client
import json
import pathlib
import sys
import tempfile
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from managed_waf import IMAGE, NETWORK, ROOT, host, run  # noqa: E402
from rate_limit_isolation import address  # noqa: E402

CELL = "cdnf-e2e-admission-cell"
ORIGIN = "cdnf-e2e-admission-origin"
MOUNTS = (
    ("docker/nginx/openresty.conf", "/usr/local/openresty/nginx/conf/nginx.conf"),
    ("docker/nginx/edge-runtime.conf", "/etc/nginx/conf.d/default.conf"),
    ("docker/nginx/proxy-cache.conf", "/etc/nginx/proxy-cache.conf"),
    ("docker/nginx/cache-upstream.conf", "/etc/nginx/cache-upstream.conf"),
    ("docker/nginx/origin-proxy.conf", "/etc/nginx/origin-proxy.conf"),
    ("docker/openresty/runtime.lua", "/etc/cdnfoundry/runtime.lua"),
)


def domain(name: str, identifier: int, origin_ip: str, security_limit: int, profile_limit: int, **cache: object) -> dict:
    config = host("off", False, 0, origin_ip)
    config["domain"], config["domain_id"] = name, identifier
    config["security"]["limits"]["cache_admissions_per_second"] = security_limit
    config["cache"] = {
        "enabled": True, "edge_ttl_seconds": 600, "browser_ttl_seconds": 60, "maximum_object_bytes": 1048576,
        "respect_origin_headers": True, "query_policy": "include_all", "admission_requests": 1, "epoch": 1,
        "maximum_variants_per_resource": 32, "profile_name": "standard",
        "profile": {"maximum_object_bytes": 1048576, "admissions_per_second": profile_limit}, **cache,
    }
    return config


class Cell:
    def __init__(self, ip: str):
        self.ip = ip

    def cache(self, hostname: str, path: str, method: str = "GET", headers: dict | None = None) -> str:
        connection = http.client.HTTPConnection(self.ip, 8080, timeout=10)
        try:
            connection.request(method, path, body=b"x" if method == "POST" else None, headers={"Host": hostname, **(headers or {})})
            response = connection.getresponse()
            response.read()
            assert response.status == 200, (hostname, path, response.status)
            return response.getheader("X-CDNF-Cache") or ""
        finally:
            connection.close()


def next_second() -> None:
    """Admissions are counted per clock second, so a group of requests that must share a budget starts at the top of one."""
    time.sleep(1.02 - (time.time() % 1))


def stored(cell: Cell, hostname: str, paths: list[str]) -> int:
    return sum(cell.cache(hostname, path) == "HIT" for path in paths)


def overlay(identifier: int, limits: dict) -> None:
    payload = {"task_id": f"admission-{identifier}", "action": "security_overlay", "domain_id": identifier, "sequence": 5, "state": "restricted", "limits": limits}
    run("docker", "exec", CELL, "wget", "-q", "-O-", "--header=X-Edge-Status-Token: e2e", "--header=Content-Type: application/json",
        f"--post-data={json.dumps(payload, separators=(',', ':'))}", "http://127.0.0.1:9080/control")


def main() -> None:
    run("docker", "rm", "-f", CELL, ORIGIN, check=False)
    with tempfile.TemporaryDirectory(prefix="cdnf-e2e-admission-") as directory:
        temporary = pathlib.Path(directory)
        temporary.chmod(0o755)
        conf = temporary / "origin.conf"
        conf.write_text('server { listen 80; location /private { add_header Cache-Control "private" always; return 200 "ok"; } location / { return 200 "ok"; } }\n')
        conf.chmod(0o644)
        run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "-v", f"{conf}:/etc/nginx/conf.d/default.conf:ro", "nginx:1.30.3-alpine")
        origin_ip = address(ORIGIN)
        hosts = {
            "budget.cache.test": domain("budget.cache.test", 1301, origin_ip, 3, 3),
            "security.cache.test": domain("security.cache.test", 1302, origin_ip, 3, 100),
            "profile.cache.test": domain("profile.cache.test", 1303, origin_ip, 50, 3),
            "overlay.cache.test": domain("overlay.cache.test", 1304, origin_ip, 50, 100),
            "second.cache.test": domain("second.cache.test", 1305, origin_ip, 50, 100, admission_requests=2),
            "variants.cache.test": domain("variants.cache.test", 1306, origin_ip, 50, 100, maximum_variants_per_resource=2),
        }
        runtime = temporary / "runtime.json"
        runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "admission-1", "certificates": {}, "hosts": hosts}))
        runtime.chmod(0o644)
        run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=cache.test", "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
        for item in (temporary / "tls.key", temporary / "tls.crt"):
            item.chmod(0o644)
        try:
            mounts = [argument for source, target in MOUNTS for argument in ("-v", f"{ROOT / source}:{target}:ro")]
            run("docker", "run", "-d", "--name", CELL, "--network", NETWORK,
                "-e", "EDGE_RUNTIME_FILE=/var/lib/cdnfoundry/runtime/active.json", "-e", "EDGE_STATUS_TOKEN=e2e",
                *mounts, "-v", f"{runtime}:/var/lib/cdnfoundry/runtime/active.json:ro",
                "-v", f"{temporary / 'tls.crt'}:/run/edge/tls.crt:ro", "-v", f"{temporary / 'tls.key'}:/run/edge/tls.key:ro",
                "--tmpfs", "/var/cache/nginx:rw,noexec,nosuid,size=64m,mode=0777", IMAGE)
            cell = Cell(address(CELL))
            deadline = time.monotonic() + 60
            while True:
                try:
                    cell.cache("budget.cache.test", "/ready")
                    break
                except (OSError, AssertionError, http.client.HTTPException):
                    assert time.monotonic() < deadline, run("docker", "logs", CELL, check=False).stderr[-3000:]
                    time.sleep(1)

            next_second()
            cell.cache("budget.cache.test", "/resident")
            next_second()
            started = int(time.time())
            for index in range(10):
                assert cell.cache("budget.cache.test", "/resident") == "HIT"
                assert cell.cache("budget.cache.test", f"/cookie-{index}", headers={"Cookie": "session=1"}) == "BYPASS"
                assert cell.cache("budget.cache.test", f"/post-{index}", method="POST") == "BYPASS"
                assert cell.cache("budget.cache.test", f"/private-{index}") == "BYPASS"
            assert cell.cache("budget.cache.test", "/new") == "MISS"
            assert int(time.time()) == started, "the requests did not fit one second; the result says nothing about the budget"
            assert stored(cell, "budget.cache.test", ["/new"]) == 1, "hits and uncacheable requests spent the admission budget"

            for hostname, why in (("security.cache.test", "the domain security limit"), ("profile.cache.test", "the cache profile limit")):
                paths = [f"/object-{index}" for index in range(10)]
                next_second()
                for path in paths:
                    cell.cache(hostname, path)
                count = stored(cell, hostname, paths)
                assert count == 3, f"{why} of 3 per second stored {count} of 10 new objects"

            overlay(1304, {"cache_admissions_per_second": 2})
            paths = [f"/object-{index}" for index in range(10)]
            next_second()
            for path in paths:
                cell.cache("overlay.cache.test", path)
            count = stored(cell, "overlay.cache.test", paths)
            assert count == 2, f"the overlay limit of 2 per second stored {count} of 10 new objects"

            cell.cache("second.cache.test", "/page", headers={"Cookie": "session=1"})
            first = cell.cache("second.cache.test", "/page")
            assert first == "BYPASS", f"a bypassed request counted toward the two admission requests: {first}"
            assert cell.cache("second.cache.test", "/page") == "MISS"
            assert cell.cache("second.cache.test", "/page") == "HIT"

            for index in range(5):
                cell.cache("variants.cache.test", f"/resource?v={index}", headers={"Cookie": "session=1"})
            assert cell.cache("variants.cache.test", "/resource?v=kept") == "MISS"
            kept = cell.cache("variants.cache.test", "/resource?v=kept")
            assert kept == "HIT", f"bypassed requests used up the variants of the resource: {kept}"

            logs = run("docker", "logs", CELL, check=False)
            assert "failed to run" not in (logs.stdout + logs.stderr), (logs.stdout + logs.stderr)[-3000:]
            print("cache_admission passed: only storable misses spend the budget, the tighter limit applies, bypasses are not counted")
        finally:
            run("docker", "rm", "-f", CELL, ORIGIN, check=False)


if __name__ == "__main__":
    main()
