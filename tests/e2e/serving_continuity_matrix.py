#!/usr/bin/env python3
"""Serving continues while each observability and control service is stopped in turn, on a real cell.

A disposable cell runs the real runtime and nginx configuration, logs to the development stack's Vector exactly as a production cell
does, and serves one domain with a block rule from its own snapshot. For every service in the matrix the container is stopped, the
cell is driven (a proxied page, a blocked request, the public reference header, a refused method), and the service is started again
and waited for. Each round also checks that every protection decides as before: the blocking WAF, a named IP list, a rate limit, a challenge, JWT validation, a security overlay and
reputation reporting. A cell restart follows the matrix; the overlay, which a restart empties until the agent replays it, is checked for that. A request that fails,
answers 5xx, or loses its public header fails the run. The development stack's own containers
are stopped for seconds and restored in `finally`; no volume is touched.
"""

import base64
import hashlib
import http.client
import json
import pathlib
import sys
import tempfile
import time

from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import padding, rsa

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from ip_lists_cell import compile_list  # noqa: E402
from managed_waf import IMAGE, host, run  # noqa: E402
import ipaddress  # noqa: E402

NETWORK = "cdnfoundry-dev_dns"
CELL, ORIGIN = "cdnf-e2e-continuity", "cdnf-e2e-continuity-origin"
MATRIX = ["vector", "clickhouse", "loki", "grafana", "prometheus", "horizon", "core"]
REQUESTS = 40
OVERLAY_DOMAIN_ID = 833
JWT_KEY = rsa.generate_private_key(public_exponent=65537, key_size=2048)
STATUS_TOKEN = ""


def container(service: str) -> str:
    return f"cdnfoundry-dev-{service}-1"


def get(ip: str, path: str, method: str = "GET", hostname: str = "continuity.test", extra: dict[str, str] | None = None) -> tuple[int, dict[str, str], float]:
    started = time.monotonic()
    connection = http.client.HTTPConnection(ip, 8080, timeout=10)
    connection.request(method, path, headers={"Host": hostname, "Accept": "text/html", **(extra or {})})
    response = connection.getresponse()
    response.read()
    headers = {name.lower(): value for name, value in response.getheaders()}
    connection.close()
    return response.status, headers, time.monotonic() - started


def drive(ip: str) -> dict:
    latencies = []
    for index in range(REQUESTS):
        for path, method, expected in (("/", "GET", 200), ("/blocked", "GET", 403), ("/", "PUT", 405)):
            status, headers, took = get(ip, path, method)
            assert status == expected, f"{method} {path}: expected {expected}, got {status}"
            assert len(headers.get("edge-ray", "")) == 32, f"{method} {path}: lost its reference header"
            latencies.append(took)
    latencies.sort()
    return {"requests": len(latencies), "p50_ms": round(1000 * latencies[len(latencies) // 2], 1), "p99_ms": round(1000 * latencies[int(len(latencies) * 0.99) - 1], 1), "max_ms": round(1000 * latencies[-1], 1)}


def b64(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode()


def token(valid: bool = True) -> str:
    now = int(time.time())
    head = b64(json.dumps({"alg": "RS256", "typ": "JWT", "kid": "k1"}).encode())
    body = b64(json.dumps({"iss": "https://issuer.test", "aud": "orders", "sub": "u1", "exp": now + 600, "nbf": now - 10}).encode())
    signature = JWT_KEY.sign(f"{head}.{body}".encode(), padding.PKCS1v15(), hashes.SHA256()) if valid else b"\x00" * 256
    return f"{head}.{body}.{b64(signature)}"


def control(name: str, payload: dict) -> dict:
    result = run("docker", "exec", CELL, "wget", "-q", "-O-", f"--header=X-Edge-Status-Token: {STATUS_TOKEN}", "--header=Content-Type: application/json",
                 f"--post-data={json.dumps(payload, separators=(',', ':'))}", "http://127.0.0.1:9080/control", check=False)
    assert result.returncode == 0, f"{name}: the cell refused the control command"
    return json.loads(result.stdout)


def apply_overlay() -> None:
    control("overlay", {"task_id": "continuity-overlay", "action": "security_overlay", "domain_id": OVERLAY_DOMAIN_ID, "sequence": 5, "state": "restricted",
                        "limits": {"requests_per_second": 0, "request_burst": 0}})


def offenders() -> list[dict]:
    report = run("docker", "exec", CELL, "wget", "-q", "-O-", f"--header=X-Edge-Status-Token: {STATUS_TOKEN}", "http://127.0.0.1:9080/passive-failures").stdout
    return json.loads(report)["cell"]["client_offenders"]


def guarantees(ip: str, round_number: int, overlay: bool = True) -> dict:
    """Each protection decides the same way as before the outage: WAF, IP list, rate limit, challenge, JWT, overlay and reputation evidence."""
    def status(path: str, hostname: str = "continuity.test", client: str = "198.51.100.200", extra: dict | None = None) -> int:
        return get(ip, path, hostname=hostname, extra={"X-Forwarded-For": client, "Accept": "*/*", **(extra or {})})[0]
    assert status("/?q=%3Cscript%3Ealert(1)%3C/script%3E") == 403, "the WAF stopped blocking"
    assert status("/") == 200, "an ordinary request must still pass"
    assert status("/", client="192.0.2.33") == 403, "a client in the IP list was served"
    assert status("/", client="192.0.2.99") == 200, "a client outside the IP list was refused"
    assert status("/members") == 403, "the challenge rule stopped challenging"
    time.sleep(22)  # the previous round's window and mitigation have ended
    rate_client = f"203.0.113.{10 + round_number}"
    outcomes = [status("/limited", client=rate_client) for _ in range(8)]
    assert outcomes[0] in (200, 404) and outcomes[-1] == 429, f"the rate limit did not engage: {outcomes}"  # the origin has no such page, so the allowed answers are 404
    assert status("/api/orders", "jwt.continuity.test", extra={"Authorization": f"Bearer {token()}"}) in (200, 404), "a valid token was refused"
    assert status("/api/orders", "jwt.continuity.test", extra={"Authorization": f"Bearer {token(False)}"}) == 403, "a forged token was accepted"
    assert status("/api/orders", "jwt.continuity.test") == 403, "a request without a token was accepted"
    if overlay:
        assert status("/", "overlay.continuity.test") == 429, "the security overlay stopped limiting its domain"
    assert any(entry["domain_id"] == 831 for entry in offenders()), "reputation evidence was not reported"
    return {"checks": 12 if overlay else 11}


def correlate(ip: str) -> dict:
    """The reference a visitor receives is the request_id of the stored event: a blocked request, a served page and a refused method each join a ClickHouse row."""
    found = {}
    for label, path, method in (("served", "/", "GET"), ("blocked", "/blocked", "GET"), ("refused method", "/", "PUT")):
        _, headers, _ = get(ip, path, method)
        reference = headers["edge-ray"]
        deadline = time.monotonic() + 60
        while time.monotonic() < deadline:
            count = run("docker", "exec", container("clickhouse"), "clickhouse-client", "-q", f"SELECT count() FROM cdnf.edge_events WHERE request_id = '{reference}'", check=False).stdout.strip()
            if count == "1":
                found[label] = reference
                break
            time.sleep(2)
        else:
            raise AssertionError(f"the {label} request's reference {reference} was never stored as a request_id (the count was {count!r})")
    return {"joined": sorted(found)}


def wait_running(service: str) -> None:
    deadline = time.monotonic() + 180
    while time.monotonic() < deadline:
        state = run("docker", "inspect", "--format", "{{.State.Running}} {{if .State.Health}}{{.State.Health.Status}}{{end}}", container(service), check=False).stdout.split()
        if state and state[0] == "true" and (len(state) == 1 or state[1] in ("healthy", "")):
            return
        time.sleep(2)
    raise AssertionError(f"{service} did not come back")


def main() -> None:
    present = {name for name in MATRIX if run("docker", "inspect", container(name), check=False).returncode == 0}
    assert {"vector"} <= present, "the development stack must run (Vector is the telemetry transport)"
    run("docker", "rm", "-f", CELL, ORIGIN, check=False)
    run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "nginx:1.30.3-alpine")
    origin_ip = json.loads(run("docker", "inspect", ORIGIN).stdout)[0]["NetworkSettings"]["Networks"][NETWORK]["IPAddress"]
    stopped: list[str] = []
    report: dict = {}
    with tempfile.TemporaryDirectory(prefix="cdnf-e2e-continuity-") as directory:
        temporary = pathlib.Path(directory)
        temporary.chmod(0o755)
        config = host("off", False, 0, origin_ip)
        config["domain"], config["domain_id"] = "continuity.test", 831
        config["security"]["limits"].update({"requests_per_second": 100000, "request_burst": 100000, "connections_per_client": 4096, "connections_per_domain": 100000})
        config["security"]["allowed_methods"] = ["GET", "HEAD", "POST"]
        config["security"]["trusted_proxy_cidrs"] = ["0.0.0.0/0", "::/0"]

        def rule(identifier: int, conditions: list[dict], action: str = "block", rate: dict | None = None) -> dict:
            return {"id": identifier, "name": None, "priority": identifier, "action": action, "mode": "enforce", "expires_at": None, "rate_limit": rate, "conditions": conditions}
        config["security"]["rules"] = [
            rule(1, [{"field": "path", "operator": "equals", "value": "/blocked"}]),
            rule(2, [{"field": "client_ip_list", "operator": "equals", "value": "bad"}]),
            rule(3, [{"field": "path", "operator": "equals", "value": "/limited"}], rate={"key": "client_ip", "threshold": 3, "period_seconds": 10, "duration_seconds": 10}),
            rule(4, [{"field": "path", "operator": "starts_with", "value": "/members"}], "challenge"),
        ]
        config["waf"].update({"name": "balanced", "paranoia_level": 1, "inbound_threshold": 5, "body_limit_bytes": 1048576, "blocking": True})
        jwt_config = json.loads(json.dumps(config))
        jwt_config["domain"], jwt_config["domain_id"] = "jwt.continuity.test", 832
        jwt_config["security"]["rules"] = [rule(1, [{"field": "jwt_valid", "operator": "equals", "value": False}])]
        jwt_config["security"]["jwt_validation"] = {"paths": ["/api"], "issuer": "https://issuer.test", "audience": "orders", "leeway_seconds": 5, "keys": [{"kid": "k1", "alg": "RS256", "expires_at": None, "pem": JWT_KEY.public_key().public_bytes(serialization.Encoding.PEM, serialization.PublicFormat.SubjectPublicKeyInfo).decode()}]}
        jwt_config["waf"].update({"name": "off", "paranoia_level": 0, "blocking": False})
        overlay_config = json.loads(json.dumps(config))
        overlay_config["domain"], overlay_config["domain_id"] = "overlay.continuity.test", OVERLAY_DOMAIN_ID
        overlay_config["security"]["rules"] = []
        overlay_config["waf"].update({"name": "off", "paranoia_level": 0, "blocking": False})
        lists = {"831": {"bad": compile_list([ipaddress.ip_network("192.0.2.32/28")])}}
        checksum = hashlib.sha256(json.dumps(lists, sort_keys=True, separators=(",", ":")).encode()).hexdigest()
        config["settings"]["public_headers"] = {"enabled": True, "prefix": "edge-", "pop": "", "diagnostics": False}
        runtime = temporary / "runtime.json"
        runtime.write_text(json.dumps({"schema_version": 1, "sequence": 4, "generation_id": "e2e-continuity-1", "certificates": {},
                                       "hosts": {"continuity.test": config, "jwt.continuity.test": jwt_config, "overlay.continuity.test": overlay_config},
                                       "ip_lists": lists, "dataset_versions": {"ip_lists": checksum}}))
        runtime.chmod(0o644)
        run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=continuity.test", "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
        for item in (temporary / "tls.key", temporary / "tls.crt"):
            item.chmod(0o644)
        root = pathlib.Path(__file__).resolve().parents[2]
        mounts = {"docker/openresty/runtime.lua": "/etc/cdnfoundry/runtime.lua", "docker/nginx/openresty.conf": "/usr/local/openresty/nginx/conf/nginx.conf",
                  "docker/nginx/edge-runtime.conf": "/etc/nginx/conf.d/default.conf", "docker/nginx/proxy-cache.conf": "/etc/nginx/proxy-cache.conf",
                  "docker/nginx/cache-upstream.conf": "/etc/nginx/cache-upstream.conf"}
        arguments = []
        for source, target in mounts.items():
            arguments += ["-v", f"{root / source}:{target}:ro"]
        try:
            # The node secret the development Vector checks on every event (the telemetry proof), read from its container and never printed.
            global STATUS_TOKEN
            token = STATUS_TOKEN = run("docker", "exec", container("vector"), "printenv", "EDGE_STATUS_TOKEN").stdout.strip()
            run("docker", "run", "-d", "--name", CELL, "--network", NETWORK, "-e", "EDGE_RUNTIME_FILE=/var/lib/cdnfoundry/runtime/active.json", "-e", f"EDGE_STATUS_TOKEN={token}",
                "-v", f"{runtime}:/var/lib/cdnfoundry/runtime/active.json:ro", "-v", f"{temporary / 'tls.crt'}:/run/edge/tls.crt:ro", "-v", f"{temporary / 'tls.key'}:/run/edge/tls.key:ro",
                *arguments, "--tmpfs", "/var/cache/nginx:rw,noexec,nosuid,size=64m,mode=0777", IMAGE)
            ip = json.loads(run("docker", "inspect", CELL).stdout)[0]["NetworkSettings"]["Networks"][NETWORK]["IPAddress"]
            deadline = time.monotonic() + 60
            while time.monotonic() < deadline:
                try:
                    get(ip, "/ready")
                    break
                except OSError:
                    time.sleep(1)
            else:
                raise AssertionError(run("docker", "logs", CELL, check=False).stderr)
            report["baseline"] = drive(ip)
            apply_overlay()
            report["baseline guarantees"] = guarantees(ip, 0)
            if "clickhouse" in present:
                report["correlation"] = correlate(ip)
            for service in [name for name in MATRIX if name in present]:
                run("docker", "stop", "-t", "5", container(service))
                stopped.append(service)
                try:
                    report[f"{service} stopped"] = drive(ip)
                    report[f"{service} guarantees"] = guarantees(ip, len(stopped))
                finally:
                    run("docker", "start", container(service))
                    stopped.remove(service)
                wait_running(service)
            # A restarted cell reads its snapshot and lists from disk at once; the agent replays the overlay, which a restart empties.
            run("docker", "restart", "-t", "5", CELL)
            deadline = time.monotonic() + 60
            while True:
                try:
                    get(ip, "/ready")
                    break
                except OSError:
                    assert time.monotonic() < deadline, "the restarted cell did not return"
                    time.sleep(1)
            report["cell restart guarantees"] = guarantees(ip, 20, overlay=False)
            assert get(ip, "/", hostname="overlay.continuity.test")[0] == 200, "the overlay should be empty until the agent replays it"
            apply_overlay()
            assert get(ip, "/", hostname="overlay.continuity.test")[0] == 429, "the replayed overlay must limit again"
            logs = run("docker", "logs", CELL, check=False)
            assert "attempt to" not in logs.stdout + logs.stderr and "[emerg]" not in logs.stderr, (logs.stderr or logs.stdout)[-800:]
        finally:
            for service in stopped:
                run("docker", "start", container(service), check=False)
            run("docker", "rm", "-f", CELL, ORIGIN, check=False)
    for name, numbers in report.items():
        print(f"{name}: {numbers}")
    print("e2e serving continuity matrix passed for:", ", ".join(name.removesuffix(" stopped") for name in report if name.endswith(" stopped")))


if __name__ == "__main__":
    main()
