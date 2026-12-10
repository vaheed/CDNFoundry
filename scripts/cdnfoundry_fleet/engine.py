"""The Fleet engine: the one place that performs infrastructure actions.

The CLI and the local web both call these methods. They hold the unlocked vault
work directory, the transport, and the rendered bundles, and they never contain
screen or argument-parsing logic.
"""
from __future__ import annotations

import copy
import hashlib
import json
import shlex
from pathlib import Path
from typing import Any, Callable

from . import actions, databases, impact, manifest as mf, provision as tmpfs_material
from .checks import Check, gate_with_retry, node_gate, run_checks
from .common import FleetError, ValidationError, atomic_json, load_json, utc_now
from .control_cli import Runner, bundle_digest
from .inventory import collect as collect_inventory, redact
from .progress import Tracker, plan_steps
from .render import Renderer
from . import management as mg
from .ssh import SshError, SshTransport, Target, load_targets, save_target
from .state import FleetState, validate_management_networks

RELEASES = "releases"
INVENTORY = "inventory"


class VaultRunner(Runner):
    """The HA commands' Runner, reaching each node with its stored key, port, and pinned host key."""

    def __init__(self, transport: SshTransport, targets: dict[str, Target], deploy_dir: str = "/opt/cdnfoundry") -> None:
        super().__init__(("ssh",), user="root", deploy_dir=deploy_dir)
        self.transport, self.targets = transport, targets

    def _ssh(self, node: dict[str, Any], remote: str, *, input_bytes: bytes | None = None, timeout: int = 1800):  # type: ignore[override]
        return self.transport.run_raw(self.targets[node["name"]], remote, stdin=input_bytes, timeout=timeout)


class FleetEngine:
    def __init__(self, work: Path, repo_root: Path, output_dir: Path, *, transport: Any = None, say: Callable[[str], None] = print, progress: Tracker | None = None) -> None:
        self.work, self.repo_root, self.output_dir, self.say = work, repo_root, output_dir, say
        self.progress = progress
        self.store = FleetState(work)
        self.transport = transport or SshTransport(work)
        self.events: list[dict[str, Any]] = []
        self._prepared: set[str] = set()
        self._geo: tuple[str | None, str | None] = (None, None)

    # -- state ------------------------------------------------------------------------------------------
    def state(self) -> dict[str, Any]:
        return self.store.load()

    def targets(self, state: dict[str, Any] | None = None) -> dict[str, Target]:
        state = state or self.state()
        return load_targets(self.work, set(state["nodes"]))

    def _release_file(self, name: str) -> Path:
        return self.work / RELEASES / name

    def release_manifest(self, which: str = "current") -> dict[str, Any] | None:
        path = self._release_file(f"{which}.json")
        return json.loads(path.read_text(encoding="utf-8")) if path.exists() else None

    def trusted_key(self) -> str:
        path = self._release_file("trusted.pub")
        if not path.exists():
            raise ValidationError("No release signing key is trusted yet; run `cdnfoundry-fleet trust-release-key --key-file ...`")
        return path.read_text(encoding="utf-8")

    def trust_release_key(self, pem: str) -> None:
        mf.public_key_from_pem(pem)
        self._release_file("signing.key").unlink(missing_ok=True)
        path = self._release_file("trusted.pub")
        path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        path.write_text(pem.strip() + "\n", encoding="utf-8")

    # -- nodes ------------------------------------------------------------------------------------------
    def public_key(self) -> str:
        """The one public key every node must authorise before it is added."""
        return self.transport.ensure_fleet_key() if hasattr(self.transport, "ensure_fleet_key") else ""

    def set_node_ssh(self, name: str, host: str, port: int, user: str) -> str:
        state = self.state()
        if name not in state["nodes"]:
            raise ValidationError(f"Unknown node: {name}")
        target = Target(name, host, port, user)
        self.public_key()
        save_target(self.work, target)
        return self.transport.pin_host_key(target)

    def ensure_targets(self, *, user: str = "root", port: int = 22) -> list[str]:
        """Give every host without SSH details the default login (root on port 22) and return the hosts changed."""
        state = self.state()
        have = self.targets(state)
        added = [n for n in sorted(state["nodes"]) if n not in have]
        for name in added:
            save_target(self.work, Target(name, state["nodes"][name]["public_ipv4"], port, user))
        if added:
            self.public_key()
        return added

    def test_connection(self, name: str) -> None:
        """Pin the host key on first use, then run a no-op as the stored SSH user. Raises SshError with ssh's own reason."""
        state = self.state()
        self._missing_access(state, [name])
        target = self.targets(state)[name]
        self.public_key()
        self.transport.pin_host_key(target)
        result = self.transport.run(target, "true")
        if not result.ok:
            raise SshError(f"{name}: the login worked but the test command failed: {(result.stderr or result.stdout).strip()[:200]}")

    # -- install tracking, DNS, certificates, and the guided deploy ------------------------------------------------
    def installed(self) -> set[str]:
        path = self.work / "deploy" / "installed.json"
        return set(json.loads(path.read_text(encoding="utf-8"))) if path.exists() else set()

    def mark_installed(self, name: str) -> None:
        atomic_json(self.work / "deploy" / "installed.json", sorted(self.installed() | {name}))

    def deploy_session(self) -> dict[str, Any] | None:
        """What the last install was asked to do, kept until it succeeds so an interrupted install can continue."""
        path = self.work / "deploy" / "session.json"
        return json.loads(path.read_text(encoding="utf-8")) if path.exists() else None

    def remember_deploy(self, locations: dict[str, tuple[str | None, str | None]], release: str) -> None:
        atomic_json(self.work / "deploy" / "session.json", {"geo": {n: list(v) for n, v in locations.items()}, "release": release, "started": utc_now()}, 0o600)

    def forget_deploy(self) -> None:
        (self.work / "deploy" / "session.json").unlink(missing_ok=True)

    def steps_done_in_journal(self) -> int:
        path = self.work / "journal" / "current.json"
        return len(json.loads(path.read_text(encoding="utf-8")).get("done", [])) if path.exists() else 0

    def pending_nodes(self, state: dict[str, Any] | None = None) -> list[str]:
        """Hosts not installed yet, in the order they must start."""
        state = state or self.state()
        order: list[str] = []
        for group in Renderer.start_order(state):
            order += [n for n in group["nodes"] if n not in order]
        done = self.installed()
        return [n for n in order if n not in done]

    def dns_names(self) -> tuple[list[dict[str, Any]], list[dict[str, Any]]]:
        return mg.dns_records(self.state())

    def check_dns(self) -> dict[str, tuple[bool, str]]:
        """Asks the public resolver 1.1.1.1, the way the certificate authority will see the names."""
        records, glue = mg.dns_records(self.state())
        return {r["name"]: mg.check_name(r["name"], r["ips"]) for r in records + glue}

    def management_certificates(self) -> dict[str, dict[str, Any]]:
        return mg.stored(self.work, self.state())

    def set_management_certificate(self, names: list[str], certificate_pem: str, key_pem: str) -> dict[str, Any]:
        state = self.state()
        hosts = [mg.hostname(state, n) for n in names]
        info = mg.validate_certificate(certificate_pem, key_pem, hosts)
        for name in names:
            mg.save_certificate(self.work, name, certificate_pem, key_pem)
        self.events.append({"kind": "management-certificate", "names": names})
        return info

    def remove_management_certificate(self, name: str) -> bool:
        mg.hostname(self.state(), name)
        return mg.remove_certificate(self.work, name)

    def generate_local_certificates(self, names: list[str]) -> None:
        """Local-CA certificates for names that have no operator certificate and cannot get an automatic one."""
        state = self.state()
        for name in names:
            mg.hostname(state, name)
        mg.generate_local(self.work, state, names)
        self.events.append({"kind": "local-certificate", "names": names})

    def local_ca(self) -> str | None:
        return mg.local_ca_certificate(self.work)

    def management_networks(self) -> list[str]:
        return list(self.state()["global"].get("management_networks", []))

    def set_management_networks(self, networks: str) -> None:
        """Replace the whole list. Empty removes the restriction. The next config run carries a change to the hosts."""
        state = self.state()
        state["global"]["management_networks"] = validate_management_networks(networks)
        self.store._write(state)

    def change_management_networks(self, add: str = "", remove: str = "") -> list[str]:
        """Add and remove networks at any time without retyping the rest. Each argument holds one or more CIDRs or addresses.

        A bare address means one host (/32 or /128). Removing a network that is not listed is an error, so a typo is
        never silently accepted. Removing the last network lifts the restriction, which is reported to the caller.
        """
        state = self.state()
        current = list(state["global"].get("management_networks", []))
        wanted_remove = validate_management_networks(remove)
        missing = [item for item in wanted_remove if item not in current]
        if missing:
            raise ValidationError(f"Not in the management networks: {', '.join(missing)}")
        updated = validate_management_networks([*[item for item in current if item not in wanted_remove], *validate_management_networks(add)])
        state["global"]["management_networks"] = updated
        self.store._write(state)
        return updated

    def features(self) -> dict[str, dict[str, Any]]:
        """The monitoring, central log, and backup settings of the plan."""
        return copy.deepcopy(self.state()["features"])

    def configure_feature(self, feature: str, config: dict[str, Any]) -> None:
        """Set monitoring, central logs, or backups. The next config run carries the change to the hosts."""
        self.store.configure_feature(self.state(), feature, config)
        self.events.append({"kind": f"configure-{feature}", "mode": config.get("mode")})

    def deploy_blockers(self, pending: list[str]) -> list[str]:
        problems = []
        if self.release_manifest() is None:
            problems.append("No signed release is set")
        if not pending:
            problems.append("Every host is already installed")
        return problems

    def deploy(self, locations: dict[str, tuple[str | None, str | None]] | None = None, *, log: Callable[[str], None] | None = None) -> actions.Outcome | None:
        """Install every pending host in start order. Returns the failed outcome, or None when all succeeded.

        A management name that has no operator certificate and does not resolve to its host in 1.1.1.1 cannot get a Let's Encrypt
        certificate. It gets a local one instead, so the control plane still opens over HTTPS.
        """
        say = log or self.say
        locations = locations or {}
        state = self.state()
        pending = self.pending_nodes(state)
        blockers = self.deploy_blockers(pending)
        if blockers:
            raise ValidationError("Cannot deploy yet: " + "; ".join(blockers))
        waiting = mg.unready(state, self.work, self.check_dns())
        if waiting:
            for _key, reason in waiting:
                say(f"DNS not ready, {reason}")
            say("Let's Encrypt cannot validate these names yet, so Fleet generates local certificates for them. Browsers warn until you trust the local CA or replace them.")
            self.generate_local_certificates([key for key, _ in waiting])
        if self.progress:
            self.progress.plan([{"id": f"{n}:connect", "node": n, "kind": "connect", "label": f"{n}: connect"} for n in pending]
                               + [step for n in pending for step in plan_steps(self.bootstrap_plan(n))])
        for name in pending:
            say(f"{name}: testing the SSH connection")
            if self.progress:
                self.progress.step(f"{name}:connect", "running")
            try:
                self.test_connection(name)
            except FleetError as exc:
                if self.progress:
                    self.progress.step(f"{name}:connect", "failed", str(exc))
                raise
            if self.progress:
                self.progress.step(f"{name}:connect", "ok")
        release = self.release_manifest()
        if len(pending) > 1 and release is not None:
            # Connect, install prerequisites, and pull images on every host at once; the host-by-host installs below skip what is done.
            combined = actions.Plan("deploy", state["global"]["release"], steps=[step for n in pending for step in self.bootstrap_plan(n).steps])
            failed = self._engine(state).prepare(combined, release, log=say)
            if failed is not None:
                return failed
        for name in pending:
            country, continent = locations.get(name, (None, None))
            outcome = self.bootstrap(name, country=country, continent=continent, log=say)
            if not outcome.ok:
                return outcome
        if any(state["nodes"][n]["role"] == "control" for n in pending):
            if not ControlActions(self).ensure_recovery_point(say):
                say("Backups are disabled: this install has no recovery point. Run configure-backups, then backup-now.")
        return None

    def _origin_probe_allowed(self, state: dict[str, Any]) -> bool:
        if state["features"].get("origin_probe", {}).get("mode") != "enabled":
            return False
        if not any(node["role"] in {"edge", "dns-edge"} and node.get("enabled", True)
                   for node in state["nodes"].values()):
            return False
        standby = (state.get("ha") or {}).get("standby")
        installed = self.installed()
        control = next((name for name, node in sorted(state["nodes"].items())
                        if node["role"] == "control" and name != standby and name in installed
                        and node.get("enabled", True)), None)
        if control is None:
            return False
        target = self.targets(state).get(control)
        if target is None:
            raise ValidationError(f"{control}: store SSH access before checking origin probe policy")
        expression = 'echo App\\Support\\OriginMonitoring::manualAllowed() ? "allowed\\n" : "disabled\\n";'
        read_answer = ""

        def read() -> tuple[bool, str]:
            nonlocal read_answer
            result = self.transport.run(
                target, f"cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod exec -T "
                # The core container runs as a user without a home directory; tinker exits 1 unless it has a writable one.
                f"-e HOME=/tmp -e XDG_CONFIG_HOME=/tmp core php artisan tinker --no-ansi --execute={shlex.quote(expression)}", timeout=20,
            )
            read_answer = result.stdout.strip()
            detail = read_answer if result.ok else ((getattr(result, "stderr", "") or "").strip().splitlines() or ["the command failed"])[-1][:200]
            return result.ok and read_answer in {"allowed", "disabled"}, detail or "empty answer"

        # The control node's core container can be mid-restart during its own upgrade, including the time its own
        # image pull and migration take; a render for an unrelated node must not fail hard on that window, so this
        # waits as long as node_gate already waits for a node to come back, not a shorter hand-picked budget.
        self.say(f"{control}: reading the origin probe policy from the control plane (up to {18 * 10} seconds of retries)")
        if not gate_with_retry(read, report=lambda text: self.say(f"{control}: origin probe policy, {text}"))[0]:
            raise ValidationError(f"{control}: could not read origin probe policy. Check the control plane before applying Fleet changes.")
        return read_answer == "allowed"

    def _render(self, state: dict[str, Any], *, origin_probe_allowed: bool | None = None) -> dict[str, tuple[str, str]]:
        if origin_probe_allowed is None:
            origin_probe_allowed = self._origin_probe_allowed(state)
        for node in state["nodes"].values():
            self.store._ensure_node_secrets(node)  # a vault from an older release may lack a secret the compose file needs
        before = {n: bundle_digest(self.output_dir / n) for n in state["nodes"]}
        Renderer(self.repo_root, self.store, self.output_dir, origin_probe_allowed=origin_probe_allowed).render(state)
        return {n: (before[n], bundle_digest(self.output_dir / n)) for n in state["nodes"] if state["nodes"][n].get("enabled", True)}

    def _preflight(self, state: dict[str, Any], node: str, manifest: dict[str, Any]) -> tuple[bool, str]:
        from . import components

        target = self.targets(state)[node]
        return components.preflight(lambda command: self.transport.run(target, command, timeout=actions.LONG_STEP_SECONDS), manifest, components.catalogue_rules(self.repo_root))

    def _engine(self, state: dict[str, Any], plan_nodes: dict[str, dict[str, Any]] | None = None, *, mixed_versions_ok: bool = True,
                archives: list[Path] | None = None) -> actions.Engine:
        targets = self.targets(state)
        journal = actions.Journal(self.work / "journal" / "current.json")
        services = {}
        for name in state["nodes"]:
            compose = self.output_dir / name / "compose.yml"
            if compose.exists():
                import yaml

                services[name] = set((yaml.safe_load(compose.read_text(encoding="utf-8")) or {}).get("services", {}))
        built = actions.Engine(
            self.transport, targets, state["nodes"], self.output_dir, journal,
            gate=lambda n: self._gate_and_record(n, lambda: gate_with_retry(lambda: node_gate(self.transport, targets[n], state["nodes"][n], state), report=self._report_gate)),
            switchover=self._switchover,
            mixed_versions_ok=mixed_versions_ok, services=services, provision=self._provision, progress=self.progress,
            preflight=lambda n, m: self._preflight(state, n, m), archives=archives,
            verify=lambda n: gate_with_retry(lambda: node_gate(self.transport, targets[n], state["nodes"][n], state), report=self._report_gate),
            refresh=self._refresh_items,
        )
        built.prepared = self._prepared
        return built

    def _deployed_file(self) -> Path:
        return self.work / "deploy" / "deployed.json"

    def deployed_digests(self) -> dict[str, str]:
        """The digest of the bundle each host last ran successfully. Config changes are measured against it, not against the last render."""
        path = self._deployed_file()
        return {k: str(v) for k, v in load_json(path).items()} if path.exists() else {}

    def _report_gate(self, text: str) -> None:
        if self.progress:
            self.progress.line(text)

    def _gate_and_record(self, name: str, gate: Callable[[], tuple[bool, str]]) -> tuple[bool, str]:
        ok, detail = gate()
        if ok:
            recorded = self.deployed_digests()
            recorded[name] = bundle_digest(self.output_dir / name)
            atomic_json(self._deployed_file(), recorded, 0o600)
            self._record_profile(name)
        return ok, detail

    def _profile_file(self, name: str) -> Path:
        return self.work / "deploy" / "profiles" / f"{name}.json"

    def _record_profile(self, name: str) -> None:
        """Remember what a host last ran as digests only (files, environment keys, service hashes), never values."""
        (self.work / "deploy" / "profiles").mkdir(parents=True, exist_ok=True, mode=0o700)
        atomic_json(self._profile_file(name), impact.profile(self.output_dir / name), 0o600)

    def _refresh_items(self, name: str) -> list[tuple[str, str]]:
        """The services a full activation of a host must reload or restart itself, because they read a file that changed since the
        bundle the host last ran and Compose recreates a container only when its own configuration changes. A host with no recorded
        bundle has nothing to compare, so start.sh alone runs, as before."""
        path = self._profile_file(name)
        if not path.exists():
            return []
        rows = impact.plan_node(name, load_json(path), impact.profile(self.output_dir / name))
        return sorted({(row.service, row.action) for row in rows if row.action in {"reload", "restart"}})

    def service_plan(self, changed: set[str]) -> list[impact.Change]:
        """The service-level rows of a configuration change, against what each changed host last ran."""
        rows: list[impact.Change] = []
        for name in sorted(changed):
            path = self._profile_file(name)
            before = load_json(path) if path.exists() else None
            rows += impact.plan_node(name, before, impact.profile(self.output_dir / name))
        return rows

    def _provision(self, name: str) -> tuple[bool, str]:
        """Issue the node's in-memory key material from the vault's PKI and write it to the host's tmpfs."""
        state = self.state()
        node = state["nodes"][name]
        files = tmpfs_material.issue(self.work, self.repo_root, node)
        return tmpfs_material.install(self.transport, self.targets(state)[name], files)

    def recover(self, names: list[str] | None = None) -> actions.Outcome:
        """Restore boot prerequisites and start existing containers without deploying a bundle."""
        state = self.state()
        selected = names or [n for n, node in state["nodes"].items() if node["enabled"]]
        unknown = set(selected) - state["nodes"].keys()
        if unknown:
            raise ValidationError(f"Unknown nodes: {', '.join(sorted(unknown))}")
        disabled = [n for n in selected if not state["nodes"][n]["enabled"]]
        if disabled:
            raise ValidationError(f"Enable nodes before recovery: {', '.join(disabled)}")
        self._missing_access(state, selected)
        targets, done = self.targets(state), []
        material: dict[str, dict[str, bytes]] = {}
        # Recovery must never mint a replacement encryption key. Check every node before changing hosts.
        for name in selected:
            if tmpfs_material.needs_material(state["nodes"][name]["role"]):
                folder = self.work / "secrets" / "nodes" / name / "listener"
                paths = {n: folder / n for n in ("edge-runtime.crt", "edge-runtime.key", "edge-state-encryption.key")}
                if state["nodes"][name]["role"] == "dns-edge":
                    paths["node.key"] = self.work / "pki" / "nodes" / name / "node.key"
                if any(not p.is_file() for p in paths.values()):
                    raise ValidationError(f"{name}: existing runtime material is missing from the vault; restore its backup before recovery")
                material[name] = {n: p.read_bytes() for n, p in paths.items()}
        for name in actions.order_nodes(state["nodes"], ha_standby=(state.get("ha") or {}).get("standby")):
            if name not in selected:
                continue
            self.say(f"{name}: restore boot prerequisites and start existing containers")
            release = shlex.quote(state["nodes"][name].get("release") or state["global"]["release"])
            checked = self.transport.run(targets[name], f"test \"$(cat /opt/cdnfoundry/RELEASE)\" = {release}")
            if not checked.ok:
                return actions.Outcome(False, done, name, "installed release does not match the vault; recovery stopped")
            if name in material:
                ok, detail = tmpfs_material.install(self.transport, targets[name], material[name])
                if not ok:
                    return actions.Outcome(False, done, name, detail)
            started = self.transport.run(targets[name], tmpfs_material.recovery_command(), timeout=300)
            if not started.ok:
                return actions.Outcome(False, done, name, (started.stderr or started.stdout).strip()[-300:])
            ok, detail = gate_with_retry(lambda: node_gate(self.transport, targets[name], state["nodes"][name], state), report=self._report_gate)
            if not ok:
                return actions.Outcome(False, done, name, detail)
            done.append(name)
        return actions.Outcome(True, done)

    def _switchover(self, node: str) -> None:
        from .control_cli import Control

        runner = VaultRunner(self.transport, self.targets())
        Control(self.store, self.repo_root, self.output_dir, runner, say=self.say).switchover()

    def _missing_access(self, state: dict[str, Any], names: list[str]) -> None:
        missing = [n for n in names if n not in self.targets(state)]
        if missing:
            raise ValidationError(f"No SSH access stored for: {', '.join(missing)}; run `node-ssh` first")

    # -- actions ----------------------------------------------------------------------------------------
    def _needs_enrollment(self, state: dict[str, Any], name: str) -> bool:
        node = state["nodes"][name]
        return node["role"] in {"edge", "dns-edge"} and "EDGE_ID" not in node.get("extra_env", {})

    def bootstrap_plan(self, name: str) -> actions.Plan:
        state = self.state()
        self._missing_access(state, [name])
        return actions.plan_bootstrap(name, state["global"]["release"], enroll=self._needs_enrollment(state, name), prepull=self.release_manifest() is not None,
                                      provision=tmpfs_material.needs_material(state["nodes"][name]["role"]))

    def bootstrap(self, name: str, *, country: str | None = None, continent: str | None = None, log: Callable[[str], None] | None = None) -> actions.Outcome:
        plan = self.bootstrap_plan(name)
        state = self.state()
        if any(s.kind == "enroll" for s in plan.steps) and not (country and continent):
            raise ValidationError("A PoP needs its country and continent codes (they place it in Geo-DNS): pass --country and --continent")
        release = self.release_manifest()
        if release is None:
            raise ValidationError("No signed release is set. Run `cdnfoundry-fleet set-release --manifest release.json` first: Fleet installs only signed releases.")
        self._geo = (country, continent)
        self._render(state)
        engine = self._engine(state)
        engine.enroll = self._enroll
        self.events.append({"kind": "bootstrap", "node": name})
        outcome = engine.apply(plan, release, log=log or self.say)
        if outcome.ok:
            self.mark_installed(name)
            if state["nodes"][name]["role"] == "control":
                ok, detail = self._seed_dns_identity(name)
                (log or self.say)(f"{name}: " + ("platform DNS identity stored in the panel" if ok else f"platform DNS identity not stored ({detail}); enter it under System DNS identity"))
                ok, detail = self._register_dns_primary(name)
                (log or self.say)(f"{name}: " + ("PowerDNS primary registered in the panel" if ok else f"could not register the PowerDNS primary ({detail}); add it under DNS clusters"))
        return outcome

    def _seed_dns_identity(self, name: str) -> tuple[bool, str]:
        """Store the platform DNS identity Fleet already knows: the platform domain, the ns1 and ns2 glue, and standard SOA values.

        Only IPv4 glue is sent. An IPv6 glue address is accepted only after an enrolled edge has seen it answer, which cannot be true yet.
        The control plane keeps an identity that already exists unchanged.
        """
        state = self.state()
        platform = state["global"]["platform_domain"]
        _records, glue = mg.dns_records(state)
        nameservers = [{"hostname": g["name"], "ipv4": next((a for a in g["ips"] if ":" not in a), None)} for g in glue]
        if len(nameservers) < 2 or not all(n["ipv4"] for n in nameservers):
            return False, "needs two DNS nodes with a public IPv4 address"
        identity = {
            "platform_domain": platform, "proxy_hostname": f"proxy.{platform}", "nameservers": nameservers,
            "soa_primary": f"ns1.{platform}", "soa_mailbox": f"hostmaster.{platform}",
            "soa_refresh": 3600, "soa_retry": 600, "soa_expire": 604800, "soa_minimum_ttl": 300, "default_ttl": 300,
        }
        r = self.transport.run(
            self.targets(state)[name],
            f"cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod exec -T core php artisan cdnf:dns:identity:seed {shlex.quote(json.dumps(identity))}",
        )
        return r.ok, "" if r.ok else (r.stderr or r.stdout).strip()[-200:]

    def _register_dns_primary(self, name: str) -> tuple[bool, str]:
        """Register the private PowerDNS primary as a DNS cluster. The control plane tests it and enables it once healthy."""
        state = self.state()
        node = state["nodes"][name]
        endpoint = node.get("bind_ipv4") if node.get("bind_ipv4") not in (None, "", "0.0.0.0") else node["public_ipv4"]
        platform = state["global"]["platform_domain"]
        names = "".join(f" --nameserver={shlex.quote(f'{label}.{platform}')}" for label in ("ns1", "ns2"))
        key = "$(sed -n 's/^PDNS_API_KEY=//p' .env.prod)"
        r = self.transport.run(
            self.targets(state)[name],
            f"cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod exec -T -e PDNS_API_KEY=\"{key}\" core php artisan cdnf:dns:register-primary"
            f" --transfer-endpoint={shlex.quote(f'{endpoint}:5300')}{names}",
        )
        return r.ok, "" if r.ok else (r.stderr or r.stdout).strip()[-200:]

    def _enroll(self, name: str) -> tuple[bool, str]:
        """Register the PoP in the control plane, put its cells in the shared pool, and give the node its identity."""
        state = self.state()
        control = next((n for n, v in sorted(state["nodes"].items()) if v["role"] == "control"), None)
        targets = self.targets(state)
        if control is None or control not in targets:
            return False, "no control node with stored SSH access to enroll against"
        country, continent = self._geo
        r = self.transport.run(
            targets[control],
            f"cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod exec -T core php artisan cdnf:edges:enroll {shlex.quote(name)} --country={shlex.quote(country or '')} --continent={shlex.quote(continent or '')}"
            f" --ipv4={shlex.quote(state['nodes'][name]['public_ipv4'])}" + (f" --ipv6={shlex.quote(state['nodes'][name]['public_ipv6'])}" if state['nodes'][name].get('public_ipv6') else ""),
        )
        if not r.ok:
            return False, (r.stderr or r.stdout).strip()[-300:]
        try:
            data = json.loads(r.stdout.strip().splitlines()[-1])
            edge_id, token = data["edge_id"], data["bootstrap_token"]
        except (ValueError, KeyError, IndexError):
            return False, "the control plane returned no enrollment"
        extra = dict(state["nodes"][name].get("extra_env", {}))
        extra["EDGE_ID"] = edge_id
        state = self.store.update_node(state, name, {"extra_env": extra})
        self.store.write_secret("edge-bootstrap-token", token, node=name)
        self._render(state)
        return True, f"enrolled as {edge_id}"

    def config_plan(self) -> tuple[actions.Plan, dict[str, tuple[str, str]]]:
        state = self.state()
        digests = self._render(state)
        deployed = self.deployed_digests()
        changed = {n for n, (old, new) in digests.items() if deployed.get(n, old) != new}
        ha_standby = (state.get("ha") or {}).get("standby")
        # A node whose change needs no more than a firewall step, a file update, a reload, a restart or a recreation of named services
        # is activated narrowly. A node without a recorded profile, with unknown inputs, or where Compose cannot name the affected
        # services keeps the full activation.
        narrow, live = {}, {}
        for node in changed:
            rows = self.service_plan({node})
            widest = impact.widest(rows)
            if widest in impact.NARROW:
                narrow[node] = widest
                live[node] = impact.live_items(rows)
        return actions.plan_config_change(state["nodes"], changed, state["global"]["release"], ha_standby=ha_standby, narrow=narrow, live=live), digests

    def config_preview(self) -> tuple[actions.Plan, list[impact.Change]]:
        """The node plan and the service-level rows of what `apply_config` would deploy now. It changes no host."""
        plan, digests = self.config_plan()
        deployed = self.deployed_digests()
        changed = {n for n, (old, new) in digests.items() if deployed.get(n, old) != new} | {s.node for s in plan.steps}
        return plan, self.service_plan(changed)

    def apply_config(self, *, log: Callable[[str], None] | None = None) -> actions.Outcome:
        plan, _ = self.config_plan()
        state = self.state()
        self._missing_access(state, [s.node for s in plan.steps])
        current = self.release_manifest() or {"release": state["global"]["release"], "roles": {}, "images": {}}
        return self._engine(state).apply(plan, current, log=log or self.say)

    def reconcile_origin_probe(self) -> actions.Outcome:
        """Apply changes to the optional worker using the installed release and recorded service hashes."""
        state = self.state()
        allowed = self._origin_probe_allowed(state)
        installed = self.installed()
        changed = set()
        for name, node in state["nodes"].items():
            if name not in installed or node["role"] not in {"edge", "dns-edge"} or not node.get("enabled", True):
                continue
            path = self._profile_file(name)
            services = load_json(path).get("services") if path.exists() else None
            if services is None:
                return actions.Outcome(False, [], name, "Record the running bundle with Fleet before reconciling its probe worker.")
            if ("origin-probe" in services) != allowed:
                changed.add(name)
        if not changed:
            return actions.Outcome(True, [])

        current = self.release_manifest()
        if not current or current["release"] != state["global"]["release"]:
            return actions.Outcome(False, [], detail="The installed release must match the Fleet checkout before probe reconciliation.")
        self._render(state, origin_probe_allowed=allowed)
        worker_action = [("origin-probe", "reconcile")]
        for name in sorted(changed):
            rows = self.service_plan({name})
            if [(row.service, row.action) for row in rows] != worker_action:
                return actions.Outcome(False, [], name, "Review the other pending configuration changes before reconciling this worker.")
        self._missing_access(state, sorted(changed))
        plan = actions.plan_config_change(
            state["nodes"], changed, current["release"],
            narrow=dict.fromkeys(changed, "reconcile"), live=dict.fromkeys(changed, worker_action),
        )
        return self._engine(state).apply(plan, current, log=self.say)

    def target_release(self) -> str:
        """The release to install or upgrade to.

        A first install uses the release chosen at setup. An upgrade uses the tag the checkout is on, else the release chosen at setup.
        """
        import subprocess

        if self.release_manifest() is None:
            return self.state()["global"]["release"]

        tag = subprocess.run(["git", "-C", str(self.repo_root), "describe", "--tags", "--exact-match"], capture_output=True, text=True, check=False)
        return tag.stdout.strip() if tag.returncode == 0 and tag.stdout.strip() else self.state()["global"]["release"]

    def automatic_release(self, release: str | None = None, *, digest: Any = None) -> dict[str, Any]:
        """Build and sign the manifest for the target release, creating Fleet's own signing key on first use.

        The key lives only in the encrypted vault. The signature proves the manifest came from this Fleet and this checkout, not from CI.
        """
        from cryptography.hazmat.primitives import serialization
        from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

        from . import release as rel

        private_file, public_file = self._release_file("signing.key"), self._release_file("trusted.pub")
        if not private_file.exists():
            if public_file.exists():
                raise ValidationError("You pinned your own release key, so Fleet cannot sign for you. Give it the signed manifest (--manifest FILE)")
            key = Ed25519PrivateKey.generate()
            self.trust_release_key(key.public_key().public_bytes(serialization.Encoding.PEM, serialization.PublicFormat.SubjectPublicKeyInfo).decode())
            private_file.touch(mode=0o600)
            private_file.write_bytes(key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.PKCS8, serialization.NoEncryption()))
        manifest = rel.automatic_manifest(self.repo_root, release or self.target_release(), **({"digest": digest} if digest else {}))
        return rel.sign_file(manifest, private_file.read_bytes())

    def component_release(self, component: str, image: str) -> dict[str, Any]:
        """Sign a release that changes only one component of the running one."""
        from . import release as rel

        current = self.release_manifest()
        if current is None:
            raise ValidationError("No release is running yet; install the platform first")
        if component == "upload_scanner" and self.state()["features"].get("upload_scanner", {}).get("mode") != "enabled":
            raise ValidationError("The upload scanner is not enabled on this fleet")
        private_file = self._release_file("signing.key")
        if not private_file.exists():
            raise ValidationError("Fleet has no signing key of its own, so it cannot sign a component update")
        return rel.sign_file(rel.component_manifest(self.repo_root, current, component, image), private_file.read_bytes())

    def verify_release(self, document: dict[str, Any], *, key_pem: str | None = None) -> dict[str, Any]:
        manifest = mf.verify(document, mf.public_key_from_pem(key_pem or self.trusted_key()))
        mf.verify_checkout(manifest, self.repo_root)
        return manifest

    def set_release(self, document: dict[str, Any] | None = None, *, key_pem: str | None = None) -> dict[str, Any]:
        """Adopt a signed release for the first install: sets the release and image references, deploys nothing."""
        if self.release_manifest() is not None:
            raise ValidationError("A release is already running; use `upgrade` to move to another")
        manifest = self.verify_release(document or self.automatic_release(), key_pem=key_pem)
        state = self.state()
        candidate = copy.deepcopy(state)
        old = candidate["global"]["release"]
        candidate["global"]["release"] = manifest["release"]
        for node in candidate["nodes"].values():
            if node.get("release") == old:
                node["release"] = manifest["release"]
            node["extra_env"] = {**node.get("extra_env", {}), **manifest["env_images"]}
        self.store.validate(candidate, require_secrets=False)
        self.store._write(candidate)
        releases = self.work / RELEASES
        releases.mkdir(parents=True, exist_ok=True, mode=0o700)
        atomic_json(releases / "current.json", manifest, 0o600)
        self.events.append({"kind": "set-release", "release": manifest["release"]})
        return manifest

    def held_canary(self) -> dict[str, str] | None:
        """The host that alone runs an unfinished component update, and the digest of that update's manifest."""
        path = self._release_file("canary.json")
        return json.loads(path.read_text(encoding="utf-8")) if path.exists() else None

    def upgrade_plan(self, document: dict[str, Any] | None = None, *, key_pem: str | None = None, canary: str | None = None,
                     archives: list[Path] | None = None) -> tuple[actions.Plan, dict[str, Any], mf.Diff]:
        manifest = self.verify_release(document or self.automatic_release(), key_pem=key_pem)
        state = self.state()
        current = self.release_manifest()
        ha_standby = (state.get("ha") or {}).get("standby")
        held = self.held_canary()
        if held and held["manifest"] != hashlib.sha256(mf.canonical(manifest)).hexdigest():
            raise ValidationError(f"{held['node']} runs a canary that is not finished. Run that update again to promote it, or abandon it with rollback --canary")
        if canary and not manifest.get("component"):
            raise ValidationError("--canary applies to a component update; a platform upgrade already goes one host at a time")
        for archive in archives or []:
            if not archive.is_file():
                raise ValidationError(f"{archive} is not a file")
        # A promotion keeps the canary's place in the order, so the finished steps are recognised.
        plan = actions.plan_upgrade(state["nodes"], current, manifest, ha_standby=ha_standby, canary=canary or (held or {}).get("node"), imports=bool(archives))
        return plan, manifest, mf.diff(current, manifest)

    def upgrade(self, document: dict[str, Any] | None = None, *, key_pem: str | None = None, log: Callable[[str], None] | None = None,
                canary: str | None = None, archives: list[Path] | None = None) -> actions.Outcome:
        document = document or self.automatic_release()
        plan, manifest, _diff = self.upgrade_plan(document, key_pem=key_pem, canary=canary, archives=archives)
        state = self.state()
        self._missing_access(state, [s.node for s in plan.steps])
        candidate = copy.deepcopy(state)
        old_release = candidate["global"]["release"]
        candidate["global"]["release"] = manifest["release"]
        # An image only the running release set (a component update) goes back to the new release's own choice.
        running = self.release_manifest() or {}
        dropped = set(running.get("env_images", {})) - set(manifest["env_images"])
        for node in candidate["nodes"].values():
            if node.get("release") == old_release:
                node["release"] = manifest["release"]
            kept = {key: value for key, value in node.get("extra_env", {}).items() if key not in dropped}
            node["extra_env"] = {**kept, **manifest["env_images"]}
        origin_probe_allowed = self._origin_probe_allowed(candidate)
        self.store.validate(candidate, require_secrets=False)
        self.store._write(candidate)
        self._render(candidate, origin_probe_allowed=origin_probe_allowed)
        built = self._engine(candidate, mixed_versions_ok=bool(manifest.get("mixed_versions_ok", True)), archives=archives)
        outcome = built.apply(plan, manifest, log=log or self.say, hold_after=canary)
        if outcome.held:
            # Only the canary changed. The recorded release stays as it was until the update is promoted.
            self.store._write(state)
            self._release_file("canary.json").parent.mkdir(parents=True, exist_ok=True, mode=0o700)
            atomic_json(self._release_file("canary.json"), {"node": canary, "manifest": hashlib.sha256(mf.canonical(manifest)).hexdigest()}, 0o600)
        elif outcome.ok:
            current = self.release_manifest()
            releases = self.work / RELEASES
            releases.mkdir(parents=True, exist_ok=True, mode=0o700)
            if current:
                atomic_json(releases / "previous.json", current, 0o600)
            atomic_json(releases / "current.json", manifest, 0o600)
            (self.work / "journal" / "current.json").unlink(missing_ok=True)
            self._release_file("canary.json").unlink(missing_ok=True)
        elif manifest["release"] == old_release:
            # A failed component update leaves the recorded images as they were.
            self.store._write(state)
        else:
            # The fleet stays on the previous release: restore the recorded release in state.
            reverted = copy.deepcopy(candidate)
            reverted["global"]["release"] = old_release
            for node in reverted["nodes"].values():
                if node.get("release") == manifest["release"]:
                    node["release"] = old_release
            self.store._write(reverted)
        return outcome

    def abandon_canary(self, *, log: Callable[[str], None] | None = None) -> list[str]:
        """Return the one host a held update changed to what the rest of the fleet runs."""
        held = self.held_canary()
        if not held:
            raise ValidationError("No canary is held")
        state = self.state()
        self._missing_access(state, [held["node"]])
        rolled = self._engine(state)._rollback([held["node"]], [], log or self.say)
        if rolled == [held["node"]]:
            self._release_file("canary.json").unlink(missing_ok=True)
            (self.work / "journal" / "current.json").unlink(missing_ok=True)
        return rolled

    def rollback(self, scope: list[str] | None = None, *, log: Callable[[str], None] | None = None) -> list[str]:
        if self.held_canary():
            raise ValidationError("A canary is held; promote it, or abandon it with rollback --canary")
        current, previous = self.release_manifest(), self.release_manifest("previous")
        if not current or not previous:
            raise ValidationError("There is no previous release to return to")
        mf.rollback_allowed(current, previous)
        state = self.state()
        component_only = current["release"] == previous["release"]
        names = scope or actions.order_nodes(state["nodes"])
        if component_only and not scope:
            # Only these hosts changed; the others hold an older previous bundle that must not be restored.
            changed = mf.diff(previous, current)
            names = [n for n in names if mf.node_needs_restart(state["nodes"][n]["role"], changed, current)]
        self._missing_access(state, names)
        engine = self._engine(state)
        say = log or self.say
        targets = self.targets(state)
        already = []
        for n in names:
            running = self.transport.run(targets[n], f"cat {actions.REMOTE_ROOT}/RELEASE 2>/dev/null").stdout.strip()
            if running == previous["release"] and not component_only:
                say(f"{n}: already runs {running}")
                already.append(n)
        rolled = already + engine._rollback([n for n in names if n not in already], [], say)
        if not scope and set(rolled) == set(names):
            candidate = copy.deepcopy(state)
            was = candidate["global"]["release"]
            candidate["global"]["release"] = previous["release"]
            for node in candidate["nodes"].values():
                if node.get("release") == was:
                    node["release"] = previous["release"]
                added = set(current.get("env_images", {})) - set(previous.get("env_images", {}))
                kept = {key: value for key, value in node.get("extra_env", {}).items() if key not in added}
                node["extra_env"] = {**kept, **previous.get("env_images", {})}
            self.store.validate(candidate, require_secrets=False)
            self.store._write(candidate)
            releases = self.work / RELEASES
            atomic_json(releases / "current.json", previous, 0o600)
            (releases / "previous.json").unlink(missing_ok=True)
        return rolled

    # -- inventory --------------------------------------------------------------------------------------
    def inventory(self) -> dict[str, dict[str, Any]]:
        """The last hardware and system inventory of each host, as recorded by `collect_inventory`."""
        out: dict[str, dict[str, Any]] = {}
        for name in self.state()["nodes"]:
            path = self.work / INVENTORY / f"{name}.json"
            if path.exists():
                try:
                    out[name] = json.loads(path.read_text(encoding="utf-8"))
                except ValueError:
                    continue
        return out

    def collect_inventory(self, names: list[str] | None = None, *, workers: int = 6) -> dict[str, dict[str, Any]]:
        """Read the inventory of the given hosts (all when none are named) in parallel and record each one that answered."""
        from concurrent.futures import ThreadPoolExecutor

        state = self.state()
        targets = self.targets(state)
        chosen = [n for n in (names or sorted(state["nodes"])) if n in state["nodes"]]
        if self.progress:
            self.progress.plan([{"id": f"{n}:inventory", "node": n, "kind": "inventory", "label": f"{n}: read hardware"} for n in chosen])

        def one(name: str) -> tuple[str, dict[str, Any] | None, str]:
            if name not in targets:
                return name, None, "no SSH login saved"
            if self.progress:
                self.progress.step(f"{name}:inventory", "running")
            try:
                inv = collect_inventory(self.transport, targets[name])
            except SshError as exc:
                return name, None, str(exc)
            return name, inv or None, "" if inv else "the host answered, but not with an inventory"

        out: dict[str, dict[str, Any]] = {}
        with ThreadPoolExecutor(max_workers=max(1, min(workers, len(chosen) or 1))) as pool:
            for name, inv, problem in pool.map(one, chosen):
                if inv:
                    atomic_json(self.work / INVENTORY / f"{name}.json", inv, 0o600)
                    out[name] = inv
                    self.say(f"{name}: {inv.get('cpu_cores') or '?'} cores, {round((inv.get('mem_total_mb') or 0) / 1024, 1)} GB memory, {inv.get('kernel')}")
                else:
                    self.say(f"{name}: no inventory ({problem})")
                if self.progress:
                    self.progress.step(f"{name}:inventory", "ok" if inv else "failed", problem)
        return out

    def probe_nodes(self, *, workers: int = 6) -> dict[str, dict[str, Any]]:
        """A read-only look at every host right now, for the live view. Nothing is recorded; an unreachable host is a result, not an error."""
        from concurrent.futures import ThreadPoolExecutor

        state = self.state()
        targets = self.targets(state)

        def one(name: str) -> tuple[str, dict[str, Any]]:
            if name not in targets:
                return name, {"ok": False, "error": "No SSH login saved"}
            try:
                inv = collect_inventory(self.transport, targets[name])
            except SshError as exc:
                return name, {"ok": False, "error": str(exc)[:200]}
            return name, ({"ok": True, "inventory": inv} if inv else {"ok": False, "error": "The host answered without an inventory"})

        names = sorted(state["nodes"])
        with ThreadPoolExecutor(max_workers=max(1, min(workers, len(names) or 1))) as pool:
            return dict(pool.map(one, names))

    def container_log(self, name: str, container: str, lines: int = 300) -> str:
        """The tail of one container's log, read-only. The container must be one the host reported, so the name never reaches a shell unchecked."""
        import re as _re

        if not _re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,63}", container):
            raise ValidationError("That is not a container name")
        known = {c["name"] for c in (self.inventory().get(name) or {}).get("containers", [])}
        if container not in known:
            raise ValidationError("Fleet has not seen that container on this host. Refresh the hardware inventory first.")
        target = self.targets().get(name)
        if target is None:
            raise ValidationError("No SSH login saved for this host")
        result = self.transport.run(target, f"docker logs --tail {int(max(1, min(lines, 1000)))} --timestamps {container} 2>&1", timeout=30)
        return redact((result.stdout or result.stderr)[-200_000:])

    # -- checks and security ----------------------------------------------------------------------------
    def doctor(self, only: list[str] | None = None) -> list[Check]:
        state = self.state()
        targets = {n: t for n, t in self.targets(state).items() if only is None or n in only}
        roles = {n: v["role"] for n, v in state["nodes"].items()}
        mon = state["features"]["monitoring"]
        hosts = {n for n, v in state["nodes"].items() if v["role"] == "monitoring"} | ({n for n, v in state["nodes"].items() if v["role"] == "control"} if mon["mode"] == "colocated" else set())
        checks = run_checks(self.transport, targets, state["global"]["release"], roles, hosts, self.progress)
        missing = [n for n in state["nodes"] if n not in targets and (only is None or n in only)]
        extra = [Check(n, "SSH access stored", False, "run node-ssh") for n in missing]
        ingress = self.work / "ha" / "ingress.crt"
        if (state.get("ha") or {}).get("standby") and ingress.exists():
            import subprocess

            ok = subprocess.run(["openssl", "x509", "-noout", "-checkend", str(30 * 86400)], input=ingress.read_bytes(), capture_output=True, check=False).returncode == 0
            extra.append(Check("fleet", "Standby control certificate valid for 30 days", ok, "" if ok else "run `control refresh-ingress`"))
        if state["features"]["backups"]["mode"] != "disabled" and any(v["role"] == "control" for v in state["nodes"].values()):
            try:
                verified = ControlActions(self).verified_backup_count()
            except FleetError:
                verified = -1
            if verified == 0:
                extra.append(Check("fleet", "A verified backup exists", False, "the recovery point is nothing; run `backup-now`"))
        return checks + extra

    def security_status(self) -> list[dict[str, Any]]:
        from .security import classify

        return classify(self.release_manifest(), self.repo_root)


class ControlActions:
    """Backups, restores and update requests of the control plane, run on a control node through its own artisan commands."""

    def __init__(self, engine: FleetEngine) -> None:
        self.e = engine

    def _read_control(self, state: dict[str, Any], node: str | None, expression: str) -> Any:
        _, target = self._control(state, node)
        php = ('require "vendor/autoload.php"; $app=require "bootstrap/app.php"; '
               '$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); '
               f'echo json_encode({expression}, JSON_THROW_ON_ERROR);')
        command = f'cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod exec -T core php -r {shlex.quote(php)}'
        result = self.e.transport.run(target, command, check=True)
        try:
            return json.loads(result.stdout)
        except ValueError as exc:
            raise ValidationError('Cannot read control backup state from the control node.') from exc

    def _control(self, state: dict[str, Any], name: str | None) -> tuple[str, Target]:
        if name is None:
            section = state.get("ha") or {}
            name = section.get("active") or next((n for n, v in sorted(state["nodes"].items()) if v["role"] == "control"), None)
        if name is None or name not in state["nodes"] or state["nodes"][name]["role"] != "control":
            raise ValidationError("A control node is required")
        targets = self.e.targets(state)
        if name not in targets:
            raise ValidationError(f"No SSH access stored for {name}; run node-ssh first")
        return name, targets[name]

    # -- update requests ----------------------------------------------------------------------------------
    # The Admin panel only records that an update is wanted. Fleet reads that over its own SSH access, deploys a signed
    # release as it always does, and reports the outcome. The panel gets no way to reach Fleet or any host.
    def _updates(self, arguments: str) -> str:
        _, target = self._control(self.e.state(), None)
        result = self.e.transport.run(target, f"cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod exec -T core php artisan cdnf:updates {arguments}", check=True)
        lines = result.stdout.strip().splitlines()
        return lines[-1] if lines else ""

    def update_requests(self) -> list[dict[str, Any]]:
        try:
            rows = json.loads(self._updates("list"))
        except ValueError as exc:
            raise ValidationError("Cannot read the update requests from the control node.") from exc
        if not isinstance(rows, list):
            raise ValidationError("Cannot read the update requests from the control node.")
        return rows

    def report_update(self, request: str, status: str, *, release: str | None = None, manifest: str | None = None, detail: str | None = None,
                      ruleset: str | None = None, image: str | None = None, hosts: str | None = None) -> None:
        options = {"status": status, "release": release, "manifest": manifest, "detail": detail, "ruleset": ruleset, "image": image, "hosts": hosts}
        given = " ".join(f"--{name}={shlex.quote(value)}" for name, value in options.items() if value)
        self._updates(f"report {shlex.quote(request)} {given}")

    def _report_outcome(self, request: str, status: str, detail: str | None = None, *, ruleset: str | None = None, hosts: str | None = None) -> None:
        """A report that cannot be delivered never changes what happened to the fleet; the operator is told instead."""
        try:
            self.report_update(request, status, detail=detail, ruleset=ruleset, hosts=hosts)
        except FleetError as exc:
            self.e.say(f"The panel was not told that request {request} is {status}: {exc}")

    def request_component(self, request: str) -> str:
        row = next((row for row in self.update_requests() if row.get("id") == request), None)
        if row is None:
            raise ValidationError(f"There is no unfinished update request {request}")
        return str(row.get("component"))

    def _ruleset_of(self, image: str) -> str | None:
        """The rule engine and rule set commits an edge image was built from, read on a host that has pulled it."""
        state = self.e.state()
        name = next((n for n, node in state["nodes"].items() if node["role"] in {"edge", "dns-edge"}), None)
        if name is None:
            return None
        try:
            result = self.e.transport.run(self.e.targets(state)[name], f"docker run --rm --network none --entrypoint cat {shlex.quote(image)} /etc/cdnfoundry/ruleset-versions.json")
            versions = json.loads(result.stdout)
        except (SshError, ValueError, KeyError):
            return None
        return json.dumps({key: versions[key] for key in ("crs", "modsecurity")}) if result.ok and {"crs", "modsecurity"} <= set(versions) else None

    @staticmethod
    def host_results(plan: actions.Plan, outcome: actions.Outcome) -> str:
        """What each host the update touches ended on, as reported by its own health gate."""
        hosts = {}
        for node in dict.fromkeys(step.node for step in plan.steps):
            if node in outcome.rolled_back:
                hosts[node] = "rolled_back"
            elif (outcome.failed or "").split(":", 1)[0] == node:
                hosts[node] = "failed"
            else:
                hosts[node] = "updated" if f"{node}:gate" in outcome.done else "unchanged"
        return json.dumps(hosts)

    def upgrade_for_request(self, request: str, document: dict[str, Any], *, key_pem: str | None = None, canary: str | None = None,
                            archives: list[Path] | None = None) -> actions.Outcome:
        from . import release as rel

        held = self.e.held_canary()
        plan, manifest, _diff = self.e.upgrade_plan(document, key_pem=key_pem, canary=canary, archives=archives)
        # Reported before anything changes, so an unknown or already finished request stops the upgrade here. A promoted canary is already deploying.
        if not held:
            image = manifest.get("env_images", {}).get(rel.COMPONENT_IMAGES.get(manifest.get("component", ""), ""))
            self.report_update(request, "deploying", release=manifest["release"], manifest=hashlib.sha256(mf.canonical(manifest)).hexdigest(), image=image)
        if not plan.steps:
            self._report_outcome(request, "succeeded", "Every host already runs this release")
            return actions.Outcome(True, [])
        try:
            outcome = self.e.upgrade(document, key_pem=key_pem, canary=canary, archives=archives)
        except BaseException:
            self._report_outcome(request, "failed", "Fleet stopped before the upgrade finished; see its log")
            raise
        hosts = self.host_results(plan, outcome)
        if outcome.held:
            self._report_outcome(request, "deploying", f"Canary on {canary}; waiting for the operator to promote it", hosts=hosts)
            return outcome
        image = manifest.get("env_images", {}).get("CDNF_EDGE_RUNTIME_IMAGE")
        ruleset = self._ruleset_of(image) if outcome.ok and image else None
        self._report_outcome(request, "succeeded" if outcome.ok else "failed", None if outcome.ok else f"{outcome.failed or 'The upgrade'} failed; see the Fleet log",
                             ruleset=ruleset, hosts=hosts)
        return outcome

    def rollback_for_request(self, request: str, *, canary: bool = False) -> list[str]:
        rolled = self.e.abandon_canary() if canary else self.e.rollback(None)
        self._report_outcome(request, "rolled_back", hosts=json.dumps({node: "rolled_back" for node in rolled}))
        return rolled

    def report_upstream(self, releases: list[dict[str, Any]]) -> None:
        self._updates(f"available --data={shlex.quote(json.dumps(releases))}")

    def backup_now(self) -> str:
        state = self.e.state()
        if state["features"]["backups"]["mode"] == "disabled":
            raise ValidationError("Backups are disabled; run configure-backups first")
        name, target = self._control(state, None)
        r = self.e.transport.run(target, f"cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod exec -T core php artisan cdnf:backups:create --wait", check=True)
        try:
            receipt = json.loads(r.stdout.strip().splitlines()[-1])
        except (ValueError, IndexError) as exc:
            raise ValidationError('The backup command returned no readable receipt. Refresh backup history before retrying.') from exc
        if not isinstance(receipt, dict) or receipt.get('status') != 'succeeded' or not receipt.get('snapshot_id') or not receipt.get('verified_at'):
            raise ValidationError('The backup did not return a verified snapshot. Refresh backup history and check the control node.')
        return json.dumps(receipt)

    def backups(self) -> list[dict[str, Any]]:
        """Read the latest 25 durable receipts, including backups started outside Fleet."""
        expression = ('Illuminate\\Support\\Facades\\DB::table("backups")'
               '->orderByDesc("created_at")->orderByDesc("id")->limit(25)'
               '->get(["id","status","snapshot_id","size_bytes","created_at","verified_at"])')
        try:
            rows = self._read_control(self.e.state(), None, expression)
        except ValidationError as exc:
            raise ValidationError('Cannot read backup history from the control node.') from exc
        if not isinstance(rows, list) or len(rows) > 25 or any(not isinstance(row, dict) or 'status' not in row for row in rows):
            raise ValidationError('The control node returned an invalid backup history.')
        return rows

    def verified_backup_count(self) -> int:
        """How many backups the control database records as succeeded and verified against the repository."""
        state = self.e.state()
        try:
            return int(self._read_control(state, None, 'Illuminate\\Support\\Facades\\DB::table("backups")->where("status", "succeeded")->whereNotNull("verified_at")->count()'))
        except (ValueError, TypeError, ValidationError, SshError):
            return -1

    def ensure_recovery_point(self, log: Callable[[str], None] | None = None) -> bool:
        """Take the first backup and confirm it is recorded as verified. A fleet whose only recovery point is "nothing" is not ready.

        Returns False when backups are disabled by choice, which the caller reports as a warning rather than success. Raises when
        a backup was expected and did not verify.
        """
        say = log or self.e.say
        if self.e.state()["features"]["backups"]["mode"] == "disabled":
            return False
        if self.verified_backup_count() > 0:
            return True
        say("No verified backup exists yet; taking the first one before reporting the install ready")
        self.backup_now()
        if self.verified_backup_count() < 1:
            raise ValidationError("The first backup finished but is not recorded as verified. The install is not ready: fix the backup repository, then run `backup-now`")
        return True

    def restore_plan(self, node: str, snapshot: str, overwrite_live: bool) -> dict[str, Any]:
        state = self.e.state()
        name, target = self._control(state, node)
        count = int(self._read_control(state, name, 'Illuminate\\Support\\Facades\\Schema::hasTable("users") ? Illuminate\\Support\\Facades\\DB::table("users")->count() : 0'))
        if count < 0:
            raise ValidationError(f"Could not read the state of {name}; is the control node running?")
        if count > 0 and not overwrite_live:
            raise ValidationError(f"{name} holds {count} user(s). Restore into a fresh control node, or pass --overwrite-live with the preflight --operation.")
        return {"node": name, "snapshot": snapshot, "replaces": f"{count} user(s) and all control data on {name}" if count else f"nothing: {name} is empty", "confirm": f"RESTORE {snapshot}"}

    def restore(self, node: str, snapshot: str, confirm: str | None, *, overwrite_live: bool = False, operation: str | None = None) -> str:
        plan = self.restore_plan(node, snapshot, overwrite_live)
        if confirm != plan["confirm"]:
            raise ValidationError(f"Type exactly: {plan['confirm']}")
        if overwrite_live and not operation:
            raise ValidationError("Overwriting a live control node needs the preflight operation UUID (--operation)")
        state = self.e.state()
        _, target = self._control(state, node)
        arg = operation if (overwrite_live and operation) else f"--snapshot={snapshot}"
        r = self.e.transport.run(
            target, f"cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod run --rm --no-deps -e BACKUP_RESTORE_ALLOWED=true core php artisan cdnf:backups:restore {arg}", check=True,
        )
        return r.stdout.strip()[-300:]


MOVE_CONFIRMATION = "MOVE CONTROL DATABASE"
# Writers that stop while the data moves. DNS and HTTP traffic never pass through them, so serving continues from the last published state.
MOVE_WRITERS = ("web", "horizon", "scheduler", "notifier", "edge-control")
# Tables whose rows the backup and the restore themselves change, which a before-and-after comparison must leave out.
MOVE_VOLATILE_TABLES = ("cache", "cache_locks", "jobs", "failed_jobs", "job_batches", "sessions", "audit_logs", "backups", "operations")


class ControlDatabaseMove:
    """Move the control database from the control node's embedded PostgreSQL to a server the operator runs.

    The data travels through a verified backup and the control plane's own restore. The embedded volume is never touched, so a failed move
    returns to it. Writers stop while the data moves; DNS and HTTP traffic do not pass through them.
    """

    def __init__(self, engine: FleetEngine) -> None:
        self.e = engine
        self.control = ControlActions(engine)

    def plan(self, config: dict[str, Any]) -> dict[str, Any]:
        state = self.e.state()
        entry = databases.normalize("control", {**config, "mode": "remote"})
        if databases.settings(state, "control")["mode"] != "embedded":
            raise ValidationError("The control database is already remote. Move between servers with a backup and `restore`, or set it back with configure-database")
        if state["features"]["backups"]["mode"] == "disabled":
            raise ValidationError("The move goes through a verified backup; run configure-backups first")
        name, _ = self.control._control(state, None)
        path = self.e.store.secret_path("control-db-password")
        if not path.exists():
            raise ValidationError("Store the remote database password first: set-secret --secret control-db-password --from-file <file>")
        return {"node": name, "target": entry, "confirm": MOVE_CONFIRMATION,
                "steps": ["check the remote database from the control node", "stop the writers", "take a verified backup", "switch the control node to the remote database",
                          "restore the backup into it", "compare the rows", "start the writers"]}

    def _compose(self, command: str) -> str:
        return f"cd {actions.REMOTE_ROOT} && {actions.COMPOSE} {command}"

    def probe(self, target: Target, entry: dict[str, Any], password: str, ca_text: str | None) -> int:
        """Connect from the control node exactly as the application will, and count the tables. Secrets travel on standard input only."""
        quote = shlex.quote
        lines = ["set -eu", "CA=$(mktemp)"]
        if ca_text:
            lines += ["cat > \"$CA\" <<'CDNF_CA_END'", ca_text.strip(), "CDNF_CA_END"]
        trust = '"$CA"' if ca_text else "system"
        lines += [f"export PGPASSWORD={quote(password)} PGHOST={quote(entry['host'])} PGPORT={entry['port']} PGDATABASE={quote(entry['database'])} "
                  f"PGUSER={quote(entry['username'])} PGSSLMODE={entry['sslmode']} PGSSLROOTCERT={trust}",
                  "psql -Atc \"select 'tables=' || count(*) from information_schema.tables where table_schema='public'\""]
        script = "\n".join(lines) + "\n"
        result = self.e.transport.run(target, self._compose("run --rm --no-deps -T --entrypoint sh core -s"), stdin=script.encode(), timeout=180)
        if not result.ok:
            detail = (result.stderr or result.stdout or "no output").strip().splitlines()[-1][:240]
            raise ValidationError(f"The control node cannot use the remote database: {detail}")
        for line in result.stdout.splitlines():
            if line.startswith("tables="):
                return int(line.split("=", 1)[1])
        raise ValidationError("The remote database check returned no table count")

    def counts(self, state: dict[str, Any], node: str) -> dict[str, int]:
        skipped = ",".join(f'"{t}"' for t in MOVE_VOLATILE_TABLES)
        expression = ('collect(Illuminate\\Support\\Facades\\DB::select("select table_name from information_schema.tables where table_schema = \'public\' and table_type = \'BASE TABLE\'"))'
                      f'->pluck("table_name")->reject(fn ($t) => in_array($t, [{skipped}], true))'
                      '->mapWithKeys(fn ($t) => [$t => Illuminate\\Support\\Facades\\DB::table($t)->count()])->all()')
        rows = self.control._read_control(state, node, expression)
        if not isinstance(rows, dict) or not rows:
            raise ValidationError("The control node returned no table counts")
        return {str(k): int(v) for k, v in rows.items()}

    def move(self, config: dict[str, Any], confirm: str | None, *, log: Callable[[str], None] | None = None) -> dict[str, Any]:
        say = log or self.e.say
        plan = self.plan(config)
        if confirm != plan["confirm"]:
            raise ValidationError(f"Type exactly: {plan['confirm']}")
        state = self.e.state()
        name, target = self.control._control(state, None)
        password = self.e.store.read_secret("control-db-password")
        ca_file = config.get("ca_file")
        stored = databases.ca_path(self.e.store.state_dir, "control")
        ca_text = Path(str(ca_file)).read_text(encoding="utf-8") if ca_file else (stored.read_text(encoding="utf-8") if stored.exists() and not config.get("clear_ca") else None)
        say("Checking the remote database from the control node")
        tables = self.probe(target, plan["target"], password, ca_text)
        if tables:
            raise ValidationError(f"The remote database already holds {tables} table(s). Give the move an empty database")
        previous = state["features"].get("databases", {}).get("control")
        stopped = False
        switched = False

        def writers(verb: str) -> None:
            names = " ".join(MOVE_WRITERS)
            self.e.transport.run(target, self._compose(f"{verb} {'--no-deps ' if verb == 'up -d' else ''}{names}"), check=True, timeout=600)

        def revert(reason: str) -> None:
            say(f"Returning to the embedded database: {reason}")
            if switched:
                restored = {"target": "control", "mode": "embedded"} if previous is None else {**previous, "target": "control"}
                self.e.store.configure_feature(self.e.state(), "databases", restored)
                self.e.apply_config(log=say)
            if stopped:
                writers("up -d")

        try:
            say("Stopping the writers")
            writers("stop")
            stopped = True
            before = self.counts(state, name)
            say("Taking a verified backup")
            receipt = json.loads(self.control.backup_now())
            snapshot = receipt["snapshot_id"]
            say("Switching the control node to the remote database")
            self.e.store.configure_feature(self.e.state(), "databases", {**config, "target": "control", "mode": "remote"})
            switched = True
            outcome = self.e.apply_config(log=say)
            if not outcome.ok:
                raise ValidationError(f"The control node did not activate on the remote database: {outcome.detail or outcome.failed}")
            say("Restoring the backup into the remote database")
            self.control.restore(name, snapshot, f"RESTORE {snapshot}")
            after = self.counts(self.e.state(), name)
            differing = {t: (before[t], after.get(t)) for t in before if before[t] != after.get(t)}
            if differing:
                raise ValidationError(f"The remote database holds different rows after the restore: {differing}")
            writers("up -d")
            stopped = False
        except Exception as exc:
            revert(str(exc))
            raise ValidationError(f"The move stopped and the control node is back on the embedded database. The embedded volume was not changed. Cause: {exc}") from exc
        return {"status": "moved", "node": name, "snapshot_id": snapshot, "tables_compared": len(before),
                "next": "The embedded control-db volume is still on the host and is no longer used. Keep it until you trust the remote server, then remove it by hand."}


class StandbySetup:
    """Everything Fleet already knows about a fleet, used to add the standby control node from a host address alone."""

    def __init__(self, engine: FleetEngine) -> None:
        self.e = engine

    def _run(self, target: Target, command: str) -> str:
        return self.e.transport.run(target, command, check=True).stdout

    def private_address(self, target: Target) -> str:
        """The node's one private (VPN or LAN) address. Replication must not cross the public internet, so Fleet will not guess."""
        from . import ha

        found: list[str] = []
        for line in self._run(target, "ip -o -4 addr show scope global").splitlines():
            parts = line.split()
            if len(parts) >= 4:
                address = parts[3].split("/")[0]
                try:
                    found.append(ha.validate_replication_address(address))
                except ValidationError:
                    continue
        found = sorted(set(found))
        if len(found) != 1:
            raise ValidationError(
                f"{target.name} has {'no private address' if not found else 'several private addresses: ' + ', '.join(found)}. "
                "Put both control nodes on a private network or VPN, or pass the address explicitly."
            )
        return found[0]

    def ingress_certificate(self, state: dict[str, Any], active: Target) -> tuple[str, str]:
        """The certificate Caddy on the active node already holds for the control hostname, so nobody supplies one."""
        host = f"control.{state['global']['operator_domain']}"
        own = mg.tls_dir(self.e.work)
        if (own / "control.crt").exists() and (own / "control.key").exists():
            # An operator or Fleet-local certificate is what the active node serves, so the standby serves the same one.
            return (own / "control.crt").read_text(encoding="utf-8"), (own / "control.key").read_text(encoding="utf-8")
        base = f"cd {actions.REMOTE_ROOT} && docker compose --env-file .env.prod exec -T caddy"
        path = self._run(active, f"{base} find /data/caddy/certificates -type f -name {shlex.quote(host + '.crt')}").strip().splitlines()
        if not path:
            raise ValidationError(f"The active node's Caddy holds no certificate for {host} yet. Wait for it to be issued, then try again.")
        crt = path[0].strip()
        key = crt[:-4] + ".key"
        return self._run(active, f"{base} cat {shlex.quote(crt)}"), self._run(active, f"{base} cat {shlex.quote(key)}")

    def next_name(self, state: dict[str, Any]) -> str:
        n = 2
        while f"control-{n}" in state["nodes"]:
            n += 1
        return f"control-{n}"

    def add(self, host: str, *, name: str | None = None, ssh_port: int = 22, ssh_user: str = "root", replication_address: str | None = None,
            active_replication_address: str | None = None, certificate: Path | None = None, key: Path | None = None, **options: Any) -> dict[str, Any]:
        from .control_cli import Control

        e = self.e
        state = e.state()
        controls = [n for n, v in sorted(state["nodes"].items()) if v["role"] == "control"]
        if len(controls) != 1:
            raise ValidationError("add-standby needs exactly one existing control node")
        active_name = controls[0]
        targets = e.targets(state)
        if active_name not in targets:
            raise ValidationError(f"No SSH access stored for {active_name}; run node-ssh first")
        name = name or self.next_name(state)
        target = Target(name, host, ssh_port, ssh_user)
        e.public_key()
        save_target(e.work, target)
        e.transport.pin_host_key(target)
        e.say(f"{name}: installing prerequisites")
        e.transport.run(target, 'sh -s', stdin=actions.PREREQUISITES, check=True, timeout=actions.LONG_STEP_SECONDS)
        e.say("reading the private replication addresses and the control certificate from the nodes")
        standby_address = replication_address or self.private_address(target)
        active_address = active_replication_address or self.private_address(targets[active_name])
        if certificate and key:
            cert_text, key_text = certificate.read_text(encoding="utf-8"), key.read_text(encoding="utf-8")
        else:
            cert_text, key_text = self.ingress_certificate(state, targets[active_name])
        stage = e.work / "ha-incoming"
        stage.mkdir(mode=0o700, exist_ok=True)
        (stage / "ingress.crt").write_text(cert_text, encoding="utf-8")
        (stage / "ingress.key").write_text(key_text, encoding="utf-8")
        (stage / "ingress.key").chmod(0o600)
        manifest = e.release_manifest()
        if manifest:  # a node that may be promoted must run the same digest-pinned images as the active node
            options["extra_env"] = {**manifest["env_images"], **(options.get("extra_env") or {})}
        reachable = {**e.targets(e.state()), name: target}  # the standby is not in the plan yet, but Fleet must already reach it
        runner = VaultRunner(e.transport, reachable)
        control = Control(e.store, e.repo_root, e.output_dir, runner, say=e.say)
        try:
            result = control.add_standby(host, name=name, replication_address=standby_address, active_replication_address=active_address,
                                         certificate=stage / "ingress.crt", key=stage / "ingress.key", public_ipv4=host, **options)
        finally:
            (stage / "ingress.key").unlink(missing_ok=True)
        e.events.append({"kind": "add-standby", "node": name})
        return result

    def refresh(self) -> dict[str, Any]:
        """Re-read the control certificate from the active node (it renews there) and redeploy it to the standby."""
        e = self.e
        state = e.state()
        section = state.get("ha") or {}
        if not section.get("standby"):
            raise ValidationError("This fleet has no standby control node")
        active = e.targets(state)[section["active"]]
        cert_text, key_text = self.ingress_certificate(state, active)
        from .control_cli import Control

        stage = e.work / "ha-incoming"
        stage.mkdir(mode=0o700, exist_ok=True)
        (stage / "ingress.crt").write_text(cert_text, encoding="utf-8")
        (stage / "ingress.key").write_text(key_text, encoding="utf-8")
        (stage / "ingress.key").chmod(0o600)
        try:
            Control._validate_ingress_certificate(state, stage / "ingress.crt", stage / "ingress.key")
            ha_dir = e.work / "ha"
            (ha_dir / "ingress.crt").write_text(cert_text, encoding="utf-8")
            (ha_dir / "ingress.key").write_text(key_text, encoding="utf-8")
            (ha_dir / "ingress.key").chmod(0o600)
        finally:
            (stage / "ingress.key").unlink(missing_ok=True)
        outcome = e.apply_config()
        return {"ok": outcome.ok, "detail": outcome.detail}


def ha_action(engine: FleetEngine, action: str, **options: Any) -> dict[str, Any]:
    """The Phase 6 control commands, run with each node's stored key and pinned host key."""
    import argparse

    from . import control_cli

    if action == "add-standby":
        keep = {k: options[k] for k in ("name", "ssh_port", "ssh_user", "replication_address", "active_replication_address") if options.get(k) is not None}
        for k in ("certificate", "key"):
            if options.get(f"ingress_{k if k == 'key' else 'certificate'}"):
                keep[k] = Path(options["ingress_certificate" if k == "certificate" else "ingress_key"])
        extra = {k: options[k] for k in ("public_ipv6", "region", "bind_ipv4", "bind_ipv6", "edge_wait") if options.get(k) is not None}
        return StandbySetup(engine).add(options["host"], **keep, **extra)
    if action == "refresh-ingress":
        return StandbySetup(engine).refresh()
    state = engine.state()
    runner = VaultRunner(engine.transport, engine.targets(state))
    defaults = dict(
        control_action=action, repo_root=str(engine.repo_root), ssh_user="root", deploy_dir=actions.REMOTE_ROOT, ssh_command="ssh",
        edge_timeout=300, extra_env=[], control_address_family="ipv4", bind_ipv4="0.0.0.0", bind_ipv6=None, public_ipv6=None, region="global",
        old_active_is_powered_off=False, replication_address=None, active_replication_address=None, name="control-2",
    )
    args = argparse.Namespace(**{**defaults, **options})
    return control_cli.execute(args, engine.store, engine.output_dir, runner=runner, say=engine.say)
