"""Narrow activation: in-place file updates and service-level reloads, on a real filesystem and with real containers.

The first half runs the exact shell Fleet sends to a host against a temporary directory. The second half starts a real
gateway container from the production image family and proves, by container ID and start time, that an allowlist edit
reloads the gateway and recreates nothing. It is skipped when Docker or the gateway image is not available.
"""
from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from threading import Event
from urllib.error import URLError
from urllib.request import urlopen

import pytest
import yaml

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))

from cdnfoundry_fleet import actions as a  # noqa: E402

ROOT = Path(__file__).resolve().parents[2]


def production_image(service: str) -> str:
    return yaml.safe_load((ROOT / "compose.prod.yml").read_text())["services"][service]["image"]


GATEWAY_IMAGE = production_image("caddy")


def sh(script: str, cwd: Path | None = None) -> subprocess.CompletedProcess:
    return subprocess.run(["sh", "-c", script], cwd=cwd, capture_output=True, text=True, check=False, timeout=120)


def write_tree(root: Path, files: dict[str, str]) -> None:
    for name, text in files.items():
        path = root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text)


def tree(root: Path) -> dict[str, str]:
    return {str(p.relative_to(root)): p.read_text() for p in sorted(root.rglob("*")) if p.is_file()}


def test_the_sync_updates_files_in_place_and_removes_files_the_new_bundle_does_not_hold(tmp_path: Path) -> None:
    live, nxt = tmp_path / "live", tmp_path / "live.next"
    write_tree(live, {"docker/a.yml": "old-a", "docker/gone.yml": "old", "generated/list.caddy": "old-list", ".cdnf-good": "", "RELEASE": "1"})
    write_tree(nxt, {"docker/a.yml": "new-a", "docker/added.yml": "added", "generated/list.caddy": "new-list", "RELEASE": "2"})
    inodes = {p: (live / p).stat().st_ino for p in ("docker/a.yml", "generated/list.caddy")}
    directory = live.stat().st_ino
    done = sh(sync_command(live, nxt, backup=True))
    assert done.returncode == 0, done.stderr
    assert tree(live) == {"docker/a.yml": "new-a", "docker/added.yml": "added", "generated/list.caddy": "new-list", "RELEASE": "2"}
    assert {p: (live / p).stat().st_ino for p in inodes} == inodes, "a rewritten file keeps its inode, so a container bind mount still sees it"
    assert live.stat().st_ino == directory, "the directory is never replaced"
    previous = tmp_path / "live.previous"
    assert tree(previous) == {"docker/a.yml": "old-a", "docker/gone.yml": "old", "generated/list.caddy": "old-list", ".cdnf-good": "", "RELEASE": "1"}


def sync_command(live: Path, nxt: Path, *, backup: bool) -> str:
    return a.sync_script(str(nxt), str(live), keep_good_copy=backup)


def test_a_directory_that_never_passed_its_gate_is_not_kept_as_the_rollback_target(tmp_path: Path) -> None:
    live, nxt = tmp_path / "live", tmp_path / "live.next"
    write_tree(live, {"RELEASE": "1"})
    write_tree(nxt, {"RELEASE": "2"})
    assert sh(sync_command(live, nxt, backup=True)).returncode == 0
    assert not (tmp_path / "live.previous").exists()
    assert (live / "RELEASE").read_text() == "2"


def test_a_first_install_creates_the_directory(tmp_path: Path) -> None:
    live, nxt = tmp_path / "live", tmp_path / "live.next"
    write_tree(nxt, {"compose.yml": "services: {}", "generated/x": "1"})
    assert sh(sync_command(live, nxt, backup=True)).returncode == 0
    assert tree(live) == {"compose.yml": "services: {}", "generated/x": "1"}


def test_restoring_the_previous_files_returns_the_directory_to_what_it_was(tmp_path: Path) -> None:
    live, nxt = tmp_path / "live", tmp_path / "live.next"
    original = {"docker/a.yml": "old-a", "docker/gone.yml": "old", ".cdnf-good": "", "RELEASE": "1"}
    write_tree(live, original)
    write_tree(nxt, {"docker/a.yml": "new-a", "RELEASE": "2"})
    assert sh(sync_command(live, nxt, backup=True)).returncode == 0
    assert sh(sync_command(live, tmp_path / "live.previous", backup=False)).returncode == 0
    assert tree(live) == original


def test_running_the_sync_twice_after_the_staged_directory_is_gone_changes_nothing(tmp_path: Path) -> None:
    live, nxt = tmp_path / "live", tmp_path / "live.next"
    write_tree(live, {"a": "1", ".cdnf-good": ""})
    write_tree(nxt, {"a": "2"})
    command = f"set -e; if [ -d {nxt} ]; then {sync_command(live, nxt, backup=True)}; rm -rf {nxt}; fi"
    assert sh(command).returncode == 0 and sh(command).returncode == 0
    assert tree(live) == {"a": "2"} and (tmp_path / "live.previous" / "a").read_text() == "1"


def test_live_commands_order_the_firewall_then_reloads_then_restarts_then_recreations() -> None:
    commands = a.live_commands([("prometheus", "reload"), ("vector", "restart"), ("core", "recreate"), ("host", "firewall"), ("horizon", "recreate")])
    assert commands[0] == "./firewall.sh"
    text = "\n".join(commands)
    assert text.index("promtool check config") < text.index("kill -s HUP prometheus") < text.index("vector validate") < text.index("restart vector") < text.index("up -d --no-deps core horizon")
    assert a.decode_live(a.encode_live([("caddy", "reload"), ("host", "firewall")])) == [("caddy", "reload"), ("host", "firewall")]


def test_a_reload_with_no_defined_command_is_refused_and_not_guessed() -> None:
    with pytest.raises(a.ActionError):
        a.live_commands([("loki", "reload")])


@pytest.mark.parametrize("service", ["migrate", "pdns-migrate", "clickhouse-migrate", "grafana-control-db-provision"])
def test_one_shot_activation_waits_for_the_tool_and_propagates_its_exit_status(service: str) -> None:
    assert a.live_commands([(service, "restart")]) == [f"{a.COMPOSE} run --rm --no-deps {service}", a.LOG_COLLECTOR_REFRESH]


def test_grafana_bootstrap_is_a_continuous_reconciler_and_is_restarted() -> None:
    assert a.live_commands([("grafana-bootstrap", "restart")]) == [f"{a.COMPOSE} restart grafana-bootstrap"]


GATEWAY = """{
	admin off
	auto_https off
}
:8080 {
	@outside {
		path /admin
		not {
			import /etc/caddy/allowlists/management-networks.caddy
		}
	}
	handle @outside {
		respond "Forbidden" 403
	}
	respond "ok" 200
}
"""

needs_gateway = pytest.mark.skipif(shutil.which("docker") is None or subprocess.run(["docker", "image", "inspect", GATEWAY_IMAGE], capture_output=True).returncode != 0,
                                   reason="Docker and the gateway image are required")


def docker(*args: str, cwd: Path | None = None) -> subprocess.CompletedProcess:
    return subprocess.run(["docker", *args], cwd=cwd, capture_output=True, text=True, check=False, timeout=180)


def inspect(container: str) -> tuple[str, str, int]:
    result = docker("inspect", container)
    assert result.returncode == 0, result.stderr
    data = json.loads(result.stdout)[0]
    return data["Id"], data["State"]["StartedAt"], data["RestartCount"]


@needs_gateway
def test_an_allowlist_edit_reloads_the_gateway_without_recreating_it_and_a_bad_file_is_refused(tmp_path: Path) -> None:
    project = tmp_path / "node"
    (project / "deploy/production").mkdir(parents=True)
    (project / "generated/allowlists").mkdir(parents=True)
    (project / "deploy/production/Caddyfile").write_text(GATEWAY)
    (project / "generated/allowlists/management-networks.caddy").write_text("remote_ip 192.0.2.0/24\n")
    (project / ".env.prod").write_text("")
    name = f"cdnf-live-{os.getpid()}"
    port = 28000 + os.getpid() % 1000
    (project / "compose.yml").write_text(
        f"name: {name}\nservices:\n  caddy:\n    image: {GATEWAY_IMAGE}\n    container_name: {name}-caddy\n    ports: ['127.0.0.1:{port}:8080']\n    volumes:\n"
        "      - ./deploy/production/Caddyfile:/etc/caddy/Caddyfile:ro\n      - ./generated/allowlists:/etc/caddy/allowlists:ro\n    profiles: [control]\n")
    try:
        assert docker("compose", "--env-file", ".env.prod", "--profile", "*", "up", "-d", cwd=project).returncode == 0
        container = f"{name}-caddy"
        before = inspect(container)

        def status() -> int:
            for _ in range(20):
                out = subprocess.run(["curl", "-s", "-o", "/dev/null", "-w", "%{http_code}", f"http://127.0.0.1:{port}/admin"], capture_output=True, text=True)
                if out.stdout.strip() not in {"", "000"}:
                    return int(out.stdout)
                time.sleep(0.5)
            raise AssertionError("the gateway did not answer")

        assert status() == 403  # the client is outside the list

        # Stage the new list the way Fleet does, then run the exact commands of the narrow activation.
        nxt = tmp_path / "node.next"
        shutil.copytree(project, nxt)
        (nxt / "generated/allowlists/management-networks.caddy").write_text("remote_ip 0.0.0.0/0 ::/0\n")
        (project / ".cdnf-good").write_text("")
        script = f"set -e; {a.sync_script(str(nxt), str(project), keep_good_copy=True)}; cd {project}" + "".join(f" && {{ {c}; }}" for c in a.live_commands([("caddy", "reload")]))
        stop, started = Event(), Event()
        samples: list[int | str] = []

        def sample_serving_path() -> None:
            while not stop.is_set():
                try:
                    with urlopen(f"http://127.0.0.1:{port}/", timeout=1) as response:
                        samples.append(response.status)
                except (URLError, TimeoutError) as error:
                    samples.append(str(error))
                started.set()
                stop.wait(0.02)

        with ThreadPoolExecutor(max_workers=1) as monitor:
            probe = monitor.submit(sample_serving_path)
            try:
                assert started.wait(3), "continuity probe did not start"
                done = sh(script)
            finally:
                stop.set()
            probe.result()
        assert done.returncode == 0, done.stdout + done.stderr
        assert len(samples) > 1 and set(samples) == {200}, samples
        print(f"gateway_reload_requests={len(samples)} gateway_reload_failures=0")
        assert status() == 200, "the gateway reads the new list"
        assert inspect(container) == before, "the gateway container was neither recreated nor restarted"

        # A list the gateway cannot parse is refused before the reload; the running configuration keeps serving.
        shutil.rmtree(nxt)
        shutil.copytree(project, nxt)
        (nxt / "generated/allowlists/management-networks.caddy").write_text("not-a-matcher 1\n")
        bad = sh(f"set -e; {a.sync_script(str(nxt), str(project), keep_good_copy=True)}; cd {project}" + "".join(f" && {{ {c}; }}" for c in a.live_commands([("caddy", "reload")])))
        assert bad.returncode != 0
        assert status() == 200 and inspect(container) == before

        # The rollback puts the last known-good files back in place and reloads the same service.
        back = sh(f"set -e; {a.sync_script(str(project) + '.previous', str(project), keep_good_copy=False)}; cd {project}" + "".join(f" && {{ {c}; }}" for c in a.live_commands([("caddy", "reload")])))
        assert back.returncode == 0, back.stdout + back.stderr
        assert (project / "generated/allowlists/management-networks.caddy").read_text() == "remote_ip 192.0.2.0/24\n"
        assert status() == 403 and inspect(container) == before
    finally:
        docker("compose", "--env-file", ".env.prod", "--profile", "*", "down", "-t", "1", cwd=project)


def have_images(*services: str) -> bool:
    return shutil.which("docker") is not None and all(docker("image", "inspect", production_image(s)).returncode == 0 for s in services)


PROMETHEUS = """global: {scrape_interval: 1m}
rule_files: [/etc/prometheus/rules.yml]
scrape_configs:
  - job_name: self
    file_sd_configs: [{files: [/etc/prometheus/targets.yml]}]
"""
ALERTMANAGER = """route: {receiver: none}
receivers: [{name: none}]
"""
VECTOR = """sources: {demo: {type: demo_logs, format: json, interval: 1}}
sinks: {out: {type: blackhole, inputs: [demo]}}
"""


def run_live(project: Path, nxt: Path, items: list[tuple[str, str]]) -> subprocess.CompletedProcess:
    """The command line of a narrow activation exactly as the engine builds it."""
    return sh(f"set -e; if [ -d {nxt} ]; then {a.sync_script(str(nxt), str(project), keep_good_copy=True)}; rm -rf {nxt}; fi; cd {project}"
              + "".join(f" && {{ {c}; }}" for c in a.live_commands(items)))


def stage(project: Path, nxt: Path, files: dict[str, str]) -> None:
    shutil.rmtree(nxt, ignore_errors=True)
    shutil.copytree(project, nxt, ignore=shutil.ignore_patterns(".cdnf-good"))
    for name, text in files.items():
        (nxt / name).write_text(text)
    (project / ".cdnf-good").write_text("")


@pytest.mark.skipif(not have_images("prometheus", "alertmanager", "vector"), reason="the pinned production images are not on this host")
def test_reloads_restarts_and_recreations_touch_only_the_named_service_on_the_pinned_production_images(tmp_path: Path) -> None:
    project = tmp_path / "node"
    for directory in ("docker/prometheus", "docker/alertmanager", "docker/vector", "generated"):
        (project / directory).mkdir(parents=True)
    files = {"docker/prometheus/prometheus.yml": PROMETHEUS, "docker/prometheus/rules.yml": "groups: []\n", "generated/targets.yml": "[]\n",
             "docker/alertmanager/alertmanager.yml": ALERTMANAGER, "docker/vector/vector.yaml": VECTOR, ".env.prod": ""}
    write_tree(project, files)
    for path in project.rglob("*"):
        path.chmod(0o755 if path.is_dir() else 0o644)
    name = f"cdnf-live2-{os.getpid()}"
    (project / "compose.yml").write_text(f"""name: {name}
services:
  prometheus:
    image: {production_image('prometheus')}
    command: [--config.file=/etc/prometheus/prometheus.yml, --storage.tsdb.path=/prometheus]
    volumes: ['./docker/prometheus/prometheus.yml:/etc/prometheus/prometheus.yml:ro', './docker/prometheus/rules.yml:/etc/prometheus/rules.yml:ro', './generated/targets.yml:/etc/prometheus/targets.yml:ro']
    profiles: [telemetry]
  alertmanager:
    image: {production_image('alertmanager')}
    volumes: ['./docker/alertmanager/alertmanager.yml:/etc/alertmanager/alertmanager.yml:ro']
    profiles: [telemetry]
  vector:
    image: {production_image('vector')}
    volumes: ['./docker/vector/vector.yaml:/etc/vector/vector.yaml:ro']
    environment: {{MARKER: one}}
    profiles: [telemetry]
""")
    base = ["docker", "compose", "--env-file", ".env.prod", "--profile", "*"]
    nxt = tmp_path / "node.next"

    def ids() -> dict[str, tuple[str, str, int]]:
        return {s: inspect(f"{name}-{s}-1") for s in ("prometheus", "alertmanager", "vector")}

    try:
        assert subprocess.run([*base, "up", "-d"], cwd=project, capture_output=True, text=True, timeout=180).returncode == 0
        for _ in range(30):  # Prometheus and Alertmanager answer only after start
            if docker("exec", f"{name}-prometheus-1", "wget", "-qO-", "http://127.0.0.1:9090/-/ready").returncode == 0:
                break
            time.sleep(1)
        before = ids()

        # A reload: a new rule file is read, the same containers keep running.
        stage(project, nxt, {"docker/prometheus/rules.yml": "groups:\n  - name: probe\n    rules:\n      - record: probe_one\n        expr: vector(1)\n"})
        done = run_live(project, nxt, [("prometheus", "reload")])
        assert done.returncode == 0, done.stdout + done.stderr
        assert "probe" in docker("exec", f"{name}-prometheus-1", "wget", "-qO-", "http://127.0.0.1:9090/api/v1/rules").stdout, "Prometheus reads the new rule"
        assert ids() == before

        # A broken configuration is refused by promtool before any signal is sent; the old rule keeps loaded.
        stage(project, nxt, {"docker/prometheus/prometheus.yml": "scrape_configs: [this is not valid"})
        bad = run_live(project, nxt, [("prometheus", "reload")])
        assert bad.returncode != 0 and ids() == before
        assert "probe" in docker("exec", f"{name}-prometheus-1", "wget", "-qO-", "http://127.0.0.1:9090/api/v1/rules").stdout
        restored = sh(f"set -e; {a.sync_script(str(project) + '.previous', str(project), keep_good_copy=False)}")
        assert restored.returncode == 0 and (project / "docker/prometheus/prometheus.yml").read_text() == PROMETHEUS

        # Alertmanager reloads too.
        stage(project, nxt, {"docker/alertmanager/alertmanager.yml": ALERTMANAGER + "# changed\n"})
        assert run_live(project, nxt, [("alertmanager", "reload")]).returncode == 0
        assert ids() == before

        # A restart: validated first, only that container restarts. A broken pipeline is refused and the old process keeps running.
        stage(project, nxt, {"docker/vector/vector.yaml": VECTOR.replace("interval: 1", "interval: 2")})
        assert run_live(project, nxt, [("vector", "restart")]).returncode == 0
        after = ids()
        assert after["vector"][0] == before["vector"][0] and after["vector"][1] != before["vector"][1], "vector restarted"
        assert after["prometheus"] == before["prometheus"] and after["alertmanager"] == before["alertmanager"]
        stage(project, nxt, {"docker/vector/vector.yaml": "sources: {broken"})
        assert run_live(project, nxt, [("vector", "restart")]).returncode != 0
        assert ids() == after

        # A recreation: one service whose Compose configuration changed; the others keep their container and start time.
        stage(project, nxt, {"compose.yml": (project / "compose.yml").read_text().replace("MARKER: one", "MARKER: two")})
        assert run_live(project, nxt, [("vector", "recreate")]).returncode == 0
        last = ids()
        assert last["vector"][0] != after["vector"][0], "vector was recreated"
        assert last["prometheus"] == after["prometheus"] and last["alertmanager"] == after["alertmanager"]
    finally:
        subprocess.run([*base, "down", "-t", "1"], cwd=project, capture_output=True, timeout=120)


@pytest.mark.skipif(
    not have_images("loki", "dnsdist", "pdns-auth", "clickhouse"),
    reason="the pinned DNS and telemetry images are not on this host",
)
def test_dns_and_telemetry_activation_preserves_unrelated_containers(tmp_path: Path) -> None:
    project = tmp_path / "node"
    name = f"cdnf-live-runtime-{os.getpid()}"
    write_tree(project, {
        ".env.prod": "",
        "loki.yml": (ROOT / "docker/loki/loki.yml").read_text(),
        "dnsdist.conf": 'setLocal("0.0.0.0:53")\nsetACL({"0.0.0.0/0"})\naddAction(AllRule(), SpoofAction("192.0.2.10"))\n',
        "migrations/001_fixture.sql": "CREATE TABLE IF NOT EXISTS cdnf.fixture (id UInt8) ENGINE = TinyLog;\n",
    })
    (project / "migrations").chmod(0o755)
    for fixture in ("loki.yml", "dnsdist.conf", "migrations/001_fixture.sql"):
        (project / fixture).chmod(0o644)
    (project / "compose.yml").write_text(f"""name: {name}
services:
  loki:
    image: {production_image('loki')}
    user: "0:0"
    command: [-config.file=/etc/loki/loki.yml, -config.expand-env=true]
    environment:
      LOKI_RETENTION_PERIOD: 168h
      LOKI_MAX_QUERY_LENGTH: 168h
    volumes: ['./loki.yml:/etc/loki/loki.yml:ro']
    tmpfs: [/loki]
  dnsdist:
    image: {production_image('dnsdist')}
    command: [--supervised, --disable-syslog]
    volumes: ['./dnsdist.conf:/etc/dnsdist/dnsdist.conf:ro']
  pdns-auth:
    image: {production_image('pdns-auth')}
    entrypoint: [sh, -ec]
    command: ['if [ ! -s /tmp/pdns.sqlite3 ]; then sqlite3 /tmp/pdns.sqlite3 < /usr/local/share/doc/pdns/schema.sqlite3.sql; fi; exec pdns_server --launch=gsqlite3 --gsqlite3-database=/tmp/pdns.sqlite3 --daemon=no --guardian=no']
  clickhouse:
    image: {production_image('clickhouse')}
    environment: {{CLICKHOUSE_DB: cdnf, CLICKHOUSE_USER: cdnf, CLICKHOUSE_PASSWORD: fixture-only}}
    tmpfs: [/var/lib/clickhouse]
  clickhouse-migrate:
    image: {production_image('clickhouse')}
    entrypoint: [sh, /migrate.sh]
    environment: {{CLICKHOUSE_HOST: clickhouse, CLICKHOUSE_USER: cdnf, CLICKHOUSE_PASSWORD: fixture-only}}
    volumes: [{ROOT}/docker/clickhouse/migrate.sh:/migrate.sh:ro, ./migrations:/migrations:ro]
    profiles: [tools]
""")
    base = ("compose", "--env-file", ".env.prod", "--profile", "*")
    services = ("clickhouse", "loki", "dnsdist", "pdns-auth")

    def snapshot() -> dict[str, tuple[str, str, int]]:
        return {service: inspect(f"{name}-{service}-1") for service in services}

    checked = {
        "loki": ("clickhouse", "wget", "-qO-", "http://loki:3100/ready"),
        "dnsdist": ("clickhouse", "nslookup", "-type=A", "fixture.example", "dnsdist"),
        "pdns-auth": ("pdns-auth", "pdns_control", "rping"),
        "clickhouse": ("clickhouse", "clickhouse-client", "--user=cdnf", "--password=fixture-only", "--query=SELECT 1"),
    }

    def wait_ready(service: str) -> None:
        for _ in range(45):
            result = docker(*base, "exec", "-T", *checked[service], cwd=project)
            if result.returncode == 0 and (service != "dnsdist" or "192.0.2.10" in result.stdout):
                return
            time.sleep(1)
        logs = docker(*base, "logs", "--tail", "12", service, cwd=project)
        pytest.fail(f"{service} did not become ready: {result.stderr}\n{logs.stdout}\n{logs.stderr}")

    try:
        started = docker(*base, "up", "-d", *services, cwd=project)
        assert started.returncode == 0, started.stderr
        for service in services:
            wait_ready(service)
        before = snapshot()
        for service in services:
            restarted = run_live(project, tmp_path / "node.next", [(service, "restart")])
            assert restarted.returncode == 0, restarted.stderr
            wait_ready(service)
            after = snapshot()
            assert after[service][0] == before[service][0]
            assert after[service][1] != before[service][1]
            assert {key: value for key, value in after.items() if key != service} == {
                key: value for key, value in before.items() if key != service
            }
            before = after

        one_shot = [("clickhouse-migrate", "restart")]
        first = run_live(project, tmp_path / "node.next", one_shot)
        assert first.returncode == 0, first.stderr
        assert "clickhouse_migrations_applied=1" in first.stdout
        repeat = run_live(project, tmp_path / "node.next", one_shot)
        assert repeat.returncode == 0, repeat.stderr
        assert "clickhouse_migrations_applied=0" in repeat.stdout
        assert snapshot() == before

        nxt = tmp_path / "node.next"
        stage(project, nxt, {
            "compose.yml": (project / "compose.yml").read_text().replace("LOKI_RETENTION_PERIOD: 168h", "LOKI_RETENTION_PERIOD: 192h"),
            "migrations/001_fixture.sql": "-- edited after application\n",
        })
        failed = run_live(project, nxt, [("dnsdist", "restart"), *one_shot, ("loki", "recreate")])
        assert failed.returncode != 0
        assert "001_fixture.sql changed after it was applied" in failed.stderr
        wait_ready("dnsdist")
        wait_ready("clickhouse")
        after = snapshot()
        assert after["dnsdist"][0] == before["dnsdist"][0]
        assert after["dnsdist"][1] != before["dnsdist"][1]
        assert {key: value for key, value in after.items() if key != "dnsdist"} == {
            key: value for key, value in before.items() if key != "dnsdist"
        }
    finally:
        docker(*base, "down", "-t", "1", cwd=project)


@pytest.mark.skipif(
    not have_images("control-db", "pdns-db") or docker("image", "inspect", "cdnfoundry-dev-core").returncode != 0,
    reason="the pinned PostgreSQL and locally built control-plane images are required",
)
def test_postgres_migration_and_provisioning_tools_are_repeatable(tmp_path: Path) -> None:
    project = tmp_path / "node"
    name = f"cdnf-live-postgres-{os.getpid()}"
    services = yaml.safe_load((ROOT / "compose.prod.yml").read_text())["services"]
    write_tree(project, {
        ".env.prod": "",
        "pdns-before.sql": "CREATE TABLE domains (id integer PRIMARY KEY);\n",
    })
    (project / "pdns-before.sql").chmod(0o644)
    databases = {"control-db": "cdnf", "pdns-db": "pdns"}
    compose_services = {
        service: {
            "image": services[service]["image"],
            "environment": {"POSTGRES_USER": database, "POSTGRES_DB": database, "POSTGRES_PASSWORD": "fixture-only"},
            "tmpfs": ["/var/lib/postgresql"],
        }
        for service, database in databases.items()
    }
    compose_services["pdns-db"]["volumes"] = ["./pdns-before.sql:/docker-entrypoint-initdb.d/10-fixture.sql:ro"]
    compose_services.update({
        "migrate": {
            "image": "cdnfoundry-dev-core",
            "pull_policy": "never",
            "profiles": ["tools"],
            "entrypoint": ["sh", "-ec", 'cp -a /opt/cdnf-vendor/. /app/vendor/; exec "$$@"', "--"],
            "command": services["migrate"]["command"],
            "environment": {
                "APP_ENV": "local", "DB_CONNECTION": "pgsql", "DB_HOST": "control-db",
                "DB_DATABASE": "cdnf", "DB_USERNAME": "cdnf", "DB_PASSWORD": "fixture-only", "DB_URL": "",
                "CACHE_STORE": "array", "QUEUE_CONNECTION": "sync", "LOG_CHANNEL": "stderr",
            },
            "volumes": [f"{ROOT}/core:/app:ro"],
            "tmpfs": ["/app/vendor:size=512m", "/app/storage:size=64m", "/app/bootstrap/cache:size=16m"],
        },
        "pdns-migrate": {
            "image": services["pdns-migrate"]["image"],
            "profiles": ["tools"],
            "command": services["pdns-migrate"]["command"],
            "environment": {"PGPASSWORD": "fixture-only"},
            "volumes": [f"{ROOT}/docker/postgres/pdns-migrations:/migrations:ro"],
        },
        "grafana-control-db-provision": {
            "image": services["grafana-control-db-provision"]["image"],
            "profiles": ["tools"],
            "command": services["grafana-control-db-provision"]["command"],
            "environment": {
                "PGHOST": "control-db", "PGDATABASE": "cdnf", "PGUSER": "cdnf", "PGPASSWORD": "fixture-only",
                "GRAFANA_POSTGRES_PASSWORD": "grafana-fixture-only",
            },
            "volumes": [f"{ROOT}/docker/grafana/postgres:/provision:ro"],
        },
    })
    (project / "compose.yml").write_text(yaml.safe_dump({"name": name, "services": compose_services}))
    base = ("compose", "--env-file", ".env.prod", "--profile", "*")
    commands = [(service, "restart") for service in ("migrate", "pdns-migrate", "grafana-control-db-provision")]

    try:
        started = docker(*base, "up", "-d", *databases, cwd=project)
        assert started.returncode == 0, started.stderr
        for service, database in databases.items():
            for _ in range(45):
                ready = docker(*base, "exec", "-T", service, "pg_isready", "-h", "127.0.0.1", "-U", database, "-d", database, cwd=project)
                if ready.returncode == 0:
                    break
                time.sleep(1)
            else:
                pytest.fail(f"{service} did not become ready: {ready.stderr}")
        before = {service: inspect(f"{name}-{service}-1") for service in databases}
        for attempt in range(2):
            applied = run_live(project, tmp_path / "node.next", commands)
            assert applied.returncode == 0, applied.stdout + applied.stderr
            if attempt == 1:
                assert "Nothing to migrate" in applied.stdout
        assert {service: inspect(f"{name}-{service}-1") for service in databases} == before

        pdns = docker(*base, "exec", "-T", "pdns-db", "psql", "-U", "pdns", "-d", "pdns", "-Atc",
                      "SELECT count(*) FROM pg_tables WHERE tablename IN ('comments', 'cryptokeys', 'domainmetadata', 'supermasters', 'tsigkeys')", cwd=project)
        assert pdns.returncode == 0 and pdns.stdout.strip() == "5", pdns.stderr
        grants = docker(*base, "exec", "-T", "control-db", "psql", "-U", "cdnf", "-d", "cdnf", "-Atc",
                        "SELECT has_column_privilege('cdnf_grafana', 'domains', 'name', 'SELECT') AND NOT has_table_privilege('cdnf_grafana', 'domains', 'UPDATE')",
                        cwd=project)
        assert grants.returncode == 0 and grants.stdout.strip() == "t", grants.stderr
    finally:
        docker(*base, "down", "-t", "1", cwd=project)


@needs_gateway
def test_origin_probe_lifecycle_only_touches_the_worker(tmp_path: Path) -> None:
    project = tmp_path / "node"
    nxt = tmp_path / "node.next"
    name = f"cdnf-worker-lifecycle-{os.getpid()}"
    serving = f"""name: {name}
services:
  serving:
    image: {GATEWAY_IMAGE}
    entrypoint: [sleep, '300']
"""
    with_worker = serving + f"""  origin-probe:
    image: {GATEWAY_IMAGE}
    profiles: [origin-probe]
    entrypoint: [sleep, '300']
"""
    write_tree(project, {".env.prod": "", "compose.yml": serving})
    base = ("compose", "--env-file", ".env.prod", "--profile", "*")
    action = [("origin-probe", "reconcile")]
    serving_name, worker_name = (f"{name}-{service}-1" for service in ("serving", "origin-probe"))
    try:
        started = docker(*base, "up", "-d", "serving", cwd=project)
        assert started.returncode == 0, started.stderr
        before = inspect(serving_name)
        stage(project, nxt, {"compose.yml": with_worker})
        enabled = run_live(project, nxt, action)
        assert enabled.returncode == 0, enabled.stdout + enabled.stderr
        worker = inspect(worker_name)
        assert inspect(serving_name) == before

        stage(project, nxt, {"compose.yml": serving})
        disabled = run_live(project, nxt, action)
        assert disabled.returncode == 0, disabled.stdout + disabled.stderr
        repeated = run_live(project, nxt, action)
        assert repeated.returncode == 0, repeated.stdout + repeated.stderr
        assert docker("inspect", "--format", "{{.State.Status}}", worker_name).stdout.strip() == "exited"
        assert inspect(serving_name) == before

        restored = sh(f"set -e; {a.sync_script(str(project) + '.previous', str(project), keep_good_copy=False)}; cd {project}; " + a.ORIGIN_PROBE_ACTIVATION)
        assert restored.returncode == 0, restored.stdout + restored.stderr
        assert inspect(worker_name)[0] == worker[0]
        assert inspect(worker_name)[1] != worker[1]
        assert inspect(serving_name) == before
    finally:
        docker(*base, "down", "-t", "1", "--remove-orphans", cwd=project)


def test_the_log_collector_is_restarted_after_a_recreation_or_a_one_shot_and_only_when_it_runs_on_the_host() -> None:
    recreated = a.live_commands([("core", "recreate")])
    assert recreated[-1] == a.LOG_COLLECTOR_REFRESH and recreated.index(f"{a.COMPOSE} up -d --no-deps core") < len(recreated) - 1
    assert "grep -qx log-collector" in a.LOG_COLLECTOR_REFRESH and "restart log-collector" in a.LOG_COLLECTOR_REFRESH
    assert a.LOG_COLLECTOR_REFRESH not in a.live_commands([("vector", "restart")]), "a plain restart keeps the container ID the collector follows"
    assert a.LOG_COLLECTOR_REFRESH not in a.live_commands([("prometheus", "reload")])


def test_a_whole_bundle_activation_restarts_the_log_collector_after_the_containers_changed(tmp_path) -> None:
    from pathlib import Path
    from scripts.cdnfoundry_fleet.render import Renderer
    from scripts.cdnfoundry_fleet.state import FleetState
    from tests.fleet.test_bundle_compose import ROOT, images

    store = FleetState(tmp_path / "state")
    state = store.init({"operator_domain": "ops.example.test", "platform_domain": "cdn.example.test", "release": "v2.0.0", "acme_email": "acme@example.test"})
    state = store.add_node(state, {"name": "control-1", "role": "control", "public_ipv4": "93.184.216.10", "extra_env": images()})
    store.configure_feature(state, "monitoring", {"mode": "colocated"})
    Renderer(ROOT, store, Path(tmp_path) / "bundles").render(store.load())
    script = (Path(tmp_path) / "bundles" / "control-1" / "start.sh").read_text()
    assert script.index("ps --status running --services") > script.index("up -d")
    assert "restart log-collector" in script and "grep -qx log-collector" in script
