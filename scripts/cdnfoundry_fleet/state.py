from __future__ import annotations

import copy
import ipaddress
import os
import shutil
from contextlib import contextmanager
from pathlib import Path
from typing import Any, Iterator

from . import databases, ha
from .common import (
    StateError,
    ValidationError,
    atomic_json,
    atomic_write,
    ensure_mode,
    load_json,
    laravel_app_key,
    random_secret,
    utc_now,
    validate_env_mapping,
    validate_gateway_address_map,
    validate_hostname,
    validate_ip,
    validate_laravel_app_key,
    validate_node_name,
    validate_region,
    validate_release,
    validate_bool,
)

SCHEMA_VERSION = 1
ROLES = {"control", "edge", "dns", "dns-edge", "monitoring", "usage"}
MONITORING_MODES = {"disabled", "colocated", "dedicated"}
LOG_MODES = {"disabled", "centralized"}
BACKUP_MODES = {"disabled", "control", "all-stateful"}
ORIGIN_PROBE_MODES = {"disabled", "enabled"}
UPLOAD_SCANNER_MODES = {"disabled", "enabled"}
NULLABLE_NODE_ADDRESSES = {"public_ipv6", "bind_ipv6", "monitor_ipv4", "monitor_ipv6", "log_ipv4", "log_ipv6"}

GLOBAL_SECRET_NAMES = {
    "app-key",
    "artifact-signing-key",
    "control-db-password",
    "valkey-password",
    "grafana-admin-password",
    "grafana-clickhouse-password",
    "grafana-postgres-password",
    "clickhouse-password",
    "clickhouse-ingest-password",
    "clickhouse-reader-password",
    "clickhouse-zones-password",
    "metrics-token",
    "edge-proxy-secret",
    "telemetry-token",
    "backup-password",
    "backup-access-key",
    "backup-secret-key",
    "log-auth-token",
}

# Created only when a standby control node is added; a single-node fleet does not hold them.
# `usage-db-password` is the password of a remote usage database the operator supplies.
OPTIONAL_GLOBAL_SECRET_NAMES = {"control-replication-password", "usage-db-password"}

NODE_SECRET_NAMES = {
    "pdns-db-password",
    "usage-db-password",
    "pdns-api-key",
    "edge-status-token",
    "edge-bootstrap-token",
}


MANAGEMENT_NETWORK_LIMIT = 64


def validate_management_networks(value: Any) -> list[str]:
    """CIDRs allowed to reach the administrator panel, the administrator API, Horizon, and Grafana. Empty means no restriction."""
    items = value.replace(",", " ").split() if isinstance(value, str) else list(value or [])
    networks: list[str] = []
    for item in items:
        try:
            network = ipaddress.ip_network(str(item).strip(), strict=False)
        except ValueError as exc:
            raise ValidationError(f"global.management_networks has an invalid network: {item}") from exc
        if network.prefixlen == 0:
            raise ValidationError("global.management_networks must not contain 0.0.0.0/0 or ::/0; leave the list empty to remove the restriction")
        if str(network) not in networks:
            networks.append(str(network))
    if len(networks) > MANAGEMENT_NETWORK_LIMIT:
        raise ValidationError(f"global.management_networks accepts at most {MANAGEMENT_NETWORK_LIMIT} networks")
    return networks


if os.name == "nt":
    import msvcrt

    def _lock(fd: int, exclusive: bool) -> None:
        msvcrt.locking(fd, msvcrt.LK_NBLCK, 1)

    def _unlock(fd: int) -> None:
        try:
            os.lseek(fd, 0, os.SEEK_SET)
            msvcrt.locking(fd, msvcrt.LK_UNLCK, 1)
        except OSError:
            pass
else:
    import fcntl

    def _lock(fd: int, exclusive: bool) -> None:
        fcntl.flock(fd, (fcntl.LOCK_EX if exclusive else fcntl.LOCK_SH) | fcntl.LOCK_NB)

    def _unlock(fd: int) -> None:
        fcntl.flock(fd, fcntl.LOCK_UN)


class FleetState:
    def __init__(self, state_dir: Path, *, dry_run: bool = False) -> None:
        self.state_dir = state_dir.resolve()
        self.state_file = self.state_dir / "fleet.json"
        self.secrets_dir = self.state_dir / "secrets"
        self.pki_dir = self.state_dir / "pki"
        self.lock_file = self.state_dir / ".fleet.lock"
        self.backup_dir = self.state_dir / "history"
        self.dry_run = dry_run

    @contextmanager
    def locked(self, *, exclusive: bool = True) -> Iterator[None]:
        if self.dry_run:
            yield
            return
        self.state_dir.mkdir(parents=True, exist_ok=True, mode=0o700)
        try:
            self.state_dir.chmod(0o700)
        except PermissionError:
            pass
        fd = os.open(self.lock_file, os.O_CREAT | os.O_RDWR, 0o600)
        try:
            try:
                _lock(fd, exclusive)
            except OSError as exc:
                raise StateError("Another fleet generator process is already running") from exc
            yield
        finally:
            _unlock(fd)
            os.close(fd)

    def exists(self) -> bool:
        return self.state_file.exists()

    def load(self) -> dict[str, Any]:
        state = load_json(self.state_file)
        self.validate(state, require_secrets=False)
        return state

    def init(self, config: dict[str, Any]) -> dict[str, Any]:
        if self.exists():
            raise StateError(f"Fleet state already exists at {self.state_file}")
        global_cfg = config.get("global", config)
        now = utc_now()
        state: dict[str, Any] = {
            "schema_version": SCHEMA_VERSION,
            "global": {
                "operator_domain": validate_hostname(global_cfg["operator_domain"]),
                "platform_domain": validate_hostname(global_cfg["platform_domain"]),
                "release": validate_release(global_cfg["release"]),
                "acme_email": str(global_cfg.get("acme_email", "")),
                "management_networks": validate_management_networks(global_cfg.get("management_networks", [])),
                "ipv6": validate_bool(global_cfg.get("ipv6", False), "global.ipv6"),
            },
            "features": {
                "monitoring": {"mode": "disabled", "host": None},
                "logs": {"mode": "disabled", "host": None},
                "backups": {"mode": "disabled", "repository": None, "region": None},
                "origin_probe": {"mode": "disabled"},
                "upload_scanner": {"mode": "disabled"},
            },
            "nodes": {},
            "metadata": {
                "created_at": now,
                "updated_at": now,
                "last_successful_validation": None,
                "last_successful_render": None,
                "generation": 1,
            },
        }
        self.validate(state, require_secrets=False)
        if not self.dry_run:
            self._prepare_dirs()
            self._ensure_global_secrets()
            self._ensure_fleet_ssh_key()
            self._write(state, backup=False)
        return state

    def _ensure_fleet_ssh_key(self) -> None:
        """The single SSH key pair Fleet uses to reach every node, created with the fleet."""
        from .ssh import SshTransport

        SshTransport(self.state_dir).ensure_fleet_key()

    def _prepare_dirs(self) -> None:
        for directory in (self.state_dir, self.secrets_dir, self.pki_dir, self.backup_dir):
            directory.mkdir(parents=True, exist_ok=True, mode=0o700)
            ensure_mode(directory, 0o700)

    def _write(self, state: dict[str, Any], *, backup: bool = True) -> None:
        self.validate(state, require_secrets=not self.dry_run)
        if self.dry_run:
            return
        self._prepare_dirs()
        if backup and self.state_file.exists():
            import time
            stamp = str(time.time_ns())
            target = self.backup_dir / f"fleet-{stamp}.json"
            shutil.copy2(self.state_file, target)
            target.chmod(0o600)
        state["metadata"]["updated_at"] = utc_now()
        state["metadata"]["generation"] = int(state["metadata"].get("generation", 0)) + 1
        atomic_json(self.state_file, state, 0o600)
        self._prune_history(20)

    def _prune_history(self, keep: int) -> None:
        entries = sorted(self.backup_dir.glob("fleet-*.json"), reverse=True)
        for path in entries[keep:]:
            path.unlink(missing_ok=True)

    def transaction(self) -> "StateTransaction":
        return StateTransaction(self)

    def validate(self, state: dict[str, Any], *, require_secrets: bool = True) -> None:
        if state.get("schema_version") != SCHEMA_VERSION:
            raise ValidationError(f"Unsupported fleet schema version: {state.get('schema_version')!r}")
        global_cfg = state.get("global", {})
        validate_hostname(global_cfg.get("operator_domain", ""))
        validate_hostname(global_cfg.get("platform_domain", ""))
        validate_release(global_cfg.get("release", ""))
        validate_bool(global_cfg.get("ipv6", False), "global.ipv6")
        features = state.get("features", {})
        monitoring = features.get("monitoring", {})
        logs = features.get("logs", {})
        backups = features.get("backups", {})
        if monitoring.get("mode") not in MONITORING_MODES:
            raise ValidationError("Invalid monitoring mode")
        if logs.get("mode") not in LOG_MODES:
            raise ValidationError("Invalid logs mode")
        if backups.get("mode") not in BACKUP_MODES:
            raise ValidationError("Invalid backup mode")
        # A state written before the origin probe worker existed has no entry: that is disabled.
        if features.get("origin_probe", {"mode": "disabled"}).get("mode") not in ORIGIN_PROBE_MODES:
            raise ValidationError("Invalid origin probe mode")
        if features.get("upload_scanner", {"mode": "disabled"}).get("mode") not in UPLOAD_SCANNER_MODES:
            raise ValidationError("Invalid upload scanner mode")

        names: set[str] = set()
        hostnames: set[str] = set()
        ips: set[str] = set()
        monitoring_targets: set[str] = set()
        for key, node in state.get("nodes", {}).items():
            validate_bool(node.get("enabled", True), "node.enabled")
            validate_bool(node.get("draining", False), "node.draining")
            name = validate_node_name(key)
            if node.get("name") != name:
                raise ValidationError(f"Node key/name mismatch for {key}")
            if name in names:
                raise ValidationError(f"Duplicate node name: {name}")
            names.add(name)
            if node.get("role") not in ROLES:
                raise ValidationError(f"Invalid role for {name}: {node.get('role')}")
            validate_region(node.get("region", ""))
            validate_region(node.get("location", ""), "location")
            hostname = validate_hostname(node.get("hostname", ""))
            if hostname in hostnames:
                raise ValidationError(f"Duplicate hostname: {hostname}")
            hostnames.add(hostname)
            for field in ("public_ipv4", "public_ipv6", "bind_ipv4", "bind_ipv6", "monitor_ipv4", "monitor_ipv6", "log_ipv4", "log_ipv6"):
                value = validate_ip(node.get(field), required=field in {"public_ipv4", "bind_ipv4"}, family=int(field[-1]))
                if value and field in {"public_ipv4", "public_ipv6", "monitor_ipv4", "monitor_ipv6", "log_ipv4", "log_ipv6"}:
                    if value in ips:
                        raise ValidationError(f"Duplicate fleet IP address: {value}")
                    ips.add(value)
            target = node.get("monitor_ipv4") or node.get("public_ipv4")
            if target in monitoring_targets:
                raise ValidationError(f"Duplicate monitoring target: {target}")
            monitoring_targets.add(target)
            validate_env_mapping(node.get("extra_env", {}))
            if node.get("release"):
                validate_release(node["release"])

            if require_secrets:
                self._validate_node_secrets(node)

        ha.validate(state)
        databases.validate(state)
        if sum(1 for node in state.get("nodes", {}).values() if node.get("role") == "usage") > 1:
            raise ValidationError("At most one usage-role node is supported")
        if monitoring.get("mode") == "dedicated":
            host = monitoring.get("host")
            if host not in names or state["nodes"][host]["role"] != "monitoring":
                raise ValidationError("Dedicated monitoring requires an existing monitoring-role node")
        if logs.get("mode") == "centralized" and logs.get("host") not in names:
            raise ValidationError("Centralized logs require an existing log host")
        if require_secrets:
            for secret in GLOBAL_SECRET_NAMES:
                path = self.secret_path(secret)
                if not path.exists():
                    raise ValidationError(f"Missing global secret: {secret}")
                ensure_mode(path, 0o600)
            validate_laravel_app_key(self.read_secret("app-key"))
            if ha.enabled(state) and not self.secret_path("control-replication-password").exists():
                raise ValidationError("Missing global secret: control-replication-password")

    def _validate_node_secrets(self, node: dict[str, Any]) -> None:
        required: set[str] = set()
        if node["role"] in {"dns", "dns-edge"}:
            required |= {"pdns-api-key"}
        if node["role"] == "control":
            required |= {"pdns-db-password", "pdns-api-key"}
        if node["role"] in {"edge", "dns-edge"}:
            required |= {"edge-status-token"}
        if node["role"] == "usage":
            required |= {"usage-db-password"}
        for secret in required:
            path = self.secret_path(secret, node=node["name"])
            if not path.exists():
                raise ValidationError(f"Missing {secret} for node {node['name']}")
            ensure_mode(path, 0o600)

    def load_feature_mode(self, feature: str) -> str:
        try:
            return load_json(self.state_file)["features"][feature]["mode"]
        except Exception:
            return "disabled"

    def add_node(self, state: dict[str, Any], node: dict[str, Any], *, top_level: dict[str, Any] | None = None) -> dict[str, Any]:
        """`top_level` sets other state sections in the same validated write, such as the `ha` section a standby needs."""
        name = validate_node_name(node["name"])
        if name in state["nodes"]:
            raise ValidationError(f"Node already exists: {name}")
        clean = self._normalize_node(state, node)
        candidate = copy.deepcopy(state)
        candidate.update(copy.deepcopy(top_level or {}))
        candidate["nodes"][name] = clean
        self.validate(candidate, require_secrets=False)
        if not self.dry_run:
            self._ensure_node_secrets(clean)
        self._write(candidate)
        return candidate

    def update_node(self, state: dict[str, Any], name: str, changes: dict[str, Any]) -> dict[str, Any]:
        validate_node_name(name)
        if name not in state["nodes"]:
            raise ValidationError(f"Unknown node: {name}")
        merged = copy.deepcopy(state["nodes"][name])
        merged.update({k: v for k, v in changes.items() if v is not None or k in NULLABLE_NODE_ADDRESSES})
        merged["name"] = name
        clean = self._normalize_node(state, merged)
        candidate = copy.deepcopy(state)
        candidate["nodes"][name] = clean
        self.validate(candidate, require_secrets=False)
        if not self.dry_run:
            self._ensure_node_secrets(clean)
        self._write(candidate)
        return candidate

    def remove_node(self, state: dict[str, Any], name: str) -> dict[str, Any]:
        validate_node_name(name)
        if name not in state["nodes"]:
            raise ValidationError(f"Unknown node: {name}")
        candidate = copy.deepcopy(state)
        candidate["nodes"].pop(name)
        for feature in ("monitoring", "logs"):
            if candidate["features"][feature].get("host") == name:
                raise ValidationError(f"Node {name} is configured as the {feature} host")
        self.validate(candidate, require_secrets=False)
        self._write(candidate)
        return candidate

    def _normalize_node(self, state: dict[str, Any], node: dict[str, Any]) -> dict[str, Any]:
        role = node.get("role")
        if role not in ROLES:
            raise ValidationError(f"Invalid role: {role!r}")
        name = validate_node_name(node["name"])
        operator_domain = state["global"]["operator_domain"]
        hostname = node.get("hostname") or f"{name}.{operator_domain}"
        extra_env = validate_env_mapping(node.get("extra_env", {}))
        if "EDGE_GATEWAY_ADDRESS_MAP" in extra_env:
            validate_gateway_address_map(extra_env["EDGE_GATEWAY_ADDRESS_MAP"])
        if "EDGE_HOST_GATEWAY_IPV4" in extra_env:
            try:
                gateway = ipaddress.IPv4Address(extra_env["EDGE_HOST_GATEWAY_IPV4"])
            except ipaddress.AddressValueError as exc:
                raise ValidationError("EDGE_HOST_GATEWAY_IPV4 must be a private IPv4 address") from exc
            if (role not in {"edge", "dns-edge"} or not gateway.is_private or gateway.is_loopback
                    or gateway.is_link_local or gateway.is_unspecified or gateway.is_multicast or gateway.is_reserved):
                raise ValidationError("EDGE_HOST_GATEWAY_IPV4 requires a private edge-host IPv4 address")
        return {
            "name": name,
            "role": role,
            "region": validate_region(node.get("region", "global")),
            "location": validate_region(node.get("location", node.get("region", "global")), "location"),
            "hostname": validate_hostname(hostname),
            "public_ipv4": validate_ip(node.get("public_ipv4"), required=True),
            "public_ipv6": validate_ip(node.get("public_ipv6")),
            "bind_ipv4": validate_ip(node.get("bind_ipv4") or "0.0.0.0", required=True),
            "bind_ipv6": validate_ip(node.get("bind_ipv6", "::" if state["global"].get("ipv6") else None)),
            "monitor_ipv4": validate_ip(node.get("monitor_ipv4")),
            "monitor_ipv6": validate_ip(node.get("monitor_ipv6")),
            "log_ipv4": validate_ip(node.get("log_ipv4")),
            "log_ipv6": validate_ip(node.get("log_ipv6")),
            "release": validate_release(node.get("release") or state["global"]["release"]),
            "extra_env": extra_env,
            "enabled": validate_bool(node.get("enabled", True), "node.enabled"),
            "draining": validate_bool(node.get("draining", False), "node.draining"),
            "health": {
                "failure_threshold": int(node.get("health", {}).get("failure_threshold", 3)),
                "success_threshold": int(node.get("health", {}).get("success_threshold", 2)),
                "stale_after_seconds": int(node.get("health", {}).get("stale_after_seconds", 90)),
            },
        }

    def configure_feature(self, state: dict[str, Any], feature: str, config: dict[str, Any]) -> dict[str, Any]:
        candidate = copy.deepcopy(state)
        if feature == "monitoring":
            mode = config["mode"]
            if mode not in MONITORING_MODES:
                raise ValidationError("Invalid monitoring mode")
            candidate["features"][feature] = {"mode": mode, "host": config.get("host")}
        elif feature == "logs":
            mode = config["mode"]
            if mode not in LOG_MODES:
                raise ValidationError("Invalid logs mode")
            candidate["features"][feature] = {
                "mode": mode,
                "host": config.get("host"),
                "endpoint": config.get("endpoint"),
            }
            if mode == "centralized" and not self.dry_run:
                self.ensure_secret("log-auth-token")
        elif feature == "backups":
            mode = config["mode"]
            if mode not in BACKUP_MODES:
                raise ValidationError("Invalid backup mode")
            candidate["features"][feature] = {
                "mode": mode,
                "repository": config.get("repository"),
                "region": config.get("region") or "us-east-1",
            }
        elif feature == "databases":
            target = config.get("target")
            entry = databases.normalize(str(target), config)
            ca_file = config.get("ca_file")
            if ca_file and not self.dry_run:
                self._prepare_dirs()
                databases.store_ca(self.state_dir, str(target), Path(str(ca_file)))
            # A CA stored earlier stays in use until the operator asks for the system roots with clear_ca.
            if entry["mode"] == "remote":
                entry["ca"] = bool(ca_file) or (databases.ca_path(self.state_dir, str(target)).exists() and not config.get("clear_ca"))
            candidate["features"].setdefault("databases", {})[str(target)] = entry
        elif feature == "origin_probe":
            mode = config["mode"]
            if mode not in ORIGIN_PROBE_MODES:
                raise ValidationError("Invalid origin probe mode")
            candidate["features"][feature] = {"mode": mode}
        elif feature == "upload_scanner":
            mode = config["mode"]
            if mode not in UPLOAD_SCANNER_MODES:
                raise ValidationError("Invalid upload scanner mode")
            candidate["features"][feature] = {"mode": mode}
        else:
            raise ValidationError(f"Unknown feature: {feature}")
        self.validate(candidate, require_secrets=False)
        self._write(candidate)
        return candidate

    def secret_path(self, name: str, *, node: str | None = None) -> Path:
        if node:
            validate_node_name(node)
            return self.secrets_dir / "nodes" / node / name
        return self.secrets_dir / "global" / name

    def ensure_secret(self, name: str, *, node: str | None = None, value: str | None = None) -> Path:
        if node:
            if name not in NODE_SECRET_NAMES:
                raise ValidationError(f"Unsupported node secret: {name}")
        elif name not in GLOBAL_SECRET_NAMES | OPTIONAL_GLOBAL_SECRET_NAMES:
            raise ValidationError(f"Unsupported global secret: {name}")
        path = self.secret_path(name, node=node)
        if path.exists():
            ensure_mode(path, 0o600)
            return path
        if self.dry_run:
            return path
        path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        path.parent.chmod(0o700)
        generated = value or (laravel_app_key() if name == "app-key" else random_secret(32))
        if name == "app-key":
            validate_laravel_app_key(generated)
        atomic_write(path, generated + "\n", 0o600)
        return path

    def read_secret(self, name: str, *, node: str | None = None) -> str:
        path = self.secret_path(name, node=node)
        try:
            ensure_mode(path, 0o600)
            return path.read_text(encoding="utf-8").rstrip("\n")
        except FileNotFoundError as exc:
            raise StateError(f"Missing secret {name}{' for ' + node if node else ''}") from exc

    def write_secret(self, name: str, value: str, *, node: str | None = None) -> Path:
        if node:
            if name not in NODE_SECRET_NAMES:
                raise ValidationError(f"Unsupported node secret: {name}")
            validate_node_name(node)
        elif name not in GLOBAL_SECRET_NAMES | OPTIONAL_GLOBAL_SECRET_NAMES:
            raise ValidationError(f"Unsupported global secret: {name}")
        clean = value.rstrip("\r\n")
        if not clean:
            raise ValidationError("Secret value must not be empty")
        if name == "app-key":
            validate_laravel_app_key(clean)
        path = self.secret_path(name, node=node)
        if self.dry_run:
            return path
        path.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        path.parent.chmod(0o700)
        atomic_write(path, clean + "\n", 0o600)
        return path

    def delete_secret(self, name: str, *, node: str | None = None) -> None:
        path = self.secret_path(name, node=node)
        if not self.dry_run:
            path.unlink(missing_ok=True)

    def pending_secret_path(self, name: str, *, node: str) -> Path:
        if name not in NODE_SECRET_NAMES:
            raise ValidationError(f"Unsupported node secret: {name}")
        validate_node_name(node)
        return self.secrets_dir / "pending" / "nodes" / node / name

    def prepare_secret_rotation(self, name: str, *, node: str) -> Path:
        current = self.secret_path(name, node=node)
        if not current.exists():
            raise ValidationError(f"Secret does not exist: {name}")
        pending = self.pending_secret_path(name, node=node)
        if pending.exists():
            raise ValidationError(f"A pending rotation already exists for {name} on {node}")
        if self.dry_run:
            return pending
        pending.parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        pending.parent.chmod(0o700)
        atomic_write(pending, random_secret(32) + "\n", 0o600)
        return pending

    def commit_secret_rotation(self, name: str, *, node: str) -> None:
        current = self.secret_path(name, node=node)
        pending = self.pending_secret_path(name, node=node)
        if not current.exists():
            raise ValidationError(f"Secret does not exist: {name}")
        if not pending.exists():
            raise ValidationError(f"No pending rotation exists for {name} on {node}")
        if self.dry_run:
            return
        old = current.read_text(encoding="utf-8")
        new = pending.read_text(encoding="utf-8")
        archive = current.parent / ".previous"
        archive.mkdir(parents=True, exist_ok=True, mode=0o700)
        archive.chmod(0o700)
        atomic_write(archive / f"{name}-{utc_now().replace(':', '')}", old, 0o600)
        atomic_write(current, new, 0o600)
        pending.unlink()

    def abort_secret_rotation(self, name: str, *, node: str) -> None:
        pending = self.pending_secret_path(name, node=node)
        if not pending.exists():
            raise ValidationError(f"No pending rotation exists for {name} on {node}")
        if not self.dry_run:
            pending.unlink()

    def rotate_secret(self, name: str, *, node: str | None = None) -> None:
        path = self.secret_path(name, node=node)
        if not path.exists():
            raise ValidationError(f"Secret does not exist: {name}")
        if self.dry_run:
            return
        old = path.read_text(encoding="utf-8")
        archive = path.parent / ".previous"
        archive.mkdir(parents=True, exist_ok=True, mode=0o700)
        archive.chmod(0o700)
        atomic_write(archive / f"{name}-{utc_now().replace(':', '')}", old, 0o600)
        value = laravel_app_key() if name == "app-key" else random_secret(32)
        atomic_write(path, value + "\n", 0o600)

    def _ensure_global_secrets(self) -> None:
        for name in sorted(GLOBAL_SECRET_NAMES):
            self.ensure_secret(name)

    def _ensure_node_secrets(self, node: dict[str, Any]) -> None:
        if node["role"] in {"dns", "dns-edge"}:
            self.ensure_secret("pdns-api-key", node=node["name"])
        if node["role"] == "control":
            self.ensure_secret("pdns-db-password", node=node["name"])
            self.ensure_secret("pdns-api-key", node=node["name"])
        if node["role"] == "usage":
            self.ensure_secret("usage-db-password", node=node["name"])
        # Vector runs on every role and its compose file interpolates the token, even on a host that scrapes no edge.
        self.ensure_secret("edge-status-token", node=node["name"])


class StateTransaction:
    def __init__(self, store: FleetState) -> None:
        self.store = store
        self.original: dict[str, Any] | None = None
        self.candidate: dict[str, Any] | None = None

    def __enter__(self) -> dict[str, Any]:
        self.original = self.store.load()
        self.candidate = copy.deepcopy(self.original)
        return self.candidate

    def __exit__(self, exc_type: object, exc: object, tb: object) -> bool:
        if exc_type is None and self.candidate is not None:
            self.store._write(self.candidate)
        return False
