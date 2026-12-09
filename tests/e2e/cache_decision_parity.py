#!/usr/bin/env python3
"""Compares the cache decision prediction with a real cell.

core/tests/Fixtures/cache_decision_cases.json lists requests, origin responses and the outcome each must have. The Laravel
test CacheDecisionExplanationTest checks that the prediction gives that outcome. This script checks that a cell running the
current runtime gives it too, so the two cannot drift apart. A response is stored when the second identical request is a HIT.
"""

import http.client
import json
import pathlib
import sys
import tempfile
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from cache_admission import CELL as _unused, MOUNTS, domain  # noqa: E402,F401
from managed_waf import IMAGE, NETWORK, ROOT, run  # noqa: E402
from rate_limit_isolation import address  # noqa: E402

CELL = "cdnf-e2e-parity-cell"
ORIGIN = "cdnf-e2e-parity-origin"
HOSTNAME = "parity.cache.test"
FIXTURE = ROOT / "core/tests/Fixtures/cache_decision_cases.json"


def origin_config(paths: dict) -> str:
    locations = []
    for path, response in paths.items():
        lines = []
        if "cache_control" in response:
            lines.append(f'add_header Cache-Control "{response["cache_control"]}" always;')
        if response.get("set_cookie"):
            lines.append('add_header Set-Cookie "origin=1" always;')
        if "vary" in response:
            lines.append(f'add_header Vary "{response["vary"]}" always;')
        lines.append(f'return {response.get("status", 200)} "ok";')
        locations.append(f"location = {path} {{ {' '.join(lines)} }}")
    return "server { listen 80; " + " ".join(locations) + ' location / { return 200 "ok"; } }\n'


def request(ip: str, case: dict) -> str:
    headers = {"Host": HOSTNAME}
    if case.get("cookies"):
        headers["Cookie"] = "; ".join(f"{name}=1" for name in case["cookies"])
    if case.get("authorization"):
        headers["Authorization"] = "Bearer x"
    if case.get("range"):
        headers["Range"] = "bytes=0-1"
    method = case.get("method", "GET")
    connection = http.client.HTTPConnection(ip, 8080, timeout=10)
    try:
        connection.request(method, case["path"], body=b"x" if method == "POST" else None, headers=headers)
        response = connection.getresponse()
        response.read()
        return response.getheader("X-CDNF-Cache") or ""
    finally:
        connection.close()


def main() -> None:
    fixture = json.loads(FIXTURE.read_text())
    run("docker", "rm", "-f", CELL, ORIGIN, check=False)
    with tempfile.TemporaryDirectory(prefix="cdnf-e2e-parity-") as directory:
        temporary = pathlib.Path(directory)
        temporary.chmod(0o755)
        conf = temporary / "origin.conf"
        conf.write_text(origin_config(fixture["origin_paths"]))
        conf.chmod(0o644)
        run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "-v", f"{conf}:/etc/nginx/conf.d/default.conf:ro", "nginx:1.30.3-alpine")
        config = domain(HOSTNAME, 1401, address(ORIGIN), 50, 100)
        config["cache"] = {**config["cache"], **fixture["settings"]}
        config["rules"] = {"caches": fixture["rules"]}
        runtime = temporary / "runtime.json"
        runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "parity-1", "certificates": {}, "hosts": {HOSTNAME: config}}))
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
            ip = address(CELL)
            deadline = time.monotonic() + 60
            while True:
                try:
                    request(ip, {"path": "/ready"})
                    break
                except (OSError, http.client.HTTPException):
                    assert time.monotonic() < deadline, run("docker", "logs", CELL, check=False).stderr[-3000:]
                    time.sleep(1)

            wrong = []
            for case in fixture["cases"]:
                time.sleep(1.02 - (time.time() % 1))  # one admission budget per clock second
                request(ip, case)
                observed = "stored" if request(ip, case) == "HIT" else "not_stored"
                if observed != case["expect"]:
                    wrong.append(f'{case["name"]}: the cell gave {observed}, the prediction expects {case["expect"]}')
            for pair in fixture["same_key"]:
                time.sleep(1.02 - (time.time() % 1))
                request(ip, {"path": pair["first"]})
                shared = request(ip, {"path": pair["second"]}) == "HIT"
                if shared != pair["same"]:
                    wrong.append(f'{pair["first"]} and {pair["second"]}: the cell shared the key = {shared}, expected {pair["same"]}')
            assert not wrong, "\n".join(wrong)
            print(f"cache_decision_parity passed: {len(fixture['cases'])} outcomes and {len(fixture['same_key'])} key pairs match the cell")
        finally:
            run("docker", "rm", "-f", CELL, ORIGIN, check=False)


if __name__ == "__main__":
    main()
