#!/usr/bin/env python3
"""Real authoritative DNS qualification through Laravel, PowerDNS, and DNSdist."""

from __future__ import annotations

import json
import os
import re
import secrets
import subprocess
import time
import urllib.error
import urllib.request
import uuid

BASE = os.environ.get("CDNF_BASE_URL", "http://localhost:8080").rstrip("/")
COMPOSE = os.environ.get("CDNF_COMPOSE_FILE", "compose.dev.yml")
ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "../.."))
RUN = f"{int(time.time())}-{secrets.token_hex(3)}"
EMAIL = f"e2e-{RUN}@example.test"
PASSWORD = f"e2e-{secrets.token_urlsafe(20)}"
ZONE = f"e2e-{RUN}.test"
REVERSE_ZONE = f"e2e-{RUN}.2.0.192.in-addr.arpa"


def call(method: str, path: str, payload: object | None = None, token: str | None = None) -> tuple[int, object]:
    headers = {"Accept": "application/json"}
    body = None
    if payload is not None:
        headers["Content-Type"] = "application/json"
        headers["Idempotency-Key"] = str(uuid.uuid4())
        body = json.dumps(payload).encode()
    if token:
        headers["Authorization"] = f"Bearer {token}"
    request = urllib.request.Request(BASE + path, data=body, headers=headers, method=method)
    try:
        with urllib.request.urlopen(request, timeout=15) as response:
            raw = response.read()
            return response.status, json.loads(raw) if raw else {}
    except urllib.error.HTTPError as error:
        raw = error.read()
        try:
            details = json.loads(raw) if raw else {}
        except json.JSONDecodeError:
            details = raw.decode(errors="replace")
        raise AssertionError(
            f"{method} {path} returned HTTP {error.code}: {details}"
        ) from error


def artisan(expression: str) -> None:
    subprocess.run(["docker", "compose", "-f", COMPOSE, "exec", "-T", "core", "php", "artisan", "tinker", f"--execute={expression}"], cwd=ROOT, check=True, timeout=30, stdout=subprocess.DEVNULL)


def quote(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def dig(owner: str, record_type: str, tcp: bool = False) -> str:
    command = ["dig", "@127.0.0.1", "-p", "1053", owner, record_type, "+short"]
    if tcp:
        command.append("+tcp")
    return subprocess.run(command, check=True, text=True, capture_output=True, timeout=10).stdout.strip()


def dig_authority(owner: str, record_type: str) -> str:
    return subprocess.run(["dig", "@127.0.0.1", "-p", "1053", owner, record_type, "+noall", "+authority"], check=True, text=True, capture_output=True, timeout=10).stdout.strip()


def negative_answer(owner: str, record_type: str, status: str) -> None:
    result = subprocess.run(["dig", "@127.0.0.1", "-p", "1053", owner, record_type,
                             "+noall", "+comments", "+authority"], check=True, text=True, capture_output=True, timeout=10).stdout
    assert f"status: {status}," in result and re.search(r"ANSWER: 0,", result), result
    flags = re.search(r"flags: ([^;]+);", result)
    assert flags and "aa" in flags[1].split(), "a negative answer must be authoritative"
    assert any(line.split()[0] == ZONE + "." and " SOA " in line.replace("\t", " ")
               for line in result.splitlines() if line and not line.startswith(";")), "negative answers must carry the zone's SOA"


def soa_serial() -> int:
    return int(dig(ZONE, "SOA").split()[2])


def compose(*arguments: str) -> None:
    subprocess.run(["docker", "compose", "-f", COMPOSE, *arguments], cwd=ROOT, check=True, timeout=300, stdout=subprocess.DEVNULL)


def runtime_queue_size(job_class: str | None = None) -> int:
    if job_class is None:
        command = ["LLEN", "laravel-database-queues:dns"]
        result = subprocess.run(["docker", "compose", "-f", COMPOSE, "exec", "-T", "redis", "valkey-cli", *command], cwd=ROOT, check=True, text=True, capture_output=True, timeout=10)
        return int(result.stdout.strip())

    command = ["--raw", "LRANGE", "laravel-database-queues:dns", "0", "-1"]
    result = subprocess.run(["docker", "compose", "-f", COMPOSE, "exec", "-T", "redis", "valkey-cli", *command], cwd=ROOT, check=True, text=True, capture_output=True, timeout=10)
    return sum(1 for line in result.stdout.splitlines() if line and json.loads(line).get("displayName") == job_class)


def wait_http() -> None:
    deadline = time.monotonic() + 60
    while time.monotonic() < deadline:
        try:
            status, _ = call("GET", "/api/health")
            if status == 200:
                return
        except (OSError, urllib.error.URLError, AssertionError):
            pass
        time.sleep(1)
    raise AssertionError("control plane did not recover")


def eventually(query: tuple[str, str], value: str) -> str:
    """A zone reaches the serving node by a pull, so an answer may trail the write by a few seconds."""
    deadline = time.monotonic() + 90
    output = ""
    while time.monotonic() < deadline:
        try:
            output = dig_authority(*query) if query[1] == "NS" else dig(*query)
            if value in output:
                return output
        except subprocess.SubprocessError:
            pass
        time.sleep(1)
    raise AssertionError((query, output))


def wait_dns(expected: str = "192.0.2.20") -> None:
    deadline = time.monotonic() + 90
    while time.monotonic() < deadline:
        try:
            if expected in dig(ZONE, "A"):
                return
        except subprocess.SubprocessError:
            pass
        time.sleep(0.5)
    raise AssertionError("authoritative DNS did not recover")


def wait_deployment(token: str, domain_id: int) -> None:
    deadline = time.monotonic() + 45
    while time.monotonic() < deadline:
        _, result = call("GET", f"/api/domains/{domain_id}/dns/deployment", token=token)
        deployments = result["data"]["deployments"]
        if deployments and all(item["status"] == "succeeded" and item["deployed_revision"] == result["data"]["desired_revision"] for item in deployments):
            return
        if any(item["status"] == "failed" for item in deployments):
            raise AssertionError(result)
        time.sleep(0.5)
    raise AssertionError("DNS deployment did not converge")


def wait_operation(token: str, operation_id: str, timeout: int = 30) -> dict[str, object]:
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        _, result = call("GET", f"/api/operations/{operation_id}", token=token)
        operation = result["data"]
        if operation["status"] == "succeeded":
            return operation
        if operation["status"] == "failed":
            raise AssertionError(operation)
        time.sleep(0.25)
    raise AssertionError(f"operation {operation_id} did not finish")


def main() -> None:
    artisan("App\\Models\\User::query()->create(['name'=>'E2E','email'=>" + quote(EMAIL) + ",'password'=>Illuminate\\Support\\Facades\\Hash::make(" + quote(PASSWORD) + "),'type'=>'admin']);")
    _, login = call("POST", "/api/auth/login", {"email": EMAIL, "password": PASSWORD, "device_name": "e2e-e2e"})
    token = login["data"]["token"]
    _, clusters = call("GET", "/api/admin/dns/clusters", token=token)
    cluster = next((item for item in clusters["data"] if item["api_url"] == "http://pdns-primary:8081"), None)
    if cluster is None:
        _, created = call("POST", "/api/admin/dns/clusters", {"name": f"e2e-{RUN}", "location": "e2e", "api_url": "http://pdns-primary:8081", "transfer_endpoint": "172.28.30.10:5300", "api_key": "pdns-dev-api-key", "server_id": "localhost", "nameservers": [{"hostname": "ns1.cdnf.test"}, {"hostname": "ns2.cdnf.test"}]}, token)
        cluster = created["data"]
        wait_operation(token, created["operation_id"])
        _, refreshed = call("GET", f"/api/admin/dns/clusters/{cluster['id']}", token=token)
        cluster = refreshed["data"]
    elif cluster["last_health_status"] != "healthy":
        _, testing = call("POST", f"/api/admin/dns/clusters/{cluster['id']}/test", {}, token)
        wait_operation(token, testing["data"]["id"])
        _, refreshed = call("GET", f"/api/admin/dns/clusters/{cluster['id']}", token=token)
        cluster = refreshed["data"]
    if not cluster["enabled"]:
        _, enabled = call("POST", f"/api/admin/dns/clusters/{cluster['id']}/enable", {}, token)
        wait_operation(token, enabled["operation_id"])
    settings = {
        "platform_domain": "cdnf.test", "proxy_hostname": "proxy.cdnf.test",
        "nameservers": [{"hostname": "ns1.cdnf.test", "ipv4": "8.8.8.8"}, {"hostname": "ns2.cdnf.test", "ipv4": "1.1.1.1"}],
        "soa_primary": "ns1.cdnf.test", "soa_mailbox": "hostmaster.cdnf.test", "soa_refresh": 3600, "soa_retry": 600, "soa_expire": 1209600, "soa_minimum_ttl": 300, "default_ttl": 300,
    }
    _, validated_settings = call("POST", "/api/admin/system/settings/dns/validate", settings, token)
    _, identity = call("PATCH", "/api/admin/system/settings/dns", settings | {"confirmation_token": validated_settings["data"]["confirmation_token"]}, token)
    completed_identity = wait_operation(token, identity["data"]["id"])
    assert completed_identity["result"]["targets"] == 1, completed_identity
    _, created_domain = call("POST", "/api/domains", {"name": ZONE}, token)
    domain_id = created_domain["data"]["id"]
    call("POST", f"/api/admin/domains/{domain_id}/force-verify", {}, token)
    call("POST", f"/api/domains/{domain_id}/activate", {}, token)
    records = [
        ("A", "@", "192.0.2.20", {}), ("AAAA", "@", "2001:db8::20", {}),
        ("CNAME", "alias", ZONE + ".", {}), ("MX", "@", "mail.example.net.", {"priority": 10}),
        ("TXT", "txt", "e2e-real-runtime", {}), ("NS", "delegated", "ns.example.net.", {}),
        ("CAA", "@", '0 issue "letsencrypt.org"', {}),
        ("SRV", "_sip._tcp", "sip.example.net.", {"priority": 10, "weight": 20, "port": 5060}),
    ]
    apex_a_id = None
    for record_type, name, content, extra in records:
        _, created_record = call("POST", f"/api/domains/{domain_id}/dns/records", {"type": record_type, "name": name, "content": content, "ttl": 60, **extra}, token)
        if record_type == "A" and name == "@":
            apex_a_id = created_record["data"]["id"]
    wait_deployment(token, domain_id)
    expected = {
        (ZONE, "A"): "192.0.2.20", (ZONE, "AAAA"): "2001:db8::20", (f"alias.{ZONE}", "CNAME"): ZONE + ".",
        (ZONE, "MX"): "10 mail.example.net.", (f"txt.{ZONE}", "TXT"): '"e2e-real-runtime"',
        (f"delegated.{ZONE}", "NS"): "ns.example.net.", (ZONE, "CAA"): '0 issue "letsencrypt.org"',
        (f"_sip._tcp.{ZONE}", "SRV"): "10 20 5060 sip.example.net.",
    }
    for query, value in expected.items():
        eventually(query, value)
    negative_answer(f"missing.{ZONE}", "A", "NXDOMAIN")
    negative_answer(f"txt.{ZONE}", "AAAA", "NOERROR")
    initial_serial = soa_serial()
    large_txt = [f"{index:02d}-" + "x" * 197 for index in range(8)]
    for content in large_txt:
        call("POST", f"/api/domains/{domain_id}/dns/records", {"type": "TXT", "name": "large", "content": content, "ttl": 60}, token)
    wait_deployment(token, domain_id)
    for content in large_txt:
        eventually((f"large.{ZONE}", "TXT"), '"' + content + '"')
    truncated = subprocess.run(["dig", "@127.0.0.1", "-p", "1053", f"large.{ZONE}", "TXT",
                                "+notcp", "+bufsize=512", "+ignore", "+noall", "+comments"],
                               check=True, text=True, capture_output=True, timeout=10).stdout
    flags = re.search(r"flags: ([^;]+);", truncated)
    assert flags and "tc" in flags[1].split(), "an oversized UDP response must signal truncation"
    tcp_answer = dig(f"large.{ZONE}", "TXT", tcp=True)
    assert all('"' + value + '"' in tcp_answer.splitlines() for value in large_txt), "TCP fallback must return the complete RRset"
    updated_serial = soa_serial()
    assert updated_serial > initial_serial, "zone replacement must advance the SOA serial"
    _, reverse_created = call("POST", "/api/domains", {"name": REVERSE_ZONE}, token)
    reverse_id = reverse_created["data"]["id"]
    call("POST", f"/api/admin/domains/{reverse_id}/force-verify", {}, token)
    call("POST", f"/api/domains/{reverse_id}/activate", {}, token)
    call("POST", f"/api/domains/{reverse_id}/dns/records", {"type": "PTR", "name": "20", "content": "target.example.net.", "ttl": 60}, token)
    wait_deployment(token, reverse_id)
    eventually((f"20.{REVERSE_ZONE}", "PTR"), "target.example.net.")
    assert "192.0.2.20" in dig(ZONE, "A", tcp=True)
    ipv6_transport = subprocess.run(["dig", "@::1", "-p", "1053", ZONE, "AAAA", "+short"], check=True, text=True, capture_output=True, timeout=10).stdout
    assert "2001:db8::20" in ipv6_transport

    compose("stop", "horizon")
    # A long-running topology may already contain an unrelated bounded
    # scheduler job. This checkpoint owns only DNS reconciliation work.
    assert runtime_queue_size("App\\Jobs\\ReconcileDnsZone") == 0
    for index in range(100):
        call("PATCH", f"/api/domains/{domain_id}/dns/records/{apex_a_id}", {"content": f"192.0.2.{(index % 200) + 21}"}, token)
    # The scheduler may independently queue its bounded platform-identity job
    # while Horizon is stopped; count only this domain-reconciliation class.
    queued_updates = runtime_queue_size("App\\Jobs\\ReconcileDnsZone")
    assert queued_updates == 1, f"expected one coalesced runtime job, found {queued_updates}"
    compose("start", "horizon")
    wait_deployment(token, domain_id)
    wait_dns("192.0.2.120")

    compose("stop", "core", "web", "horizon", "scheduler", "control-db", "redis")
    assert "192.0.2.120" in dig(ZONE, "A")
    compose("start", "control-db", "redis", "core", "web", "horizon", "scheduler")
    wait_http()
    compose("restart", "pdns-primary", "pdns-auth", "dnsdist", "horizon", "core")
    wait_http()
    wait_dns("192.0.2.120")
    assert "e2e-real-runtime" in dig(f"txt.{ZONE}", "TXT")
    assert soa_serial() >= updated_serial, "restart must not regress the SOA serial"
    print("dns_authoritative_e2e=passed types=9 ipv4_transport=passed ipv6_transport=passed negative_answers=passed udp_truncation_tcp=passed monotonic_serial=passed coalesced_updates=100:1 control_outage=passed restart=passed")


if __name__ == "__main__":
    try:
        main()
    finally:
        compose("start", "control-db", "redis", "core", "web", "horizon", "scheduler", "pdns-primary", "pdns-auth", "dnsdist")
        wait_http()
        artisan("foreach(App\\Models\\Domain::query()->whereIn('name',[" + quote(ZONE) + "," + quote(REVERSE_ZONE) + "])->get() as $d){foreach(App\\Models\\DnsCluster::all() as $c){try{app(App\\Support\\PowerDnsClient::class)->deleteZone($c,$d->name);}catch(Throwable $e){}} $d->delete();} App\\Models\\User::query()->where('email'," + quote(EMAIL) + ")->delete();")
