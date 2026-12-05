#!/usr/bin/env python3
"""Real-runtime qualification of a remote control database, with real PostgreSQL over verified TLS.

A PostgreSQL server that the fleet does not manage stands in for a managed service. Its certificate and access list come from the Fleet
`usage` bundle of a separate lab fleet, which is the only way to get a server with a fleet-signed certificate without a second tool. The
control fleet under test is a different fleet state: `configure-database` points it at that server, and everything below uses the
environment and files that Fleet rendered into the control bundle. The run proves that:
  - the rendered control bundle drops the embedded `control-db`, and carries the database values and the CA file;
  - the application's full migration runs over a verified TLS connection, and the connection really is TLS;
  - `verify-full` is enforced: system roots are refused for a private CA, and a plain connection is refused by the server;
  - the control backup (`cdnf:backups:create --wait`) and the restore into a fresh database (`cdnf:backups:restore --snapshot`) work against
    the remote server, so an operator can recover without the embedded database;
  - the move from an embedded-style source to the remote server, through a backup and a restore, keeps every table's rows;
  - Grafana's provisioning step and its real datasource reach the server with the CA, and the same datasource fails without it.

Needs Docker, internet access to pull the pinned Grafana image once, and a control image built from this checkout:
`python3 tests/e2e/remote_control_database.py --build-image`.
"""
from __future__ import annotations

import argparse
import base64
import ipaddress
import json
import os
import pathlib
import re
import subprocess
import sys
import tempfile
import time
import urllib.request
import uuid

import yaml

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))
from cdnfoundry_fleet.render import Renderer  # noqa: E402
from cdnfoundry_fleet.state import FleetState  # noqa: E402

CORE = "cdnf-core-usage-backup:test"
COMPOSE = (ROOT / "compose.prod.yml").read_text(encoding="utf-8")


def run(*args: str, check: bool = True, timeout: int = 600, cwd: pathlib.Path | None = None) -> subprocess.CompletedProcess:
    result = subprocess.run(list(args), capture_output=True, text=True, timeout=timeout, cwd=cwd)
    if check and result.returncode:
        raise RuntimeError(f"{' '.join(args[:6])} failed:\n{result.stderr[-1500:]}\n{result.stdout[-600:]}")
    return result


def pinned(pattern: str) -> str:
    match = re.search(rf"image: ({pattern}@sha256:[0-9a-f]+)", COMPOSE)
    assert match, pattern
    return match.group(1)


def env_file(path: pathlib.Path) -> dict[str, str]:
    values = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        if line and not line.startswith("#") and "=" in line:
            key, _, value = line.partition("=")
            values[key] = value.strip('"')
    return values


def main() -> int:
    global CORE
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--core-image", default=CORE)
    parser.add_argument("--build-image", action="store_true")
    arguments = parser.parse_args()
    CORE = arguments.core_image
    if arguments.build_image:
        run("docker", "build", "--target", "production", "-t", CORE, str(ROOT / "core"), timeout=1800)
    postgres = pinned("postgres:[^\\s]+")
    grafana = pinned("grafana/grafana:[^\\s]+")
    work = pathlib.Path(tempfile.mkdtemp(prefix="cdnf-remote-control-"))
    work.chmod(0o755)
    (work / "restic-password").write_text("remote-control-lab-password\n")
    suffix = uuid.uuid4().hex[:8]
    project = f"cdnf-remote-db-{suffix}"
    source_name, network = f"cdnf-rdb-source-{suffix}", f"{project}_egress"

    # --- The remote server: the usage bundle of a lab fleet supplies the TLS material and the access list. ---
    lab = FleetState(work / "lab")
    with lab.locked():
        lab.init({"operator_domain": "ops.example.com", "platform_domain": "example.net", "release": "v1.2.1", "acme_email": "ops@example.com"})
        for name, role, address in (("control-1", "control", "192.0.2.10"), ("usage-1", "usage", "192.0.2.11")):
            lab.add_node(lab.load(), {"name": name, "role": role, "region": "eu", "location": name, "public_ipv4": address, "bind_ipv4": "0.0.0.0"})
    lab_state = lab.load()
    server_host = lab_state["nodes"]["usage-1"]["hostname"]
    superuser_password = lab.read_secret("usage-db-password", node="usage-1")
    Renderer(ROOT, lab, work / "lab-bundles").render(lab_state, node_name="usage-1")
    server = work / "lab-bundles" / "usage-1"
    (server / "override.yml").write_text("services:\n  usage-db:\n    ports: !reset []\n")
    compose = ["docker", "compose", "-p", project, "--env-file", ".env.prod", "-f", "compose.yml", "-f", "override.yml", "--profile", "usage"]
    ca = server / "pki" / "edge-server-ca.crt"

    try:
        run(*compose, "up", "-d", "--wait", "--wait-timeout", "120", cwd=server, timeout=240)
        container = run(*compose, "ps", "-q", "usage-db", cwd=server).stdout.strip()
        address = run("docker", "inspect", "-f", f"{{{{(index .NetworkSettings.Networks \"{network}\").IPAddress}}}}", container).stdout.strip()
        subnet = run("docker", "network", "inspect", "-f", "{{(index .IPAM.Config 0).Subnet}}", network).stdout.strip()
        assert ipaddress.ip_address(address) in ipaddress.ip_network(subnet)

        def admin(sql: str, database: str = "postgres") -> str:
            return run("docker", "exec", container, "psql", "-U", "cdnfoundry_usage", "-d", database, "-Atc", sql).stdout.strip()

        # The remote role has CREATEROLE because Grafana's provisioning creates its own read-only role through it.
        admin("CREATE ROLE cdnf LOGIN CREATEROLE PASSWORD 'remote-control-secret'")
        admin("CREATE DATABASE cdnf_prod OWNER cdnf")
        admin("CREATE DATABASE cdnf_moved OWNER cdnf")
        admin("CREATE ROLE usage_app LOGIN CREATEROLE PASSWORD 'remote-usage-secret'")
        admin("CREATE DATABASE usage_prod OWNER usage_app")
        hba = server / "usage" / "pg_hba.conf"
        hba.write_text(hba.read_text() + f"hostssl all cdnf,cdnf_grafana,usage_app {subnet} scram-sha-256\n")
        admin("select pg_reload_conf()")
        time.sleep(1)
        print("   the remote PostgreSQL server accepts TLS connections for the control role only")

        # --- The control fleet under test. ---
        fleet = FleetState(work / "fleet")
        with fleet.locked():
            fleet.init({"operator_domain": "ops.example.com", "platform_domain": "example.net", "release": "v1.2.1", "acme_email": "ops@example.com"})
            fleet.add_node(fleet.load(), {"name": "control-1", "role": "control", "region": "eu", "location": "fra", "public_ipv4": "192.0.2.20", "bind_ipv4": "0.0.0.0"})
            fleet.configure_feature(fleet.load(), "databases", {"target": "control", "mode": "remote", "host": server_host, "database": "cdnf_prod",
                                                               "username": "cdnf", "ca_file": str(ca)})
            fleet.write_secret("control-db-password", "remote-control-secret")
        Renderer(ROOT, fleet, work / "bundles").render(fleet.load(), node_name="control-1")
        bundle = work / "bundles" / "control-1"
        env = env_file(bundle / ".env.prod")
        rendered = yaml.safe_load((bundle / "compose.yml").read_text(encoding="utf-8"))
        assert "control-db" not in rendered["services"], "a remote control database drops the embedded one"
        assert (env["DB_HOST"], env["DB_DATABASE"], env["DB_USERNAME"], env["DB_SSLMODE"]) == (server_host, "cdnf_prod", "cdnf", "verify-full")
        assert env["DB_SSLROOTCERT"] == "/run/secrets/control-db-ca.crt" and (bundle / "databases" / "control-ca.crt").read_text() == ca.read_text()
        assert env["GRAFANA_POSTGRES_DATABASE"] == "cdnf_prod" and env["GRAFANA_POSTGRES_HOST"] == server_host
        print("   Fleet rendered the control bundle without control-db, with the database values and the CA file")

        app_key = "base64:" + base64.b64encode(os.urandom(32)).decode()

        def artisan(*command: str, database: dict[str, str] | None = None, extra: tuple[str, ...] = (), host: str = server_host, target: str = address,
                    network_name: str = network) -> subprocess.CompletedProcess:
            values = database or {"DB_HOST": host, "DB_PORT": env["DB_PORT"], "DB_DATABASE": env["DB_DATABASE"], "DB_USERNAME": env["DB_USERNAME"],
                                  "DB_PASSWORD": env["CONTROL_DB_PASSWORD"], "DB_SSLMODE": env["DB_SSLMODE"], "DB_SSLROOTCERT": env["DB_SSLROOTCERT"]}
            command_line = ["docker", "run", "--rm", "--network", network_name, "--add-host", f"{server_host}:{target}", "--user", "root", "-v", f"{work}:/lab",
                            "-v", f"{bundle / 'databases' / 'control-ca.crt'}:/run/secrets/control-db-ca.crt:ro",
                            "-e", "APP_ENV=local", "-e", f"APP_KEY={app_key}", "-e", "DB_CONNECTION=pgsql", "-e", "CACHE_STORE=array", "-e", "SESSION_DRIVER=array",
                            "-e", "QUEUE_CONNECTION=sync", "-e", "LOG_CHANNEL=stderr", "-e", "RESTIC_REPOSITORY=/lab/repository", "-e", "RESTIC_PASSWORD_FILE=/lab/restic-password"]
            for key, value in values.items():
                command_line += ["-e", f"{key}={value}"]
            for item in extra:
                command_line += ["-e", item]
            return run(*command_line, "--entrypoint", "php", CORE, "artisan", *command, "--no-interaction", check=False, timeout=900)

        # Verification is enforced: a private CA is not in the system roots, and the server refuses a plain connection.
        untrusted = artisan("migrate", "--force", database={**{"DB_HOST": server_host, "DB_PORT": env["DB_PORT"], "DB_DATABASE": "cdnf_prod", "DB_USERNAME": "cdnf",
                                                              "DB_PASSWORD": "remote-control-secret", "DB_SSLMODE": "verify-full", "DB_SSLROOTCERT": "system"}})
        assert untrusted.returncode != 0 and "certificate verify failed" in untrusted.stderr + untrusted.stdout, untrusted.stderr[-600:]
        plain = artisan("migrate", "--force", database={"DB_HOST": server_host, "DB_PORT": env["DB_PORT"], "DB_DATABASE": "cdnf_prod", "DB_USERNAME": "cdnf",
                                                         "DB_PASSWORD": "remote-control-secret", "DB_SSLMODE": "disable", "DB_SSLROOTCERT": ""})
        assert plain.returncode != 0 and ("no pg_hba.conf entry" in plain.stderr + plain.stdout or "SSL" in plain.stderr + plain.stdout), plain.stderr[-600:]
        print("   system roots and a plain connection are both refused; only the supplied CA is accepted")

        migrated = artisan("migrate", "--force")
        assert migrated.returncode == 0, migrated.stderr[-1500:] + migrated.stdout[-600:]
        tables = int(admin("select count(*) from information_schema.tables where table_schema='public' and table_type='BASE TABLE'", "cdnf_prod"))
        assert tables > 30, tables
        ssl = artisan("tinker", "--execute=echo DB::selectOne('select ssl from pg_stat_ssl where pid = pg_backend_pid()')->ssl ? 'tls' : 'plain';")
        assert ssl.stdout.strip().endswith("tls"), ssl.stdout + ssl.stderr
        print(f"   the full application migration created {tables} tables over a verified TLS connection")

        seed = ("DB::table('users')->insert(['name'=>'Remote Admin','email'=>'admin@example.com','password'=>'x','type'=>'admin','created_at'=>now(),'updated_at'=>now()]);"
                " echo DB::table('users')->count();")
        assert artisan("tinker", f"--execute={seed}").stdout.strip().endswith("1")

        # --- Backup and restore against the remote server. ---
        run("docker", "run", "--rm", "--user", "root", "-v", f"{work}:/lab", "-e", "RESTIC_REPOSITORY=/lab/repository", "-e", "RESTIC_PASSWORD_FILE=/lab/restic-password",
            "--entrypoint", "restic", CORE, "init")
        created = artisan("cdnf:backups:create", "--wait")
        assert created.returncode == 0, created.stderr[-1500:] + created.stdout[-600:]
        receipt = json.loads(created.stdout.strip().splitlines()[-1])
        assert receipt["status"] == "succeeded" and receipt["snapshot_id"] and receipt["verified_at"], receipt
        admin("DELETE FROM users", "cdnf_prod")
        restored = artisan("cdnf:backups:restore", f"--snapshot={receipt['snapshot_id']}", extra=("BACKUP_RESTORE_ALLOWED=true",))
        assert restored.returncode == 0, restored.stderr[-1500:] + restored.stdout[-600:]
        assert admin("select email from users", "cdnf_prod") == "admin@example.com"
        print("   the control backup ran against the remote server and a restore into it returned the user")

        # --- The move: an embedded-style source, a backup, and a restore into the empty remote database. ---
        run("docker", "run", "-d", "--name", source_name, "--network", network, "-e", "POSTGRES_USER=cdnf", "-e", "POSTGRES_PASSWORD=source-secret", "-e", "POSTGRES_DB=cdnf", postgres)
        for _ in range(60):
            if run("docker", "exec", source_name, "pg_isready", "-h", "127.0.0.1", "-U", "cdnf", check=False).returncode == 0:
                break
            time.sleep(1)
        source_env = {"DB_HOST": source_name, "DB_PORT": "5432", "DB_DATABASE": "cdnf", "DB_USERNAME": "cdnf", "DB_PASSWORD": "source-secret", "DB_SSLMODE": "disable", "DB_SSLROOTCERT": ""}
        assert artisan("migrate", "--force", database=source_env).returncode == 0
        source_seed = ("foreach (range(1,5) as $n) { DB::table('users')->insert(['name'=>\"User $n\",'email'=>\"u$n@example.com\",'password'=>'x','type'=>'user','created_at'=>now(),'updated_at'=>now()]); }"
                       " echo DB::table('users')->count();")
        seeded = artisan("tinker", f"--execute={source_seed}", database=source_env)
        assert seeded.stdout.strip().endswith("5"), seeded.stdout[-500:] + seeded.stderr[-800:]
        move = artisan("cdnf:backups:create", "--wait", database=source_env)
        assert move.returncode == 0, move.stderr[-1500:]
        snapshot = json.loads(move.stdout.strip().splitlines()[-1])["snapshot_id"]
        moved_env = {**{"DB_HOST": server_host, "DB_PORT": env["DB_PORT"], "DB_DATABASE": "cdnf_moved", "DB_USERNAME": "cdnf", "DB_PASSWORD": "remote-control-secret",
                        "DB_SSLMODE": "verify-full", "DB_SSLROOTCERT": "/run/secrets/control-db-ca.crt"}}
        # Fleet renders the target first, so the application migrates the empty database before the restore, exactly as it does on activation.
        assert artisan("migrate", "--force", database=moved_env).returncode == 0
        assert artisan("cdnf:backups:restore", f"--snapshot={snapshot}", database=moved_env, extra=("BACKUP_RESTORE_ALLOWED=true",)).returncode == 0

        def counts(query_run) -> dict[str, int]:
            sql = ("select table_name || '=' || (xpath('/row/c/text()', query_to_xml(format('select count(*) as c from %I', table_name), false, true, '')))[1]::text "
                   "from information_schema.tables where table_schema='public' and table_type='BASE TABLE' order by 1")
            return {line.split("=")[0]: int(line.split("=")[1]) for line in query_run(sql).splitlines() if line}

        source_counts = counts(lambda sql: run("docker", "exec", source_name, "psql", "-U", "cdnf", "-d", "cdnf", "-Atc", sql).stdout)
        moved_counts = counts(lambda sql: admin(sql, "cdnf_moved"))
        skipped = {"cache", "cache_locks", "jobs", "sessions", "audit_logs", "backups", "operations"}
        differing = {t: (source_counts[t], moved_counts.get(t)) for t in source_counts if t not in skipped and source_counts[t] != moved_counts.get(t)}
        assert not differing, f"the move changed row counts: {differing}"
        assert moved_counts["users"] == 5
        print(f"   the move kept every row: {len(source_counts)} tables compared, users {moved_counts['users']}")

        # --- A dedicated usage database on the same kind of server: its migration, its rows, and the view Grafana reads. ---
        usage_env = {"USAGE_DB_HOST": server_host, "USAGE_DB_PORT": "5432", "USAGE_DB_DATABASE": "usage_prod", "USAGE_DB_USERNAME": "usage_app",
                     "USAGE_DB_PASSWORD": "remote-usage-secret", "USAGE_DB_SSLMODE": "verify-full", "USAGE_DB_SSLROOTCERT": "/run/secrets/control-db-ca.crt"}
        usage_migrated = artisan("cdnf:usage:migrate", extra=tuple(f"{k}={v}" for k, v in usage_env.items()))
        assert usage_migrated.returncode == 0, usage_migrated.stderr[-1200:] + usage_migrated.stdout[-400:]
        assert admin("select to_regclass('public.grafana_usage_rollups') is not null", "usage_prod") == "t", "the usage store defines the Grafana view"
        admin("INSERT INTO usage_rollups (domain_id, interval_start, interval_end, granularity, requests, bytes_in, bytes_out, status, created_at, updated_at) "
              "SELECT 7, date_trunc('hour', now()) - (n || ' hours')::interval, date_trunc('hour', now()) - (n || ' hours')::interval + interval '1 hour', 'hour', 100, 1, 2, 'finalized', now(), now() "
              "FROM generate_series(0, 23) n", "usage_prod")
        print("   the usage store migrated on its own database and defines the Grafana view")

        # --- Grafana: the provisioning step and the real datasource. ---
        provision_env = ["-e", f"PGHOST={server_host}", "-e", "PGPORT=5432", "-e", "PGDATABASE=cdnf_prod", "-e", "PGUSER=cdnf", "-e", "PGPASSWORD=remote-control-secret",
                         "-e", "PGSSLMODE=verify-full", "-e", "GRAFANA_POSTGRES_PASSWORD=grafana-reader-secret"]

        def provision(root_cert: str) -> subprocess.CompletedProcess:
            return run("docker", "run", "--rm", "--network", network, "--add-host", f"{server_host}:{address}", "-v", f"{ROOT / 'docker/grafana/postgres'}:/provision:ro",
                       "-v", f"{ca}:/run/secrets/control-db-ca.crt:ro", *provision_env, "-e", f"GRAFANA_POSTGRES_SSLROOTCERT={root_cert}",
                       "-e", f"GRAFANA_USAGE_PROVISION_HOST={server_host}", "-e", "GRAFANA_USAGE_PROVISION_DATABASE=usage_prod", "-e", "GRAFANA_USAGE_PROVISION_USER=usage_app",
                       "-e", "GRAFANA_USAGE_PROVISION_PASSWORD=remote-usage-secret", "-e", "GRAFANA_USAGE_PROVISION_SSLMODE=verify-full",
                       "-e", f"GRAFANA_USAGE_POSTGRES_SSLROOTCERT={root_cert}", postgres, "sh", "/provision/provision.sh", check=False)

        refused = provision("")
        assert refused.returncode != 0 and "certificate verify failed" in refused.stderr, refused.stderr
        accepted = provision(env["GRAFANA_POSTGRES_SSLROOTCERT"])
        assert accepted.returncode == 0, accepted.stderr
        assert admin("select rolconfig @> ARRAY['default_transaction_read_only=on'] from pg_roles where rolname='cdnf_grafana'") == "t"
        assert admin("select has_database_privilege('cdnf_grafana','cdnf_prod','CONNECT')") == "t"
        assert admin("select has_table_privilege('cdnf_grafana','grafana_usage_rollups','SELECT') and not has_table_privilege('cdnf_grafana','usage_rollups','SELECT')", "usage_prod") == "t", \
            "Grafana reads the usage view and not the table behind it"
        print("   Grafana's provisioning step connected with the CA, was refused without it, and created the read-only role on the renamed database")

        datasources = yaml.safe_load((ROOT / "docker/grafana/provisioning/datasources/datasources.yml").read_text(encoding="utf-8"))
        datasources["datasources"] = [d for d in datasources["datasources"] if d.get("uid") in {"control-db", "usage-db"}]
        assert len(datasources["datasources"]) == 2, "the control and usage datasources exist"
        (work / "provisioning" / "datasources").mkdir(parents=True)
        (work / "provisioning" / "datasources" / "datasources.yml").write_text(yaml.safe_dump(datasources))

        def datasource_health(root_cert: str, ca_mounted: bool) -> str:
            name = f"{project}-grafana-{uuid.uuid4().hex[:5]}"
            mounts = ["-v", f"{ca}:/run/secrets/control-db-ca.crt:ro"] if ca_mounted else []
            run("docker", "run", "-d", "--name", name, "--network", network, "--add-host", f"{server_host}:{address}", "--user", "472", "-p", "127.0.0.1::3000",
                "-v", f"{work / 'provisioning'}:/etc/grafana/provisioning:ro", *mounts,
                "-e", "GF_SECURITY_ADMIN_PASSWORD=lab-admin", "-e", "GF_ANALYTICS_REPORTING_ENABLED=false", "-e", "GF_PLUGINS_PREINSTALL_DISABLED=true",
                "-e", f"GRAFANA_POSTGRES_HOST={server_host}", "-e", "GRAFANA_POSTGRES_PORT=5432", "-e", "GRAFANA_POSTGRES_DATABASE=cdnf_prod",
                "-e", "GRAFANA_POSTGRES_USER=cdnf_grafana", "-e", "GRAFANA_POSTGRES_PASSWORD=grafana-reader-secret", "-e", "GRAFANA_POSTGRES_SSLMODE=verify-full",
                "-e", f"GRAFANA_POSTGRES_SSLROOTCERT={root_cert}",
                "-e", f"GRAFANA_USAGE_POSTGRES_HOST={server_host}", "-e", "GRAFANA_USAGE_POSTGRES_PORT=5432", "-e", "GRAFANA_USAGE_POSTGRES_DATABASE=usage_prod",
                "-e", "GRAFANA_USAGE_POSTGRES_SSLMODE=verify-full", "-e", f"GRAFANA_USAGE_POSTGRES_SSLROOTCERT={root_cert}", grafana)
            try:
                port = run("docker", "port", name, "3000/tcp").stdout.split(":")[-1].strip()
                auth = "Basic " + base64.b64encode(b"admin:lab-admin").decode()

                def fetch(path: str, body: dict | None = None) -> str:
                    request = urllib.request.Request(f"http://127.0.0.1:{port}{path}", data=json.dumps(body).encode() if body else None,
                                                     headers={"Authorization": auth, "Content-Type": "application/json"})
                    last = ""
                    for _ in range(60):
                        try:
                            return urllib.request.urlopen(request, timeout=20).read().decode()
                        except urllib.error.HTTPError as error:
                            last = error.read().decode()
                            if error.code not in (502, 503):
                                return last
                        except OSError:
                            pass
                        time.sleep(2)
                    return last

                query = {"queries": [{"refId": "A", "datasource": {"type": "postgres", "uid": "usage-db"}, "rawSql": "SELECT COALESCE(sum(requests), 0) AS requests FROM grafana_usage_rollups",
                                      "format": "table", "rawQuery": True, "editorMode": "code"}], "from": "now-1h", "to": "now"}
                return {"control": fetch("/api/datasources/uid/control-db/health"), "usage": fetch("/api/datasources/uid/usage-db/health"), "query": fetch("/api/ds/query", query)}
            finally:
                run("docker", "rm", "-f", name, check=False)

        good = datasource_health(env["GRAFANA_POSTGRES_SSLROOTCERT"], True)
        assert "Database Connection OK" in good["control"] and "Database Connection OK" in good["usage"], good
        assert "2400" in good["query"].replace(" ", ""), f"the usage panel's own query must read the 24 rollup rows through Grafana: {good['query'][:400]}"
        bad = datasource_health("", False)
        for key in ("control", "usage"):
            assert "Database Connection OK" not in bad[key] and any(word in bad[key].lower() for word in ("certificate", "tls", "x509")), bad[key]
        print("   Grafana reached the control database and the dedicated usage database with the CA, read the usage rows through the view, and failed without it")
        print("passed")
    finally:
        run(*compose, "down", "-v", cwd=server, check=False)
        run("docker", "rm", "-f", source_name, check=False)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
