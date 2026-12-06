#!/usr/bin/env python3
"""Read-only public staging health and authoritative DNS probes; no browser access.

This is a focused installation check, not the full staging or production gate.
It never creates application data, runs migrations, or changes host services.
"""

from __future__ import annotations

import argparse
import ipaddress
import json
import os
import re
import secrets
import subprocess
import tempfile
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path

from staging_traffic import probe as edge_probe


def https_origin(value: str) -> str:
    parsed = urllib.parse.urlsplit(value)
    if (
        parsed.scheme != "https"
        or not parsed.hostname
        or parsed.username is not None
        or parsed.password is not None
        or parsed.path not in {"", "/"}
        or parsed.query
        or parsed.fragment
    ):
        raise argparse.ArgumentTypeError("Use an HTTPS origin without credentials, path or query")
    return value.rstrip("/")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def check_http(url: str, expected: int, bare_denial: bool = False) -> dict:
    opener = urllib.request.build_opener(NoRedirect())
    request = urllib.request.Request(url, headers={"Accept": "application/json"})
    try:
        response = opener.open(request, timeout=20)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        status = response.code
        raw = response.read(65537)
        if len(raw) > 65536:
            raise ValueError("Response exceeded 64 KiB")
        if status != expected:
            raise ValueError(f"Expected HTTP {expected}, observed {status}")
        if bare_denial:
            if (raw.strip() != b"Forbidden" or "no-store" not in response.headers.get("Cache-Control", "")
                    or response.headers.get("Set-Cookie") or response.headers.get("Location")):
                raise ValueError("Expected a bare, uncacheable management denial without cookies or redirect")
        elif not isinstance(json.loads(raw), dict):
            raise ValueError("Expected a JSON object")
    return {"status": status, "tls_verified": True}


def check_dns(server: str, zone: str, tcp: bool) -> dict:
    result = subprocess.run(
        ["dig", "@" + server, zone, "SOA", "+time=3", "+tries=1", "+noall",
         "+comments", "+answer", "+ignore", "+tcp" if tcp else "+notcp"],
        capture_output=True, text=True, timeout=10, check=True,
    )
    header = next((line for line in result.stdout.splitlines() if "flags:" in line), "")
    flags = header.split("flags:", 1)[-1].split(";", 1)[0].split()
    if "status: NOERROR" not in result.stdout or "aa" not in flags or "tc" in flags:
        raise ValueError("Expected an authoritative, untruncated NOERROR response")
    answers = [line.split() for line in result.stdout.splitlines() if line and not line.startswith(";")]
    soa = [row for row in answers if len(row) == 11 and row[3] == "SOA"]
    if len(soa) != 1 or soa[0][0].lower().rstrip(".") != zone:
        raise ValueError("Expected one SOA for the requested zone")
    return {"server": server, "transport": "tcp" if tcp else "udp", "serial": int(soa[0][6])}


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--control", type=https_origin, required=True)
    parser.add_argument("--grafana", type=https_origin, required=True)
    parser.add_argument("--management-access", choices=["allowed", "denied"], default="allowed",
                        help="Whether this probe source is in the management allowlist; denied verifies the gateway's bare 403 boundary")
    parser.add_argument("--zone")
    parser.add_argument("--dns-server", action="append", default=[], type=ipaddress.ip_address)
    parser.add_argument("--edge-hostname")
    parser.add_argument("--edge", action="append", default=[], type=ipaddress.ip_address)
    parser.add_argument("--cache-path")
    parser.add_argument("--origin-probe-prefix")
    parser.add_argument("--origin-expected-status", type=int, choices=[200, 204], default=200)
    parser.add_argument("--report", type=Path, required=True)
    args = parser.parse_args()
    if bool(args.zone) != bool(args.dns_server) or len(args.dns_server) > 8:
        parser.error("Supply a zone and 1–8 DNS servers together")
    zone = (args.zone or "").lower().rstrip(".")
    if zone and not re.fullmatch(r"(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}", zone):
        parser.error("Use a canonical public DNS zone")
    edge_options = bool(args.edge_hostname or args.edge or args.cache_path or args.origin_probe_prefix)
    if edge_options and not (args.edge_hostname and args.edge and args.cache_path and args.origin_probe_prefix):
        parser.error("Supply edge hostname, 1–8 edge addresses, cache path, and origin probe prefix together")
    if len(args.edge) > 8 or (args.edge_hostname and not re.fullmatch(r"[a-z0-9.-]{1,253}", args.edge_hostname, re.I)):
        parser.error("Use 1–8 edge addresses and a DNS hostname")
    for path in (args.cache_path, args.origin_probe_prefix):
        if path is not None and (not path.startswith("/") or any(character in path for character in "?#\r\n")):
            parser.error("Use paths without queries, fragments, or newlines")
    checks = []

    def record(name, operation):
        try:
            checks.append({"check": name, "outcome": "passed", "actual": operation()})
        except Exception as error:
            # Exception text and response bodies may contain deployment details.
            checks.append({"check": name, "outcome": "failed", "error_type": type(error).__name__})
        print(name, checks[-1]["outcome"], flush=True)

    for path in ["/api/health", "/api/ready"]:
        record(path, lambda path=path: check_http(args.control + path, 200))
    if args.management_access == "denied":
        record("grafana-management-denial", lambda: check_http(args.grafana + "/api/health", 403, bare_denial=True))
        record("admin-management-denial", lambda: check_http(args.control + "/api/admin/system/health", 403, bare_denial=True))
    else:
        record("grafana-health", lambda: check_http(args.grafana + "/api/health", 200))
        record("admin-requires-auth", lambda: check_http(args.control + "/api/admin/system/health", 401))
    for server in args.dns_server:
        for tcp in [False, True]:
            record(f"dns-{server}-{'tcp' if tcp else 'udp'}", lambda server=server, tcp=tcp: check_dns(str(server), zone, tcp))
    dns = [row for row in checks if row["check"].startswith("dns-")]
    if dns and all(row["outcome"] == "passed" for row in dns):
        checks.append({"check": "dns-serial-parity", "outcome": "passed" if len({row["actual"]["serial"] for row in dns}) == 1 else "failed"})
    for address in args.edge:
        def cache_path(address=address):
            samples = [edge_probe(args.edge_hostname, str(address), args.cache_path, "https") for _ in range(4)]
            if any(sample["status"] != 200 or not sample["tls_verified"] for sample in samples):
                raise ValueError("Verified TLS or cache resource failed")
            if len({sample["body_sha256"] for sample in samples}) != 1 or not any(sample["cache"] == "HIT" for sample in samples):
                raise ValueError("Cache hit path did not return the stable resource")
            return {"tls_verified": True, "certificate_sha256": samples[0]["certificate_sha256"],
                    "cache_statuses": [sample["cache"] for sample in samples]}

        record(f"tls-cache-{address}", cache_path)

        def origin_path(address=address):
            path = args.origin_probe_prefix.rstrip("/") + "/" + secrets.token_hex(8)
            sample = edge_probe(args.edge_hostname, str(address), path, "https")
            if sample["status"] != args.origin_expected_status or sample["cache"] not in {"MISS", "BYPASS"}:
                raise ValueError("Fresh origin fetch path failed")
            return {"status": sample["status"], "cache": sample["cache"], "tls_verified": sample["tls_verified"]}

        record(f"origin-fetch-{address}", origin_path)
    passed = all(row["outcome"] == "passed" for row in checks)
    report = {"scope": "public health/authentication, authoritative DNS, and optional verified edge TLS/cache/origin paths",
              "management_access": args.management_access,
              "recorded_at": datetime.now(timezone.utc).isoformat(), "outcome": "passed" if passed else "failed", "checks": checks}
    args.report.parent.mkdir(parents=True, exist_ok=True)
    descriptor, candidate = tempfile.mkstemp(prefix=".staging-health-", dir=args.report.parent)
    try:
        with os.fdopen(descriptor, "w") as stream:
            json.dump(report, stream, indent=2)
            stream.write("\n")
        os.replace(candidate, args.report)
    finally:
        Path(candidate).unlink(missing_ok=True)
    return 0 if passed else 1


if __name__ == "__main__":
    raise SystemExit(main())
