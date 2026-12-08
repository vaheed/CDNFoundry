#!/usr/bin/env python3
"""Real managed-WAF corpus, bounds, isolation, and telemetry qualification."""

import json
import os
import pathlib
import re
import subprocess
import tempfile
import time
from concurrent.futures import ThreadPoolExecutor

ROOT = pathlib.Path(__file__).resolve().parents[2]
IMAGE = os.environ.get("CDNF_WAF_IMAGE", "cdnfoundry/edge-runtime:waf-qualification")
CELL = "cdnf-e2e-waf"
ORIGIN = "cdnf-e2e-origin"
NETWORK = os.environ.get("CDNF_EDGE_NETWORK", "cdnfoundry-dev_edge")


def run(*args: str, check: bool = True, input_text: str | None = None) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(args, cwd=ROOT, check=False, text=True, capture_output=True, input=input_text)
    if check and result.returncode:
        raise RuntimeError(f"command failed: {' '.join(args)}\n{result.stdout}\n{result.stderr}")
    return result


def request(host: str, path: str = "/", body: str | None = None) -> str:
    command = ["docker", "exec"]
    if body is not None:
        command.append("-i")
    command += [CELL, "wget", "-T", "5", "-S", "-O-", f"--header=Host: {host}"]
    if body is not None:
        command += ["--header=Content-Type: application/json", "--post-file=/dev/stdin"]
    command.append(f"http://127.0.0.1:8080{path}")
    result = run(*command, check=False, input_text=body)
    return result.stderr + result.stdout


def host(profile: str, blocking: bool, body_limit: int, origin_ip: str, exclusions: list[dict] | None = None) -> dict:
    return {
        "domain": f"{profile}.waf.test", "domain_id": {"off": 90, "monitor": 91, "balanced": 92, "strict": 93}[profile],
        "revision": 1, "settings": {"enabled": True},
        "cache": {"enabled": False, "epoch": 1},
        "compression": {"profile_name": "off", "maximum_active_requests": 0},
        "security": {
            "state": "normal", "allowed_methods": ["GET", "HEAD", "POST"], "trusted_proxy_cidrs": [],
            "limits": {"maximum_header_size": 32768, "maximum_request_body_size": 8388608,
                       "requests_per_second": 1000, "request_burst": 1000,
                       "connections_per_client": 64, "connections_per_domain": 512},
            "rules": [],
        },
        "waf": {
            "name": profile, "paranoia_level": 0 if profile == "off" else (2 if profile == "strict" else 1),
            "inbound_threshold": 3 if profile == "strict" else 5, "outbound_threshold": 4,
            "body_limit_bytes": body_limit, "blocking": blocking,
            "ruleset": "owasp-crs/4.30.0-modsecurity/3.0.17", "exclusions": exclusions or [],
        },
        "origin": {
            "host": origin_ip, "port": 80, "scheme": "http", "host_header": "waf-origin",
            "sni": None, "verify_tls": False, "connect_timeout_ms": 500, "response_timeout_ms": 2000,
            "retry_count": 0, "websocket": False, "health_check": None,
            "private_allowlist": ["172.16.0.0/12"], "blocked_networks": [], "blocked_addresses": [],
        },
    }


def main() -> None:
    run("docker", "rm", "-f", CELL, ORIGIN, check=False)
    run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "nginx:1.30.3-alpine")
    origin_ip = json.loads(run("docker", "inspect", ORIGIN).stdout)[0]["NetworkSettings"]["Networks"][NETWORK]["IPAddress"]
    with tempfile.TemporaryDirectory(prefix="cdnf-e2e-waf-") as directory:
        temporary = pathlib.Path(directory)
        temporary.chmod(0o755)
        # A stale runtime file may still carry exclusions; none may weaken CRS.
        exclusion = [
            {"id": 7, "dimension": "parameter", "value": "skip", "rule_id": 941100, "expires_at": 4102444800},
            {"id": 8, "dimension": "rule", "value": "any", "rule_id": 941100, "expires_at": 4102444800},
        ]
        hosts = {
            "off.waf.test": host("off", False, 0, origin_ip),
            "monitor.waf.test": host("monitor", False, 1048576, origin_ip),
            "balanced.waf.test": host("balanced", True, 1048576, origin_ip, exclusion),
            "strict.waf.test": host("strict", True, 262144, origin_ip),
        }
        runtime = temporary / "runtime.json"
        runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "e2e-generation-1", "certificates": {}, "hosts": hosts}))
        runtime.chmod(0o644)
        run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
            "-subj", "/CN=waf.test", "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
        for item in (temporary / "tls.key", temporary / "tls.crt"):
            item.chmod(0o644)
        run("docker", "run", "-d", "--name", CELL, "--network", NETWORK,
            "-e", "EDGE_RUNTIME_FILE=/var/lib/cdnfoundry/runtime/active.json", "-e", "EDGE_STATUS_TOKEN=e2e",
            # The assertions read access-log rows from the container log.
            "-e", "EDGE_ACCESS_LOG_STDOUT=true",
            "-v", f"{runtime}:/var/lib/cdnfoundry/runtime/active.json:ro",
            "-v", f"{temporary / 'tls.crt'}:/run/edge/tls.crt:ro", "-v", f"{temporary / 'tls.key'}:/run/edge/tls.key:ro",
            "--tmpfs", "/var/cache/nginx:rw,noexec,nosuid,size=64m,mode=0777", IMAGE)
        try:
            configuration = run("docker", "exec", CELL, "sh", "-c", "if test -f /var/lib/nginx/tmp/nginx-without-syslog.conf; then openresty -t -c /var/lib/nginx/tmp/nginx-without-syslog.conf; else openresty -t; fi", check=False)
            if configuration.returncode:
                logs = run("docker", "logs", CELL, check=False)
                raise RuntimeError(
                    f"edge runtime configuration failed\n{configuration.stdout}{configuration.stderr}"
                    f"{logs.stdout}{logs.stderr}"
                )
            crs = run("docker", "exec", CELL, "sh", "-ec",
                      "test -s /etc/cdnfoundry/crs/rules/REQUEST-941-APPLICATION-ATTACK-XSS.conf && "
                      "grep -q 'id:941100' /etc/cdnfoundry/crs/rules/REQUEST-941-APPLICATION-ATTACK-XSS.conf")
            assert crs.returncode == 0
            # The rule catalog the panel tunes, and the ids a score carries back, must cover exactly the rules that add points.
            rules = run("docker", "exec", CELL, "sh", "-c", "cat /etc/cdnfoundry/crs/rules/REQUEST-9*.conf").stdout.replace("\\\n", " ")
            blocks: list[str] = []
            for line in (line.strip() for line in rules.splitlines()):
                if line.startswith(("SecRule ", "SecAction ")):
                    if re.search(r"\bid:\d+", line) or not blocks:
                        blocks.append(line)
                    else:  # a link of the chain above
                        blocks[-1] += " " + line
            adding = {int(re.search(r"\bid:(\d+)", block).group(1)): block for block in blocks if re.search(r"setvar:'?tx\.inbound_anomaly_score_pl\d=\+", block)}
            unnamed = [rule for rule, block in adding.items() if "tx.cdnf_matched=" not in block]
            assert not unnamed, f"rules add points without naming themselves: {unnamed}"
            catalog = {rule["id"] for rule in json.loads((ROOT / "core/resources/contracts/crs-rules.json").read_text())["rules"]}
            # An update candidate may add rules (they are enforced, and listed for tuning from the next platform release) but never drop one.
            if os.environ.get("CDNF_WAF_CANDIDATE") == "true":
                assert catalog <= set(adding), f"the candidate drops rules a domain can tune: {sorted(catalog - set(adding))}"
            else:
                assert catalog == set(adding), f"catalog differs from the image: missing {sorted(set(adding) - catalog)}, unknown {sorted(catalog - set(adding))}"
            attack = "/?q=%3Cscript%3Ealert(1)%3C/script%3E"
            # The container was just started: wait for the cell to listen instead of racing its startup.
            deadline = time.monotonic() + 60
            first = request("off.waf.test", attack)
            while "200 OK" not in first and time.monotonic() < deadline:
                time.sleep(1)
                first = request("off.waf.test", attack)
            assert "200 OK" in first, first
            assert "200 OK" in request("balanced.waf.test", "/?clean=1")
            monitor = request("monitor.waf.test", attack)
            assert "200 OK" in monitor, monitor
            blocked = request("balanced.waf.test", attack)
            assert "403 Forbidden" in blocked, blocked
            assert "403 Forbidden" in request("strict.waf.test", "/?id=1%20union%20select%20password")
            for bypass in ("/?skip=1&q=%3Cscript%3E", "/?q=%3Cscript%3E&skip=", "/?other=1&q=%3Cscript%3Ealert(1)%3C/script%3E"):
                excluded = request("balanced.waf.test", bypass)
                assert "403 Forbidden" in excluded, (bypass, excluded)
            assert "400 Bad Request" in request("balanced.waf.test", "/", '{"broken":')
            assert "413 Request Entity Too Large" in request("strict.waf.test", "/", "x" * 262145)

            with ThreadPoolExecutor(max_workers=24) as executor:
                waf_results = list(executor.map(lambda _: request("balanced.waf.test", attack), range(48)))
                healthy_results = list(executor.map(lambda _: request("off.waf.test", "/"), range(48)))
            # A client that keeps sending attacks is first blocked by the WAF and, after 20 blocked requests in a minute, contained by
            # the cell (429). Either way no attack is served.
            assert all("403 Forbidden" in result or "429 Too Many Requests" in result for result in waf_results)
            assert sum("403 Forbidden" in result for result in waf_results) >= 10
            assert all("200 OK" in result for result in healthy_results)

            logs = run("docker", "logs", CELL).stdout + run("docker", "logs", CELL).stderr
            assert '"waf_profile":"monitor"' in logs and '"waf_action":"monitor"' in logs
            assert '"domain_id":,' not in logs and '"asn":,' not in logs, "an internal hop logged a line that is not valid JSON"
            balanced = [json.loads(line) for line in logs.splitlines() if line.startswith("{") and '"waf_profile":"balanced"' in line]
            blocks = [row for row in balanced if row["waf_action"] == "block"]
            assert blocks and all(row["status"] == 403 and row["waf_rule_id"] != 0 and row["waf_score"] > 0
                                  and row["security_action"] == "block" and row["security_reason"] == "waf_block" for row in blocks), balanced[:3]
            passed = [row for row in balanced if row["status"] == 200]
            assert passed and all(row["waf_action"] == "pass" and row["waf_rule_id"] == 0 for row in passed), balanced[:3]
            assert not any(row["waf_action"] == "inspect" for row in balanced)
            # Every inspected request names the rule set and engine that judged it; an uninspected one names none.
            assert all(re.fullmatch(r"crs [0-9a-f]{12} modsecurity [0-9a-f]{12}", row["waf_engine"]) for row in blocks + passed), balanced[:3]
            assert all(json.loads(line)["waf_engine"] == "" for line in logs.splitlines() if line.startswith("{") and '"waf_profile":"off"' in line)
            assert "---A--" in logs and "---H--" in logs and "---Z--" in logs
            assert '"waf_exclusion_id":0' in logs and '"waf_exclusion_id":7' not in logs and '"waf_body_limit":"exceeded"' in logs
            leaked = [line for line in logs.splitlines() if not line.startswith("{") and ("alert(1)" in line or '{"broken":' in line)]
            assert not leaked, "\n".join(leaked[:5])
        finally:
            run("docker", "rm", "-f", CELL, ORIGIN, check=False)
    print("e2e managed WAF runtime qualification passed")


if __name__ == "__main__":
    main()
