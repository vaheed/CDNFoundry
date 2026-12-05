"""Where the platform's PostgreSQL databases live: the control database and the usage database.

By default the control database runs in the control node's bundle and usage is stored in it. An administrator can instead point either
one, or both, at a PostgreSQL server the fleet does not install (a managed service or an existing cluster), and usage can have its own
fleet-managed node (the `usage` role). The fleet state holds only addresses and names. Passwords stay in the vault:
`control-db-password` for the control database and `usage-db-password` for a remote usage database. A remote server is reached only over
TLS with a verified certificate.
"""
from __future__ import annotations

import ipaddress
import re
import shutil
import ssl
from pathlib import Path
from typing import Any

from .common import ValidationError, atomic_write, validate_hostname

TARGETS = ("control", "usage")
MODES = {"control": {"embedded", "remote"}, "usage": {"auto", "colocated", "node", "remote"}}
DEFAULTS: dict[str, dict[str, Any]] = {"control": {"mode": "embedded"}, "usage": {"mode": "auto"}}
SSL_MODES = {"verify-full", "verify-ca"}
IDENTIFIER = re.compile(r"^[A-Za-z_][A-Za-z0-9_]{0,62}$")
REMOTE_DEFAULTS = {
    "control": {"port": 5432, "database": "cdnf", "username": "cdnf", "sslmode": "verify-full"},
    "usage": {"port": 5432, "database": "cdnfoundry_usage", "username": "cdnfoundry_usage", "sslmode": "verify-full"},
}
ENV_PREFIX = {"control": "DB", "usage": "USAGE_DB"}
CA_DIRECTORY = "databases"


def settings(state: dict[str, Any], target: str) -> dict[str, Any]:
    """The stored settings of one database with the defaults filled in."""
    stored = state.get("features", {}).get("databases", {}).get(target) or {}
    return {**DEFAULTS[target], **stored}


def effective_usage_mode(state: dict[str, Any]) -> str:
    """`auto` follows the fleet: a usage-role node means `node`, none means usage stays in the control database."""
    mode = settings(state, "usage")["mode"]
    if mode != "auto":
        return mode
    return "node" if any(n.get("role") == "usage" and n.get("enabled", True) for n in state.get("nodes", {}).values()) else "colocated"


def normalize(target: str, config: dict[str, Any]) -> dict[str, Any]:
    """A validated entry for `features.databases.<target>`."""
    if target not in TARGETS:
        raise ValidationError(f"Unknown database target: {target}")
    mode = config.get("mode")
    if mode not in MODES[target]:
        raise ValidationError(f"Invalid {target} database mode {mode!r}; use one of {', '.join(sorted(MODES[target]))}")
    if mode != "remote":
        stray = sorted(key for key in ("host", "port", "database", "username", "sslmode", "ca_file", "ca") if config.get(key) not in (None, ""))
        if stray:
            raise ValidationError(f"{', '.join(stray)} only apply to a remote database")
        return {"mode": mode}
    defaults = REMOTE_DEFAULTS[target]
    host = str(config.get("host") or "").strip()
    if not host:
        raise ValidationError(f"A remote {target} database needs a host")
    try:
        address = ipaddress.ip_address(host.strip("[]"))
    except ValueError:
        host = validate_hostname(host)
    else:
        if address.is_loopback or address.is_unspecified or address.is_link_local or address.is_multicast:
            raise ValidationError("A remote database cannot be a loopback, unspecified, link-local or multicast address")
        host = str(address)
    try:
        port = int(config.get("port") or defaults["port"])
    except (TypeError, ValueError) as exc:
        raise ValidationError("The database port must be a number") from exc
    if not 1 <= port <= 65535:
        raise ValidationError("The database port must be between 1 and 65535")
    entry: dict[str, Any] = {"mode": "remote", "host": host, "port": port}
    for key in ("database", "username"):
        value = str(config.get(key) or defaults[key])
        if not IDENTIFIER.fullmatch(value):
            raise ValidationError(f"The database {key} must be letters, digits and underscores, starting with a letter or underscore")
        entry[key] = value
    sslmode = str(config.get("sslmode") or defaults["sslmode"])
    if sslmode not in SSL_MODES:
        raise ValidationError(f"The database TLS mode must be one of {', '.join(sorted(SSL_MODES))}; an unverified connection is not offered")
    entry["sslmode"] = sslmode
    entry["ca"] = bool(config.get("ca"))
    return entry


def validate(state: dict[str, Any]) -> None:
    """The databases and the nodes must agree."""
    section = state.get("features", {}).get("databases", {})
    unknown = sorted(set(section) - set(TARGETS))
    if unknown:
        raise ValidationError(f"Unknown database target(s): {', '.join(unknown)}")
    for target in TARGETS:
        if target in section:
            normalize(target, section[target])
    has_usage_node = any(n.get("role") == "usage" for n in state.get("nodes", {}).values())
    mode = settings(state, "usage")["mode"]
    if mode == "node" and not has_usage_node:
        raise ValidationError("The usage database mode `node` needs a usage-role node")
    if mode in {"colocated", "remote"} and has_usage_node:
        raise ValidationError(f"The usage database mode `{mode}` cannot be used while a usage-role node exists; remove the node or use mode `node`")


def store_ca(state_dir: Path, target: str, source: Path) -> None:
    """Keep a CA certificate bundle the operator supplied, after checking that it holds certificates and no private key."""
    text = source.read_text(encoding="utf-8")
    if "PRIVATE KEY" in text:
        raise ValidationError("The CA file contains a private key; give only certificates")
    blocks = re.findall(r"-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----", text, re.S)
    if not blocks:
        raise ValidationError("The CA file holds no PEM certificate")
    for block in blocks:
        try:
            ssl.PEM_cert_to_DER_cert(block)
        except ValueError as exc:
            raise ValidationError("The CA file holds a certificate that cannot be read") from exc
    atomic_write(state_dir / CA_DIRECTORY / f"{target}-ca.crt", "\n".join(blocks) + "\n", 0o644)


def ca_path(state_dir: Path, target: str) -> Path:
    return state_dir / CA_DIRECTORY / f"{target}-ca.crt"


def remote_environment(state: dict[str, Any], target: str) -> dict[str, str]:
    """The environment the control bundles need for a remote database. Empty for any other mode."""
    entry = settings(state, target)
    if entry["mode"] != "remote":
        return {}
    prefix = ENV_PREFIX[target]
    values = {f"{prefix}_HOST": str(entry["host"]), f"{prefix}_PORT": str(entry["port"]), f"{prefix}_DATABASE": entry["database"],
              f"{prefix}_USERNAME": entry["username"], f"{prefix}_SSLMODE": entry["sslmode"]}
    if entry.get("ca"):
        values[f"{prefix}_SSLROOTCERT"] = f"/run/secrets/{target}-db-ca.crt"
        values["DB_CA_FILE" if target == "control" else "USAGE_DB_CA_FILE"] = f"./{CA_DIRECTORY}/{target}-ca.crt"
    else:
        # libpq 16 and later reads the operating system roots for this value; without it a verified connection looks for ~/.postgresql/root.crt.
        values[f"{prefix}_SSLROOTCERT"] = "system"
    if target == "control":
        # Grafana's datasource and its provisioning step need a file path, or nothing for the system roots.
        values["GRAFANA_POSTGRES_SSLROOTCERT"] = values["DB_SSLROOTCERT"] if entry.get("ca") else ""
    return values


def copy_ca_files(state: dict[str, Any], state_dir: Path, destination: Path) -> None:
    """Place the supplied CA files in a control bundle."""
    for target in TARGETS:
        entry = settings(state, target)
        if entry["mode"] == "remote" and entry.get("ca"):
            source = ca_path(state_dir, target)
            if not source.exists():
                raise ValidationError(f"The {target} database CA file is missing from the fleet state; configure it again with --ca-file")
            (destination / CA_DIRECTORY).mkdir(parents=True, exist_ok=True, mode=0o700)
            shutil.copy2(source, destination / CA_DIRECTORY / f"{target}-ca.crt")
