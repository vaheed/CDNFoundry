#!/usr/bin/env python3
"""Real-runtime qualification that a request the cell's per-client limiter refuses is still recorded with its domain.

A cell runs the real image behind a UDP sink named `vector`, which receives the syslog access log as Vector would. One client sends far more
than nginx's baseline allows (100 requests per second, a burst of 200), so some requests are answered `503` before the access phase. Every
one of those lines must carry the domain, the telemetry proof Vector requires, `security_action` block and the reason
`client_rate_exceeded`; the lines of served requests must stay `allow` with no reason, and a host the cell does not serve must stay unattributed
(domain 0, `unknown_host`).
"""

import json
import pathlib
import socket
import sys
import tempfile
import threading
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from ipv6_rate_limit_keys import address, proxy_header  # noqa: E402
from managed_waf import IMAGE, NETWORK, host, run  # noqa: E402

CELL = "cdnf-e2e-limiter-cell"
ORIGIN = "cdnf-e2e-limiter-origin"
SINK = "cdnf-e2e-limiter-vector"
DOMAIN_ID = 4711
HOSTNAME = "limited.limiter.test"

SINK_SCRIPT = r"""
import socket
s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM); s.bind(("0.0.0.0", 9000))
with open("/tmp/access.log", "ab", buffering=0) as out:
    while True:
        data, _ = s.recvfrom(65535)
        out.write(data + b"\n")
"""


def fetch(cell_ip: str, hostname: str, source: str, path: str = "/") -> int:
    request = f"GET {path} HTTP/1.1\r\nHost: {hostname}\r\nConnection: close\r\n\r\n".encode()
    with socket.create_connection((cell_ip, 8081), timeout=10) as connection:
        connection.sendall(proxy_header(source) + request)
        data = b""
        while b"\r\n" not in data:
            chunk = connection.recv(4096)
            if not chunk:
                break
            data += chunk
    return int(data.split(b" ", 2)[1])


def sink_lines() -> list[dict]:
    raw = run("docker", "exec", SINK, "cat", "/tmp/access.log", check=False).stdout
    lines = []
    for line in raw.splitlines():
        start = line.find("{")
        if start >= 0:
            try:
                lines.append(json.loads(line[start:]))
            except json.JSONDecodeError:
                pass
    return lines


def main() -> None:
    run("docker", "rm", "-f", ORIGIN, CELL, SINK, check=False)
    run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "nginx:1.30.3-alpine")
    run("docker", "run", "-d", "--name", SINK, "--network", NETWORK, "--network-alias", "vector", "python:3.13-alpine", "python3", "-c", SINK_SCRIPT)
    origin_ip = address(ORIGIN)
    subnet = json.loads(run("docker", "network", "inspect", NETWORK).stdout)[0]["IPAM"]["Config"][0]["Subnet"]
    try:
        with tempfile.TemporaryDirectory(prefix="cdnf-e2e-limiter-") as directory:
            temporary = pathlib.Path(directory)
            temporary.chmod(0o755)
            config = host("off", False, 0, origin_ip)
            config["domain"], config["domain_id"] = HOSTNAME, DOMAIN_ID
            # Lua's own per-client limit is far above nginx's baseline, so the nginx limiter is the one that refuses.
            config["security"]["limits"].update({"requests_per_second": 100000, "request_burst": 100000, "connections_per_client": 4096, "connections_per_domain": 100000})
            runtime = temporary / "runtime.json"
            runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "e2e-limiter-1", "certificates": {}, "hosts": {HOSTNAME: config}}))
            runtime.chmod(0o644)
            run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=limiter.test", "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
            for item in (temporary / "tls.key", temporary / "tls.crt"):
                item.chmod(0o644)
            run("docker", "run", "-d", "--name", CELL, "--network", NETWORK,
                "-e", "EDGE_RUNTIME_FILE=/var/lib/cdnfoundry/runtime/active.json", "-e", "EDGE_STATUS_TOKEN=e2e", "-e", f"EDGE_PROXY_PROTOCOL_TRUSTED_CIDRS={subnet}",
                "-v", f"{runtime}:/var/lib/cdnfoundry/runtime/active.json:ro",
                "-v", f"{temporary / 'tls.crt'}:/run/edge/tls.crt:ro", "-v", f"{temporary / 'tls.key'}:/run/edge/tls.key:ro",
                "--tmpfs", "/var/cache/nginx:rw,noexec,nosuid,size=64m,mode=0777", IMAGE)
            ip = address(CELL)
            deadline = time.monotonic() + 60
            while time.monotonic() < deadline:
                try:
                    if fetch(ip, HOSTNAME, "198.51.100.250") == 200:
                        break
                except OSError:
                    pass
                time.sleep(1)
            else:
                raise AssertionError(run("docker", "logs", CELL, check=False).stderr)
            time.sleep(1.2)

            statuses: list[int] = []
            lock = threading.Lock()

            def worker() -> None:
                for _ in range(60):
                    try:
                        code = fetch(ip, HOSTNAME, "203.0.113.10", "/limiter-flood")
                    except OSError:
                        continue
                    with lock:
                        statuses.append(code)

            threads = [threading.Thread(target=worker) for _ in range(16)]
            for thread in threads:
                thread.start()
            for thread in threads:
                thread.join()
            refused = statuses.count(503)
            assert refused >= 50, f"the nginx limiter never refused enough requests: {sorted(set(statuses))} refused={refused} of {len(statuses)}"
            fetch(ip, "unserved.limiter.test", "203.0.113.11", "/limiter-unknown")
            # The access log reaches the sink through a buffered syslog socket; wait for every flood line, not a fixed time.
            deadline = time.monotonic() + 20
            while time.monotonic() < deadline:
                lines = sink_lines()
                if sum(1 for line in lines if line.get("path") == "/limiter-flood") >= len(statuses):
                    break
                time.sleep(0.5)
            lines = sink_lines()
            flood = [line for line in lines if line.get("path") == "/limiter-flood"]
            limited = [line for line in flood if line["status"] == 503]
            served = [line for line in flood if line["status"] != 503]
            assert len(limited) == refused, (len(limited), refused)
            for line in limited:
                assert line["domain_id"] == DOMAIN_ID, line
                assert line["hostname"] == HOSTNAME and len(line["telemetry_proof"]) == 64, line
                assert line["security_action"] == "block" and line["security_reason"] == "client_rate_exceeded", line
            for line in served:
                assert line["security_action"] == "allow" and line["security_reason"] == "" and line["domain_id"] == DOMAIN_ID, line
            unknown = [line for line in lines if line.get("path") == "/limiter-unknown"]
            assert unknown and all(line["domain_id"] == 0 and line["security_reason"] == "unknown_host" for line in unknown), unknown
            print(f"limiter_refusals_recorded passed: {refused} refusals of {len(statuses)} requests were all logged with the domain, the proof and the reason")
    finally:
        run("docker", "rm", "-f", ORIGIN, CELL, SINK, check=False)


if __name__ == "__main__":
    main()
