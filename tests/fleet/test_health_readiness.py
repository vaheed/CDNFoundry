"""A previous unhealthy status must not short-circuit bounded activation."""
import json
from pathlib import Path
import subprocess
import sys
import time

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
from cdnfoundry_fleet.render import HEALTH_WAIT_PY


def run_wait(monkeypatch, observations, *, array=False):
    clock = [0.0]
    calls = []
    states = iter(observations)
    current = [None]

    def inspect(command, **options):
        assert command[:5] == ["docker", "compose", "--env-file", ".env.prod", "--profile"]
        assert command[-2:] == ["core", "web"]
        calls.append(command)
        current[0] = next(states, current[0])
        rows = current[0]
        if isinstance(rows, Exception):
            raise rows
        return json.dumps(rows) if array else "\n".join(json.dumps(row) for row in rows)

    monkeypatch.setattr(sys, "argv", ["-", "web core", "--profile", "control"])
    monkeypatch.setattr(time, "monotonic", lambda: clock[0])
    monkeypatch.setattr(time, "sleep", lambda seconds: clock.__setitem__(0, clock[0] + seconds))
    monkeypatch.setattr(subprocess, "check_output", inspect)
    exec(compile(HEALTH_WAIT_PY, "generated-start-readiness", "exec"), {})
    return calls, clock[0]


def row(service, health="healthy", state="running"):
    return {"Service": service, "State": state, "Health": health}


@pytest.mark.parametrize("array", [False, True])
def test_existing_unhealthy_upstream_can_recover(monkeypatch, array):
    calls, elapsed = run_wait(monkeypatch, [
        [row("core"), row("web", "unhealthy")],
        [row("core"), row("web", "starting")],
        [row("core"), row("web")],
    ], array=array)
    assert len(calls) == 3
    assert elapsed == 4


def test_missing_or_unhealthy_service_cannot_pass_the_deadline(monkeypatch):
    with pytest.raises(SystemExit, match="within 300s: web"):
        run_wait(monkeypatch, [[row("core")]])


def test_running_service_with_persistent_bad_health_cannot_pass(monkeypatch):
    with pytest.raises(SystemExit, match="within 300s: web"):
        run_wait(monkeypatch, [[row("core"), row("web", "unhealthy")]])


def test_stopped_service_fails_without_waiting(monkeypatch):
    with pytest.raises(SystemExit, match="stopped before becoming healthy: web"):
        run_wait(monkeypatch, [[row("core"), row("web", "", "exited")]])


def test_docker_failure_is_not_replaced_by_success(monkeypatch):
    with pytest.raises(subprocess.CalledProcessError):
        run_wait(monkeypatch, [subprocess.CalledProcessError(42, ["docker"])])
