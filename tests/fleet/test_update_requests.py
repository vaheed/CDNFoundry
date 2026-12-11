"""Update requests recorded in the Admin panel: Fleet reads them, deploys as usual and reports the outcome."""

from __future__ import annotations

import hashlib
import json
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
sys.path.insert(0, str(Path(__file__).resolve().parent))

from cdnfoundry_fleet import actions, manifest as mf, release as rel  # noqa: E402
from cdnfoundry_fleet.common import ValidationError  # noqa: E402
from cdnfoundry_fleet.engine import ControlActions  # noqa: E402
from cdnfoundry_fleet.ssh import SshError, Target, save_target  # noqa: E402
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

    def upgrade(document, key_pem=None, log=None, canary=None, archives=None):
        upgraded.append(document)
        if isinstance(outcome, BaseException):
            raise outcome
        return outcome

    fleet.upgrade_plan = lambda document, key_pem=None, canary=None, archives=None: (plan, MANIFEST, None)  # type: ignore[method-assign]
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


def running(tmp_path: Path, transport: Panel, root: Path):
    """A fleet that runs one release, signed with Fleet's own key, rendered from this checkout."""
    fleet = engine(tmp_path, transport)
    fleet.repo_root = root
    env = {var: f"ghcr.io/cdnfoundry/cdnfoundry-{name}@sha256:{'1' * 64}" for var, name in rel.IMAGE_NAMES.items()}
    current = rel.build(root, release="v2.5.0", env_images=env)
    fleet.release_manifest = lambda which="current": current if which == "current" else None  # type: ignore[method-assign]
    from cryptography.hazmat.primitives import serialization
    from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

    private = fleet._release_file("signing.key")
    private.parent.mkdir(parents=True, exist_ok=True)
    private.write_bytes(Ed25519PrivateKey.generate().private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8, serialization.NoEncryption()))
    return fleet, current


def test_a_component_update_changes_one_image_and_keeps_the_platform_release(tmp_path: Path) -> None:
    root = Path(__file__).resolve().parents[2]
    fleet, current = running(tmp_path, Panel(), root)
    image = f"ghcr.io/cdnfoundry/cdnfoundry-edge-runtime@sha256:{'2' * 64}"
    manifest = fleet.component_release("managed_waf", image)["manifest"]
    assert manifest["release"] == "v2.5.0" and manifest["configs"] == current["configs"]
    difference = mf.diff(current, manifest)
    assert list(difference.images) == ["ghcr.io/cdnfoundry/cdnfoundry-edge-runtime"] and not difference.configs
    assert difference.roles == ["dns-edge", "edge"], "control and DNS hosts are not touched"


def test_the_scanner_is_updated_on_its_own_and_only_from_its_own_repository(tmp_path: Path) -> None:
    root = Path(__file__).resolve().parents[2]
    _fleet, current = running(tmp_path, Panel(), root)
    manifest = rel.component_manifest(root, current, "upload_scanner", f"clamav/clamav@sha256:{'3' * 64}")
    assert mf.diff(current, manifest).roles == ["dns-edge", "edge"]
    assert manifest["env_images"]["CDNF_UPLOAD_SCANNER_IMAGE"].endswith("3" * 64)
    for component, image, message in [
        ("upload_scanner", f"registry.example.test/clamav@sha256:{'3' * 64}", "different repository"),
        ("managed_waf", "ghcr.io/cdnfoundry/cdnfoundry-edge-runtime:latest", "not pinned"),
        ("platform", f"clamav/clamav@sha256:{'3' * 64}", "Unknown component"),
        ("managed_waf", current["env_images"]["CDNF_EDGE_RUNTIME_IMAGE"], "already runs"),
    ]:
        with pytest.raises(ValidationError, match=message):
            rel.component_manifest(root, current, component, image)


def test_a_successful_waf_update_reports_the_rule_commits_of_the_new_image(tmp_path: Path) -> None:
    class Edge(Panel):
        def run(self, target, command, **kw):
            if "ruleset-versions.json" in command:
                self.ran.append(command)
                return R(0, '{"crs":"' + "c" * 40 + '","modsecurity":"' + "d" * 40 + '"}\n')
            return super().run(target, command, **kw)

    transport = Edge()
    control, _upgraded = prepared(tmp_path, transport, actions.Outcome(True, []))
    control.e.upgrade_plan = lambda document, key_pem=None, canary=None, archives=None: (  # type: ignore[method-assign]
        actions.Plan("upgrade", "v2.5.0", steps=[actions.Step("edge-1:prepull", "edge-1", "prepull")]),
        {"release": "v2.5.0", "images": {}, "env_images": {"CDNF_EDGE_RUNTIME_IMAGE": "ghcr.io/cdnfoundry/cdnfoundry-edge-runtime@sha256:" + "2" * 64}}, None)
    control._ruleset_of = lambda image: '{"crs": "abc"}'  # type: ignore[method-assign]
    control.upgrade_for_request(REQUEST, {})
    assert "--ruleset='{\"crs\": \"abc\"}'" in reports(transport)[-1]


class Applier:
    """Stands in for the rolling engine: records the plan and returns the given outcome."""

    def __init__(self, outcome: actions.Outcome) -> None:
        self.outcome, self.plans, self.rolled_back = outcome, [], []

    def apply(self, plan, manifest, log=None, hold_after=None):
        self.plans.append(plan)
        return self.outcome

    def _rollback(self, names, done, say):
        self.rolled_back.extend(names)
        return list(names)


def with_edge(tmp_path: Path, outcome: actions.Outcome):
    root = Path(__file__).resolve().parents[2]
    fleet, current = running(tmp_path, Panel(), root)
    state = fleet.store.add_node(fleet.state(), {"name": "edge-1", "role": "edge", "public_ipv4": "203.0.113.20"})
    state["global"]["release"] = current["release"]
    for node in state["nodes"].values():
        node["release"] = current["release"]
        node["extra_env"] = dict(current["env_images"])
    state["features"]["upload_scanner"] = {"mode": "enabled"}
    fleet.store._write(state)
    save_target(fleet.work, Target("edge-1", "203.0.113.20"))
    applier = Applier(outcome)
    fleet.trusted_key = lambda: public_pem(fleet)  # type: ignore[method-assign]
    fleet._missing_access = lambda state, names: None  # type: ignore[method-assign]
    fleet._origin_probe_allowed = lambda state: None  # type: ignore[method-assign]
    fleet._render = lambda state, **kw: None  # type: ignore[method-assign]
    fleet._engine = lambda state, **kw: applier  # type: ignore[method-assign]
    recorded = lambda which="current": mf_load(fleet, which) or (current if which == "current" else None)
    fleet.release_manifest = recorded  # type: ignore[method-assign]
    return fleet, current, applier


def public_pem(fleet) -> str:
    from cryptography.hazmat.primitives import serialization

    private = serialization.load_pem_private_key(fleet._release_file("signing.key").read_bytes(), password=None)
    return private.public_key().public_bytes(serialization.Encoding.PEM, serialization.PublicFormat.SubjectPublicKeyInfo).decode()


def mf_load(fleet, which: str):
    path = fleet._release_file(f"{which}.json")
    return json.loads(path.read_text()) if path.exists() else None


SCANNER = f"clamav/clamav@sha256:{'3' * 64}"


def test_a_component_release_that_was_altered_after_signing_changes_nothing(tmp_path: Path) -> None:
    fleet, _current, applier = with_edge(tmp_path, actions.Outcome(True, []))
    document = fleet.component_release("upload_scanner", SCANNER)
    document["manifest"]["env_images"]["CDNF_UPLOAD_SCANNER_IMAGE"] = f"clamav/clamav@sha256:{'4' * 64}"
    before = fleet.state()
    with pytest.raises(mf.ManifestError, match="signature does not verify"):
        fleet.upgrade(document)
    assert not applier.plans and fleet.state() == before


def test_a_failed_component_update_keeps_the_recorded_images(tmp_path: Path) -> None:
    fleet, current, applier = with_edge(tmp_path, actions.Outcome(False, [], "edge-1:activate", "did not start"))
    before = fleet.state()
    assert not fleet.upgrade(fleet.component_release("upload_scanner", SCANNER)).ok
    assert applier.plans
    assert fleet.state()["nodes"] == before["nodes"]
    assert fleet.release_manifest() == current and fleet.release_manifest("previous") is None


def test_a_component_rollback_returns_only_the_hosts_the_update_changed(tmp_path: Path) -> None:
    fleet, current, applier = with_edge(tmp_path, actions.Outcome(True, []))
    assert fleet.upgrade(fleet.component_release("upload_scanner", SCANNER)).ok
    assert fleet.state()["nodes"]["edge-1"]["extra_env"]["CDNF_UPLOAD_SCANNER_IMAGE"] == SCANNER
    assert fleet.rollback() == ["edge-1"] and applier.rolled_back == ["edge-1"]
    assert fleet.release_manifest() == current
    assert fleet.state()["nodes"]["edge-1"]["extra_env"] == current["env_images"]


def test_a_held_canary_changes_one_host_then_is_promoted(tmp_path: Path) -> None:
    fleet, current, applier = with_edge(tmp_path, actions.Outcome(False, ["edge-1:gate"], held=True))
    document = fleet.component_release("upload_scanner", SCANNER)
    before = fleet.state()
    assert fleet.upgrade(document, canary="edge-1").held
    assert fleet.state()["nodes"] == before["nodes"] and fleet.release_manifest() == current
    assert fleet.held_canary()["node"] == "edge-1"
    # Nothing else may replace or roll back the fleet while one host differs from the rest.
    with pytest.raises(ValidationError, match="canary that is not finished"):
        fleet.upgrade(fleet.component_release("upload_scanner", f"clamav/clamav@sha256:{'5' * 64}"))
    with pytest.raises(ValidationError, match="rollback --canary"):
        fleet.rollback()

    applier.outcome = actions.Outcome(True, [])
    assert fleet.upgrade(document).ok
    assert fleet.held_canary() is None
    assert fleet.state()["nodes"]["edge-1"]["extra_env"]["CDNF_UPLOAD_SCANNER_IMAGE"] == SCANNER


def test_an_abandoned_canary_returns_only_that_host(tmp_path: Path) -> None:
    fleet, current, applier = with_edge(tmp_path, actions.Outcome(False, ["edge-1:gate"], held=True))
    fleet.upgrade(fleet.component_release("upload_scanner", SCANNER), canary="edge-1")
    assert fleet.abandon_canary() == ["edge-1"] and applier.rolled_back == ["edge-1"]
    assert fleet.held_canary() is None and fleet.release_manifest() == current
    with pytest.raises(ValidationError, match="No canary"):
        fleet.abandon_canary()


def test_each_host_of_a_partial_rollout_is_reported_as_it_ended() -> None:
    plan = actions.Plan("upgrade", "v2.5.0", steps=[actions.Step(f"{n}:gate", n, "gate") for n in ("a", "b", "c", "d")])
    outcome = actions.Outcome(False, ["a:gate"], "b:gate", "unhealthy", ["b"])
    assert json.loads(ControlActions.host_results(plan, outcome)) == {"a": "updated", "b": "rolled_back", "c": "unchanged", "d": "unchanged"}

