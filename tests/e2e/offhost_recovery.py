#!/usr/bin/env python3
"""Encrypted off-host S3 backup and clean replacement PostgreSQL qualification."""

from __future__ import annotations

import json
import os
import pathlib
import re
import secrets
import shutil
import subprocess
import time

import object_store

ROOT = pathlib.Path(__file__).resolve().parents[2]
COMPOSE = os.environ.get("CDNF_COMPOSE_FILE", "compose.dev.yml")
NETWORK = os.environ.get("CDNF_CONTROL_NETWORK", "cdnfoundry-dev_control")
POSTGRES_IMAGE = os.environ.get("CDNF_POSTGRES_IMAGE", "postgres:18.4-alpine")
QUEUE_IMAGE = os.environ.get("CDNF_QUEUE_IMAGE", "valkey/valkey:9.1.0-alpine")
RUN = f"{int(time.time())}-{secrets.token_hex(4)}"
MINIO = f"cdnfoundry-e2e-object-{RUN}"
RESTORE = f"cdnfoundry-e2e-replacement-{RUN}"
QUEUE = f"cdnfoundry-e2e-queue-{RUN}"
BUCKET = f"e2e-{RUN}"
S3_USER = f"e2e{secrets.token_hex(8)}"
S3_PASSWORD = secrets.token_urlsafe(32)
RESTIC_PASSWORD = secrets.token_urlsafe(40)
MARKER = f"e2e-recovery-{RUN}@example.test"


def run(*args: str, timeout: int = 180, check: bool = True) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(args, cwd=ROOT, text=True, capture_output=True, timeout=timeout, check=False)
    if check and result.returncode != 0:
        raise RuntimeError(f"command failed: {' '.join(args)}\n{result.stdout}\n{result.stderr}")
    return result


def compose(*args: str, timeout: int = 180) -> subprocess.CompletedProcess[str]:
    return run("docker", "compose", "-f", COMPOSE, *args, timeout=timeout)


def core_image() -> str:
    image = compose("images", "-q", "core").stdout.strip()
    if not image:
        raise RuntimeError("the development core image is unavailable; run make dev-up first")
    return image


def backup_environment(repository: str, password: str = RESTIC_PASSWORD) -> list[str]:
    return [
        "-e", f"RESTIC_REPOSITORY={repository}",
        "-e", f"RESTIC_PASSWORD={password}",
        "-e", f"AWS_ACCESS_KEY_ID={S3_USER}",
        "-e", f"AWS_SECRET_ACCESS_KEY={S3_PASSWORD}",
        "-e", "AWS_DEFAULT_REGION=us-east-1",
    ]


def postgres_environment(host: str, database: str, user: str, password: str) -> list[str]:
    return [
        "-e", f"PGHOST={host}", "-e", "PGPORT=5432", "-e", f"PGDATABASE={database}",
        "-e", f"PGUSER={user}", "-e", f"PGPASSWORD={password}",
    ]


def wait_ready(container: str, user: str, database: str, timeout: int = 45) -> None:
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        result = run("docker", "exec", container, "pg_isready", "-U", user, "-d", database, check=False)
        if result.returncode == 0:
            return
        time.sleep(1)
    raise RuntimeError(f"PostgreSQL container {container} did not become ready")


def psql(container: str, user: str, database: str, sql: str) -> str:
    return run("docker", "exec", container, "psql", "-U", user, "-d", database, "-Atc", sql).stdout.strip()


def source_psql(sql: str) -> str:
    return compose("exec", "-T", "control-db", "psql", "-U", "cdnf", "-d", "cdnf", "-Atc", sql).stdout.strip()


def queue_length(pattern: str) -> int:
    keys = run("docker", "exec", QUEUE, "valkey-cli", "--scan", "--pattern", pattern).stdout.splitlines()
    return sum(int(run("docker", "exec", QUEUE, "valkey-cli", "llen", key).stdout.strip()) for key in keys)


def state_counts_source() -> dict[str, int]:
    tables = ("users", "domains", "dns_records", "dns_deployments", "edges", "edge_artifacts", "tls_certificates")
    return {table: int(source_psql(f'SELECT count(*) FROM "{table}"')) for table in tables}


def state_counts_restore() -> dict[str, int]:
    tables = ("users", "domains", "dns_records", "dns_deployments", "edges", "edge_artifacts", "tls_certificates")
    return {table: int(psql(RESTORE, "cdnf_restore", "cdnf_restore", f'SELECT count(*) FROM "{table}"')) for table in tables}


def main() -> None:
    image = core_image()
    repository = f"s3:http://{MINIO}:{object_store.PORT}/{BUCKET}"
    started_at = time.time()
    snapshot = ""

    object_directory = object_store.start(MINIO, NETWORK, S3_USER, S3_PASSWORD)
    try:

        source_psql(
            "INSERT INTO users (name,email,password,type,disabled_at,created_at,updated_at) "
            f"VALUES ('recovery marker','{MARKER}','not-a-login-secret','admin',now(),now(),now())"
        )
        cutoff_at = time.time()
        source_counts = state_counts_source()

        common = ["docker", "run", "--rm", "--network", NETWORK, "--entrypoint", ""]
        run(*common, *backup_environment(repository), image, "restic", "init")
        backup = run(
            *common, *backup_environment(repository),
            *postgres_environment("control-db", "cdnf", "cdnf", "cdnf-dev-only"),
            image, "/usr/local/bin/cdnf-backup-create", timeout=600,
        )
        events = [json.loads(line) for line in backup.stdout.splitlines() if line.startswith("{")]
        summaries = [event for event in events if event.get("snapshot_id")]
        if not summaries:
            raise RuntimeError(f"Restic backup returned no snapshot identifier: {backup.stdout}")
        snapshot = summaries[-1]["snapshot_id"]
        backup_completed_at = time.time()
        run(*common, *backup_environment(repository), image, "restic", "check", "--read-data-subset=100%", timeout=600)

        wrong = run(
            *common, *backup_environment(repository, "wrong-decryption-material"),
            image, "restic", "snapshots", snapshot, check=False,
        )
        if wrong.returncode == 0:
            raise AssertionError("the encrypted repository accepted incorrect decryption material")

        restore_started_at = time.time()
        run(
            "docker", "run", "-d", "--rm", "--name", RESTORE, "--network", NETWORK,
            "--tmpfs", "/var/lib/postgresql:rw,nosuid,nodev,size=2g",
            "-e", "POSTGRES_DB=cdnf_restore", "-e", "POSTGRES_USER=cdnf_restore",
            "-e", "POSTGRES_PASSWORD=e2e-restore-only", POSTGRES_IMAGE,
        )
        wait_ready(RESTORE, "cdnf_restore", "cdnf_restore")
        run(
            *common, *backup_environment(repository),
            *postgres_environment(RESTORE, "cdnf_restore", "cdnf_restore", "e2e-restore-only"),
            image, "/usr/local/bin/cdnf-backup-restore", snapshot, timeout=600,
        )
        restored_counts = state_counts_restore()
        if restored_counts != source_counts:
            raise AssertionError((source_counts, restored_counts))
        marker_count = psql(RESTORE, "cdnf_restore", "cdnf_restore", f"SELECT count(*) FROM users WHERE email='{MARKER}'")
        if marker_count != "1":
            raise AssertionError("the just-before-backup recovery marker was not restored")
        compose(
            "run", "--rm", "--no-deps",
            "-e", "APP_ENV=production", "-e", f"DB_HOST={RESTORE}", "-e", "DB_PORT=5432",
            "-e", "DB_DATABASE=cdnf_restore", "-e", "DB_USERNAME=cdnf_restore",
            "-e", "DB_PASSWORD=e2e-restore-only", "core", "php", "artisan", "migrate", "--force",
            timeout=600,
        )
        recorded = set(psql(RESTORE, "cdnf_restore", "cdnf_restore", "SELECT migration FROM migrations").split())
        expected = {path.stem for path in (ROOT / "core/database/migrations").glob("*.php")}
        # A long-lived database can hold rows for migration files since removed; only a missing file is a failure.
        if not expected <= recorded:
            raise AssertionError(f"replacement schema lacks migrations: {sorted(expected - recorded)}")
        migration_count = len(recorded)
        restored_counts["migrations"] = migration_count

        # Queue contents are deliberately absent on a replacement host. Prove
        # that each bounded global reconciler can reconstruct work from desired
        # PostgreSQL state into a fresh queue without copying old Redis data.
        run("docker", "run", "-d", "--rm", "--name", QUEUE, "--network", NETWORK, "--tmpfs", "/data", QUEUE_IMAGE)
        deadline = time.monotonic() + 30
        while time.monotonic() < deadline:
            if run("docker", "exec", QUEUE, "valkey-cli", "ping", check=False).stdout.strip() == "PONG":
                break
            time.sleep(0.5)
        else:
            raise RuntimeError("replacement queue did not become ready")
        expression = (
            "$classes=['dns.global_reconcile'=>App\\Jobs\\ReconcileAllDnsZones::class,"
            "'edges.global_reconcile'=>App\\Jobs\\ReconcileAllEdgeDomains::class,"
            "'tls.global_reconcile'=>App\\Jobs\\ReconcileAllTls::class,"
            "'purges.global_reconcile'=>App\\Jobs\\ReconcileAllPurges::class];"
            "foreach($classes as $type=>$class){$operation=App\\Models\\Operation::query()->create("
            "['type'=>$type,'status'=>'pending','input'=>['reason'=>'replacement_queue_recovery']]);"
            "$class::dispatch($operation->id);};"
            "$from=now()->utc()->subHour()->startOfHour();$to=now()->utc()->startOfHour();"
            "$usage=App\\Models\\Operation::query()->create(['type'=>'usage.global_reconcile','status'=>'pending',"
            "'input'=>['from'=>$from->toIso8601String(),'to'=>$to->toIso8601String()]]);"
            "App\\Jobs\\BuildUsageRollups::dispatch($from->toIso8601String(),$to->toIso8601String(),null,$usage->id);"
            "echo json_encode(['usage_operation_id'=>$usage->id]);"
        )
        dispatched = compose(
            "run", "--rm", "--no-deps", "-e", f"DB_HOST={RESTORE}", "-e", "DB_PORT=5432",
            "-e", "DB_DATABASE=cdnf_restore", "-e", "DB_USERNAME=cdnf_restore",
            "-e", "DB_PASSWORD=e2e-restore-only", "-e", f"REDIS_HOST={QUEUE}",
            "-e", "CACHE_STORE=redis", "-e", "QUEUE_CONNECTION=redis",
            "core", "php", "artisan", "tinker", f"--execute={expression}", timeout=180,
        )
        receipt = json.loads(next(line for line in reversed(dispatched.stdout.splitlines()) if line.startswith('{')))
        usage_operation = receipt['usage_operation_id']
        if not re.fullmatch(r'[0-9a-fA-F-]{36}', usage_operation):
            raise AssertionError('Replacement usage operation has an invalid identifier')
        interval = f"(SELECT (input->>'from')::timestamptz FROM operations WHERE id='{usage_operation}')"
        # Only the disposable replacement loses this derived interval. The worker must reconstruct
        # its coverage and nonzero rows, rather than passing with rows copied from the backup.
        psql(RESTORE, "cdnf_restore", "cdnf_restore",
             f"DELETE FROM usage_rollups WHERE granularity='hour' AND interval_start={interval}; "
             f"DELETE FROM usage_coverage WHERE interval_start={interval}")
        reconstructed_jobs = queue_length("*queues:bulk_maintenance") + queue_length("*queues:purge")
        if reconstructed_jobs != 5:
            raise AssertionError(f"replacement queue contains {reconstructed_jobs} global jobs, expected 5")
        compose(
            "run", "--rm", "--no-deps", "-e", f"DB_HOST={RESTORE}", "-e", "DB_PORT=5432",
            "-e", "DB_DATABASE=cdnf_restore", "-e", "DB_USERNAME=cdnf_restore",
            "-e", "DB_PASSWORD=e2e-restore-only", "-e", f"REDIS_HOST={QUEUE}",
            "-e", "CACHE_STORE=redis", "-e", "QUEUE_CONNECTION=redis",
            "core", "php", "artisan", "queue:work", "redis", "--queue=bulk_maintenance,purge",
            "--stop-when-empty", "--tries=1", "--timeout=180", timeout=600,
        )
        if queue_length("*queues:bulk_maintenance") + queue_length("*queues:purge") != 0:
            raise AssertionError("replacement global reconciliation queue did not drain")
        reconstructed_runtime_jobs = sum(queue_length(f"*queues:{lane}") for lane in ("dns", "edge", "verification", "tls"))
        # Runtime work is reconstructed per domain; a restored database with no domains has none to rebuild.
        if restored_counts["domains"] > 0 and reconstructed_runtime_jobs == 0:
            raise AssertionError("global reconciliation reconstructed no bounded runtime work")
        if restored_counts["domains"] == 0 and reconstructed_runtime_jobs != 0:
            raise AssertionError("global reconciliation queued runtime work for a database without domains")
        reconciliations_succeeded = int(psql(
            RESTORE, "cdnf_restore", "cdnf_restore",
            "SELECT count(*) FROM operations WHERE type IN ('dns.global_reconcile','edges.global_reconcile',"
            "'tls.global_reconcile','purges.global_reconcile','usage.global_reconcile') "
            "AND status='succeeded' AND created_at > now() - interval '10 minutes'",
        ))
        if reconciliations_succeeded < 5:
            raise AssertionError(f"only {reconciliations_succeeded} replacement reconciliations succeeded")
        active_domains = int(psql(
            RESTORE, "cdnf_restore", "cdnf_restore", "SELECT count(*) FROM domains WHERE deleted_at IS NULL",
        ))
        rebuilt_usage_intervals = int(psql(
            RESTORE, "cdnf_restore", "cdnf_restore",
            "SELECT count(*) FROM usage_rollups WHERE granularity='hour' AND status='finalized' "
            f"AND interval_start={interval}",
        ))
        coverage = json.loads(psql(
            RESTORE, "cdnf_restore", "cdnf_restore",
            "SELECT json_build_object('status',status,'reason',reason,'domains_with_traffic',domains_with_traffic) "
            f"FROM usage_coverage WHERE interval_start={interval}",
        ))
        enabled_edges = int(psql(RESTORE, "cdnf_restore", "cdnf_restore", "SELECT count(*) FROM edges WHERE enabled"))
        expected_status = 'incomplete' if enabled_edges and rebuilt_usage_intervals == 0 else 'finalized'
        expected_reason = 'no_telemetry_for_interval' if expected_status == 'incomplete' else None
        if coverage != {'status': expected_status, 'reason': expected_reason, 'domains_with_traffic': rebuilt_usage_intervals}:
            raise AssertionError(f"Replacement usage coverage does not describe the rebuilt interval: {coverage}")
        if rebuilt_usage_intervals > active_domains:
            raise AssertionError('Replacement usage contains more domain intervals than active domains')
        zero_rows = int(psql(
            RESTORE, "cdnf_restore", "cdnf_restore",
            f"SELECT count(*) FROM usage_rollups WHERE granularity='hour' AND interval_start={interval} "
            "AND requests+bytes_in+bytes_out+cache_hits+dns_queries=0",
        ))
        if zero_rows:
            raise AssertionError('Replacement recovery fabricated finalized zero-traffic usage rows')
        restore_completed_at = time.time()

        print(json.dumps({
            "offhost_recovery": "passed",
            "object_host_image": object_store.IMAGE,
            "snapshot": snapshot,
            "rpo_seconds": round(backup_completed_at - cutoff_at, 3),
            "rto_seconds": round(restore_completed_at - restore_started_at, 3),
            "total_seconds": round(restore_completed_at - started_at, 3),
            "counts": restored_counts,
            "reconstructed_queue_jobs": reconstructed_jobs,
            "reconstructed_runtime_jobs": reconstructed_runtime_jobs,
            "reconciliations_succeeded": reconciliations_succeeded,
            "rebuilt_usage_intervals": rebuilt_usage_intervals,
            "usage_coverage": coverage,
            "active_domains": active_domains,
            "wrong_password_rejected": True,
        }, sort_keys=True))
    finally:
        run("docker", "stop", RESTORE, check=False)
        run("docker", "stop", QUEUE, check=False)
        run("docker", "stop", MINIO, check=False)
        shutil.rmtree(object_directory, ignore_errors=True)
        source_psql(f"DELETE FROM users WHERE email='{MARKER}'")


if __name__ == "__main__":
    main()
