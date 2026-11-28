#!/usr/bin/env python3
"""Run Fleet's narrow migration/provisioning commands against disposable PostgreSQL.

Uses the production image and real PowerDNS migration and Grafana provisioning
scripts. No persistent development database or named volume is used. Covers
repeated activation, a failed tool stopping later actions, and file rollback;
database migrations themselves are never rolled back.
"""
from __future__ import annotations

import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import uuid

import yaml

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))
from cdnfoundry_fleet import actions  # noqa: E402


def run(command: list[str], cwd: Path) -> subprocess.CompletedProcess:
    return subprocess.run(command, cwd=cwd, text=True, capture_output=True, timeout=180)


def require(result: subprocess.CompletedProcess, description: str) -> str:
    if result.returncode:
        # Fixture credentials only; SQL errors are retained for diagnosis.
        raise AssertionError(f"{description}: exit {result.returncode}\n{result.stdout[-1500:]}\n{result.stderr[-1500:]}")
    return result.stdout.strip()


def main() -> None:
    services = yaml.safe_load((ROOT / "compose.prod.yml").read_text())["services"]
    image = services["pdns-migrate"]["image"]
    name = "cdnf-migration-" + uuid.uuid4().hex[:12]
    with tempfile.TemporaryDirectory(prefix=name) as temporary:
        project = Path(temporary) / "node"
        project.mkdir()
        for source in ("docker/postgres/pdns-migrations", "docker/grafana/postgres"):
            shutil.copytree(ROOT / source, project / source)
        shutil.copyfile(ROOT / "docker/postgres/pdns-schema.sql", project / "schema.sql")
        (project / ".env.prod").write_text("")
        (project / "fixture.sql").write_text(
            "CREATE TABLE domains (id bigint PRIMARY KEY, name text, display_name text, "
            "deleted_at timestamp, created_at timestamp);\n"
        )
        compose = {"name": name, "services": {
            "pdns-db": {"image": image, "environment": {
                "POSTGRES_USER": "pdns", "POSTGRES_DB": "pdns", "POSTGRES_PASSWORD": "fixture-only"},
                "tmpfs": ["/var/lib/postgresql"], "volumes": ["./schema.sql:/docker-entrypoint-initdb.d/schema.sql:ro"],
                "healthcheck": {"test": ["CMD", "pg_isready", "-U", "pdns"], "interval": "1s", "timeout": "2s", "retries": 60}},
            "control-db": {"image": image, "environment": {
                "POSTGRES_USER": "cdnf", "POSTGRES_DB": "cdnf", "POSTGRES_PASSWORD": "fixture-only"},
                "tmpfs": ["/var/lib/postgresql"], "volumes": ["./fixture.sql:/docker-entrypoint-initdb.d/fixture.sql:ro"],
                "healthcheck": {"test": ["CMD", "pg_isready", "-U", "cdnf"], "interval": "1s", "timeout": "2s", "retries": 60}},
            "pdns-migrate": {"image": image, "command": services["pdns-migrate"]["command"],
                "environment": {"PGPASSWORD": "fixture-only"}, "volumes": ["./docker/postgres/pdns-migrations:/migrations:ro"]},
            "grafana-control-db-provision": {"image": image, "command": services["grafana-control-db-provision"]["command"],
                "environment": {"PGHOST": "control-db", "PGDATABASE": "cdnf", "PGUSER": "cdnf", "PGPASSWORD": "fixture-only",
                                "GRAFANA_POSTGRES_PASSWORD": "fixture-reader-only"},
                "volumes": ["./docker/grafana/postgres:/provision:ro"]},
        }}
        (project / "compose.yml").write_text(yaml.safe_dump(compose))
        base = ["docker", "compose", "--env-file", ".env.prod", "--profile", "*"]

        def sql(service: str, user: str, query: str) -> str:
            return require(run([*base, "exec", "-T", service, "psql", "-U", user, "-Atc", query], project), "database assertion")

        def identity() -> dict:
            ids = require(run([*base, "ps", "-q"], project), "container IDs").splitlines()
            data = json.loads(require(run(["docker", "inspect", *ids], project), "container state"))
            return {item["Name"]: (item["Id"], item["State"]["StartedAt"], item["RestartCount"]) for item in data}

        def activate(items: list[tuple[str, str]]) -> subprocess.CompletedProcess:
            script = "set -e\n" + "\n".join(actions.live_commands(items))
            return run(["sh", "-c", script], project)

        try:
            require(run([*base, "up", "-d", "--wait", "--wait-timeout", "90", "pdns-db", "control-db"], project), "start isolated databases")
            before = identity()
            tools = [("pdns-migrate", "restart"), ("grafana-control-db-provision", "restart")]
            for _ in range(2):
                require(activate(tools), "repeat real migrations and provisioning")
                assert identity() == before, "tools must not restart or recreate databases"
                assert sql("pdns-db", "pdns", "SELECT to_regclass('public.comments')") == "comments"
                assert sql("control-db", "cdnf", "SELECT rolconfig @> ARRAY['default_transaction_read_only=on'] FROM pg_roles WHERE rolname='cdnf_grafana'") == "t"

            # The real SQL command must fail, and the following provisioning must not run.
            migration = project / "docker/postgres/pdns-migrations/2026_07_17_000001_add_powerdns_metadata_tables.sql"
            original = migration.read_text()
            migration.write_text(original + "\nTHIS IS INVALID SQL;\n")
            sql("control-db", "cdnf", "ALTER ROLE cdnf_grafana SET statement_timeout = '7s'")
            failed = activate(tools)
            assert failed.returncode != 0, "activation must propagate the migration's nonzero exit"
            assert "syntax error" in failed.stderr, "the refusal must come from PostgreSQL"
            assert sql("control-db", "cdnf", "SELECT rolconfig @> ARRAY['statement_timeout=7s'] FROM pg_roles WHERE rolname='cdnf_grafana'") == "t", "later actions must stop"
            assert identity() == before

            # Restore files using the same in-place rollback command Fleet sends to a node.
            previous = Path(str(project) + ".previous")
            shutil.copytree(project, previous)
            (previous / migration.relative_to(project)).write_text(original)
            require(run(["sh", "-c", "set -e; " + actions.sync_script(str(previous), str(project), keep_good_copy=False)], project), "restore previous files")
            require(activate(tools), "activate restored tools")
            assert sql("control-db", "cdnf", "SELECT rolconfig @> ARRAY['statement_timeout=30s'] FROM pg_roles WHERE rolname='cdnf_grafana'") == "t"
            assert identity() == before
            print("PASS: real PowerDNS migration and Grafana database provisioning, repeat, failure, stop, file rollback; database IDs/start times/restart counts unchanged")
        finally:
            require(run([*base, "down", "--timeout", "1"], project), "remove isolated project")


if __name__ == "__main__":
    main()
