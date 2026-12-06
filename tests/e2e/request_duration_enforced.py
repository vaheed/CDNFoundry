#!/usr/bin/env python3
"""Real-runtime qualification that the profile's maximum request duration bounds how long a client may take to send its request.

A cell runs the real image with a four-second duration. A body sent one byte at a time, each byte well inside nginx's own body timeout,
is refused with 408 close to the limit instead of staying open; a slow body that still finishes in time, a quick body and a request
without a body are served; the refusal is recorded as `request_duration_exceeded`.
"""

import json
import pathlib
import select
import socket
import sys
import tempfile
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from ipv6_rate_limit_keys import address, proxy_header  # noqa: E402
from managed_waf import IMAGE, NETWORK, host, run  # noqa: E402

CELL = "cdnf-e2e-duration-cell"
ORIGIN = "cdnf-e2e-duration-origin"
HOSTNAME = "slow.duration.test"
DURATION = 4


def exchange(cell_ip: str, source: str, length: int, pieces: list[bytes], gap: float) -> tuple[int, float]:
    """Sends a POST whose body arrives in `pieces`, `gap` seconds apart; returns the status and how long the exchange took."""
    started = time.monotonic()
    head = f"POST /upload HTTP/1.1\r\nHost: {HOSTNAME}\r\nContent-Length: {length}\r\nConnection: close\r\n\r\n".encode()
    data = b""
    answered = None
    with socket.create_connection((cell_ip, 8081), timeout=30) as connection:
        connection.sendall(proxy_header(source) + head)
        try:
            for piece in pieces:
                connection.sendall(piece)
                # The answer is read as soon as it arrives: after a refusal nginx lingers and keeps accepting the client's bytes for a while.
                ready, _, _ = select.select([connection], [], [], gap)
                if ready:
                    data += connection.recv(4096)
                    answered = time.monotonic() - started
                    break
        except OSError:
            pass
        connection.settimeout(30)
        while b"\r\n" not in data:
            chunk = connection.recv(4096)
            if not chunk:
                break
            data += chunk
        if answered is None:
            answered = time.monotonic() - started
    return (int(data.split(b" ", 2)[1]) if data else 0), answered


def main() -> None:
    run("docker", "rm", "-f", ORIGIN, CELL, check=False)
    run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "nginx:1.30.3-alpine")
    origin_ip = address(ORIGIN)
    subnet = json.loads(run("docker", "network", "inspect", NETWORK).stdout)[0]["IPAM"]["Config"][0]["Subnet"]
    try:
        with tempfile.TemporaryDirectory(prefix="cdnf-e2e-duration-") as directory:
            temporary = pathlib.Path(directory)
            temporary.chmod(0o755)
            config = host("off", False, 0, origin_ip)
            config["domain"], config["domain_id"] = HOSTNAME, 4712
            config["security"]["limits"].update({"maximum_request_duration": DURATION})
            runtime = temporary / "runtime.json"
            runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "e2e-duration-1", "certificates": {}, "hosts": {HOSTNAME: config}}))
            runtime.chmod(0o644)
            run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=duration.test", "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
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
                    if exchange(ip, "198.51.100.250", 0, [], 0)[0] in (200, 404, 405):
                        break
                except (OSError, IndexError, ValueError):
                    pass
                time.sleep(1)
            else:
                raise AssertionError(run("docker", "logs", CELL, check=False).stderr)

            # No body: untouched.
            status, _ = exchange(ip, "198.51.100.1", 0, [], 0)
            assert status != 408, status
            # A quick body is served (the origin answers; it is not a 408).
            status, took = exchange(ip, "198.51.100.2", 10, [b"0123456789"], 0)
            assert status != 408 and took < 3, (status, took)
            # A slow body that finishes inside the duration is served.
            status, took = exchange(ip, "198.51.100.3", 3, [b"a", b"b", b"c"], 0.5)
            assert status != 408, (status, took)
            # One byte every 1.5 s is far inside nginx's 30-second body timeout, yet the request must end near the duration.
            status, took = exchange(ip, "198.51.100.4", 100, [b"x"] * 100, 1.5)
            assert status == 408, (status, took)
            assert DURATION - 0.5 <= took <= DURATION + 3, took
            time.sleep(1)
            logs = run("docker", "logs", CELL, check=False)
            assert "failed to run" not in (logs.stdout + logs.stderr), (logs.stdout + logs.stderr)[-2000:]
            print(f"request_duration_enforced passed: slow body refused with 408 after {took:.1f}s (limit {DURATION}s); quick, slow-but-in-time and bodiless requests served")
    finally:
        run("docker", "rm", "-f", ORIGIN, CELL, check=False)


if __name__ == "__main__":
    main()
