#!/usr/bin/env python3
"""Real-runtime qualification that one noisy client is contained on its own and that the cell reports how many clients took part.

A cell runs the real image with deliberately tight per-client limits, so a client that sends requests quickly causes
`client_rate_exceeded` events, which are escalating events. One client is contained after it crosses the per-client threshold,
other clients and other domains are untouched, and the cell's report to the agent says how many distinct clients caused the
events. With --control-plane it also submits the real cell summaries through the deployed report action, checking that 1,000
requests from one client leave the domain normal and 500 clients tighten it. The HTTP heartbeat transport is tested separately.
"""

import argparse
import base64
import json
import secrets
import pathlib
import socket
import sys
import tempfile
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from ipv6_rate_limit_keys import address, proxy_header  # noqa: E402
from managed_waf import IMAGE, NETWORK, host, run  # noqa: E402
from telemetry_analytics import artisan, php_string  # noqa: E402

CELL = "cdnf-e2e-containment"
ORIGIN = "cdnf-e2e-containment-origin"


def fetch(cell_ip: str, hostname: str, source: str, headers: dict | None = None) -> tuple[int, str]:
    """One request from `source`: its status and the security reason the cell gave. Pass a dict to also receive the response headers."""
    request = f"GET / HTTP/1.1\r\nHost: {hostname}\r\nConnection: close\r\n\r\n".encode()
    with socket.create_connection((cell_ip, 8081), timeout=10) as connection:
        connection.sendall(proxy_header(source) + request)
        data = b""
        while b"\r\n\r\n" not in data:
            chunk = connection.recv(4096)
            if not chunk:
                break
            data += chunk
    head = data.split(b"\r\n\r\n", 1)[0].decode("latin1")
    reason = next((line.split(":", 1)[1].strip() for line in head.split("\r\n") if line.lower().startswith("x-cdnf-security-reason:")), "")
    if headers is not None:
        headers.update({line.split(":", 1)[0].lower(): line.split(":", 1)[1].strip() for line in head.split("\r\n")[1:] if ":" in line})
    return int(head.split(" ", 2)[1]), reason


def domain(name: str, identifier: int, origin_ip: str) -> dict:
    config = host("off", False, 0, origin_ip)
    config["domain"], config["domain_id"] = name, identifier
    # One request per second and a burst of one: a client that sends more is refused with client_rate_exceeded.
    config["security"]["limits"].update({"requests_per_second": 1, "request_burst": 1, "connections_per_client": 256, "connections_per_domain": 100000})
    return config


def evidence(name: str, domain_id: int) -> list[dict]:
    result = run("docker", "exec", name, "wget", "-q", "-O-", "--header=X-Edge-Status-Token: e2e", "http://127.0.0.1:9080/passive-failures")
    return [event for event in json.loads(result.stdout)["security"] if event["domain_id"] == domain_id]


def flood(cell_ip: str, hostname: str, source: str, requests: int) -> list[tuple[int, str]]:
    return [fetch(cell_ip, hostname, source) for _ in range(requests)]


def control_fixture() -> dict:
    zone = f"containment-{secrets.token_hex(8)}.test"
    value = artisan(
        "echo Illuminate\\Support\\Facades\\DB::transaction(function(){"
        "$d=App\\Models\\Domain::query()->create(['name'=>" + php_string(zone)
        + ",'display_name'=>'Containment fixture','lifecycle_state'=>'active','revision'=>1,"
        + "'security_settings'=>['quarantine_policy'=>'automatic']+App\\Support\\SecurityConfig::defaults()]);"
        + "$e=App\\Models\\Edge::query()->create(['name'=>" + php_string(zone) + ",'country_code'=>'DE','continent_code'=>'EU']);"
        + "$c=$e->cells()->create(['slot'=>1,'status'=>'ready']);"
        + "App\\Models\\DomainEdgeCell::query()->create(['domain_id'=>$d->id,'edge_id'=>$e->id,'replica'=>1,'active_cell_id'=>$c->id,'desired_revision'=>1,'state'=>'active']);"
        + "$d->dnsRecords()->create(['name'=>'noisy.'.$d->name,'type'=>'A','content'=>'192.0.2.1','content_hash'=>hash('sha256','192.0.2.1'),'ttl'=>60,'mode'=>'proxied','origin'=>['host'=>'192.0.2.1','port'=>80,'scheme'=>'http']]);"
        + "return json_encode(['domain_id'=>$d->id,'edge_id'=>$e->id,'zone'=>$d->name]);});"
    )
    return json.loads(value.splitlines()[-1])


def submit_report(fixture: dict, events: list[dict], expected: set[str]) -> None:
    encoded = base64.b64encode(json.dumps(events).encode()).decode()
    state = artisan(
        "$e=App\\Models\\Edge::query()->findOrFail(" + php_string(fixture['edge_id']) + ");"
        + "foreach(json_decode(base64_decode('" + encoded + "'),true) as $event){App\\Actions\\RecordSecurityReport::execute($e,$event);}"
        + "$d=App\\Models\\Domain::query()->findOrFail(" + str(fixture['domain_id']) + ");echo $d->automatic_security_state;"
    ).splitlines()[-1]
    assert state in expected, (state, expected)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--control-plane", action="store_true", help="qualify single-client versus 500-client escalation using generated control-plane state")
    args = parser.parse_args()
    global CELL, ORIGIN
    if args.control_plane:
        CELL += "-control"
        ORIGIN += "-control"
    fixture = control_fixture() if args.control_plane else None
    identifier = fixture["domain_id"] if fixture else 401
    noisy_hostname = "noisy." + fixture["zone"] if fixture else "noisy.contain.test"
    quiet_hostname = "quiet." + fixture["zone"] if fixture else "quiet.contain.test"
    run("docker", "rm", "-f", ORIGIN, CELL, check=False)
    run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "nginx:1.30.3-alpine")
    origin_ip = address(ORIGIN)
    subnet = json.loads(run("docker", "network", "inspect", NETWORK).stdout)[0]["IPAM"]["Config"][0]["Subnet"]
    with tempfile.TemporaryDirectory(prefix="cdnf-e2e-contain-") as directory:
        temporary = pathlib.Path(directory)
        temporary.chmod(0o755)
        hosts = {noisy_hostname: domain(noisy_hostname, identifier, origin_ip), quiet_hostname: domain(quiet_hostname, 402, origin_ip)}
        runtime = temporary / "runtime.json"
        runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "e2e-contain-1", "certificates": {}, "hosts": hosts}))
        runtime.chmod(0o644)
        run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=contain.test",
            "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
        for item in (temporary / "tls.key", temporary / "tls.crt"):
            item.chmod(0o644)
        try:
            run("docker", "run", "-d", "--name", CELL, "--network", NETWORK,
                "-e", "EDGE_RUNTIME_FILE=/var/lib/cdnfoundry/runtime/active.json", "-e", "EDGE_STATUS_TOKEN=e2e",
                "-e", f"EDGE_PROXY_PROTOCOL_TRUSTED_CIDRS={subnet}",
                "-v", f"{runtime}:/var/lib/cdnfoundry/runtime/active.json:ro",
                "-v", f"{temporary / 'tls.crt'}:/run/edge/tls.crt:ro", "-v", f"{temporary / 'tls.key'}:/run/edge/tls.key:ro",
                "--tmpfs", "/var/cache/nginx:rw,noexec,nosuid,size=64m,mode=0777", IMAGE)
            ip = address(CELL)
            deadline = time.monotonic() + 60
            while time.monotonic() < deadline:
                try:
                    if fetch(ip, quiet_hostname, "198.51.100.250")[0] == 200:
                        break
                except OSError:
                    pass
                time.sleep(1)
            else:
                raise AssertionError(run("docker", "logs", CELL, check=False).stderr)
            time.sleep(1.2)

            # One client sends far more than it may. It first meets the per-client limit, then is contained outright.
            started = time.monotonic()
            results = flood(ip, noisy_hostname, "203.0.113.10", 120)
            reasons = [reason for _, reason in results]
            assert "client_rate_exceeded" in reasons, reasons
            assert reasons[-1] == "client_temporarily_blocked", f"the client was never contained: {set(reasons)}"
            contained_at = reasons.index("client_temporarily_blocked")
            assert all(reason == "client_temporarily_blocked" for reason in reasons[contained_at:]), "a contained client got through again"
            assert all(status == 429 for status, reason in results if reason)
            assert time.monotonic() - started < 10, "single-client containment exceeded ten seconds"
            # A contained client is told how long to wait: the time left on its block, a positive whole number of seconds.
            contained_headers: dict = {}
            assert fetch(ip, noisy_hostname, "203.0.113.10", contained_headers) == (429, "client_temporarily_blocked")
            assert contained_headers.get("retry-after", "").isdigit() and int(contained_headers["retry-after"]) >= 1, contained_headers
            if fixture:
                for _ in range(880):
                    time.sleep(0.015)
                    assert fetch(ip, noisy_hostname, "203.0.113.10") == (429, "client_temporarily_blocked")

            # The containment is the client's alone: another client of the same domain is served, and so is this client elsewhere.
            time.sleep(1.2)
            assert fetch(ip, noisy_hostname, "203.0.113.11") == (200, ""), "another client of the domain was affected"
            time.sleep(1.2)
            assert fetch(ip, quiet_hostname, "203.0.113.10") == (200, ""), "the ban followed the client to another domain"

            # One client, however loud, is one client in the evidence the cell reports.
            events = evidence(CELL, identifier)
            assert events and all(event["clients"] == 1 for event in events), events
            assert any(event["reason_code"] == "client_rate_exceeded" for event in events)

            if fixture:
                submit_report(fixture, events, {"normal"})

            # A client counts under its IPv6 prefix: its other addresses are contained with it, and another /64 is not.
            flood(ip, quiet_hostname, "2001:db8:77:1::1", 120)
            assert fetch(ip, quiet_hostname, "2001:db8:77:1:aaaa::2")[1] == "client_temporarily_blocked"
            time.sleep(1.2)
            assert fetch(ip, quiet_hostname, "2001:db8:77:2::1") == (200, "")

            # Many clients each causing a few events is what the report must show as many distinct clients.
            for index in range(500 if fixture else 12):
                time.sleep(0.08 if fixture else 0.25)
                source = f"198.18.{index // 250}.{index % 250 + 1}"
                for _ in range(6):
                    fetch(ip, noisy_hostname, source)
            events = evidence(CELL, identifier)
            assert max(event["clients"] for event in events) >= 10, events
            if fixture:
                assert max(event["clients"] for event in events) == 16, events
                submit_report(fixture, events, {"suspected", "restricted"})
            log = run("docker", "logs", CELL, check=False)
            assert "attempt to" not in log.stdout + log.stderr, log.stderr[-800:]
        finally:
            run("docker", "rm", "-f", ORIGIN, CELL, check=False)
            if fixture:
                artisan("App\\Models\\Domain::query()->whereKey(" + str(fixture["domain_id"]) + ")->delete();App\\Models\\Edge::query()->whereKey(" + php_string(fixture["edge_id"]) + ")->delete();")
    if fixture:
        print(json.dumps({"single_client_requests": 1000, "distributed_clients": 500, "reported_client_cap": 16, "control_report_action": "passed", "http_heartbeat_transport": "not_exercised_here"}))
    print("e2e client containment qualification passed")


if __name__ == "__main__":
    main()
