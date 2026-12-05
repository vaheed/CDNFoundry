#!/usr/bin/env python3
"""Backup and restore drill of a dedicated usage database, with real PostgreSQL and the control image's own scripts.

A control database and a separate usage database run side by side. The control image's real `cdnf-backup-create` writes one snapshot for
each into a local Restic repository. The drill then proves:
  - the usage database has its own snapshot, tagged `cdnfoundry-usage`, beside the control snapshot;
  - losing the usage database and restoring it with `cdnf-backup-restore-usage` returns identical rows, while the control database is
    stopped, so the restore needs nothing from it;
  - a restore over a usage database that holds rows is refused;
  - a control restore with the usage server stopped succeeds and restores the control data, so it needs nothing from the usage node;
  - a usage outage never stops the control backup, and the failure is reported.

Needs Docker and a control image built from this checkout: `python3 tests/e2e/usage_backup_restore.py --build-image`.
"""
from __future__ import annotations

import argparse
import pathlib
import subprocess
import tempfile
import time

ROOT = pathlib.Path(__file__).resolve().parents[2]
NETWORK = "cdnf-usage-backup"
CORE = "cdnf-core-usage-backup:test"


def docker(*arguments: str, check: bool = True) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(("docker", *arguments), text=True, capture_output=True, check=False)
    if check and result.returncode:
        raise RuntimeError(f"docker {' '.join(arguments[:6])} failed:\n{result.stdout}\n{result.stderr}")
    return result


def postgres_image() -> str:
    import re
    match = re.search(r"image: (postgres:[^\s]+@sha256:[0-9a-f]+)", (ROOT / "compose.prod.yml").read_text(encoding="utf-8"))
    assert match
    return match.group(1)


def psql(container: str, database: str, user: str, sql: str) -> str:
    return docker("exec", container, "psql", "-U", user, "-d", database, "-Atc", sql).stdout.strip()


def wait(container: str, user: str, database: str) -> None:
    for _ in range(60):
        if docker("exec", container, "pg_isready", "-h", "127.0.0.1", "-U", user, "-d", database, check=False).returncode == 0:
            return
        time.sleep(1)
    raise RuntimeError(f"{container} did not start")


def core(script: str, directory: pathlib.Path, *, usage: bool = True) -> subprocess.CompletedProcess[str]:
    command = ["run", "--rm", "--network", NETWORK, "--user", "root", "-v", f"{directory}:/lab", "--entrypoint", "sh",
               "-e", "RESTIC_REPOSITORY=/lab/repository", "-e", "RESTIC_PASSWORD_FILE=/lab/password",
               "-e", "PGHOST=cdnf-ub-control", "-e", "PGUSER=cdnf", "-e", "PGPASSWORD=lab", "-e", "PGDATABASE=cdnf"]
    if usage:
        command += ["-e", "USAGE_DB_HOST=cdnf-ub-usage", "-e", "USAGE_DB_PASSWORD=lab", "-e", "USAGE_DB_SSLMODE=disable"]
    return docker(*command, CORE, "-c", script, check=False)


def main() -> int:
    global CORE
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--core-image", default=CORE)
    parser.add_argument("--build-image", action="store_true")
    arguments = parser.parse_args()
    CORE = arguments.core_image
    if arguments.build_image:
        docker("build", "--target", "production", "-t", CORE, str(ROOT / "core"))
    directory = pathlib.Path(tempfile.mkdtemp(prefix="cdnf-usage-backup-"))
    directory.chmod(0o755)
    (directory / "password").write_text("usage-backup-lab-password\n")
    docker("network", "create", NETWORK, check=False)
    image = postgres_image()
    try:
        docker("run", "-d", "--name", "cdnf-ub-control", "--network", NETWORK, "-e", "POSTGRES_USER=cdnf", "-e", "POSTGRES_PASSWORD=lab", "-e", "POSTGRES_DB=cdnf", image)
        docker("run", "-d", "--name", "cdnf-ub-usage", "--network", NETWORK, "-e", "POSTGRES_USER=cdnfoundry_usage", "-e", "POSTGRES_PASSWORD=lab", "-e", "POSTGRES_DB=cdnfoundry_usage", image)
        wait("cdnf-ub-control", "cdnf", "cdnf")
        wait("cdnf-ub-usage", "cdnfoundry_usage", "cdnfoundry_usage")

        # The real usage migration creates the tables; rows then give the restore something to prove.
        migrate = docker("run", "--rm", "--network", NETWORK, "--user", "root", "-e", "APP_ENV=local", "-e", "CACHE_STORE=array", "-e", "LOG_CHANNEL=stderr",
                         "-e", "USAGE_DB_HOST=cdnf-ub-usage", "-e", "USAGE_DB_PASSWORD=lab", "-e", "USAGE_DB_SSLMODE=disable", "--entrypoint", "php", CORE, "artisan", "cdnf:usage:migrate", check=False)
        assert migrate.returncode == 0, migrate.stdout + migrate.stderr
        psql("cdnf-ub-usage", "cdnfoundry_usage", "cdnfoundry_usage",
             "INSERT INTO usage_rollups (domain_id, interval_start, interval_end, granularity, requests, bytes_in, bytes_out, status, domain_name, created_at, updated_at) "
             "SELECT 7, now() - (n || ' hours')::interval, now() - (n || ' hours')::interval + interval '1 hour', 'hour', 10 + n, 1, 2, 'finalized', 'a.example', now(), now() FROM generate_series(1, 24) n")
        psql("cdnf-ub-control", "cdnf", "cdnf", "CREATE TABLE control_marker (id int primary key, note text); INSERT INTO control_marker VALUES (1, 'desired state')")
        before = psql("cdnf-ub-usage", "cdnfoundry_usage", "cdnfoundry_usage", "SELECT count(*), sum(requests) FROM usage_rollups")
        assert before.startswith("24|"), before

        created = core("restic init >/dev/null && cdnf-backup-create", directory)
        assert created.returncode == 0, created.stdout + created.stderr
        snapshots = core("restic snapshots --json", directory).stdout
        assert "cdnfoundry-usage" in snapshots and "cdnfoundry-control" in snapshots, snapshots
        print("   one backup run wrote a usage snapshot beside the control snapshot")

        # Lose the usage database, and the control database with it being stopped: the usage restore needs only its own snapshot.
        docker("stop", "cdnf-ub-control")
        psql("cdnf-ub-usage", "cdnfoundry_usage", "cdnfoundry_usage", "TRUNCATE usage_rollups, usage_coverage, usage_counter_producers, usage_counter_unattributed")
        restored = core("cdnf-backup-restore-usage latest", directory)
        assert restored.returncode == 0, restored.stdout + restored.stderr
        after = psql("cdnf-ub-usage", "cdnfoundry_usage", "cdnfoundry_usage", "SELECT count(*), sum(requests) FROM usage_rollups")
        assert after == before, (before, after)
        print("   the usage database was restored with the control database stopped; rows and totals are identical")
        refused = core("cdnf-backup-restore-usage latest", directory)
        assert refused.returncode != 0 and "refusing to restore over it" in refused.stderr, refused.stdout + refused.stderr
        print("   a restore over existing usage rows was refused")

        # The control restore needs nothing from the usage node.
        docker("start", "cdnf-ub-control")
        wait("cdnf-ub-control", "cdnf", "cdnf")
        docker("stop", "cdnf-ub-usage")
        psql("cdnf-ub-control", "cdnf", "cdnf", "DROP TABLE control_marker")
        control_snapshot = [line for line in core("restic snapshots --tag cdnfoundry-control --json", directory).stdout.split('"short_id":"')[1:]][-1].split('"')[0]
        control = core(f"cdnf-backup-restore {control_snapshot}", directory, usage=False)
        assert control.returncode == 0, control.stdout + control.stderr
        assert psql("cdnf-ub-control", "cdnf", "cdnf", "SELECT note FROM control_marker") == "desired state"
        print("   the control restore succeeded with the usage server stopped")

        # A usage outage must not stop the control backup, and must be reported.
        outage = core("cdnf-backup-create", directory)
        assert outage.returncode == 0, "a usage outage must not stop the control backup:\n" + outage.stdout + outage.stderr
        assert "the usage database was not backed up" in outage.stderr, outage.stderr
        print("   with the usage server down the control backup still succeeded and reported the missing usage backup")
        print("passed")
    finally:
        for name in ("cdnf-ub-control", "cdnf-ub-usage"):
            docker("rm", "-f", name, check=False)
        docker("network", "rm", NETWORK, check=False)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
