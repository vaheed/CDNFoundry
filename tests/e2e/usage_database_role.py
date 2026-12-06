#!/usr/bin/env python3
"""Real-runtime qualification of the Fleet `usage` role.

Fleet renders the bundle of a usage node from the checkout's real production Compose file. The bundle's `usage-db` service runs on
the real PostgreSQL image with the fleet certificate, and the control plane's own image connects to it. The run proves that:
  - the server only accepts TLS: a plain connection is refused;
  - a client whose address is not in the rendered access list is refused, and one that is listed is accepted;
  - a wrong password is refused;
  - `cdnf:usage:migrate` creates the usage tables over a verified TLS connection (`verify-full` against the fleet CA);
  - a client that does not trust the fleet CA is refused;
  - the migration is repeatable.
The published listener is replaced by the container network for the run, so the run never binds a host port.
"""

import ipaddress
import json
import pathlib
import subprocess
import sys
import tempfile
import time
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))
from cdnfoundry_fleet.render import Renderer  # noqa: E402
from cdnfoundry_fleet.state import FleetState  # noqa: E402


def run(*args: str, cwd: pathlib.Path = ROOT, check: bool = True, timeout: int = 300) -> subprocess.CompletedProcess:
    result = subprocess.run(list(args), capture_output=True, text=True, cwd=cwd, timeout=timeout)
    if check and result.returncode:
        raise RuntimeError(f"{' '.join(args[:5])} failed: {result.stderr[-1200:]}{result.stdout[-400:]}")
    return result


def main() -> None:
    work = pathlib.Path(tempfile.mkdtemp(prefix="cdnf-usage-role-"))
    store = FleetState(work / "state")
    with store.locked():
        store.init({"operator_domain": "ops.example.com", "platform_domain": "example.net", "release": "v1.2.1", "acme_email": "ops@example.com"})
        for name, role, address in (("control-1", "control", "192.0.2.10"), ("usage-1", "usage", "192.0.2.11")):
            store.add_node(store.load(), {"name": name, "role": role, "region": "eu", "location": name, "public_ipv4": address, "bind_ipv4": "0.0.0.0"})
    state = store.load()
    hostname = state["nodes"]["usage-1"]["hostname"]
    password = store.read_secret("usage-db-password", node="usage-1")
    Renderer(ROOT, store, work / "bundles").render(state, node_name="usage-1")
    bundle = work / "bundles" / "usage-1"
    # The run reaches the database over the container network, so the host listener is dropped from this copy only.
    (bundle / "override.yml").write_text("services:\n  usage-db:\n    ports: !reset []\n")
    project = f"cdnf-usage-role-{uuid.uuid4().hex[:8]}"
    compose = ["docker", "compose", "-p", project, "--env-file", ".env.prod", "-f", "compose.yml", "-f", "override.yml", "--profile", "usage"]
    config = json.loads(run("docker", "compose", "-f", "compose.dev.yml", "config", "--format", "json").stdout)
    vendor = config["volumes"]["core-vendor"]["name"]
    postgres = config["services"]["control-db"]["image"]
    try:
        run(*compose, "up", "-d", "--wait", "--wait-timeout", "120", cwd=bundle, timeout=240)
        container = run(*compose, "ps", "-q", "usage-db", cwd=bundle).stdout.strip()
        network = f"{project}_egress"
        address = run("docker", "inspect", "-f", f"{{{{(index .NetworkSettings.Networks \"{network}\").IPAddress}}}}", container).stdout.strip()
        subnet = run("docker", "network", "inspect", "-f", "{{(index .IPAM.Config 0).Subnet}}", network).stdout.strip()
        assert ipaddress.ip_address(address) in ipaddress.ip_network(subnet)
        ca = bundle / "pki" / "edge-server-ca.crt"

        def psql(sql: str, *, mode: str = "verify-full", secret: str = password, trust: bool = True) -> subprocess.CompletedProcess:
            environment = ["-e", f"PGPASSWORD={secret}", "-e", f"PGSSLMODE={mode}"] + (["-e", "PGSSLROOTCERT=/ca.crt"] if trust else [])
            return run("docker", "run", "--rm", "--network", network, "--add-host", f"{hostname}:{address}", "-v", f"{ca}:/ca.crt:ro", *environment, postgres,
                       "psql", "-h", hostname, "-U", "cdnfoundry_usage", "-d", "cdnfoundry_usage", "-Atc", sql, check=False)

        refused = psql("select 1")
        assert refused.returncode and "no pg_hba.conf entry" in refused.stderr, f"an unlisted client address must be refused: {refused.stderr}"
        # Admit this run's client network the way the renderer admits a control node, then reload.
        hba = bundle / "usage" / "pg_hba.conf"
        hba.write_text(hba.read_text() + f"hostssl cdnfoundry_usage cdnfoundry_usage {subnet} scram-sha-256\n")
        run("docker", "exec", container, "psql", "-U", "cdnfoundry_usage", "-d", "cdnfoundry_usage", "-Atc", "select pg_reload_conf()")
        time.sleep(1)
        accepted = psql("select ssl from pg_stat_ssl where pid = pg_backend_pid()")
        assert accepted.returncode == 0 and accepted.stdout.strip() == "t", f"a listed client over TLS must be accepted: {accepted.stderr}"
        assert psql("select 1", mode="disable").returncode != 0, "a plain connection must be refused"
        assert psql("select 1", secret="wrong-password").returncode != 0, "a wrong password must be refused"
        untrusted = psql("select 1", trust=False)
        assert untrusted.returncode != 0 and "root certificate" in untrusted.stderr, f"verify-full without the fleet CA must fail: {untrusted.stderr}"

        def migrate() -> str:
            return run("docker", "run", "--rm", "--network", network, "--add-host", f"{hostname}:{address}", "--entrypoint", "php", "--memory=512m",
                       "--mount", f"type=bind,source={ROOT / 'core'},target=/app,readonly", "--mount", f"type=volume,source={vendor},target=/app/vendor,readonly",
                       "--mount", f"type=bind,source={ca},target=/run/secrets/usage-db-ca.crt,readonly",
                       "--tmpfs", "/app/storage:rw,size=64m", "--tmpfs", "/app/bootstrap/cache:rw,size=16m",
                       "-e", "APP_ENV=local", "-e", "DB_CONNECTION=pgsql", "-e", "CACHE_STORE=array", "-e", "QUEUE_CONNECTION=sync", "-e", "LOG_CHANNEL=stderr",
                       "-e", f"USAGE_DB_HOST={hostname}", "-e", f"USAGE_DB_PASSWORD={password}", "-e", "USAGE_DB_SSLMODE=verify-full",
                       "-e", "USAGE_DB_SSLROOTCERT=/run/secrets/usage-db-ca.crt", "cdnfoundry-dev-core", "/app/artisan", "cdnf:usage:migrate", "--no-interaction").stdout

        first = migrate()
        tables = psql("select string_agg(table_name, ',' order by table_name) from information_schema.tables where table_schema = 'public' and table_name like 'usage_%'")
        assert tables.stdout.strip() == "usage_counter_producers,usage_counter_unattributed,usage_coverage,usage_rollups", (tables.stdout, tables.stderr, first)
        constraints = psql("select count(*) from pg_constraint where conrelid = 'usage_rollups'::regclass and contype = 'c'").stdout.strip()
        assert int(constraints) >= 6, constraints
        assert "Nothing to migrate" in migrate(), "the migration is repeatable"
        print(json.dumps({"result": "passed", "hostname": hostname, "tables": tables.stdout.strip().split(","), "rollup_check_constraints": int(constraints)}))
    finally:
        run(*compose, "down", "-v", cwd=bundle, check=False)


if __name__ == "__main__":
    main()
