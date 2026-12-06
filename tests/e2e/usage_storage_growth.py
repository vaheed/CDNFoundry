#!/usr/bin/env python3
"""Measure usage storage and insert WAL on isolated, migrated PostgreSQL."""

import argparse
import json
import pathlib
import subprocess
import time
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[2]
INTERVALS_PER_DOMAIN = 32

FIXTURE = """
INSERT INTO usage_rollups (
    domain_id, interval_start, interval_end, granularity, requests, bytes_in,
    bytes_out, cache_hits, dns_queries, status, source_finalized_at, created_at,
    updated_at, domain_name, owner_user_ids
)
SELECT domain_id, start_at, end_at, granularity, 1000 * :traffic, 100000 * :traffic,
       1000000 * :traffic, 500 * :traffic, 100 * :traffic, 'finalized',
       end_at, end_at, end_at, 'domain-' || domain_id || '.example.test', to_jsonb(ARRAY[domain_id])
FROM generate_series(1, :domains) AS domains(domain_id)
CROSS JOIN (
    SELECT 'hour' AS granularity, stamp AS start_at, stamp + interval '1 hour' AS end_at
    FROM generate_series(timestamptz '2026-11-29 00:00+00', timestamptz '2026-11-29 23:00+00',
                         interval '1 hour') AS hours(stamp)
    UNION ALL
    SELECT 'day', stamp, stamp + interval '1 day'
    FROM generate_series(timestamptz '2026-10-19 00:00+00', timestamptz '2026-10-25 00:00+00',
                         interval '1 day') AS days(stamp)
    UNION ALL
    SELECT 'month', timestamptz '2025-10-01 00:00+00', timestamptz '2025-11-01 00:00+00'
) AS intervals;
"""

MEASURE = """
SELECT json_build_object(
    'rows', count(*),
    'requests', sum(requests),
    'heap_bytes', pg_relation_size('usage_rollups'),
    'index_bytes', pg_indexes_size('usage_rollups'),
    'total_bytes', pg_total_relation_size('usage_rollups'),
    'maximum_owner_json_bytes', max(octet_length(owner_user_ids::text)),
    'wal_bytes', pg_wal_lsn_diff(pg_current_wal_insert_lsn(), :'wal_start'::pg_lsn)
) FROM usage_rollups;
"""


def docker(*args: str, data: str | None = None, timeout: int = 480) -> str:
    result = subprocess.run(
        ["docker", *args], input=data, text=True, stdout=subprocess.PIPE,
        stderr=subprocess.PIPE, timeout=timeout, cwd=ROOT,
    )
    if result.returncode:
        raise subprocess.CalledProcessError(result.returncode, result.args, result.stdout, result.stderr)
    return result.stdout.strip()


def sql(container: str, statement: str, *variables: str) -> str:
    return docker(
        "exec", "-i", container, "psql", "-XqAt", "-U", "usage_audit", "-d", "usage_audit",
        "-v", "ON_ERROR_STOP=1", *variables, data=statement,
    )


def measure(container: str, domain_count: int, traffic: int) -> dict:
    sql(container, "TRUNCATE usage_rollups RESTART IDENTITY; CHECKPOINT;")
    start = sql(container, "SELECT pg_current_wal_insert_lsn();")
    started_at = time.monotonic()
    sql(container, FIXTURE, "-v", f"domains={domain_count}", "-v", f"traffic={traffic}")
    insert_seconds = time.monotonic() - started_at
    result = json.loads(sql(container, MEASURE, "-v", f"wal_start={start}"))
    expected_rows = domain_count * INTERVALS_PER_DOMAIN
    if result["rows"] != expected_rows or result["requests"] != expected_rows * 1000 * traffic:
        raise RuntimeError(f"Unexpected usage fixture totals: {result}")
    return {"domains": domain_count, "traffic_multiplier": traffic,
            "insert_seconds": round(insert_seconds, 3), **result}


def qualify(args: argparse.Namespace) -> None:
    config = json.loads(docker("compose", "-f", "compose.dev.yml", "config", "--format", "json"))
    postgres = docker("image", "inspect", "--format={{.Id}}", config["services"]["control-db"]["image"])
    core = docker("image", "inspect", "--format={{.Id}}", args.core_image)
    vendor = config["volumes"]["core-vendor"]["name"]
    docker("volume", "inspect", "--format={{.Name}}", vendor)
    container = f"cdnf-usage-growth-{uuid.uuid4().hex[:12]}"

    docker(
        "run", "-d", "--name", container, "--network=none",
        "--memory=1g", "--cpus=2", "--pids-limit=64",
        "--tmpfs", "/var/lib/postgresql:rw,size=16m", "-e", "PGDATA=/usage-audit",
        "-e", "POSTGRES_USER=usage_audit", "-e", "POSTGRES_DB=usage_audit",
        "-e", "POSTGRES_HOST_AUTH_METHOD=trust", postgres,
    )
    try:
        for attempt in range(60):
            try:
                docker("exec", container, "pg_isready", "-h", "127.0.0.1",
                       "-U", "usage_audit", "-d", "usage_audit", timeout=5)
                break
            except subprocess.CalledProcessError:
                if attempt == 59:
                    raise
                time.sleep(1)

        docker(
            "run", "--rm", "--network", f"container:{container}", "--entrypoint", "php",
            "--memory=1g", "--cpus=2", "--pids-limit=64",
            "--mount", f"type=bind,source={ROOT / 'core'},target=/app,readonly",
            "--mount", f"type=volume,source={vendor},target=/app/vendor,readonly",
            "--tmpfs", "/app/storage:rw,size=64m", "--tmpfs", "/app/bootstrap/cache:rw,size=16m",
            "-e", "APP_ENV=local", "-e", "DB_CONNECTION=pgsql", "-e", "DB_HOST=127.0.0.1",
            "-e", "DB_PORT=5432", "-e", "DB_URL=",
            "-e", "DB_DATABASE=usage_audit", "-e", "DB_USERNAME=usage_audit",
            "-e", "CACHE_STORE=array", "-e", "QUEUE_CONNECTION=sync",
            "-e", "LOG_CHANNEL=stderr", core, "/app/artisan", "migrate", "--force",
        )
        print(json.dumps({"postgres_image": postgres, "core_image": core,
                          "postgres_version": sql(container, "SHOW server_version;")}), flush=True)
        for domain_count in args.domains:
            baseline = measure(container, domain_count, 1)
            higher_traffic = measure(container, domain_count, 10)
            print(json.dumps(baseline), flush=True)
            print(json.dumps(higher_traffic), flush=True)
            # Allow small differences from index page splits and visibility metadata.
            for metric in ("total_bytes", "wal_bytes"):
                if max(baseline[metric], higher_traffic[metric]) > 1.05 * min(baseline[metric], higher_traffic[metric]):
                    raise RuntimeError(f"{metric} changed by more than 5% at {domain_count} domains")
    except Exception:
        subprocess.run(["docker", "logs", "--tail=20", container], check=False, timeout=15)
        raise
    finally:
        docker("rm", "-f", container)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--core-image", default="cdnfoundry-dev-core")
    parser.add_argument("--domains", nargs="+", type=int, default=[100, 10000, 100000])
    args = parser.parse_args()
    if len(args.domains) > 3 or any(count < 1 or count > 100000 for count in args.domains):
        parser.error("provide up to three domain counts between 1 and 100000")
    try:
        qualify(args)
    except subprocess.CalledProcessError as error:
        for line in (error.stdout + "\n" + error.stderr).strip().splitlines()[-25:]:
            print(line)
        raise SystemExit(error.returncode) from error


if __name__ == "__main__":
    main()
