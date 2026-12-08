"""Every role's rendered bundle must be accepted by Docker Compose itself, not just by Fleet's own checks."""
from __future__ import annotations

import re
import shutil
import subprocess
import sys
from pathlib import Path
from types import SimpleNamespace

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))

from cdnfoundry_fleet import impact  # noqa: E402
from cdnfoundry_fleet.common import ValidationError  # noqa: E402
from cdnfoundry_fleet.engine import FleetEngine  # noqa: E402
from cdnfoundry_fleet.render import Renderer  # noqa: E402
from cdnfoundry_fleet.state import FleetState  # noqa: E402

ROOT = Path(__file__).resolve().parents[2]
D = "sha256:" + "a" * 64
pytestmark = pytest.mark.skipif(shutil.which("docker") is None, reason="docker is required")


def images() -> dict[str, str]:
    names = set(re.findall(r"\$\{(CDNF_[A-Z_]+_IMAGE)", (ROOT / "compose.prod.yml").read_text()))
    return {n: f"registry.example/{n.lower()}@{D}" for n in names}


def test_every_role_bundle_passes_docker_compose_config(tmp_path: Path) -> None:
    store = FleetState(tmp_path / "state")
    state = store.init({"operator_domain": "ops.example.test", "platform_domain": "cdn.example.test", "release": "v2.0.0", "acme_email": "acme@example.test"})
    nodes = [("control-1", "control", "93.184.216.10"), ("dns-1", "dns", "93.184.216.11"), ("pop-1", "dns-edge", "93.184.216.12"),
             ("pop-2", "edge", "93.184.216.13")]
    for name, role, ip in nodes:
        state = store.add_node(state, {"name": name, "role": role, "public_ipv4": ip, "extra_env": images()})
    store.configure_feature(state, "monitoring", {"mode": "colocated"})
    state = store.load()
    out = tmp_path / "bundles"
    Renderer(ROOT, store, out).render(state)
    for name, role, _ in nodes:
        done = subprocess.run(["docker", "compose", "--env-file", ".env.prod", "--profile", "*", "config", "--quiet"], cwd=out / name,
                              capture_output=True, text=True, check=False)
        assert done.returncode == 0, f"{name} ({role}): {done.stderr.strip()[-400:]}"


def test_every_service_a_start_script_runs_exists_in_its_own_bundle(tmp_path: Path) -> None:
    import yaml

    store = FleetState(tmp_path / "state")
    state = store.init({"operator_domain": "ops.example.test", "platform_domain": "cdn.example.test", "release": "v2.0.0", "acme_email": "acme@example.test"})
    for name, role, ip in [("control-1", "control", "93.184.216.10"), ("dns-1", "dns", "93.184.216.11"), ("pop-1", "dns-edge", "93.184.216.12"),
                           ("pop-2", "edge", "93.184.216.13")]:
        state = store.add_node(state, {"name": name, "role": role, "public_ipv4": ip, "extra_env": images()})
    store.configure_feature(state, "monitoring", {"mode": "colocated"})
    Renderer(ROOT, store, tmp_path / "bundles").render(store.load())
    for bundle in sorted((tmp_path / "bundles").iterdir()):
        if not bundle.is_dir() or bundle.suffix == ".previous":
            continue
        services = set(yaml.safe_load((bundle / "compose.yml").read_text())["services"])
        script = (bundle / "start.sh").read_text()
        named = set(re.findall(r"(?:run --rm|exec -T|up -d(?: --wait)?(?: --wait-timeout \d+)?) ((?:[a-z][a-z0-9-]+ ?)+)", script))
        used = {w for group in named for w in group.split() if not w.startswith("-")}
        used |= set(re.findall(r"run --rm (?:--no-deps )?([a-z][a-z0-9-]+)", script))
        missing = sorted(used - services - {"sh", "psql"})
        assert not missing, f"{bundle.name}: start.sh uses services its compose file lacks: {missing}"


def test_the_origin_probe_worker_runs_only_on_edge_hosts_and_only_while_the_feature_is_enabled(tmp_path: Path) -> None:
    import yaml

    nodes = [("control-1", "control", "93.184.216.10"), ("dns-1", "dns", "93.184.216.11"), ("pop-1", "dns-edge", "93.184.216.12"), ("pop-2", "edge", "93.184.216.13")]
    store = FleetState(tmp_path / "state")
    state = store.init({"operator_domain": "ops.example.test", "platform_domain": "cdn.example.test", "release": "v2.0.0", "acme_email": "acme@example.test"})
    for name, role, ip in nodes:
        state = store.add_node(state, {"name": name, "role": role, "public_ipv4": ip, "extra_env": images()})
    store.configure_feature(state, "monitoring", {"mode": "colocated"})
    out = tmp_path / "bundles"
    renderer = Renderer(ROOT, store, out)

    def render() -> None:
        renderer.render(store.load())

    def services(name: str) -> dict:
        return yaml.safe_load((out / name / "compose.yml").read_text())["services"]

    render()
    for name, role, _ in nodes:
        assert "origin-probe" not in services(name), f"{name}: the worker is not deployed while the feature is off"
        start = (out / name / "start.sh").read_text()
        assert ("grep -Fxq origin-probe" in start) == (role in {"edge", "dns-edge"})
    store.configure_feature(store.load(), "origin_probe", {"mode": "enabled"})
    render()
    assert "origin-probe" not in services("pop-2"), "offline render has no current control-plane approval"
    assert 'docker stop --time 10' in (out / "pop-2" / "start.sh").read_text()
    renderer = Renderer(ROOT, store, out, origin_probe_allowed=True)
    render()
    for name, role, _ in nodes:
        start = (out / name / "start.sh").read_text()
        if role in {"edge", "dns-edge"}:
            worker = services(name)["origin-probe"]
            assert worker["read_only"] and worker["cap_drop"] == ["ALL"] and worker["mem_limit"] == "128m" and worker["pids_limit"] == 128 and worker["cpus"] == 0.25
            assert worker["cpu_shares"] == 128
            assert list(worker["networks"]) == ["egress"], "the worker joins the egress network alone"
            assert "ports" not in worker
            assert "grep -Fxq origin-probe" in start and "up -d --no-deps --wait --wait-timeout 60 origin-probe" in start
            assert "EDGE_PROBE_SOCKET=/run/probe/probe.sock" in (out / name / ".env.prod").read_text()
            done = subprocess.run(["docker", "compose", "--env-file", ".env.prod", "--profile", "origin-probe", "--profile", "edge", "config", "--quiet"], cwd=out / name,
                                  capture_output=True, text=True, check=False)
            assert done.returncode == 0, f"{name}: {done.stderr.strip()[-400:]}"
        else:
            assert "origin-probe" not in services(name) and "origin-probe" not in start, f"{name} runs no edge agent, so it runs no worker"
    store.configure_feature(store.load(), "origin_probe", {"mode": "disabled"})
    before = impact.profile(out / "pop-2")
    render()
    assert "origin-probe" not in services("pop-2")
    rows = impact.plan_node("pop-2", before, impact.profile(out / "pop-2"))
    assert impact.live_items(rows) == [("origin-probe", "reconcile")]
    assert impact.widest(rows) == "reconcile"


def test_the_upload_scanner_runs_only_on_edge_hosts_and_only_while_the_feature_is_enabled(tmp_path: Path) -> None:
    import yaml

    nodes = [("control-1", "control", "93.184.216.10"), ("dns-1", "dns", "93.184.216.11"), ("pop-1", "dns-edge", "93.184.216.12"), ("pop-2", "edge", "93.184.216.13")]
    store = FleetState(tmp_path / "state")
    state = store.init({"operator_domain": "ops.example.test", "platform_domain": "cdn.example.test", "release": "v2.0.0", "acme_email": "acme@example.test"})
    for name, role, ip in nodes:
        state = store.add_node(state, {"name": name, "role": role, "public_ipv4": ip, "extra_env": images()})
    store.configure_feature(state, "monitoring", {"mode": "colocated"})
    out = tmp_path / "out"

    def services(name: str) -> dict:
        return yaml.safe_load((out / name / "compose.yml").read_text())["services"]

    renderer = Renderer(ROOT, store, out)
    renderer.render(store.load())
    for name, _, _ in nodes:
        assert "upload-scanner" not in services(name), f"{name}: the scanner is not deployed while the feature is off"
        assert "upload-scanner" not in (out / name / "start.sh").read_text()

    store.configure_feature(store.load(), "upload_scanner", {"mode": "enabled"})
    renderer.render(store.load())
    for name, role, _ in nodes:
        start = (out / name / "start.sh").read_text()
        if role not in {"edge", "dns-edge"}:
            assert "upload-scanner" not in services(name) and "upload-scanner" not in start
            continue
        scanner = services(name)["upload-scanner"]
        assert scanner["read_only"] and scanner["cap_drop"] == ["ALL"] and "ports" not in scanner
        assert list(scanner["networks"]) == ["egress"], "the scanner reaches nothing but the signature mirror"
        assert "upload-scanner-socket:/run/clamav:ro" in services(name)["cell-01"]["volumes"]
        assert (out / name / "docker" / "clamav" / "clamd.conf").exists()
        assert "--profile upload-scanner" in start
        done = subprocess.run(["docker", "compose", "--env-file", ".env.prod", "--profile", "upload-scanner", "--profile", "edge", "config", "--quiet"], cwd=out / name,
                              capture_output=True, text=True, check=False)
        assert done.returncode == 0, f"{name}: {done.stderr.strip()[-400:]}"


def test_fleet_reads_probe_policy_from_the_installed_primary(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr("time.sleep", lambda _seconds: None)
    calls = []
    answer = SimpleNamespace(ok=True, stdout="allowed\n")

    def run(target, command, *, timeout):
        calls.append((target, command, timeout))
        return answer

    engine = FleetEngine(tmp_path / "state", ROOT, tmp_path / "bundle", transport=SimpleNamespace(run=run))
    state = {
        "features": {"origin_probe": {"mode": "enabled"}},
        "nodes": {"z-primary": {"role": "control"}, "a-standby": {"role": "control"}, "edge": {"role": "edge"}},
        "ha": {"standby": "a-standby"},
    }
    monkeypatch.setattr(engine, "installed", lambda: {"z-primary", "a-standby"})
    monkeypatch.setattr(engine, "targets", lambda _state: {"z-primary": "primary SSH target"})
    assert engine._origin_probe_allowed(state)
    assert len(calls) == 1
    assert calls[0][0] == "primary SSH target"
    assert calls[0][2] == 20
    assert "OriginMonitoring::manualAllowed()" in calls[0][1]
    assert "-e HOME=/tmp" in calls[0][1]

    answer.stdout = "disabled\n"
    assert not engine._origin_probe_allowed(state)
    assert len(calls) == 2

    # A control node whose core container is mid-restart (its own image pull and migration, not just a brief blip)
    # answers badly for a while; this waits as long as node_gate already waits for a node to come back before
    # giving up, so a real upgrade's own restart window never blocks an unrelated edge-only apply.
    answer.ok = False
    with pytest.raises(ValidationError, match="could not read origin probe policy"):
        engine._origin_probe_allowed(state)
    assert len(calls) == 20  # gate_with_retry's default 18 attempts

    answer.ok = True
    state["features"]["origin_probe"]["mode"] = "disabled"
    assert not engine._origin_probe_allowed(state)
    assert len(calls) == 20  # the feature check short-circuits before it ever reaches the control node


def test_probe_policy_reconciliation_uses_only_the_installed_worker_plan(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    engine = FleetEngine(tmp_path / "state", ROOT, tmp_path / "bundles")
    nodes = {"pop": {"role": "edge"}, "uninstalled": {"role": "edge"}}
    state = {"nodes": nodes, "global": {"release": "v2.0.0"}}
    monkeypatch.setattr(engine, "state", lambda: state)
    monkeypatch.setattr(engine, "installed", lambda: {"pop"})
    monkeypatch.setattr(engine, "_origin_probe_allowed", lambda _: True)
    manifest = {"release": "v2.0.0"}
    monkeypatch.setattr(engine, "release_manifest", lambda: manifest)
    path = engine._profile_file("pop")
    path.parent.mkdir(parents=True)
    path.write_text('{"services":{"edge-agent":"already running"}}')
    monkeypatch.setattr(engine, "_render", lambda supplied_state, *, origin_probe_allowed: None)
    worker = SimpleNamespace(service="origin-probe", action="reconcile")
    other = SimpleNamespace(service="edge-agent", action="recreate")
    monkeypatch.setattr(engine, "service_plan", lambda names: [worker, other])
    assert not engine.reconcile_origin_probe().ok

    monkeypatch.setattr(engine, "service_plan", lambda names: [worker])
    monkeypatch.setattr(engine, "_missing_access", lambda supplied_state, names: None)

    def apply(plan, release, *, log):
        assert release == manifest
        assert {step.node for step in plan.steps} == {"pop"}
        assert [step.kind for step in plan.steps] == ["upload", "validate", "activate_live", "gate"]
        assert plan.steps[2].detail == "origin-probe:reconcile"
        path.write_text('{"services":{"edge-agent":"already running","origin-probe":"current"}}')
        return SimpleNamespace(ok=True, done=[step.id for step in plan.steps])

    monkeypatch.setattr(engine, "_engine", lambda _: SimpleNamespace(apply=apply))
    result = engine.reconcile_origin_probe()
    assert result.ok and len(result.done) == 4
    result = engine.reconcile_origin_probe()
    assert result.ok and result.done == []
