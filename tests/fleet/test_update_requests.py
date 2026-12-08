"""Update requests recorded in the Admin panel: Fleet reads them, deploys as usual and reports the outcome."""

from __future__ import annotations

import hashlib
import json
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
sys.path.insert(0, str(Path(__file__).resolve().parent))

from cdnfoundry_fleet import actions, manifest as mf  # noqa: E402
from cdnfoundry_fleet.engine import ControlActions  # noqa: E402
from cdnfoundry_fleet.ssh import SshError  # noqa: E402
from test_control_actions import R, T, engine  # noqa: E402

REQUEST = "0b9f1c1e-7c1a-4f0e-9a55-3c4d2b1a0f11"
MANIFEST = {"release": "v2.5.0", "images": {}}


class Panel(T):
    def __init__(self, fail_on: str | None = None) -> None:
        super().__init__()
        self.fail_on = fail_on

    def run(self, target, command, **kw):
        self.ran.append(command)
        if self.fail_on and self.fail_on in command:
            raise SshError("the control node refused the report")
        if "cdnf:updates list" in command:
            return R(0, json.dumps([{"id": REQUEST, "component": "managed_waf", "status": "requested"}]) + "\n")
        return R(0, "ok\n")


def prepared(tmp_path: Path, transport: Panel, outcome: actions.Outcome | BaseException, steps: bool = True):
    fleet = engine(tmp_path, transport)
    plan = actions.Plan("upgrade", "v2.5.0")
    if steps:
        plan.steps.append(actions.Step("control-1:prepull", "control-1", "prepull"))
    upgraded = []

    def upgrade(document, key_pem=None, log=None):
        upgraded.append(document)
        if isinstance(outcome, BaseException):
            raise outcome
        return outcome

    fleet.upgrade_plan = lambda document, key_pem=None: (plan, MANIFEST, None)  # type: ignore[method-assign]
    fleet.upgrade = upgrade  # type: ignore[method-assign]
    return ControlActions(fleet), upgraded


def reports(transport: Panel) -> list[str]:
    return [command.split("cdnf:updates ", 1)[1] for command in transport.ran if "cdnf:updates report" in command]


def test_requests_are_read_from_the_control_node(tmp_path: Path) -> None:
    control, _ = prepared(tmp_path, Panel(), actions.Outcome(True, []))
    assert control.update_requests()[0]["id"] == REQUEST


def test_an_upgrade_reports_the_signed_release_and_then_its_success(tmp_path: Path) -> None:
    transport = Panel()
    control, upgraded = prepared(tmp_path, transport, actions.Outcome(True, ["control-1:prepull"]))
    assert control.upgrade_for_request(REQUEST, {"manifest": MANIFEST}).ok
    first, last = reports(transport)
    assert "--status=deploying" in first and "--release=v2.5.0" in first
    assert f"--manifest={hashlib.sha256(mf.canonical(MANIFEST)).hexdigest()}" in first
    assert "--status=succeeded" in last and upgraded


def test_a_failed_or_interrupted_upgrade_is_reported_as_failed(tmp_path: Path) -> None:
    transport = Panel()
    control, _ = prepared(tmp_path, transport, actions.Outcome(False, [], "control-1:verify", "log line with 'quotes'; rm -rf /"))
    assert not control.upgrade_for_request(REQUEST, {}).ok
    assert "--status=failed" in reports(transport)[-1] and "rm -rf" not in reports(transport)[-1]

    transport = Panel()
    control, _ = prepared(tmp_path / "second", transport, KeyboardInterrupt())
    with pytest.raises(KeyboardInterrupt):
        control.upgrade_for_request(REQUEST, {})
    assert "--status=failed" in reports(transport)[-1]


def test_a_request_the_panel_refuses_stops_the_upgrade_before_any_change(tmp_path: Path) -> None:
    control, upgraded = prepared(tmp_path, Panel(fail_on="--status=deploying"), actions.Outcome(True, []))
    with pytest.raises(SshError):
        control.upgrade_for_request(REQUEST, {})
    assert not upgraded


def test_an_undeliverable_result_does_not_hide_what_happened(tmp_path: Path) -> None:
    control, upgraded = prepared(tmp_path, Panel(fail_on="--status=succeeded"), actions.Outcome(True, []))
    said: list[str] = []
    control.e.say = said.append
    assert control.upgrade_for_request(REQUEST, {}).ok and upgraded
    assert REQUEST in said[-1] and "succeeded" in said[-1]
