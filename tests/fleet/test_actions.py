from __future__ import annotations

import sys
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))

from cdnfoundry_fleet import actions as a  # noqa: E402
from cdnfoundry_fleet.ssh import SshError, Target  # noqa: E402

D1, D2 = "sha256:" + "1" * 64, "sha256:" + "2" * 64


def manifest(version: str, edge_digest: str) -> dict[str, Any]:
    return {
        "release": version, "profile": "full", "ci_passed": True, "irreversible_migration": False,
        "images": {"openresty": edge_digest, "pdns": D1, "app": D1}, "configs": {}, "env_images": {},
        "roles": {"edge": {"images": ["openresty"]}, "dns": {"images": ["pdns"]}, "control": {"images": ["app"]}},
    }


NODES = {
    "dns-1": {"role": "dns"}, "dns-2": {"role": "dns"}, "pop-1": {"role": "edge"}, "pop-2": {"role": "edge"},
    "control-1": {"role": "control"}, "control-2": {"role": "control"},
}


@dataclass
class R:
    code: int = 0
    stdout: str = ""
    stderr: str = ""

    @property
    def ok(self) -> bool:
        return self.code == 0


class FakeTransport:
    def __init__(self) -> None:
        self.calls: list[tuple[str, str]] = []
        self.drop_on: str | None = None
        self.fail_activate: set[str] = set()
        self.pulled_digest: dict[str, str] = {}

    def run(self, target: Target, command: str, *, stdin=None, check=False, timeout=None) -> R:
        self.calls.append((target.name, command))
        if self.drop_on and self.drop_on in command:
            self.drop_on = None
            raise SshError("connection dropped")
        if "docker image inspect" in command:
            image = command.rsplit(" ", 1)[-1]
            return R(0, f"{image.split('@')[0]}@{self.pulled_digest.get(target.name, image.split('@')[1])}\n")
        if "{ ./start.sh; }" in command and ".next" in command and target.name in self.fail_activate:
            return R(1, "", "boom")
        return R()

    def upload_tree(self, target: Target, local: Path, remote: str, **_) -> None:
        self.calls.append((target.name, f"upload {remote}"))


def engine(tmp_path: Path, t: FakeTransport, gate=lambda n: (True, ""), **kw) -> a.Engine:
    targets = {n: Target(n, "127.0.0.1") for n in NODES}
    for n in NODES:
        (tmp_path / "bundles" / n).mkdir(parents=True, exist_ok=True)
        (tmp_path / "bundles" / n / "start.sh").write_text("x")
    return a.Engine(t, targets, NODES, tmp_path / "bundles", a.Journal(tmp_path / "journal.json"), gate=gate, provision=lambda _n: (True, ""), **kw)


def test_plan_orders_dns_then_pops_then_control_and_skips_unchanged_roles() -> None:
    plan = a.plan_upgrade(NODES, manifest("2.0.0", D1), manifest("2.0.1", D2))
    assert [s.node for s in plan.steps if s.kind == "gate"] == ["pop-1", "pop-2"]
    assert set(plan.skipped) == {"dns-1", "dns-2", "control-1", "control-2"}


def test_standby_is_upgraded_before_the_active_control_node_with_a_switchover() -> None:
    new = manifest("2.0.1", D2)
    new["images"]["app"] = D2
    plan = a.plan_upgrade({k: v for k, v in NODES.items() if v["role"] == "control"}, manifest("2.0.0", D1), new, ha_standby="control-2")
    assert [s.node for s in plan.steps if s.kind == "gate"] == ["control-2", "control-1"]
    assert [s.node for s in plan.steps if s.kind == "switchover"] == ["control-1"]


def test_apply_runs_every_step_and_prepulls_before_activating(tmp_path: Path) -> None:
    t = FakeTransport()
    plan = a.plan_upgrade(NODES, manifest("2.0.0", D1), manifest("2.0.1", D2))
    out = engine(tmp_path, t).apply(plan, manifest("2.0.1", D2))
    assert out.ok
    pop1 = [c for n, c in t.calls if n == "pop-1"]
    assert pop1.index(next(c for c in pop1 if "docker pull" in c)) < pop1.index(next(c for c in pop1 if "{ ./start.sh; }" in c))
    assert not any(c.startswith("docker pull") for n, c in t.calls if n == "dns-1")


def test_digest_mismatch_after_pull_stops_before_anything_restarts(tmp_path: Path) -> None:
    t = FakeTransport()
    t.pulled_digest["pop-1"] = D1
    new = manifest("2.0.1", D2)
    out = engine(tmp_path, t).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert not out.ok and "pins" in out.detail and out.rolled_back == []
    assert not any("{ ./start.sh; }" in c for _, c in t.calls)


def test_dropped_connection_resumes_where_it_stopped(tmp_path: Path) -> None:
    new = manifest("2.0.1", D2)
    plan = a.plan_upgrade(NODES, manifest("2.0.0", D1), new)
    t = FakeTransport()
    t.drop_on = "{ ./start.sh; }"
    first = engine(tmp_path, t).apply(plan, new)
    assert not first.ok and "run the action again" in first.detail
    uploads_before = sum(1 for _, c in t.calls if c.startswith("upload"))
    second = engine(tmp_path, t).apply(plan, new)
    assert second.ok
    assert uploads_before == 1
    # pop-1 is not uploaded again; only pop-2 adds an upload after the resume.
    assert sum(1 for _, c in t.calls if c.startswith("upload")) == 2


def test_broken_canary_rolls_back_and_leaves_the_other_nodes_alone(tmp_path: Path) -> None:
    t = FakeTransport()
    t.fail_activate.add("pop-1")
    new = manifest("2.0.1", D2)
    out = engine(tmp_path, t).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert not out.ok and out.failed == "pop-1:activate"
    assert out.rolled_back == ["pop-1"]
    # pop-2 only had its images pulled ahead of time; it was never uploaded to, restarted, or rolled back
    assert not any(n == "pop-2" and (c.startswith("upload") or "start.sh" in c) for n, c in t.calls)


def test_failed_health_gate_rolls_back_that_node(tmp_path: Path) -> None:
    t = FakeTransport()
    new = manifest("2.0.1", D2)
    out = engine(tmp_path, t, gate=lambda n: (n != "pop-1", "dns not answering")).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert out.failed == "pop-1:gate" and out.detail == "dns not answering" and out.rolled_back == ["pop-1"]


def test_gate_failure_on_a_later_node_rolls_back_all_when_mixed_versions_are_not_allowed(tmp_path: Path) -> None:
    t = FakeTransport()
    new = manifest("2.0.1", D2)
    out = engine(tmp_path, t, gate=lambda n: (n != "pop-2", "bad"), mixed_versions_ok=False).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert out.rolled_back == ["pop-2", "pop-1"]


def test_gate_failure_rolls_back_only_the_failed_node_when_mixed_versions_are_allowed(tmp_path: Path) -> None:
    new = manifest("2.0.1", D2)
    out = engine(tmp_path, FakeTransport(), gate=lambda n: (n != "pop-2", "bad")).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert out.rolled_back == ["pop-2"]


def test_config_rejected_by_its_validator_is_never_activated(tmp_path: Path) -> None:
    class Rejecting(FakeTransport):
        def run(self, target, command, **kw):
            if "openresty -t" in command:
                self.calls.append((target.name, command))
                return R(1, "bad directive")
            return super().run(target, command, **kw)

    t = Rejecting()
    new = manifest("2.0.1", D2)
    eng = engine(tmp_path, t, services={"pop-1": {"cell-01"}, "pop-2": {"cell-01"}})
    out = eng.apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert out.failed == "pop-1:validate" and "openresty rejected" in out.detail
    assert not any("{ ./start.sh; }" in c and "failed" not in c for _, c in t.calls)


def test_a_resumed_run_uploads_again_when_the_rendered_bundle_changed(tmp_path: Path) -> None:
    new = manifest("2.0.1", D2)
    plan = a.plan_upgrade(NODES, manifest("2.0.0", D1), new)
    t = FakeTransport()
    t.drop_on = "{ ./start.sh; }"
    assert not engine(tmp_path, t).apply(plan, new).ok
    uploads = lambda: [n for n, c in t.calls if c.startswith("upload")]  # noqa: E731
    assert uploads() == ["pop-1"]
    resumed = engine(tmp_path, t)  # building the engine writes the stub bundles; change one afterwards
    (tmp_path / "bundles" / "pop-1" / "start.sh").write_text("a different, re-rendered bundle")
    assert resumed.apply(plan, new).ok
    assert uploads().count("pop-1") == 2  # the changed bundle went up again instead of resuming past the upload


class Rendezvous(FakeTransport):
    """Every image pull waits for `parties` pulls to be in flight at once, so one that runs alone times out and fails."""

    def __init__(self, parties: int) -> None:
        super().__init__()
        import threading

        self.barrier = threading.Barrier(parties, timeout=5)
        self.lock = threading.Lock()
        self.fail_pull: set[str] = set()

    def run(self, target, command, **kw):
        if command.startswith("docker pull"):
            if target.name in self.fail_pull:
                with self.lock:
                    self.calls.append((target.name, command))
                return R(1, "", "pull denied")
            try:
                self.barrier.wait()
            except Exception:
                return R(1, "", "pulls did not overlap")
        with self.lock:
            return super().run(target, command, **kw)


def pull_plan() -> tuple[a.Plan, dict[str, Any]]:
    new = manifest("2.0.1", D2)
    return a.plan_upgrade({k: v for k, v in NODES.items() if v["role"] == "edge"}, manifest("2.0.0", D1), new), new


def test_every_host_pulls_its_images_at_the_same_time_before_any_host_changes(tmp_path: Path) -> None:
    t = Rendezvous(2)  # pop-1 and pop-2 must be pulling together, or the barrier fails the pull
    plan, new = pull_plan()
    out = engine(tmp_path, t).apply(plan, new)
    assert out.ok, out.detail
    commands = [c for _n, c in t.calls]
    assert max(i for i, c in enumerate(commands) if c.startswith("docker pull")) < min(i for i, c in enumerate(commands) if "{ ./start.sh; }" in c)


def test_one_failed_pull_changes_no_host_and_the_rerun_pulls_only_what_is_missing(tmp_path: Path) -> None:
    t = Rendezvous(1)
    t.fail_pull = {"pop-2"}
    plan, new = pull_plan()
    out = engine(tmp_path, t).apply(plan, new)
    assert not out.ok and out.failed == "pop-2:prepull" and "could not pull" in out.detail and "pull denied" in out.detail and out.rolled_back == []
    assert not any("{ ./start.sh; }" in c or c.startswith("upload") for _n, c in t.calls)
    t.fail_pull, before = set(), len([1 for n, c in t.calls if n == "pop-1" and c.startswith("docker pull")])
    assert engine(tmp_path, t).apply(plan, new).ok
    assert len([1 for n, c in t.calls if n == "pop-1" and c.startswith("docker pull")]) == before  # pop-1 was already done


def test_a_rerun_with_one_host_left_to_pull_still_pulls_before_any_host_changes(tmp_path: Path) -> None:
    t = Rendezvous(1)
    t.fail_pull = {"pop-2"}
    plan, new = pull_plan()
    assert not engine(tmp_path, t).apply(plan, new).ok
    # The same failure again: pop-1 has its images, but nothing may change while pop-2 still lacks them.
    again = engine(tmp_path, t).apply(plan, new)
    assert not again.ok and again.failed == "pop-2:prepull"
    assert not any("{ ./start.sh; }" in c or c.startswith("upload") for _n, c in t.calls)
    t.fail_pull, t.calls = set(), []
    assert engine(tmp_path, t).apply(plan, new).ok
    commands = [c for _n, c in t.calls]
    assert max(i for i, c in enumerate(commands) if c.startswith("docker pull")) < min(i for i, c in enumerate(commands) if c.startswith("upload"))


def test_a_rerun_after_a_later_failure_leaves_the_upgraded_hosts_alone(tmp_path: Path) -> None:
    t = FakeTransport()
    t.fail_activate.add("pop-2")
    plan, new = pull_plan()
    first = engine(tmp_path, t).apply(plan, new)
    assert not first.ok and first.failed == "pop-2:activate" and first.rolled_back == ["pop-2"]
    t.fail_activate, t.calls = set(), []
    assert engine(tmp_path, t).apply(plan, new).ok
    # pop-1 passed its gate and was not rolled back, so only pop-2 is worked on again.
    assert not any(n == "pop-1" and (c.startswith("upload") or "start.sh" in c) for n, c in t.calls)
    assert any(n == "pop-2" and "{ ./start.sh; }" in c for n, c in t.calls)


def test_a_hosts_images_are_pulled_in_parallel_too(tmp_path: Path) -> None:
    t = Rendezvous(3)
    new = manifest("2.0.1", D2)
    new["images"].update({"vector": D2, "agent": D2})
    new["roles"]["edge"]["images"] = ["openresty", "vector", "agent"]
    nodes = {"pop-1": {"role": "edge"}}
    (tmp_path / "bundles" / "pop-1").mkdir(parents=True)
    (tmp_path / "bundles" / "pop-1" / "start.sh").write_text("x")
    eng = a.Engine(t, {"pop-1": Target("pop-1", "127.0.0.1")}, nodes, tmp_path / "bundles", a.Journal(tmp_path / "j.json"), gate=lambda n: (True, ""), provision=lambda n: (True, ""))
    out = eng.apply(a.plan_upgrade(nodes, manifest("2.0.0", D1), new), new)
    assert out.ok, out.detail
    assert len([c for _n, c in t.calls if c.startswith("docker pull")]) == 3


def test_parallel_preparation_reports_each_step_once_and_logs_each_image(tmp_path: Path) -> None:
    from cdnfoundry_fleet.progress import Tracker

    t, lines, track = Rendezvous(2), [], Tracker()
    plan, new = pull_plan()
    eng = engine(tmp_path, t)
    eng.progress = track
    assert eng.apply(plan, new, log=lines.append).ok
    states = [e["state"] for e in track.events if e["type"] == "step" and e["id"] == "pop-1:prepull"]
    assert states == ["running", "ok"]
    assert any("pop-1: pulling openresty" in line for line in lines) and any("pop-2: openresty ready" in line for line in lines)
    assert any("Preparing 2 hosts at the same time" in line for line in lines)


def test_a_stop_request_before_preparation_changes_nothing(tmp_path: Path) -> None:
    from cdnfoundry_fleet.progress import Tracker

    t, track = Rendezvous(1), Tracker()
    track.cancel_requested = True
    plan, new = pull_plan()
    eng = engine(tmp_path, t)
    eng.progress = track
    out = eng.apply(plan, new)
    assert not out.ok and "Stopped by the operator" in out.detail and t.calls == []


class Streaming(FakeTransport):
    """A transport that can stream: start.sh prints progress lines, and a quiet period is reported."""

    def run_stream(self, target, command, on_line, *, timeout=None, on_quiet=None, heartbeat=None):
        self.calls.append((target.name, command))
        for line in ("Container pdns-db  Healthy", "", "Container web  Starting"):
            on_line(line)
        if on_quiet:
            on_quiet(45)
        return R(0, "Container pdns-db  Healthy\n\nContainer web  Starting")


def test_activation_output_reaches_the_log_line_by_line_with_quiet_periods_reported(tmp_path: Path) -> None:
    lines: list[str] = []
    t = Streaming()
    new = manifest("2.0.1", D2)
    plan = a.plan_upgrade({"pop-1": {"role": "edge"}}, manifest("2.0.0", D1), new)
    eng = engine(tmp_path, t)
    out = eng.apply(plan, new, log=lines.append)
    assert out.ok
    assert "pop-1: Container pdns-db  Healthy" in lines and "pop-1: Container web  Starting" in lines
    assert "pop-1: still working, no output for 45s in this step" in lines
    assert not any(line == "pop-1: " for line in lines), "blank host lines are not logged"


def test_a_failed_activation_reports_the_tail_of_the_hosts_output(tmp_path: Path) -> None:
    class Failing(Streaming):
        def run_stream(self, target, command, on_line, **kw):
            on_line("waiting for web to become healthy")
            return R(1, "waiting for web to become healthy\ncontainer web is unhealthy", "")

    new = manifest("2.0.1", D2)
    plan = a.plan_upgrade({"pop-1": {"role": "edge"}}, manifest("2.0.0", D1), new)
    out = engine(tmp_path, Failing()).apply(plan, new)
    assert not out.ok and out.failed == "pop-1:activate" and "container web is unhealthy" in out.detail


def test_prepare_readies_all_hosts_together_and_later_runs_do_not_repeat_it(tmp_path: Path) -> None:
    t = Rendezvous(2)
    plan, new = pull_plan()
    eng = engine(tmp_path, t)
    assert eng.prepare(plan, new) is None
    pulls = len([1 for _n, c in t.calls if c.startswith("docker pull")])
    assert pulls == 2 and {"pop-1:prepull", "pop-2:prepull"} <= eng.prepared
    assert eng.apply(plan, new).ok
    assert len([1 for _n, c in t.calls if c.startswith("docker pull")]) == pulls, "apply skipped the prepared steps"


def test_prepare_reports_a_failed_pull_and_leaves_every_host_unchanged(tmp_path: Path) -> None:
    t = Rendezvous(1)
    t.fail_pull = {"pop-1"}
    plan, new = pull_plan()
    eng = engine(tmp_path, t)
    out = eng.prepare(plan, new)
    assert out is not None and not out.ok and out.failed == "pop-1:prepull"
    assert not any(c.startswith("upload") or "start.sh" in c for _n, c in t.calls)


def test_a_failed_pull_cancels_the_waiting_pulls_without_raising(tmp_path: Path) -> None:
    """With more images than workers, a failure cancels the queued pulls; reporting must skip them instead of raising CancelledError."""
    t = Rendezvous(1)
    t.fail_pull = {"pop-1"}
    plan, new = pull_plan()
    new["roles"]["edge"]["images"] = [f"image-{i}" for i in range(a.IMAGE_WORKERS * 4)]
    new["images"] = {n: "sha256:" + "a" * 64 for n in new["roles"]["edge"]["images"]}
    out = engine(tmp_path, t).apply(plan, new)
    assert not out.ok and "pull denied" in out.detail


def test_a_failed_start_reports_the_logs_of_the_failing_containers(tmp_path: Path) -> None:
    class Crashing(FakeTransport):
        def run(self, target, command, **kw):
            if "docker logs" in command:
                self.calls.append((target.name, command))
                return R(0, "--- cdnfoundry-edge-agent-1 ---\nedge agent terminated: Unable to sign the edge identity certificate\n")
            return super().run(target, command, **kw)

    t = Crashing()
    t.fail_activate = {"pop-1"}
    new = manifest("2.0.1", D2)
    out = engine(tmp_path, t).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert out.failed == "pop-1:activate"
    assert "boom" in out.detail and "Unable to sign the edge identity certificate" in out.detail


def test_a_failed_start_still_reports_when_the_logs_cannot_be_read(tmp_path: Path) -> None:
    class Unreadable(FakeTransport):
        def run(self, target, command, **kw):
            if "docker logs" in command:
                raise SshError("connection dropped")
            return super().run(target, command, **kw)

    t = Unreadable()
    t.fail_activate = {"pop-1"}
    new = manifest("2.0.1", D2)
    out = engine(tmp_path, t).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert out.failed == "pop-1:activate" and "boom" in out.detail and "could not read container logs" in out.detail


def test_a_firewall_only_change_swaps_the_bundle_and_runs_only_the_firewall_step(tmp_path: Path) -> None:
    t = FakeTransport()
    plan = a.plan_config_change(NODES, {"dns-1"}, "2.0.0", narrow={"dns-1": "firewall"})
    assert [s.kind for s in plan.steps] == ["upload", "validate", "activate_firewall", "gate"]
    out = engine(tmp_path, t).apply(plan, manifest("2.0.0", D1))
    assert out.ok
    commands = [c for n, c in t.calls if n == "dns-1"]
    assert any(".next" in c and c.rstrip().endswith("{ ./firewall.sh; }") for c in commands)
    assert not any("./start.sh" in c for c in commands), "no service is started, so no container and no migration is touched"


def test_a_change_to_files_no_service_reads_only_swaps_the_directory(tmp_path: Path) -> None:
    t = FakeTransport()
    plan = a.plan_config_change(NODES, {"pop-1"}, "2.0.0", narrow={"pop-1": "none"})
    assert [s.kind for s in plan.steps] == ["provision", "upload", "validate", "activate_files", "gate"]
    assert engine(tmp_path, t).apply(plan, manifest("2.0.0", D1)).ok
    commands = [c for n, c in t.calls if n == "pop-1"]
    assert not any("./start.sh" in c or "./firewall.sh" in c for c in commands)
    assert any(".next" in c and c.rstrip().endswith("; fi; cd /opt/cdnfoundry") for c in commands)


def test_every_wider_change_and_an_unlisted_node_keep_the_full_activation() -> None:
    for widest in ("file", "reload", "restart", "recreate", "node", ""):
        plan = a.plan_config_change(NODES, {"dns-1"}, "2.0.0", narrow={"dns-1": widest})
        assert [s.kind for s in plan.steps] == ["upload", "validate", "activate", "gate"], widest
    assert [s.kind for s in a.plan_config_change(NODES, {"dns-1"}, "2.0.0").steps] == ["upload", "validate", "activate", "gate"]
    assert a.plan_config_change(NODES, set(), "2.0.0").steps == []


def test_a_failed_narrow_step_rolls_back_that_node_and_leaves_the_rest(tmp_path: Path) -> None:
    class Failing(FakeTransport):
        def run(self, target, command, **kw):
            if "{ ./firewall.sh; }" in command and ".next" in command and target.name == "dns-1":
                self.calls.append((target.name, command))
                return R(1, "", "iptables failed")
            return super().run(target, command, **kw)

    t = Failing()
    plan = a.plan_config_change(NODES, {"dns-1", "pop-1"}, "2.0.0", narrow={"dns-1": "firewall", "pop-1": "firewall"})
    out = engine(tmp_path, t).apply(plan, manifest("2.0.0", D1))
    assert not out.ok and out.failed == "dns-1:activate_firewall" and out.rolled_back == ["dns-1"]
    assert not any(n == "pop-1" and c.startswith("upload") for n, c in t.calls), "the next node is not touched after a failure"


def test_a_reload_only_change_updates_the_files_in_place_and_reloads_only_the_named_service(tmp_path: Path) -> None:
    t = FakeTransport()
    plan = a.plan_config_change(NODES, {"control-1"}, "2.0.0", narrow={"control-1": "reload"}, live={"control-1": [("caddy", "reload")]})
    assert [s.kind for s in plan.steps] == ["upload", "validate", "activate_live", "gate"]
    assert plan.steps[2].detail == "caddy:reload"
    assert engine(tmp_path, t).apply(plan, manifest("2.0.0", D1)).ok
    command = next(c for n, c in t.calls if n == "control-1" and "USR1" in c)
    assert "cp -a /opt/cdnfoundry.next/. /opt/cdnfoundry/" in command, "files are updated in place"
    assert "mv /opt/cdnfoundry" not in command, "the directory is never renamed away from running containers"
    for forbidden in ("start.sh", "up -d", "docker compose --env-file .env.prod --profile '*' restart", "migrate"):
        assert forbidden not in command
    assert command.index("caddy validate") < command.index("kill -s USR1 caddy")


def test_a_live_activation_with_a_firewall_row_runs_the_firewall_step_too(tmp_path: Path) -> None:
    t = FakeTransport()
    plan = a.plan_config_change(NODES, {"control-1"}, "2.0.0", narrow={"control-1": "restart"}, live={"control-1": [("host", "firewall"), ("vector", "restart")]})
    assert engine(tmp_path, t).apply(plan, manifest("2.0.0", D1)).ok
    command = next(c for n, c in t.calls if n == "control-1" and "restart vector" in c)
    assert command.index("./firewall.sh") < command.index("vector validate") < command.index("restart vector")


def test_a_live_activation_without_a_service_list_keeps_the_full_activation() -> None:
    plan = a.plan_config_change(NODES, {"control-1"}, "2.0.0", narrow={"control-1": "reload"}, live={})
    assert [s.kind for s in plan.steps] == ["upload", "validate", "activate", "gate"]


def test_a_failed_live_activation_restores_the_files_and_repeats_the_same_service_action_not_the_full_start(tmp_path: Path) -> None:
    class Failing(FakeTransport):
        def run(self, target, command, **kw):
            if "kill -s USR1 caddy" in command and ".next" in command:
                self.calls.append((target.name, command))
                return R(1, "", "reload refused")
            return super().run(target, command, **kw)

    t = Failing()
    plan = a.plan_config_change(NODES, {"control-1"}, "2.0.0", narrow={"control-1": "reload"}, live={"control-1": [("caddy", "reload")]})
    out = engine(tmp_path, t).apply(plan, manifest("2.0.0", D1))
    assert not out.ok and out.failed == "control-1:activate_live" and out.rolled_back == ["control-1"]
    rollback = [c for n, c in t.calls if n == "control-1" and "/opt/cdnfoundry.previous" in c and ".next" not in c][-1]
    assert "cp -a /opt/cdnfoundry.previous/. /opt/cdnfoundry/" in rollback and "kill -s USR1 caddy" in rollback and "start.sh" not in rollback


class Offline(FakeTransport):
    """A host that cannot reach any registry and holds only what an imported archive gave it."""

    def __init__(self) -> None:
        super().__init__()
        self.loaded: set[str] = set()

    def run(self, target, command, *, stdin=None, check=False, timeout=None):
        if command == "docker load":
            self.loaded.add(target.name)
            self.calls.append((target.name, command))
            return R()
        if command.startswith("docker pull"):
            return R(1, "", "no route to host")
        if "docker image inspect" in command and target.name not in self.loaded:
            return R(1, "", "No such image")
        return super().run(target, command, stdin=stdin, check=check, timeout=timeout)


def test_an_imported_archive_serves_a_host_without_registry_access(tmp_path: Path) -> None:
    archive = tmp_path / "images.tar"
    archive.write_bytes(b"archive")
    new = manifest("2.0.1", D2)
    plan = a.plan_upgrade(NODES, manifest("2.0.0", D1), new, imports=True)
    t = Offline()
    assert engine(tmp_path, t, archives=[archive]).apply(plan, new).ok and t.loaded

    # Without the archive the same host cannot be updated, and nothing on it changes.
    plan = a.plan_upgrade(NODES, manifest("2.0.0", D1), new)
    t = Offline()
    out = engine(tmp_path / "plain", t).apply(plan, new)
    assert not out.ok and "could not pull" in out.detail and not any(c.startswith("upload") for _, c in t.calls)


def test_an_imported_archive_with_the_wrong_content_is_refused(tmp_path: Path) -> None:
    archive = tmp_path / "images.tar"
    archive.write_bytes(b"archive")
    new = manifest("2.0.1", D2)
    t = Offline()
    t.pulled_digest = {"pop-1": D1, "pop-2": D1}
    out = engine(tmp_path, t, archives=[archive]).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new, imports=True), new)
    assert not out.ok and not any(c.startswith("upload") for _, c in t.calls)


def test_apply_holds_after_the_canary_and_continues_from_there(tmp_path: Path) -> None:
    new = manifest("2.0.1", D2)
    plan = a.plan_upgrade(NODES, manifest("2.0.0", D1), new, canary="pop-2")
    t = FakeTransport()
    held = engine(tmp_path, t).apply(plan, new, hold_after="pop-2")
    assert held.held and not held.ok and "pop-2:gate" in held.done and "pop-1:activate" not in held.done
    t.calls.clear()
    assert engine(tmp_path, t).apply(plan, new).ok
    assert [n for n, c in t.calls if c.startswith("upload")] == ["pop-1"]


def test_an_edge_that_is_offline_before_the_rollout_stops_it_before_any_restart(tmp_path: Path) -> None:
    class Offline(FakeTransport):
        def run(self, target: Target, command: str, **kw) -> R:
            if target.name == "pop-2":
                raise SshError("no route to host")
            return super().run(target, command, **kw)

    new = manifest("2.0.1", D2)
    out = engine(tmp_path, Offline()).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert not out.ok and out.failed is not None and out.failed.startswith("pop-2:")
    assert out.rolled_back == []


def test_a_full_activation_restarts_the_running_services_whose_files_changed(tmp_path: Path) -> None:
    # Compose recreates a container only when its own configuration changes; Vector reads a bind-mounted pipeline at start, so a
    # release that changes the pipeline must restart it, or the host keeps running the previous file (seen on a staging edge).
    t = FakeTransport()
    new = manifest("2.0.1", D2)
    refresh = {"pop-1": [("prometheus", "reload", ("docker/prometheus/prometheus.yml",)), ("vector", "restart", ("docker/vector/vector.yaml",))]}
    out = engine(tmp_path, t, refresh=lambda n: refresh.get(n, [])).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert out.ok
    command = next(c for n, c in t.calls if n == "pop-1" and "{ ./start.sh; }" in c)
    assert command.index("./start.sh") < command.index("kill -s HUP prometheus") < command.index("vector validate") < command.index("restart vector")
    assert "ps --status running --services | grep -qx vector" in command, "a service the host does not run is left alone"
    assert "/opt/cdnfoundry.loaded/vector" in command, "the host records what the service loaded"
    assert any(n == "pop-1" and c == "sh -s" for n, c in t.calls), "an upgrade also applies the host network settings"
    other = next(c for n, c in t.calls if n == "pop-2" and "{ ./start.sh; }" in c)
    assert "restart vector" not in other and other.endswith("{ ./start.sh; }")


def test_a_failed_full_activation_restarts_the_same_services_for_the_files_put_back(tmp_path: Path) -> None:
    t = FakeTransport()
    t.fail_activate.add("pop-1")
    new = manifest("2.0.1", D2)
    out = engine(tmp_path, t, refresh=lambda n: [("vector", "restart", ("docker/vector/vector.yaml",))]).apply(a.plan_upgrade(NODES, manifest("2.0.0", D1), new), new)
    assert not out.ok and out.rolled_back == ["pop-1"]
    rollback = [c for n, c in t.calls if n == "pop-1" and "/opt/cdnfoundry.previous" in c and ".next" not in c][-1]
    assert rollback.index("./start.sh") < rollback.index("restart vector")


FAKE_DOCKER = """#!/bin/sh
case "$*" in
  *"ps --status running --services"*) echo vector ;;
  *"ps -q vector"*) cat "$STATE/id" ;;
  *"restart vector"*) echo restart >> "$STATE/log" ;;
esac
"""


def test_the_host_restarts_a_service_that_has_not_loaded_its_files_whatever_fleet_rendered_last(tmp_path: Path) -> None:
    # A service that missed one restart kept its old file through every later upgrade, because the bundle Fleet rendered last
    # already held the new file (seen on a staging edge, where Vector ran an eleven day old pipeline).
    import os
    import subprocess

    host, state, bin_dir = tmp_path / "host", tmp_path / "state", tmp_path / "bin"
    for directory in (host / "docker" / "vector", state, bin_dir):
        directory.mkdir(parents=True)
    (host / "docker" / "vector" / "vector.yaml").write_text("one")
    (host / "start.sh").write_text('#!/bin/sh\n[ -f "$STATE/recreate" ] && echo new > "$STATE/id"; exit 0\n')
    (bin_dir / "docker").write_text(FAKE_DOCKER)
    for script in (host / "start.sh", bin_dir / "docker"):
        script.chmod(0o755)
    (state / "id").write_text("old\n")
    inputs = [("vector", "restart", ("docker/vector/vector.yaml",))]
    command = "set -e; cd " + str(host) + "".join(f" && {{ {c}; }}" for c in a.start_commands(inputs, str(tmp_path / "host.loaded")))

    def restarts() -> int:
        subprocess.run(["sh", "-c", command], check=True, env={**os.environ, "PATH": f"{bin_dir}:{os.environ['PATH']}", "STATE": str(state)})
        return len((state / "log").read_text().splitlines()) if (state / "log").exists() else 0

    assert restarts() == 1, "a running service with no record is restarted once"
    assert restarts() == 1, "nothing changed"
    (host / "docker" / "vector" / "vector.yaml").write_text("two")
    assert restarts() == 2
    (host / "docker" / "vector" / "vector.yaml").write_text("three")
    (state / "recreate").write_text("")
    assert restarts() == 2, "a container start.sh created has already read the file"
    (state / "recreate").unlink()
    assert restarts() == 2, "and it is recorded"
