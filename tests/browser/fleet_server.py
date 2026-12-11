#!/usr/bin/env python3
"""Serves the local fleet web for the browser suite: a disposable vault with seeded nodes, on 127.0.0.1 only.

Nothing here touches a real fleet. Every node points at a closed local port, so a check fails fast and realistically.
"""
from __future__ import annotations

import os
import json
import secrets
import sys
import tempfile
import threading
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))

from cdnfoundry_fleet import actions  # noqa: E402
from cdnfoundry_fleet.cli import main  # noqa: E402
from cdnfoundry_fleet.progress import plan_steps  # noqa: E402
from cdnfoundry_fleet.ssh import Target, save_target, SshTransport, Result  # noqa: E402
from cdnfoundry_fleet.state import FleetState  # noqa: E402
from cdnfoundry_fleet.vault import Vault  # noqa: E402
from cdnfoundry_fleet.web import FleetWeb, esc, make_server  # noqa: E402

PORT = int(os.environ.get("CDNF_FLEET_BROWSER_PORT", "18765"))
NODES = [
    ("control-1", "control", "203.0.113.10", None),
    ("dns-1", "dns", "203.0.113.20", "2001:db8::20"),
    ("dns-2", "dns", "203.0.113.21", None),
    ("pop-singapore-a", "edge", "203.0.113.30", None),
    ("pop-frankfurt-with-a-very-long-point-of-presence-name", "edge", "203.0.113.31", "2001:db8::31"),
    ("monitoring-1", "monitoring", "203.0.113.40", None),
]

BACKUPS = [{'status':'succeeded','snapshot_id':'a'*64,'size_bytes':1253702,'created_at':'2026-11-21 16:41:38'},
           {'status':'failed','snapshot_id':None,'size_bytes':None,'created_at':'2026-11-20 16:41:38'}]


class FixtureTransport(SshTransport):
    def run(self, target, command, **kwargs):
        if '->limit(25)' in command and 'table("backups")' in command:
            return Result(0, json.dumps(BACKUPS), '')
        return super().run(target, command, **kwargs)


# How long each kind of upgrade step takes in the documentation scene, in seconds.
STEP_SECONDS = {"prepull": 41.2, "provision": 7.4, "upload": 2.1, "validate": 16.8, "activate": 33.5, "gate": 12.9}
UPGRADE_RELEASE = "v2.1.0"


class FixtureWeb(FleetWeb):
    """The real fleet web, plus one fixture-only page that starts a rolling upgrade for the documentation screenshot.

    The steps come from the real upgrade planner for the seeded hosts. The action runs no SSH command: it marks the
    first hosts done, leaves the next step running, and holds the action open so the live view can be captured.
    """

    def page(self, path: str, query: dict[str, list[str]]) -> tuple[int, str]:
        if path != "/fixture/rolling-upgrade":
            return super().page(path, query)
        job = self.run_job("Rolling upgrade", self._staged_upgrade, "upgrade")
        return 200, self.layout(path, "Fixture", f'<p><a href="/jobs/{esc(job.id)}">Open the rolling upgrade</a></p>')

    def _staged_upgrade(self, engine) -> None:
        state = engine.state()
        roles = {node["role"] for node in state["nodes"].values()}
        target = {"release": UPGRADE_RELEASE, "irreversible_migration": False, "images": {"core": "sha256:" + "b" * 64}, "configs": {},
                  "roles": {role: {"images": ["core"]} for role in roles}}
        plan = actions.plan_upgrade(state["nodes"], None, target)
        tracker = engine.progress
        tracker.plan(plan_steps(plan))
        hosts = list(dict.fromkeys(step.node for step in plan.steps))
        engine.say(f"Preparing {len(hosts)} hosts at the same time: {', '.join(sorted(hosts))}")
        prepulls = [step for step in plan.steps if step.kind == "prepull"]
        rest = [step for step in plan.steps if step.kind != "prepull"]
        finished = prepulls + rest[: len(rest) // 2]
        for step in finished:
            self._finish(tracker, engine, step)
        running = rest[len(rest) // 2]
        tracker.step(running.id, "running")
        engine.say(f"{running.label()}: started")
        threading.Event().wait()

    @staticmethod
    def _finish(tracker, engine, step) -> None:
        tracker.step(step.id, "running")
        for item in tracker.steps:
            if item["id"] == step.id:
                item["at"] = time.time() - STEP_SECONDS[step.kind]
        tracker.step(step.id, "ok")
        engine.say(f"{step.label()}: ok")


def main_() -> None:
    passphrase = secrets.token_urlsafe(18)
    os.environ["CDNF_FLEET_PASSPHRASE"] = passphrase
    work = Path(tempfile.mkdtemp(prefix="cdnf-fleet-browser-"))
    vault_path = work / "fleet.db"
    main(["init", "--vault", str(vault_path), "--non-interactive", "--operator-domain", "ops.example.test",
          "--platform-domain", "cdn.example.test", "--release", "v2.0.0"])
    vault = Vault(vault_path, passphrase)
    with vault.session() as session:
        store = FleetState(session)
        state = store.load()
        for name, role, ipv4, ipv6 in NODES:
            state = store.add_node(state, {"name": name, "role": role, "public_ipv4": ipv4, "public_ipv6": ipv6})
            save_target(session, Target(name, "127.0.0.1", 1, "root"))
    vault.record("setup", '{"operator": "fixture", "title": "Seed the browser fixture"}')
    server = make_server(FixtureWeb(vault, ROOT, work / "bundles", transport_factory=FixtureTransport), "127.0.0.1", PORT)
    print(f"fleet web fixture on http://127.0.0.1:{PORT}/", flush=True)
    server.serve_forever()


if __name__ == "__main__":
    main_()
