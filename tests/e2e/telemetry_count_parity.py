#!/usr/bin/env python3
"""One known set of requests must give the same count on every surface that promises an exact count.

Runs a real cell, the production Vector pipeline and a throwaway ClickHouse (production schema and accounts) on their own
dual-stack network. A client sends cache misses and hits, origin 404s and 502s, requests the cell blocks, over IPv4 and
IPv6, and TLS handshakes that fail, and counts every answer itself. ClickHouse is stopped for the second half of the
traffic and started again, so Vector must hold those rows in its buffer and deliver them.

The count is then read from the raw table, every request rollup (hourly, one minute, five minute usage, volume), the
Grafana account, and from a control-plane container on the same network: the analytics API, a request log export and a
Log Push run. Every surface must equal the client's count; there is no tolerance. Usage (the usage rollup and the query the
hourly usage build runs) must equal the allowed requests only, as the cell counters count them.

Log Push sends to an address that Laravel's HTTP fake answers, so the run proves which rows Log Push reads and sends, not
the network delivery (tests/e2e/log_push.py covers that). DNS counts are covered by tests/e2e/telemetry_analytics.py.

    python3 tests/e2e/telemetry_count_parity.py [--edge-image IMAGE] [--core-image IMAGE]

Without --core-image the control-plane container is the development `core` service with the test override.
"""
from __future__ import annotations

import argparse
import base64
import json
import os
import pathlib
import subprocess
import sys
import tempfile
import time
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tests/e2e"))
import managed_waf  # noqa: E402  (the cell runtime host fixture)

CLICKHOUSE = "clickhouse/clickhouse-server:26.8.7.19-alpine@sha256:2bece7c646f08865eadc2000a60427e2964adf2b46908a6d476dfa7cc5408720"
VECTOR = "timberio/vector:0.58.0-debian@sha256:1c1ea358c617ea0b23003d5af87f7a678b30f8f7096437e680380c47fc13d2d9"
CURL = "curlimages/curl:8.16.0"
COMPOSE = ["docker", "compose", "-f", "compose.dev.yml", "-f", "compose.test.yml"]
TOKEN = "count-parity-token"
EDGE, CELL, DOMAIN_ID = "e2e-parity-edge", "cell-parity", 90
PASSWORDS = {"cdnf": "parity-admin", "cdnf_ingest": "parity-ingest", "cdnf_reader": "parity-reader", "cdnf_zones": "parity-zones", "cdnf_grafana": "parity-grafana"}
# Requests per kind in each half of the run.
CACHED, MISSING, BROKEN, BLOCKED, TLS_FAILURES = 6, 3, 3, 3, 2

CONTROL = r"""
use App\Jobs\ExportRequestLogs;
use App\Jobs\PushDomainLogs;
use App\Models\Domain;
use App\Models\LogPushDestination;
use App\Models\Operation;
use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Support\Facades\Http;
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Refusing to run outside in-memory SQLite.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$from = Carbon\CarbonImmutable::parse('%(from)s');
// Analytics refuse an end in the future; the run ended before now.
$to = Carbon\CarbonImmutable::now('UTC');
$domain = Domain::query()->forceCreate(['id' => %(domain)d, 'name' => 'parity.test', 'display_name' => 'parity', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => $from->subDay(), 'created_at' => $from->subDay()]);
$user = User::query()->forceCreate(['name' => 'parity', 'email' => 'parity@example.test', 'password' => bcrypt(Illuminate\Support\Str::random(32)), 'type' => 'user']);
$domain->users()->attach($user, ['created_at' => now()]);

// The analytics API, through the HTTP kernel with an API token, as a client calls it.
$token = $user->createToken('parity')->plainTextToken;
$request = Illuminate\Http\Request::create("/api/domains/{$domain->id}/analytics/summary", 'GET', ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()]);
$request->headers->set('Authorization', "Bearer {$token}");
$request->headers->set('Accept', 'application/json');
$response = app(Illuminate\Contracts\Http\Kernel::class)->handle($request);
echo 'API ' . json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)]) . "\n";

// A request log export of the domain over the same window, by the job itself.
$operation = Operation::query()->create(['actor_id' => $user->id, 'type' => ExportRequestLogs::TYPE, 'status' => 'pending', 'input' => [
    'user_id' => $user->id, 'domain_ids' => [$domain->id], 'format' => 'ndjson', 'internal' => false,
    'from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'filters' => [],
]]);
(new ExportRequestLogs($operation->id))->handle(app(App\Support\AnalyticsStore::class));
$operation->refresh();
$ids = [];
$file = Illuminate\Support\Facades\Storage::disk('local')->path(ExportRequestLogs::path($operation));
if (is_file($file)) {
    foreach (file($file) as $line) {
        $ids[] = json_decode($line, true)['event_id'];
    }
}
echo 'EXPORT ' . json_encode(['status' => $operation->status, 'error' => $operation->error, 'rows' => $operation->result['rows'] ?? null, 'distinct' => count(array_unique($ids))]) . "\n";

// One Log Push run for a destination that existed before the traffic.
$settings = app(PlatformSettings::class);
$row = $settings->row('log_push');
$row->update(['values' => [...($row->values ?? []), 'domain_user_log_push' => true]]);
app()->forgetInstance(PlatformSettings::class);
$destination = new LogPushDestination(['domain_id' => $domain->id, 'kind' => 'https', 'name' => 'parity', 'datasets' => ['http_requests'], 'destination_hint' => 'parity',
    'status' => 'active', 'cursors' => [], 'consecutive_failures' => 0, 'failures_total' => 0, 'rows_pushed' => 0, 'bytes_pushed' => 0]);
$destination->storeSecrets(['url' => 'https://93.184.216.34/ingest', 'auth' => 'hmac', 'signing_secret' => 'parity-signing-secret']);
$destination->save();
$destination->forceFill(['created_at' => $from])->save();
Http::fake(['93.184.216.34/*' => Http::response('ok')]);
app()->call([new PushDomainLogs($destination->id), 'handle']);
$pushed = [];
foreach (Http::recorded() as [$sent]) {
    if (str_contains($sent->url(), '93.184.216.34')) {
        foreach (array_filter(explode("\n", $sent->body())) as $line) {
            $pushed[] = json_decode($line, true)['event_id'];
        }
    }
}
$destination->refresh();
echo 'PUSH ' . json_encode(['lines' => count($pushed), 'distinct' => count(array_unique($pushed)), 'rows_pushed' => $destination->rows_pushed, 'missed_rows' => $destination->missed_rows, 'error' => $destination->last_error]) . "\n";
// Usage of every hour of the window, by the query the hourly usage build runs.
$usage = ['requests' => 0, 'bytes_in' => 0, 'bytes_out' => 0, 'cache_hits' => 0];
for ($hour = $from->startOfHour(); $hour < $to; $hour = $hour->addHour()) {
    foreach (app(App\Support\AnalyticsStore::class)->usageInterval($hour, $hour->addHour(), [$domain->id => $domain->name]) as $row) {
        foreach ($usage as $measure => $value) {
            $usage[$measure] = $value + (int) $row[$measure];
        }
    }
}
echo 'USAGE ' . json_encode($usage) . "\n";
"""


def run(*args: str, check: bool = True, timeout: int = 180, input_text: str | None = None) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(args, text=True, capture_output=True, input=input_text, timeout=timeout, cwd=ROOT)
    if check and result.returncode:
        raise RuntimeError(f"command failed: {' '.join(args)}\n{result.stdout[-3000:]}\n{result.stderr[-3000:]}")
    return result


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--edge-image", default=os.environ.get("CDNF_WAF_IMAGE", "cdnfoundry/edge-runtime:waf-qualification"))
    parser.add_argument("--core-image", help="a built core image to run instead of the development core service")
    options = parser.parse_args()
    suffix = uuid.uuid4().hex[:8]
    network = f"cdnf-e2e-parity-{suffix}"
    names = {key: f"cdnf-e2e-parity-{key}-{suffix}" for key in ("ch", "vector", "origin", "cell", "control")}
    third = int(suffix[:2], 16) % 200 + 20

    def clickhouse(sql: str, user: str = "cdnf") -> str:
        return run("docker", "exec", names["ch"], "clickhouse-client", "-u", user, "--password", PASSWORDS[user], "-q", sql).stdout.strip()

    def address(container: str, family: str) -> str:
        settings = json.loads(run("docker", "inspect", container).stdout)[0]["NetworkSettings"]["Networks"][network]
        return settings["IPAddress" if family == "4" else "GlobalIPv6Address"]

    run("docker", "network", "create", "--ipv6", "--subnet", f"172.29.{third}.0/24", "--subnet", f"fd00:cdf:{suffix[:4]}::/64", network)
    try:
        with tempfile.TemporaryDirectory(prefix="cdnf-e2e-parity-") as directory:
            tmp = pathlib.Path(directory)
            tmp.chmod(0o755)
            run("docker", "run", "-d", "--name", names["ch"], "--network", network, "--network-alias", "clickhouse",
                "-e", "CLICKHOUSE_DB=cdnf", "-e", "CLICKHOUSE_USER=cdnf", "-e", f"CLICKHOUSE_PASSWORD={PASSWORDS['cdnf']}",
                "-e", "CLICKHOUSE_DEFAULT_ACCESS_MANAGEMENT=1", "-e", f"GRAFANA_CLICKHOUSE_PASSWORD={PASSWORDS['cdnf_grafana']}",
                "-e", f"CLICKHOUSE_INGEST_PASSWORD={PASSWORDS['cdnf_ingest']}", "-e", f"CLICKHOUSE_READER_PASSWORD={PASSWORDS['cdnf_reader']}",
                "-e", f"CLICKHOUSE_ZONES_PASSWORD={PASSWORDS['cdnf_zones']}",
                "-v", f"{ROOT}/docker/clickhouse/init.sql:/docker-entrypoint-initdb.d/10-init.sql:ro",
                "-v", f"{ROOT}/docker/clickhouse/users.d/grafana.xml:/etc/clickhouse-server/users.d/grafana.xml:ro",
                "-v", f"{ROOT}/docker/clickhouse/users.d/telemetry.xml:/etc/clickhouse-server/users.d/telemetry.xml:ro", CLICKHOUSE)
            for _ in range(90):
                if run("docker", "exec", names["ch"], "clickhouse-client", "-u", "cdnf", "--password", PASSWORDS["cdnf"], "-q", "EXISTS TABLE cdnf.edge_volume_1m", check=False).stdout.strip() == "1":
                    break
                time.sleep(1)
            else:
                raise RuntimeError("ClickHouse did not finish creating the schema")
            # The image restarts once after its init scripts.
            time.sleep(6)
            run("docker", "run", "-d", "--name", names["vector"], "--network", network, "--network-alias", "vector",
                "-e", f"CDNF_TELEMETRY_EDGE_ID={EDGE}", "-e", "CDNF_TELEMETRY_POP=e2e-pop", "-e", "CDNF_TELEMETRY_REGION=e2e-region",
                "-e", "CLICKHOUSE_ENDPOINT=http://clickhouse:8123", "-e", "CLICKHOUSE_USER=cdnf_ingest", "-e", f"CLICKHOUSE_PASSWORD={PASSWORDS['cdnf_ingest']}",
                "-e", f"EDGE_STATUS_TOKEN={TOKEN}", "-e", "VECTOR_DANGEROUSLY_ALLOW_ENV_VAR_INTERPOLATION=true",
                "-v", "/vector-data-dir", "-v", f"{ROOT}/docker/vector/vector.yaml:/etc/vector/vector.yaml:ro", VECTOR)
            run("docker", "run", "-d", "--name", names["origin"], "--network", network, "nginx:1.30.3-alpine")
            origin_ip = address(names["origin"], "4")

            cached = managed_waf.host("off", False, 0, origin_ip)
            cached["domain"] = "parity.test"
            cached["cache"] = {"enabled": True, "edge_ttl_seconds": 600, "browser_ttl_seconds": 0, "maximum_object_bytes": 1048576, "respect_origin_headers": False,
                               "include_query_string": True, "ignore_cookie_names": [], "stale_if_error_seconds": 0, "stale_while_revalidate_seconds": 0,
                               "status_ttl_seconds": {"200": 600}, "epoch": 1}
            broken = managed_waf.host("off", False, 0, origin_ip)
            broken["domain"] = "parity.test"
            # Nothing listens on this port: the origin connection fails and the cell answers 502.
            broken["origin"].update({"port": 81, "connect_timeout_ms": 300})
            runtime = tmp / "runtime.json"
            runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "e2e-parity", "certificates": {},
                                           "hosts": {"parity.test": cached, "broken.parity.test": broken}}))
            runtime.chmod(0o644)
            run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=parity.test",
                "-keyout", str(tmp / "tls.key"), "-out", str(tmp / "tls.crt"))
            for item in (tmp / "tls.key", tmp / "tls.crt"):
                item.chmod(0o644)
            run("docker", "run", "-d", "--name", names["cell"], "--network", network,
                "-e", "EDGE_RUNTIME_FILE=/var/lib/cdnfoundry/runtime/active.json", "-e", f"EDGE_STATUS_TOKEN={TOKEN}", "-e", f"EDGE_CELL_NAME={CELL}",
                "-v", f"{runtime}:/var/lib/cdnfoundry/runtime/active.json:ro",
                "-v", f"{tmp / 'tls.crt'}:/run/edge/tls.crt:ro", "-v", f"{tmp / 'tls.key'}:/run/edge/tls.key:ro",
                "--tmpfs", "/var/cache/nginx:rw,noexec,nosuid,size=64m,mode=0777", options.edge_image)
            time.sleep(6)
            cell4, cell6 = address(names["cell"], "4"), address(names["cell"], "6")
            assert cell6, "the cell has no IPv6 address on the test network"

            started = time.time()
            statuses: list[str] = []
            tls_failures = 0

            def traffic(half: str) -> None:
                nonlocal tls_failures
                lines = []
                for target in (cell4, f"[{cell6}]"):
                    base = f"http://{target}:8080"
                    lines += [f"curl -s -o /dev/null -w '%{{http_code}}\\n' -H 'Host: parity.test' {base}/" for _ in range(CACHED)]
                    lines += [f"curl -s -o /dev/null -w '%{{http_code}}\\n' -H 'Host: parity.test' {base}/missing-{half}-$i" for _ in range(MISSING)]
                    lines += [f"curl -s -o /dev/null -w '%{{http_code}}\\n' -H 'Host: broken.parity.test' {base}/" for _ in range(BROKEN)]
                    lines += [f"curl -s -o /dev/null -w '%{{http_code}}\\n' -X DELETE -H 'Host: parity.test' {base}/" for _ in range(BLOCKED)]
                script = "i=0\n" + "\n".join(f"i=$((i+1)); {line}" for line in lines)
                out = run("docker", "run", "--rm", "--network", network, "--entrypoint", "sh", CURL, "-c", script, timeout=300).stdout.split()
                assert len(out) == len(lines) and "000" not in out, out
                statuses.extend(out)
                # A handshake for a name the cell holds no certificate for fails and is recorded as a TLS event.
                for _ in range(TLS_FAILURES):
                    result = run("docker", "run", "--rm", "--network", network, CURL, "-sk", "-o", "/dev/null", "--resolve", f"unknown.parity.invalid:8443:{cell4}",
                                 "https://unknown.parity.invalid:8443/", check=False)
                    assert result.returncode != 0, "a handshake for an unknown name must fail"
                    tls_failures += 1

            traffic("up")
            # The second half is sent while ClickHouse is down: Vector keeps it in its buffer until ClickHouse is back.
            run("docker", "stop", names["ch"])
            traffic("down")
            time.sleep(5)
            run("docker", "start", names["ch"])
            requests = len(statuses)
            kinds = {code: statuses.count(code) for code in sorted(set(statuses))}
            print(f"client: {requests} requests {json.dumps(kinds)} and {tls_failures} failed TLS handshakes, half of them during a ClickHouse outage")
            assert {"200", "404", "502", "405"} <= set(kinds), kinds

            raw = f"SELECT count() FROM cdnf.edge_events WHERE domain_id = {DOMAIN_ID} AND event_type = 'request'"
            for _ in range(240):
                result = run("docker", "exec", names["ch"], "clickhouse-client", "-u", "cdnf", "--password", PASSWORDS["cdnf"], "-q", raw, check=False)
                if result.returncode == 0 and int(result.stdout.strip() or 0) >= requests:
                    break
                time.sleep(1)
            else:
                for key in ("vector", "cell"):
                    logs = run("docker", "logs", "--tail", "20", names[key], check=False)
                    print(f"--- {key} ---\n{logs.stdout[-2000:]}{logs.stderr[-2000:]}")
                raise AssertionError(f"rows never reached ClickHouse: {result.stdout.strip()} of {requests}")

            scoped = f"domain_id = {DOMAIN_ID}"
            counts = {
                "edge_events (raw)": clickhouse(raw),
                "edge_events, distinct event ids": clickhouse(f"SELECT uniqExact(event_id) FROM cdnf.edge_events WHERE {scoped} AND event_type = 'request'"),
                "edge_hourly": clickhouse(f"SELECT sum(requests) FROM cdnf.edge_hourly WHERE {scoped}"),
                "edge_traffic_1m": clickhouse(f"SELECT sum(requests) FROM cdnf.edge_traffic_1m WHERE {scoped}"),
                "edge_usage_5m": clickhouse(f"SELECT sum(requests) FROM cdnf.edge_usage_5m WHERE {scoped}"),
                "edge_volume_1m": clickhouse(f"SELECT sum(requests) FROM cdnf.edge_volume_1m WHERE {scoped}"),
                "Grafana account, edge_traffic_1m": clickhouse(f"SELECT sum(requests) FROM cdnf.edge_traffic_1m WHERE {scoped}", "cdnf_grafana"),
            }
            blocked = int(clickhouse(f"SELECT sum(security_blocks) FROM cdnf.edge_hourly WHERE {scoped}"))
            hits = int(clickhouse(f"SELECT sumIf(requests, cache_status = 'HIT') FROM cdnf.edge_hourly WHERE {scoped}"))
            assert hits > 0, "no request was served from the cache"
            # Vector delivers each sink on its own retry schedule after the outage, so TLS events can land after the requests.
            for _ in range(180):
                tls_raw = int(clickhouse("SELECT count() FROM cdnf.edge_events WHERE event_type = 'tls'"))
                if tls_raw >= tls_failures:
                    break
                time.sleep(1)
            tls_hourly = int(clickhouse("SELECT sum(tls_failures) FROM cdnf.edge_hourly"))

            # Log Push reads rows that reached ClickHouse at least its ingest margin (30 s) ago.
            time.sleep(35)
            hour = 3600
            window_from = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(int(started // hour * hour) - hour))
            if options.core_image:
                # The same isolation as the test override: in-memory SQLite, array cache and session, no queue worker.
                run("docker", "run", "-d", "--name", names["control"], "--network", network, "--tmpfs", "/app/storage:rw,nosuid,size=256m,mode=1777",
                    "--tmpfs", "/tmp:rw,nosuid,size=64m,mode=1777", "-e", "APP_ENV=testing", "-e", "APP_DEBUG=false",
                    "-e", "APP_KEY=base64:" + base64.b64encode(os.urandom(32)).decode(), "-e", "DB_CONNECTION=sqlite", "-e", "DB_DATABASE=:memory:", "-e", "DB_URL=",
                    "-e", "APP_CONFIG_CACHE=/tmp/config.php", "-e", "CACHE_STORE=array", "-e", "SESSION_DRIVER=array", "-e", "QUEUE_CONNECTION=sync",
                    "--entrypoint", "sleep", options.core_image, "900")
                run("docker", "exec", names["control"], "mkdir", "-p", "/app/storage/app/private", "/app/storage/framework/cache", "/app/storage/framework/views", "/app/storage/logs")
            else:
                run(*COMPOSE, "run", "-d", "--no-deps", "--name", names["control"], "--entrypoint", "sleep", "core", "900")
                run("docker", "network", "connect", network, names["control"])
            code = CONTROL % {"from": window_from, "domain": DOMAIN_ID}
            result = run("docker", "exec", "-e", "CLICKHOUSE_URL=http://clickhouse:8123", "-e", "CLICKHOUSE_USER=cdnf_reader",
                         "-e", f"CLICKHOUSE_PASSWORD={PASSWORDS['cdnf_reader']}", names["control"], "php", "artisan", "tinker", "--execute", code, check=False, timeout=600)
            assert result.returncode == 0, (result.stdout[-3000:], result.stderr[-3000:])
            lines = {line.split(" ", 1)[0]: json.loads(line.split(" ", 1)[1]) for line in result.stdout.splitlines() if line.split(" ", 1)[0] in ("API", "EXPORT", "PUSH", "USAGE")}
            assert set(lines) == {"API", "EXPORT", "PUSH", "USAGE"}, result.stdout[-3000:]
            api, export, push = lines["API"], lines["EXPORT"], lines["PUSH"]
            assert api["status"] == 200, api
            assert export["status"] == "succeeded", export
            assert push["error"] is None and push["missed_rows"] == 0, push
            counts["analytics API summary"] = api["body"]["data"]["requests"]
            counts["request log export, rows"] = export["rows"]
            counts["request log export, distinct event ids"] = export["distinct"]
            counts["Log Push, lines sent"] = push["lines"]
            counts["Log Push, distinct event ids"] = push["distinct"]
            counts["Log Push, rows pushed"] = push["rows_pushed"]

            print(f"surface|count (client sent {requests})")
            for surface, value in counts.items():
                print(f"{surface}|{value}")
            wrong = {surface: value for surface, value in counts.items() if int(value) != requests}
            assert not wrong, f"surfaces that do not equal the {requests} requests sent: {wrong}"
            expected_blocks = kinds.get("405", 0)
            assert blocked == expected_blocks, f"security blocks {blocked}, client saw {expected_blocks} blocked requests"
            assert tls_raw == tls_hourly == tls_failures, f"TLS failures: raw {tls_raw}, hourly {tls_hourly}, client {tls_failures}"
            print(f"cache hits {hits}; blocked requests {blocked}; TLS failures raw {tls_raw}, hourly {tls_hourly}")
            # Usage counts what the cell counters count: allowed client requests, never a blocked one.
            allowed = f"{scoped} AND event_type = 'request' AND security_action = 'allow'"
            expected_usage = dict(zip(("requests", "bytes_in", "bytes_out", "cache_hits"), map(int, clickhouse(
                f"SELECT count(), sum(bytes_in), sum(bytes_sent), countIf(cache_status = 'HIT') FROM cdnf.edge_events WHERE {allowed}").split())))
            rollup = dict(zip(("requests", "bytes_in", "bytes_out", "cache_hits"), map(int, clickhouse(
                f"SELECT sum(requests), sum(bytes_in), sum(bytes_out), sum(cache_hits) FROM cdnf.edge_usage_hourly WHERE {scoped}").split())))
            assert expected_usage["requests"] == requests - expected_blocks, f"allowed requests {expected_usage['requests']}, client {requests - expected_blocks}"
            assert rollup == expected_usage, f"edge_usage_hourly {rollup}, allowed raw events {expected_usage}"
            assert lines["USAGE"] == expected_usage, f"usage build {lines['USAGE']}, allowed raw events {expected_usage}"
            print(f"usage {lines['USAGE']}")
    finally:
        run("docker", "rm", "-fv", *names.values(), check=False)
        run("docker", "network", "rm", network, check=False)
    print("e2e telemetry count parity passed")


if __name__ == "__main__":
    main()
