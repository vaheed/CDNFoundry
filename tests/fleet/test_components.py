"""Upstream release checks and the checks a candidate component image passes before it may serve. Both read untrusted input."""

from __future__ import annotations

import json
import sys
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "scripts"))
sys.path.insert(0, str(Path(__file__).resolve().parent))

from cdnfoundry_fleet import actions, components  # noqa: E402
from cdnfoundry_fleet.common import ValidationError  # noqa: E402
from test_control_actions import R  # noqa: E402

ROOT = Path(__file__).resolve().parents[2]
DIGEST = "sha256:" + "a" * 64


def answers(**overrides):
    """A stand-in for the fixed upstream addresses."""
    asked: list[str] = []

    def get(url, headers=None, method="GET"):
        asked.append(url)
        if url.startswith("https://auth.docker.io/"):
            return b'{"token": "t"}', {}
        if url.startswith("https://registry-1.docker.io/"):
            return b"", {"docker-content-digest": overrides.get("digest", DIGEST)}
        if "/commits/" in url:
            return json.dumps({"sha": overrides.get("sha", "b" * 40)}).encode(), {}
        tag = "clamav-1.5.1" if "clamav" in url else "v4.31.0"
        return json.dumps({"tag_name": overrides.get("tag", tag), "published_at": "2026-12-01T10:00:00Z",
                           "html_url": "https://evil.example.test/", "body": "<script>"}).encode(), {}

    return get, asked


def test_upstream_releases_are_read_from_fixed_addresses_and_ignore_what_the_answer_links_to() -> None:
    get, asked = answers()
    found = {row["name"]: row for row in components.upstream_releases(get)}
    assert found["crs"]["version"] == "4.31.0" and found["crs"]["reference"] == "b" * 40
    assert found["clamav"] == {"name": "clamav", "version": "1.5.1", "reference": DIGEST, "released_at": "2026-12-01T10:00:00Z",
                               "source_url": "https://github.com/Cisco-Talos/clamav/releases/tag/clamav-1.5.1"}
    assert "evil" not in json.dumps(found) and "script" not in json.dumps(found)
    assert all(url.split("/")[2] in {"api.github.com", "auth.docker.io", "registry-1.docker.io"} for url in asked)


@pytest.mark.parametrize("override", [{"tag": "v4.31.0; rm -rf /"}, {"tag": "../../x"}, {"sha": "not-a-commit"}])
def test_an_answer_with_an_unexpected_shape_is_refused(override) -> None:
    with pytest.raises(ValidationError):
        components.upstream_releases(answers(**override)[0])


def test_a_scanner_image_that_is_not_published_yet_has_no_reference() -> None:
    found = components.upstream_releases(answers(digest="nonsense")[0])
    assert next(row for row in found if row["name"] == "clamav")["reference"] is None


OLD, NEW = "ghcr.io/cdnfoundry/cdnfoundry-edge-runtime@sha256:" + "1" * 64, "ghcr.io/cdnfoundry/cdnfoundry-edge-runtime@sha256:" + "2" * 64
WAF = {"component": "managed_waf", "release": "v2.5.0", "replaces": OLD, "env_images": {"CDNF_EDGE_RUNTIME_IMAGE": NEW}}


def facts(crs: str, engine: str, rules=(941100, 942100)) -> str:
    return f"OWASP_CRS/{crs}\n/usr/lib/libmodsecurity.so.{engine}\n" + "".join(f"id:{rule}\n" for rule in rules)


def host(label="v2.5.0 abc", new=None, config=0):
    def run(command: str) -> R:
        if command.startswith("docker image inspect"):
            return R(0, label)
        if "openresty -t" in command:
            return R(config, "nginx: [emerg] unknown directive" if config else "ok")
        return R(0, (new or facts("4.31.0", "3.0.17")) if "2" * 64 in command else facts("4.30.0", "3.0.17"))

    return run


@pytest.mark.parametrize(("run", "message"), [
    (host(label="v2.4.0 abc"), "not built from release"),
    (host(new=facts("4.29.0", "3.0.17")), "older rule set"),
    (host(new=facts("4.31.0", "3.0.16")), "older rule engine"),
    (host(new=facts("4.31.0", "3.0.17", rules=(941100,))), "942100"),
    (host(config=1), "does not load"),
    (host(new="/usr/lib/libmodsecurity.so.3.0.17\n"), "which rule set"),
])
def test_an_incompatible_waf_image_is_refused(run, message) -> None:
    ok, detail = components.preflight(run, WAF, {941100, 942100})
    assert not ok and message in detail


def test_a_newer_waf_image_with_every_tunable_rule_passes_and_is_inspected_without_a_network() -> None:
    ran: list[str] = []
    inner = host()
    ok, _detail = components.preflight(lambda command: ran.append(command) or inner(command), WAF, {941100, 942100})
    assert ok and all("--network none" in command for command in ran if command.startswith("docker run"))


def test_an_older_scanner_is_refused() -> None:
    manifest = {"component": "upload_scanner", "release": "v2.5.0", "replaces": "clamav/clamav@sha256:" + "1" * 64,
                "env_images": {"CDNF_UPLOAD_SCANNER_IMAGE": "clamav/clamav@sha256:" + "2" * 64}}
    run = lambda command: R(0, "ClamAV 1.4.2/1/x" if "2" * 64 in command else "ClamAV 1.4.7/1/x")
    ok, detail = components.preflight(run, manifest, set())
    assert not ok and "older ClamAV" in detail
    assert components.preflight(lambda command: R(0, "ClamAV 1.5.1"), manifest, set())[0]


def test_the_tunable_rules_come_from_the_catalogue_of_the_checkout() -> None:
    assert len(components.catalogue_rules(ROOT)) > 100


def nodes() -> dict:
    return {name: {"role": role, "enabled": True} for name, role in (("control-1", "control"), ("pop-1", "edge"), ("pop-2", "edge"))}


def manifests() -> tuple[dict, dict]:
    def build(digest: str) -> dict:
        return {"release": "v2.5.0", "irreversible_migration": False, "configs": {}, "images": {"edge": digest},
                "roles": {"edge": {"images": ["edge"], "configs": []}, "control": {"images": [], "configs": []}}}

    return build("sha256:" + "1" * 64), build("sha256:" + "2" * 64)


def test_the_chosen_canary_goes_first_and_imports_happen_before_the_pull() -> None:
    current, target = manifests()
    plan = actions.plan_upgrade(nodes(), current, target, canary="pop-2", imports=True)
    assert [step.id for step in plan.steps][:2] == ["pop-2:import", "pop-2:prepull"]
    with pytest.raises(actions.ActionError, match="not a host this update changes"):
        actions.plan_upgrade(nodes(), current, target, canary="control-1")
