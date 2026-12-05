from __future__ import annotations

import sys
from dataclasses import dataclass
from pathlib import Path
import json

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))

from cdnfoundry_fleet.common import ValidationError  # noqa: E402
from cdnfoundry_fleet.engine import ControlActions, FleetEngine  # noqa: E402
from cdnfoundry_fleet.ssh import Target, save_target  # noqa: E402
from cdnfoundry_fleet.state import FleetState  # noqa: E402


@dataclass
class R:
    code: int = 0
    stdout: str = ""
    stderr: str = ""

    @property
    def ok(self) -> bool:
        return self.code == 0


class T:
    def __init__(self, users: int = 0) -> None:
        self.users, self.ran = users, []

    def run(self, target, command, **_):
        self.ran.append(command)
        if '->count()' in command:
            return R(0, f"{self.users}\n")
        return R(0, "ok")


def engine(tmp_path: Path, transport: T, backups: str = "control") -> FleetEngine:
    store = FleetState(tmp_path / "state")
    state = store.init({"operator_domain": "ops.example.test", "platform_domain": "cdn.example.test", "release": "v2.0.0"})
    state = store.add_node(state, {"name": "control-1", "role": "control", "public_ipv4": "203.0.113.10"})
    store.configure_feature(state, "backups", {"mode": backups, "repository": "s3:https://x/y"})
    save_target(tmp_path / "state", Target("control-1", "203.0.113.10"))
    return FleetEngine(tmp_path / "state", tmp_path, tmp_path / "out", transport=transport)


SNAP = "a" * 64
RECEIPT = json.dumps({'status':'succeeded','snapshot_id':SNAP,'verified_at':'2026-11-21T12:00:00Z'})


def test_restore_needs_the_typed_confirmation_and_runs_nothing_without_it(tmp_path: Path) -> None:
    t = T()
    c = ControlActions(engine(tmp_path, t))
    with pytest.raises(ValidationError, match=f"RESTORE {SNAP}"):
        c.restore("control-1", SNAP, "yes")
    assert not any("backups:restore" in cmd for cmd in t.ran)


def test_restore_into_an_empty_node_runs_the_one_off_executor(tmp_path: Path) -> None:
    t = T()
    c = ControlActions(engine(tmp_path, t))
    plan = c.restore_plan("control-1", SNAP, False)
    assert "empty" in plan["replaces"]
    c.restore("control-1", SNAP, f"RESTORE {SNAP}")
    cmd = next(x for x in t.ran if "backups:restore" in x)
    assert "BACKUP_RESTORE_ALLOWED=true" in cmd and f"--snapshot={SNAP}" in cmd and " run --rm" in cmd


def test_a_live_control_node_is_refused_by_default_and_needs_the_operation(tmp_path: Path) -> None:
    t = T(users=3)
    c = ControlActions(engine(tmp_path, t))
    with pytest.raises(ValidationError, match="3 user"):
        c.restore_plan("control-1", SNAP, False)
    assert "3 user" in c.restore_plan("control-1", SNAP, True)["replaces"]
    with pytest.raises(ValidationError, match="operation"):
        c.restore("control-1", SNAP, f"RESTORE {SNAP}", overwrite_live=True)
    op = "11111111-1111-4111-8111-111111111111"
    c.restore("control-1", SNAP, f"RESTORE {SNAP}", overwrite_live=True, operation=op)
    assert any(op in x for x in t.ran)


def test_backup_now_requires_configured_backups(tmp_path: Path) -> None:
    with pytest.raises(ValidationError, match="disabled"):
        ControlActions(engine(tmp_path, T(), backups="disabled")).backup_now()
    class Backup(T):
        def run(self, target, command, **kwargs):
            self.ran.append(command)
            return R(0, RECEIPT)
    t = Backup()
    ControlActions(engine(tmp_path / "b", t)).backup_now()
    assert any("cdnf:backups:create --wait" in x for x in t.ran)


def test_backup_history_reads_bounded_durable_receipts_without_tinker(tmp_path: Path) -> None:
    class History(T):
        def run(self, target, command, **kwargs):
            self.ran.append(command)
            assert kwargs['check'] is True
            return R(0, json.dumps([{'status':'succeeded','snapshot_id':SNAP}]))
    transport = History()
    assert ControlActions(engine(tmp_path, transport)).backups()[0]['snapshot_id'] == SNAP
    assert 'limit(25)' in transport.ran[0] and 'tinker' not in transport.ran[0]


def test_backup_now_rejects_a_success_exit_without_a_verified_receipt(tmp_path: Path) -> None:
    with pytest.raises(ValidationError, match='receipt'):
        ControlActions(engine(tmp_path, T())).backup_now()


def test_backup_history_does_not_treat_invalid_output_as_no_backups(tmp_path: Path) -> None:
    with pytest.raises(ValidationError, match='history'):
        ControlActions(engine(tmp_path, T())).backups()


def test_restore_rejects_a_non_control_node(tmp_path: Path) -> None:
    e = engine(tmp_path, T())
    s = e.store.load()
    e.store.add_node(s, {"name": "pop-1", "role": "edge", "public_ipv4": "203.0.113.11"})
    with pytest.raises(ValidationError, match="control node"):
        ControlActions(e).restore_plan("pop-1", SNAP, False)


def test_rolling_back_twice_counts_a_node_that_already_runs_the_previous_release(tmp_path: Path) -> None:
    import json

    class Rb(T):
        def __init__(self) -> None:
            super().__init__()
            self.release = {"control-1": "v2"}

        def run(self, target, command, **_):
            self.ran.append(command)
            if "cat /opt/cdnfoundry/RELEASE" in command:
                return R(0, self.release[target.name] + "\n")
            return R()

    e = engine(tmp_path, Rb())
    (e.work / "releases").mkdir(exist_ok=True)
    for name, release in (("current", "v3"), ("previous", "v2")):
        (e.work / "releases" / f"{name}.json").write_text(json.dumps({"release": release, "irreversible_migration": False, "env_images": {"CDNF_CORE_IMAGE": f"r/c@sha256:{release[-1] * 64}"}}))
    running = e.state()
    running["global"]["release"] = "v3"
    running["nodes"]["control-1"].update({"release": "v3", "extra_env": {"CDNF_CORE_IMAGE": "r/c@sha256:" + "3" * 64}})
    e.store._write(running)
    assert e.rollback() == ["control-1"]
    assert not any("mv /opt/cdnfoundry " in c for c in e.transport.ran)  # nothing was swapped: it already ran v2
    assert json.loads((e.work / "releases" / "current.json").read_text())["release"] == "v2"
    node = e.state()["nodes"]["control-1"]
    assert node["release"] == "v2" and node["extra_env"]["CDNF_CORE_IMAGE"].endswith("2" * 64)


def test_first_backup_is_taken_and_verified_before_an_install_is_ready(tmp_path: Path) -> None:
    class Backups(T):
        def __init__(self) -> None:
            super().__init__()
            self.verified = 0

        def run(self, target, command, **_):
            self.ran.append(command)
            if "backups:create" in command:
                self.verified = 1
                return R(0, RECEIPT)
            if '->count()' in command and "backups" in command:
                return R(0, f"{self.verified}\n")
            return R(0, "ok")

    t = Backups()
    c = ControlActions(engine(tmp_path, t))
    assert c.ensure_recovery_point() is True
    assert sum("backups:create" in cmd for cmd in t.ran) == 1
    assert c.ensure_recovery_point() is True  # already verified: no second backup
    assert sum("backups:create" in cmd for cmd in t.ran) == 1


def test_an_install_is_not_ready_when_the_first_backup_does_not_verify(tmp_path: Path) -> None:
    class Unverified(T):
        def run(self, target, command, **_):
            self.ran.append(command)
            if 'backups:create' in command:
                return R(0, RECEIPT)
            if '->count()' in command and "backups" in command:
                return R(0, "0\n")
            return R(0, "ok")

    with pytest.raises(ValidationError, match="not recorded as verified"):
        ControlActions(engine(tmp_path, Unverified())).ensure_recovery_point()


def test_disabled_backups_are_reported_as_no_recovery_point_not_as_success(tmp_path: Path) -> None:
    assert ControlActions(engine(tmp_path, T(), backups="disabled")).ensure_recovery_point() is False


# --- moving the control database to a server the operator runs ---

from cdnfoundry_fleet.actions import Outcome  # noqa: E402
from cdnfoundry_fleet.engine import ControlDatabaseMove  # noqa: E402

REMOTE = {"host": "db.example.net", "database": "cdnf_prod", "username": "cdnf"}


class MoveTransport(T):
    def __init__(self, *, tables: int = 0, after: dict | None = None) -> None:
        super().__init__()
        self.tables, self.stdin, self.counts_calls = tables, [], 0
        self.before = {"users": 3, "domains": 7}
        self.after = after if after is not None else dict(self.before)

    def run(self, target, command, **kwargs):
        self.ran.append(command)
        if kwargs.get("stdin") is not None:
            self.stdin.append(kwargs["stdin"].decode())
            return R(0, f"tables={self.tables}\n")
        if "information_schema" in command:
            self.counts_calls += 1
            return R(0, json.dumps(self.before if self.counts_calls == 1 else self.after))
        if "cdnf:backups:create" in command:
            return R(0, RECEIPT)
        if "->count()" in command:
            return R(0, "0\n")
        return R(0, "ok")


def mover(tmp_path: Path, transport: MoveTransport, *, password: bool = True) -> tuple[ControlDatabaseMove, FleetEngine, list]:
    e = engine(tmp_path, transport)
    if password:
        e.store.write_secret("control-db-password", "remote-pw")
    calls: list = []
    e.apply_config = lambda log=None: (calls.append(e.store.load()["features"].get("databases", {}).get("control", {}).get("mode", "embedded")), Outcome(True, ["control-1"]))[1]
    return ControlDatabaseMove(e), e, calls


def test_the_control_database_moves_through_a_verified_backup_and_the_rows_are_compared(tmp_path: Path) -> None:
    t = MoveTransport()
    m, e, calls = mover(tmp_path, t)
    result = m.move(REMOTE, "MOVE CONTROL DATABASE", log=lambda _m: None)
    assert result["status"] == "moved" and result["snapshot_id"] == SNAP and result["tables_compared"] == 2
    assert e.store.load()["features"]["databases"]["control"]["host"] == "db.example.net"
    assert calls == ["remote"]
    order = [next(i for i, c in enumerate(t.ran) if needle in c) for needle in ("stop web", "cdnf:backups:create", f"--snapshot={SNAP}", "up -d --no-deps web")]
    assert order == sorted(order), t.ran
    # The password travels on standard input only, never in a command line.
    assert not any("remote-pw" in c for c in t.ran)
    assert "PGPASSWORD=remote-pw" in t.stdin[0] and "PGSSLMODE=verify-full" in t.stdin[0] and "PGSSLROOTCERT=system" in t.stdin[0]


def test_a_remote_database_that_is_not_empty_stops_the_move_before_anything_is_touched(tmp_path: Path) -> None:
    t = MoveTransport(tables=12)
    m, e, calls = mover(tmp_path, t)
    with pytest.raises(ValidationError, match="12 table"):
        m.move(REMOTE, "MOVE CONTROL DATABASE", log=lambda _m: None)
    assert not any("stop web" in c or "cdnf:backups" in c for c in t.ran)
    assert "databases" not in e.store.load()["features"] and calls == []


def test_a_restore_that_changes_rows_returns_the_control_node_to_the_embedded_database(tmp_path: Path) -> None:
    t = MoveTransport(after={"users": 3, "domains": 6})
    m, e, calls = mover(tmp_path, t)
    with pytest.raises(ValidationError, match="back on the embedded database"):
        m.move(REMOTE, "MOVE CONTROL DATABASE", log=lambda _m: None)
    assert e.store.load()["features"]["databases"]["control"]["mode"] == "embedded"
    assert calls == ["remote", "embedded"]
    assert any("up -d --no-deps web" in c for c in t.ran), "the writers start again"


def test_the_move_needs_its_confirmation_backups_and_a_working_remote_login(tmp_path: Path) -> None:
    t = MoveTransport()
    m, _, _ = mover(tmp_path / "a", t)
    with pytest.raises(ValidationError, match="MOVE CONTROL DATABASE"):
        m.move(REMOTE, "yes")
    assert t.ran == []
    class Refused(MoveTransport):
        def run(self, target, command, **kwargs):
            if kwargs.get("stdin") is not None:
                return R(2, "", 'psql: error: connection to server failed: FATAL:  password authentication failed for user "cdnf"\n')
            return super().run(target, command, **kwargs)
    refused = Refused()
    with pytest.raises(ValidationError, match="password authentication failed"):
        mover(tmp_path / "b", refused)[0].move(REMOTE, "MOVE CONTROL DATABASE", log=lambda _m: None)
    assert not any("stop web" in c for c in refused.ran)
    disabled = ControlDatabaseMove(engine(tmp_path / "c", MoveTransport(), backups="disabled"))
    with pytest.raises(ValidationError, match="backup"):
        disabled.plan(REMOTE)
