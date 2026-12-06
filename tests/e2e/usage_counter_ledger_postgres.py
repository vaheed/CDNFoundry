#!/usr/bin/env python3
"""Counter ledger and reconciliation on real PostgreSQL, with concurrent, duplicated and reordered reports.

A disposable, network-isolated PostgreSQL is migrated with the checkout's real migrations (so the baseline schema, the ledger tables, the
check constraints and the jsonb columns are the production ones). Four processes then report the same twelve buckets of one hour to
the ledger at the same time, each twice and in its own random order. The totals must equal one delivery of each bucket, the ledger must
hold no gap, the check constraint on gaps must hold, and the reconciler must find the counted and analytics totals in agreement.
The unit tests run on SQLite; this is the run that proves the upsert, the row locks and the jsonb checks on the production engine.
"""

import json
import pathlib
import subprocess
import time
import uuid
from concurrent.futures import ThreadPoolExecutor

ROOT = pathlib.Path(__file__).resolve().parents[2]


def docker(*args: str, data: str | None = None, timeout: int = 480) -> str:
    result = subprocess.run(["docker", *args], input=data, text=True, capture_output=True, timeout=timeout, cwd=ROOT)
    if result.returncode:
        raise RuntimeError(f"docker {' '.join(args[:4])} failed: {result.stderr[-1500:]}{result.stdout[-500:]}")
    return result.stdout.strip()


def main() -> None:
    config = json.loads(docker("compose", "-f", "compose.dev.yml", "config", "--format", "json"))
    postgres = config["services"]["control-db"]["image"]
    core_image = "cdnfoundry-dev-core"  # the image the development stack already built
    vendor = config["volumes"]["core-vendor"]["name"]
    container = f"cdnf-usage-ledger-{uuid.uuid4().hex[:10]}"
    docker("run", "-d", "--name", container, "--network=none", "--memory=1g", "--cpus=2", "--tmpfs", "/var/lib/postgresql:rw,size=16m", "-e", "PGDATA=/ledger",
           "-e", "POSTGRES_USER=ledger", "-e", "POSTGRES_DB=ledger", "-e", "POSTGRES_HOST_AUTH_METHOD=trust", postgres)

    def php(*arguments: str, timeout: int = 300) -> str:
        return docker("run", "--rm", "--network", f"container:{container}", "--entrypoint", "php", "--memory=512m", "--cpus=1",
                      "--mount", f"type=bind,source={ROOT / 'core'},target=/app,readonly", "--mount", f"type=volume,source={vendor},target=/app/vendor,readonly",
                      "--mount", f"type=bind,source={ROOT / 'tests/e2e/fixtures/usage_counter_postgres.php'},target=/scenario.php,readonly",
                      "--tmpfs", "/app/storage:rw,size=64m", "--tmpfs", "/app/bootstrap/cache:rw,size=16m",
                      "-e", "APP_ENV=local", "-e", "DB_CONNECTION=pgsql", "-e", "DB_HOST=127.0.0.1", "-e", "DB_PORT=5432", "-e", "DB_URL=", "-e", "DB_DATABASE=ledger",
                      "-e", "DB_USERNAME=ledger", "-e", "CACHE_STORE=array", "-e", "QUEUE_CONNECTION=sync", "-e", "LOG_CHANNEL=stderr", core_image, *arguments, timeout=timeout)
    try:
        for attempt in range(60):
            try:
                docker("exec", container, "pg_isready", "-h", "127.0.0.1", "-U", "ledger", "-d", "ledger", timeout=5)
                break
            except RuntimeError:
                assert attempt < 59, "PostgreSQL did not start"
                time.sleep(1)
        php("/app/artisan", "migrate", "--force")
        seeded = json.loads(php("/scenario.php", "seed"))
        with ThreadPoolExecutor(max_workers=4) as pool:
            outputs = list(pool.map(lambda seed: json.loads(php("/scenario.php", "ingest", str(seed))), [11, 22, 33, 44]))
        accepted, duplicates = sum(item["accepted"] for item in outputs), sum(item["duplicate"] for item in outputs)
        verified = json.loads(php("/scenario.php", "verify"))
        # Twelve buckets are accepted exactly once across all processes; every other delivery was a duplicate.
        assert accepted == 12 and duplicates == 4 * 24 - 12, (accepted, duplicates)
        assert verified["producer"]["highest"] == 12 and verified["producer"]["contiguous"] == 12 and verified["producer"]["gaps"] == [] and verified["producer"]["lost"] == [], verified["producer"]
        assert verified["summary"]["state"] == "complete", verified["summary"]
        first, second = verified["rows"]
        assert (first["counted_requests"], second["counted_requests"]) == (1200, 2400), verified["rows"]
        assert (first["counted_bytes_out"], second["counted_bytes_out"]) == (120000, 240000), verified["rows"]
        assert (first["counted_cache_hits"], second["counted_cache_hits"]) == (600, 1200), verified["rows"]
        assert [row["reconciliation"] for row in verified["rows"]] == ["agreed", "agreed"] and [row["status"] for row in verified["rows"]] == ["reconciled", "reconciled"], verified["rows"]
        assert verified["gaps_constraint_enforced"] is True, "the 64-gap check constraint did not hold"
        assert (verified["agreed"], verified["disagreeing"]) == (2, 0)
    finally:
        docker("rm", "-f", container)
    print(json.dumps({"processes": 4, "deliveries": 96, "accepted": accepted, "duplicates": duplicates, "ledger": verified["producer"], "rows": verified["rows"], "seed": seeded}, indent=2))
    print("e2e usage counter ledger on PostgreSQL passed")


if __name__ == "__main__":
    main()
