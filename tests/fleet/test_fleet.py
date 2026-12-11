from __future__ import annotations

import argparse
import base64
import json
import os
import re
import shutil
import stat
import subprocess
import sys
from pathlib import Path

import pytest
import yaml

REPO_PATCH = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(REPO_PATCH / "scripts"))

from cdnfoundry_fleet.common import RenderError, ValidationError
from cdnfoundry_fleet.render import Renderer
from cdnfoundry_fleet.state import FleetState


@pytest.fixture()
def source_repo(tmp_path: Path) -> Path:
    root = tmp_path / "repo"
    (root / "deploy/production").mkdir(parents=True)
    (root / "docker/postgres").mkdir(parents=True)
    (root / "docker/pdns").mkdir(parents=True)
    (root / "docker/dnsdist").mkdir(parents=True)
    (root / "docker/mmdb").mkdir(parents=True)
    (root / "docker/prometheus").mkdir(parents=True)
    (root / "docker/vector").mkdir(parents=True)
    for path in [
        "docker/postgres/pdns-schema.sql",
        "docker/postgres/ensure-pdns-runtime.sh",
        "docker/pdns/pdns.conf",
        "docker/dnsdist/dnsdist.conf",
        "docker/prometheus/prometheus.yml",
        "docker/vector/operational.yaml",
    ]:
        target = root / path
        target.write_text("# fixture\n", encoding="utf-8")
    (root / "docker/pdns/pdns.conf").write_text("api-key=pdns-dev-api-key\n", encoding="utf-8")
    (root / "docker/pdns/primary.conf").write_text(
        "gpgsql-password=pdns-dev-only\napi-key=pdns-dev-api-key\n", encoding="utf-8"
    )

    compose = {
        "services": {
            "control-db": {
                "image": "postgres:18-alpine",
                "profiles": ["control"],
                "environment": {"POSTGRES_PASSWORD": "${CONTROL_DB_PASSWORD:?required}"},
                "volumes": ["control-db:/var/lib/postgresql"],
            },
            "redis": {
                "image": "valkey:9-alpine",
                "profiles": ["control"],
                "command": ["valkey-server", "--requirepass", "${REDIS_PASSWORD:?required}"],
                "volumes": ["redis:/data"],
            },
            "core": {
                "image": "core:${CDNF_RELEASE:?required}",
                "profiles": ["control"],
                "environment": {
                    "APP_KEY": "${APP_KEY:?required}",
                    "EDGE_ARTIFACT_SIGNING_KEY": "${EDGE_ARTIFACT_SIGNING_KEY:?required}",
                    "EDGE_IDENTITY_CA_CERTIFICATE": "${EDGE_IDENTITY_CA_CERTIFICATE:?required}",
                    "EDGE_IDENTITY_CA_PRIVATE_KEY": "${EDGE_IDENTITY_CA_PRIVATE_KEY:?required}",
                },
                "volumes": [
                    "${EDGE_IDENTITY_CA_CERTIFICATE:?required}:/run/pki/edge-identity-ca.crt:ro",
                    "${EDGE_IDENTITY_CA_PRIVATE_KEY:?required}:/run/pki/edge-identity-ca.key:ro",
                ],
                "depends_on": {"control-db": {"condition": "service_started"}, "redis": {"condition": "service_started"}},
            },
            "edge-control": {
                "image": "edge-control:${CDNF_RELEASE:?required}",
                "profiles": ["control"],
                "environment": {
                    "EDGE_CONTROL_SERVER_CERTIFICATE": "${EDGE_CONTROL_SERVER_CERTIFICATE:?required}",
                    "EDGE_CONTROL_SERVER_PRIVATE_KEY": "${EDGE_CONTROL_SERVER_PRIVATE_KEY:?required}",
                },
                "volumes": [
                    "${EDGE_CONTROL_SERVER_CERTIFICATE:?required}:/run/pki/server.crt:ro",
                    "${EDGE_CONTROL_SERVER_PRIVATE_KEY:?required}:/run/pki/server.key:ro",
                ],
            },
            "migrate": {
                "image": "core:${CDNF_RELEASE:?required}",
                "profiles": ["tools"],
                "environment": {"CONTROL_DB_PASSWORD": "${CONTROL_DB_PASSWORD:?required}"},
            },
            "pdns-db": {
                "image": "postgres:18-alpine",
                "profiles": ["control"],
                "environment": {
                    "POSTGRES_DB": "pdns",
                    "POSTGRES_USER": "pdns",
                    "POSTGRES_PASSWORD": "${PDNS_DB_PASSWORD:?required}",
                },
                "volumes": [
                    "pdns-db:/var/lib/postgresql",
                    "./docker/postgres/pdns-schema.sql:/docker-entrypoint-initdb.d/10-schema.sql:ro",
                    "./docker/postgres/ensure-pdns-runtime.sh:/usr/local/bin/ensure-pdns-runtime.sh:ro",
                ],
            },
            "mmdb-updater": {
                "image": "mmdb:${CDNF_RELEASE:?required}",
                "profiles": ["dns", "edge"],
                "environment": {"MMDB_PROVIDER": "${MMDB_PROVIDER:-ipfire}", "MMDB_IPFIRE_DOWNLOAD_URL": "${MMDB_IPFIRE_DOWNLOAD_URL}"},
                "volumes": ["mmdb:/mmdb"],
            },
            "pdns-primary": {
                "image": "pdns:5",
                "profiles": ["control"],
                "environment": {
                    "PDNS_DB_PASSWORD": "${PDNS_DB_PASSWORD:?required}",
                    "PDNS_API_KEY": "${PDNS_API_KEY:?required}",
                },
                "depends_on": {"pdns-db": {"condition": "service_started"}},
                "volumes": ["./docker/pdns/primary.conf:/etc/pdns.conf:ro"],
            },
            "pdns-auth": {
                "image": "pdns:5",
                "profiles": ["dns"],
                "environment": {"PDNS_API_KEY": "${PDNS_API_KEY:?required}"},
                "depends_on": {"mmdb-updater": {"condition": "service_started"}},
                "volumes": ["./docker/pdns/pdns.conf:/etc/pdns.conf:ro", "mmdb:/mmdb:ro"],
            },
            "pdns-migrate": {
                "image": "postgres:18-alpine",
                "profiles": ["tools"],
                "environment": {"PGPASSWORD": "${PDNS_DB_PASSWORD:?required}"},
                "volumes": ["./docker/postgres/pdns-schema.sql:/migration.sql:ro"],
            },
            "dnsdist": {
                "image": "dnsdist:2",
                "profiles": ["dns"],
                "depends_on": {"pdns-auth": {"condition": "service_started"}},
                "ports": ["${DNS_BIND_V4:-0.0.0.0}:53:53/udp"],
                "volumes": ["./docker/dnsdist/dnsdist.conf:/etc/dnsdist.conf:ro"],
            },
            "edge-agent": {
                "image": "edge:${CDNF_RELEASE:?required}",
                "profiles": ["edge"],
                "environment": {
                    "EDGE_STATUS_TOKEN": "${EDGE_STATUS_TOKEN:?required}",
                    "EDGE_CONTROL_URL": "${EDGE_CONTROL_URL:?required}",
                    "EDGE_CONTROL_CA_CERTIFICATE": "${EDGE_CONTROL_CA_CERTIFICATE:?required}",
                    "EDGE_STATE_ENCRYPTION_KEY_FILE": "/run/secrets/edge-state-encryption.key",
                },
                "volumes": [
                    "${EDGE_CONTROL_CA_CERTIFICATE:?required}:/run/edge-control-ca.crt:ro",
                    "${EDGE_RUNTIME_TLS_CERTIFICATE:?required}:/run/node.crt:ro",
                    "${EDGE_RUNTIME_TLS_PRIVATE_KEY:?required}:/run/node.key:ro",
                    "${EDGE_STATE_ENCRYPTION_KEY_FILE:?required}:/run/secrets/edge-state-encryption.key:ro",
                    "edge-runtime-memory:/var/lib/cdnfoundry/runtime",
                ],
            },
            "cell-01": {
                "image": "cell:${CDNF_RELEASE:?required}",
                "profiles": ["edge"],
                "depends_on": {"mmdb-updater": {"condition": "service_started"}},
                "volumes": ["mmdb:/mmdb:ro", "cell-01-cache:/cache"],
            },
            "vector": {
                "image": "vector:latest",
                "profiles": ["telemetry", "dns", "edge"],
                "environment": {
                    "CLICKHOUSE_ENDPOINT": "${CLICKHOUSE_URL:?required}",
                    "CLICKHOUSE_PASSWORD": "${CLICKHOUSE_PASSWORD:?required}",
                },
            },
            "clickhouse": {
                "image": "clickhouse:latest",
                "profiles": ["telemetry"],
                "environment": {"CLICKHOUSE_PASSWORD": "${CLICKHOUSE_PASSWORD:?required}"},
                "volumes": ["clickhouse:/var/lib/clickhouse"],
            },
            "prometheus": {
                "image": "prometheus:latest",
                "profiles": ["telemetry"],
                "volumes": ["./docker/prometheus/prometheus.yml:/etc/prometheus.yml:ro", "prometheus:/prometheus"],
            },
            "node-exporter": {
                "image": "node-exporter:latest",
                "profiles": ["control", "dns", "edge", "telemetry"],
            },
            "log-collector": {
                "image": "vector:latest",
                "profiles": ["logs"],
                "environment": {
                    "LOG_ROLE": "${LOG_ROLE:?required}",
                    "LOG_HOST": "${LOG_HOST:?required}",
                    "LOG_COLLECTOR_ID": "${LOG_COLLECTOR_ID:?required}",
                    "LOKI_ENDPOINT": "${LOKI_ENDPOINT:?required}",
                    "LOG_AUTH_TOKEN": "${LOG_AUTH_TOKEN:?required}",
                },
                "volumes": ["./docker/vector/operational.yaml:/etc/vector/operational.yaml:ro"],
            },
        },
        "volumes": {
            "control-db": {},
            "redis": {},
            "pdns-db": {},
            "mmdb": {},
            "cell-01-cache": {},
            "edge-runtime-memory": {"driver_opts": {"type": "tmpfs", "device": "tmpfs", "o": "size=512m,mode=0700"}},
            "clickhouse": {},
            "prometheus": {},
        },
    }
    (root / "compose.prod.yml").write_text(yaml.safe_dump(compose, sort_keys=False), encoding="utf-8")
    return root


@pytest.fixture()
def store(tmp_path: Path) -> FleetState:
    state = FleetState(tmp_path / "state")
    with state.locked():
        state.init(
            {
                "operator_domain": "ops.example.com",
                "platform_domain": "example.net",
                "release": "v1.2.1",
                "acme_email": "ops@example.com",
            }
        )
    return state


def node(name: str, role: str, ip: str, *, region: str = "eu", location: str | None = None) -> dict[str, object]:
    return {
        "name": name,
        "role": role,
        "region": region,
        "location": location or name,
        "public_ipv4": ip,
        "bind_ipv4": "0.0.0.0",
    }


def add(store: FleetState, payload: dict[str, object]) -> dict[str, object]:
    with store.locked():
        return store.add_node(store.load(), payload)


def env_values(path: Path) -> dict[str, str]:
    from cdnfoundry_fleet.cli import parse_env
    return parse_env(path)


def test_dns_hosts_get_unique_stable_api_keys_and_no_database_password(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("dns-ashburn", "dns", "192.0.2.11"))
    add(store, node("dns-frankfurt", "dns", "192.0.2.12"))
    output = tmp_path / "bundles"
    renderer = Renderer(source_repo, store, output)
    renderer.render(store.load())

    first = env_values(output / "dns-ashburn/.env.prod")
    second = env_values(output / "dns-frankfurt/.env.prod")
    assert "PDNS_DB_PASSWORD" not in first, "a DNS node keeps no PowerDNS database"
    assert first["PDNS_API_KEY"] != second["PDNS_API_KEY"]

    renderer.render(store.load())
    rerendered = env_values(output / "dns-ashburn/.env.prod")
    assert rerendered["PDNS_API_KEY"] == first["PDNS_API_KEY"]


def test_dns_bundle_is_a_secondary_with_no_database_and_no_control_secrets(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("dns-singapore", "dns", "192.0.2.20"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    compose = yaml.safe_load((output / "dns-singapore/compose.yml").read_text(encoding="utf-8"))
    env = env_values(output / "dns-singapore/.env.prod")

    assert "pdns-db" not in compose["services"]
    assert "pdns-primary" not in compose["services"]
    assert "pdns-auth" in compose["services"]
    assert "control-db" not in compose["services"]
    assert not any(key.startswith("PDNS_gpgsql_") for key in compose["services"]["pdns-auth"]["environment"])
    assert "PDNS_DB_PASSWORD" not in env
    assert "CONTROL_DB_PASSWORD" not in env
    assert "APP_KEY" not in env
    assert "GRAFANA_ADMIN_PASSWORD" not in env


def test_disabled_monitoring_does_not_require_clickhouse_credentials_on_edge(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("edge-dubai", "edge", "192.0.2.30"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    compose = yaml.safe_load((output / "edge-dubai/compose.yml").read_text(encoding="utf-8"))
    env = env_values(output / "edge-dubai/.env.prod")
    assert "vector" not in compose["services"]
    assert "CLICKHOUSE_PASSWORD" not in env
    production = yaml.safe_load((REPO_PATCH / "compose.prod.yml").read_text(encoding="utf-8"))
    assert production["services"]["cell-01"]["healthcheck"]["start_period"] == "120s"
    readme = (output / "edge-dubai/README.md").read_text(encoding="utf-8")
    assert "bounded Docker" in readme
    assert "remove query strings" in readme
    assert "X-CDNF-Cache" in readme
    assert "X-CDNF-Origin" in readme


def test_dns_profile_includes_vector_when_monitoring_is_enabled(
    store: FleetState, source_repo: Path, tmp_path: Path
) -> None:
    add(store, node("control-1", "control", "192.0.2.31"))
    add(store, node("dns-1", "dns", "192.0.2.32"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "colocated", "host": None})
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load(), node_name="dns-1")
    compose = yaml.safe_load((output / "dns-1/compose.yml").read_text(encoding="utf-8"))

    assert "vector" in compose["services"]
    assert set(compose["services"]["vector"]["profiles"]) == {"dns", "edge", "telemetry"}
    assert "268435488 bytes" in (output / "dns-1/README.md").read_text(encoding="utf-8")


def test_duplicate_ip_and_malicious_node_input_are_rejected(store: FleetState) -> None:
    add(store, node("edge-one", "edge", "192.0.2.40"))
    with pytest.raises(ValidationError, match="Duplicate fleet IP"):
        add(store, node("edge-two", "edge", "192.0.2.40"))
    with pytest.raises(ValidationError):
        add(store, node("bad;rm-rf", "edge", "192.0.2.41"))
    invalid_gateway = node("edge-three", "edge", "192.0.2.42")
    invalid_gateway["extra_env"] = {"EDGE_GATEWAY_ADDRESS_MAP": '{"192.0.2.42":"0.0.0.0"}'}
    with pytest.raises(ValidationError, match="does not allow wildcard"):
        add(store, invalid_gateway)


def test_failed_update_preserves_previous_valid_state(store: FleetState) -> None:
    add(store, node("edge-one", "edge", "192.0.2.50"))
    before = store.state_file.read_bytes()
    with store.locked():
        with pytest.raises(ValidationError):
            store.update_node(store.load(), "edge-one", {"public_ipv4": "not-an-ip"})
    assert store.state_file.read_bytes() == before


def test_monitoring_targets_cover_every_host_and_update_after_removal(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.60"))
    add(store, node("monitor-1", "monitoring", "192.0.2.61"))
    add(store, node("dns-1", "dns", "192.0.2.62"))
    add(store, node("edge-1", "edge", "192.0.2.63"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "dedicated", "host": "monitor-1"})
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    targets = yaml.safe_load((output / "monitor-1/generated/prometheus-node-targets.yml").read_text(encoding="utf-8"))
    assert {group["labels"]["node"] for group in targets} == {"control-1", "monitor-1", "dns-1", "edge-1"}

    with store.locked():
        store.remove_node(store.load(), "edge-1")
    Renderer(source_repo, store, output).render(store.load(), node_name="monitor-1")
    targets = yaml.safe_load((output / "monitor-1/generated/prometheus-node-targets.yml").read_text(encoding="utf-8"))
    assert {group["labels"]["node"] for group in targets} == {"control-1", "monitor-1", "dns-1"}


@pytest.mark.parametrize("mode", ["colocated", "dedicated"])
def test_monitoring_can_scrape_remote_hosts_without_exposing_private_services(
    store: FleetState, source_repo: Path, tmp_path: Path, mode: str
) -> None:
    document = yaml.safe_load((source_repo / "compose.prod.yml").read_text())
    document["services"]["prometheus"]["networks"] = ["telemetry"]
    document["networks"] = {"telemetry": {"internal": True}}
    (source_repo / "compose.prod.yml").write_text(yaml.safe_dump(document))
    add(store, node("control-1", "control", "192.0.2.60"))
    add(store, node("dns-1", "dns", "192.0.2.62"))
    monitor = "control-1"
    if mode == "dedicated":
        monitor = "monitor-1"
        add(store, node(monitor, "monitoring", "192.0.2.61"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {
            "mode": mode, "host": monitor if mode == "dedicated" else None,
        })
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    compose = yaml.safe_load((output / monitor / "compose.yml").read_text())
    service = compose["services"]["prometheus"]
    assert set(service["networks"]) == {"telemetry", "egress"}
    assert compose["networks"]["telemetry"]["internal"] is True
    assert not compose["networks"]["egress"].get("internal", False)
    assert not service.get("ports")
    assert "prometheus" not in yaml.safe_load((output / "dns-1/compose.yml").read_text())["services"]


def test_multi_region_four_dns_ten_edge_topology_validates(store: FleetState) -> None:
    for index, location in enumerate(["ashburn", "frankfurt", "singapore", "sao-paulo"], 1):
        add(store, node(f"dns-{location}", "dns", f"192.0.2.{70 + index}", region=f"r{index}", location=location))
    edges = ["ashburn", "los-angeles", "sao-paulo", "frankfurt", "johannesburg", "dubai", "mumbai", "singapore", "tokyo", "sydney"]
    for index, location in enumerate(edges, 1):
        add(store, node(f"edge-{location}", "edge", f"198.51.100.{index}", region=f"r{index % 4}", location=location))
    state = store.load()
    store.validate(state)
    assert len([n for n in state["nodes"].values() if n["role"] == "dns"]) == 4
    assert len([n for n in state["nodes"].values() if n["role"] == "edge"]) == 10


def test_file_permissions_and_no_checksum_manifests(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("dns-sydney", "dns", "192.0.2.90"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    bundle = output / "dns-sydney"
    assert stat.S_IMODE((bundle / ".env.prod").stat().st_mode) == 0o600
    assert stat.S_IMODE((bundle / "pki/node.key").stat().st_mode) == 0o600
    assert stat.S_IMODE(store.state_file.stat().st_mode) == 0o600
    assert not (bundle / "bundle-metadata.json").exists()
    assert not (bundle / "SHA256SUMS").exists()


def test_backup_permissions_and_dns_preparation_are_in_the_release(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node('control-1', 'control', '192.0.2.91'))
    add(store, node('dns-1', 'dns', '192.0.2.92'))
    store.configure_feature(store.load(), 'backups', {'mode':'control','repository':'s3:https://objects.example.test/backups'})
    store.write_secret('backup-password', 'disposable-fixture-password')
    output = tmp_path / 'bundles'
    Renderer(source_repo, store, output).render(store.load())
    control_start = (output / 'control-1/start.sh').read_text()
    assert 'chown 0:82 secrets/restic-password' in control_start
    assert 'chmod 0640 secrets/restic-password' in control_start
    assert './prepare-dns.sh' not in control_start
    dns_start = (output / 'dns-1/start.sh').read_text()
    assert dns_start.index('./validate.sh') < dns_start.index('./prepare-dns.sh') < dns_start.index('./firewall.sh')
    assert (output / 'dns-1/prepare-dns.sh').is_file()


def test_monitoring_files_are_readable_by_non_root_consumers(
    store: FleetState, source_repo: Path, tmp_path: Path
) -> None:
    add(store, node("control-1", "control", "192.0.2.91"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "colocated", "host": None})
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    bundle = output / "control-1"
    assert stat.S_IMODE((bundle / "secrets/metrics-token").stat().st_mode) == 0o640
    assert stat.S_IMODE((bundle / "docker/prometheus/prometheus.yml").stat().st_mode) == 0o644
    for name in ("control", "node", "dns", "edge", "log"):
        assert stat.S_IMODE((bundle / f"generated/prometheus-{name}-targets.yml").stat().st_mode) == 0o644
    start = (bundle / "start.sh").read_text(encoding="utf-8")
    assert "! -path 'docker/pdns/pdns.conf' ! -path 'docker/pdns/primary.conf' -exec chmod a+r" in start


def test_control_start_waits_only_on_services_with_active_healthchecks(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    # Regression: `up --wait` fails on services whose healthcheck is explicitly disabled
    # (Loki), which left Caddy and Grafana uncreated on the stage control host.
    add(store, node("control-1", "control", "192.0.2.10"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())

    start = (output / "control-1/start.sh").read_text(encoding="utf-8")
    assert "healthy_services=" in start
    assert "--profile control --profile telemetry --profile logs up -d\n" in start or "up -d\n" in start
    assert 'if [ -n "$healthy_services" ]; then' in start
    assert 'and not (service.get("healthcheck") or {}).get("disable")' in start
    wait_line = [line for line in start.splitlines() if 'python3 - "$healthy_services"' in line]
    assert wait_line, "activation must wait on the healthy-service list, not on every service"


def test_control_start_restricts_identity_ca_key_for_php_worker(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.10"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())

    start = (output / "control-1/start.sh").read_text(encoding="utf-8")
    assert 'if [ "$(id -u)" != "0" ]' in start
    assert "chown 0:82 pki/edge-identity-ca.key" in start
    assert "chmod 0640 pki/edge-identity-ca.key" in start
    assert "chown 0:82 secrets/metrics-token" in start
    assert "chmod 0640 secrets/metrics-token" in start
    assert "docker compose --env-file .env.prod --profile control up -d\n" in start
    assert 'python3 - "$healthy_services" --profile control' in start
    assert start.index("chmod 0640 pki/edge-identity-ca.key") < start.index("./validate.sh")
    stop = (output / "control-1/stop.sh").read_text(encoding="utf-8")
    assert "--profile '*' stop" in stop
    assert "-v" not in stop
    assert stat.S_IMODE((output / "control-1/stop.sh").stat().st_mode) == 0o700
    validate = (output / "control-1/validate.sh").read_text(encoding="utf-8")
    assert 'test "$(stat -c \'%u:%g\' pki/edge-identity-ca.key)" = "0:82"' in validate


def test_combined_node_starts_dns_before_edge_registration(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("pop-1", "dns-edge", "192.0.2.20"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())

    start = (output / "pop-1/start.sh").read_text(encoding="utf-8")
    compose = yaml.safe_load((output / "pop-1/compose.yml").read_text(encoding="utf-8"))
    subprocess.run(["sh", "-n", str(output / "pop-1/start.sh")], check=True)
    assert "docker compose --env-file .env.prod --profile dns up -d\n" in start
    assert 'python3 - "$healthy_services" --profile dns' in start
    assert "ensure-pdns-runtime.sh" not in start, "a DNS node keeps no PowerDNS database to prepare"
    assert 'if [ "$edge_identity_state" = "configured" ]; then' in start
    assert '"--profile", "edge", "config", "--format", "json"' in start
    assert "env_value" not in start
    assert "scrub_bootstrap_token" not in start
    assert compose["services"]["pdns-auth"]["profiles"] == ["dns"]
    assert "PDNS_gpgsql_password" not in compose["services"]["pdns-auth"]["environment"]
    assert "PDNS_api_key" not in compose["services"]["pdns-auth"]["environment"]
    pdns_config = (output / "pop-1/docker/pdns/pdns.conf").read_text(encoding="utf-8")
    assert "pdns-dev-only" not in pdns_config
    assert "pdns-dev-api-key" not in pdns_config
    assert store.read_secret("pdns-api-key", node="pop-1") in pdns_config
    assert not (store.secret_path("pdns-db-password", node="pop-1")).exists()
    env = env_values(output / "pop-1/.env.prod")
    assert env["EDGE_DNS_API_URL"] == "http://pdns-auth:8081"
    assert env["EDGE_DNS_API_KEY"] == store.read_secret("pdns-api-key", node="pop-1")
    assert store.read_secret("pdns-api-key", node="pop-1") in pdns_config
    assert stat.S_IMODE((output / "pop-1/docker/pdns/pdns.conf").stat().st_mode) == 0o600
    assert compose["services"]["edge-agent"]["profiles"] == ["edge"]

    with store.locked():
        store.update_node(
            store.load(),
            "pop-1",
            {"extra_env": {"EDGE_ID": "11111111-2222-3333-4444-555555555555"}},
        )
    Renderer(source_repo, store, output).render(store.load(), node_name="pop-1")

    start = (output / "pop-1/start.sh").read_text(encoding="utf-8")
    assert "docker compose --env-file .env.prod --profile dns --profile edge up -d --wait" in start
    assert "env_value" not in start
    assert "scrub_bootstrap_token" not in start


@pytest.mark.parametrize("config_backend", ["fixture", "compose"])
def test_generated_start_uses_host_enrollment_without_editing_script(store: FleetState, source_repo: Path, tmp_path: Path, config_backend: str) -> None:
    # The minimal renderer fixture needs the network used by its exporters
    # when it is passed to the actual Compose parser.
    source_compose = source_repo / "compose.prod.yml"
    document = yaml.safe_load(source_compose.read_text())
    document.setdefault("networks", {})["egress"] = {}
    document["services"]["node-exporter"]["networks"] = ["egress"]
    document["services"]["edge-agent"]["environment"]["EDGE_ID"] = "${EDGE_ID:-}"
    source_compose.write_text(yaml.safe_dump(document))
    add(store, node("pop-1", "dns-edge", "192.0.2.20"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    bundle = output / "pop-1"
    original = (bundle / "start.sh").read_text()
    # Exercise generated activation and its Compose boundary. Configuration,
    # PKI and actual service startup have their separate qualification jobs.
    (bundle / "validate.sh").write_text("#!/bin/sh\nexit 0\n")
    # The host firewall is qualified in test_firewall.py; applying it here would change the machine running the tests.
    (bundle / "firewall.sh").write_text("#!/bin/sh\nexit 0\n")
    binary = tmp_path / "bin"
    binary.mkdir()
    # Host ownership is qualified against real container users in the runtime
    # suite; keep this activation boundary test runnable without host root.
    for name, body in {"id": "echo 0", "chown": "exit 0"}.items():
        command = binary / name
        command.write_text("#!/bin/sh\n"+body+"\n")
        command.chmod(0o700)
    docker = binary / "docker"
    docker.write_text('''#!/usr/bin/env python3
import json, os, pathlib, subprocess, sys
args = sys.argv[1:]
with pathlib.Path("calls.jsonl").open("a") as log:
    log.write(json.dumps(args)+"\\n")
if "config" in args and "--format" in args:
    value = ""
    for line in pathlib.Path(".env.prod").read_text().splitlines():
        if line.startswith("EDGE_ID="):
            value = line.split("=", 1)[1].strip("'\\\"")
    if os.environ["QUALIFICATION_CONFIG_BACKEND"] == "compose":
        result = subprocess.run([os.environ["QUALIFICATION_REAL_DOCKER"], *args], capture_output=True, text=True)
        sys.stdout.write(result.stdout)
        sys.stderr.write(result.stderr)
        if result.returncode:
            sys.exit(result.returncode)
    else:
        print(json.dumps({"services": {"edge-agent": {"environment": {"EDGE_ID": value}}}}))
    if os.environ.get("QUALIFICATION_CONFIG_FAILURE"):
        print("private-configuration-fixture", file=sys.stderr)
        sys.exit(17)
''')
    docker.chmod(0o700)
    environment = {**os.environ, "PATH": str(binary)+os.pathsep+os.environ["PATH"],
                   "QUALIFICATION_REAL_DOCKER": shutil.which("docker") or "docker",
                   "QUALIFICATION_CONFIG_BACKEND": config_backend}
    for enrolled in (False, True):
        env = (bundle / ".env.prod").read_text()
        lines = [line for line in env.splitlines() if not line.startswith("EDGE_ID=")]
        lines.append("EDGE_ID='11111111-2222-3333-4444-555555555555'" if enrolled else "EDGE_ID=''")
        (bundle / ".env.prod").write_text("\n".join(lines)+"\n")
        (bundle / "calls.jsonl").write_text("")
        result = subprocess.run(["sh", "start.sh"], cwd=bundle, env=environment, capture_output=True, text=True)
        assert result.returncode == 0, result.stderr
        calls = [json.loads(line) for line in (bundle / "calls.jsonl").read_text().splitlines()]
        activation = [call for call in calls if "up" in call and "dns" in call]
        assert len(activation) == 1
        assert "dns" in activation[0]
        assert ("edge" in activation[0]) is enrolled
        assert (bundle / "start.sh").read_text() == original
        assert stat.S_IMODE((bundle / "docker/pdns/pdns.conf").stat().st_mode) == 0o640

    valid_environment = (bundle / ".env.prod").read_text()
    (bundle / ".env.prod").write_text(valid_environment.replace("11111111-2222-3333-4444-555555555555", "invalid-uuid"))
    (bundle / "calls.jsonl").write_text("")
    result = subprocess.run(["sh", "start.sh"], cwd=bundle, env=environment, capture_output=True, text=True)
    assert result.returncode != 0
    assert "correct .env.prod before activation" in result.stderr
    assert "invalid-uuid" not in result.stderr
    calls = [json.loads(line) for line in (bundle / "calls.jsonl").read_text().splitlines()]
    assert not any("up" in call or "exec" in call or "run" in call for call in calls)

    (bundle / ".env.prod").write_text(valid_environment)
    (bundle / "calls.jsonl").write_text("")
    failed = subprocess.run(["sh", "start.sh"], cwd=bundle,
                            env={**environment, "QUALIFICATION_CONFIG_FAILURE": "1"}, capture_output=True, text=True)
    assert failed.returncode != 0
    assert "private-configuration-fixture" not in failed.stdout+failed.stderr
    calls = [json.loads(line) for line in (bundle / "calls.jsonl").read_text().splitlines()]
    assert not any("up" in call or "exec" in call or "run" in call for call in calls)


def test_production_control_validation_parses_caddyfile(store: FleetState, tmp_path: Path) -> None:
    from cdnfoundry_fleet.compose import load_yaml

    add(store, node("control-1", "control", "192.0.2.10"))
    renderer = Renderer(REPO_PATCH, store, tmp_path / "bundles")
    compose = load_yaml(REPO_PATCH / "compose.prod.yml")
    validate = renderer._validate_script(store.load()["nodes"]["control-1"], compose)
    assert "run --rm --no-deps caddy caddy adapt --adapter caddyfile" in validate


def test_dry_run_does_not_create_state_or_secrets(tmp_path: Path) -> None:
    store = FleetState(tmp_path / "dry-state", dry_run=True)
    state = store.init({"operator_domain": "ops.example.com", "platform_domain": "example.net", "release": "v1.2.1"})
    assert state["schema_version"] == 1
    assert not store.state_dir.exists()


def test_setup_dry_run_uses_in_memory_state(source_repo: Path, tmp_path: Path) -> None:
    import subprocess

    config = tmp_path / "starter.json"
    config.write_text(
        json.dumps(
            {
                "preset": "control-monitoring",
                "global": {
                    "operator_domain": "ops.example.com",
                    "platform_domain": "example.net",
                    "release": "v1.2.1",
                },
                "nodes": [node("control-1", "control", "192.0.2.10")],
            }
        ),
        encoding="utf-8",
    )
    state_dir = tmp_path / "dry-state"
    result = subprocess.run(
        [
            str(REPO_PATCH / "scripts/cdnfoundry-fleet"),
            "--config",
            str(config),
            "--state-dir",
            str(state_dir),
            "--output-dir",
            str(tmp_path / "dry-bundles"),
            "--repo-root",
            str(source_repo),
            "--non-interactive",
            "--dry-run",
            "setup",
        ],
        check=True,
        text=True,
        capture_output=True,
    )
    assert "Fleet validation passed (1 node(s))." in result.stdout
    assert "Dry run, not persisted: Initialized fleet state" in result.stdout
    assert "Dry run, not persisted: Generated 1 node bundle(s)" in result.stdout
    persisted_wording = [
        line for line in result.stdout.splitlines()
        if line.startswith(("Initialized", "Added", "Generated", "Updated"))
    ]
    assert persisted_wording == [], persisted_wording
    assert '"status": "validated"' in result.stdout
    assert not state_dir.exists()
    assert not (tmp_path / "dry-bundles").exists()


def test_explicit_rotation_changes_only_the_target_nodes_api_key(store: FleetState) -> None:
    add(store, node("dns-one", "dns", "192.0.2.101"))
    add(store, node("dns-two", "dns", "192.0.2.102"))
    one_before = store.read_secret("pdns-api-key", node="dns-one")
    two_before = store.read_secret("pdns-api-key", node="dns-two")
    store.rotate_secret("pdns-api-key", node="dns-one")
    assert store.read_secret("pdns-api-key", node="dns-one") != one_before
    assert store.read_secret("pdns-api-key", node="dns-two") == two_before


def test_invalid_existing_laravel_key_fails_fleet_validation(store: FleetState) -> None:
    store.secret_path("app-key").write_text("base64:" + ("a" * 64) + "\n", encoding="utf-8")
    store.secret_path("app-key").chmod(0o600)

    with pytest.raises(ValidationError, match="decode to exactly 32 bytes"):
        store.validate(store.load())


def test_set_secret_rejects_invalid_laravel_key(store: FleetState) -> None:
    with pytest.raises(ValidationError, match="base64: format"):
        store.write_secret("app-key", "not-a-laravel-key")


def test_geo_policy_records_independent_address_families_and_flap_thresholds(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, {**node("edge-tokyo", "edge", "192.0.2.110"), "public_ipv6": "2001:db8::110"})
    add(store, node("monitor-1", "monitoring", "192.0.2.111"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "dedicated", "host": "monitor-1"})
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load(), node_name="monitor-1")
    policy = json.loads((output / "monitor-1/generated/geo-routing-policy.json").read_text(encoding="utf-8"))
    assert policy["address_families"] == "independent"
    assert policy["decision_order"][0] == "valid_ecs_client_subnet"
    edge = policy["edges"][0]
    assert edge["failure_threshold"] == 3
    assert edge["success_threshold"] == 2


def test_cli_parser_exposes_all_commands_and_help() -> None:
    from cdnfoundry_fleet.cli import parser

    cli = parser()
    commands = {
        "setup",
        "web",
        "inventory",
        "management-networks",
        "watch",
        "public-key",
        "set-release",
        "node-ssh",
        "trust-release-key",
        "bootstrap",
        "upgrade",
        "updates",
        "apply-config",
        "rollback",
        "recover",
        "security",
        "backup-now",
        "backup-list",
        "restore",
        "vault-backup",
        "vault-restore",
        "status",
        "doctor",
        "init",
        "add-node",
        "update-node",
        "configure-edge-registration",
        "clear-edge-bootstrap-token",
        "set-secret",
        "remove-node",
        "list-nodes",
        "configure-monitoring",
        "configure-logs",
        "configure-backups",
        "configure-database",
        "move-control-database",
        "configure-origin-probe",
        "configure-upload-scanner",
        "reconcile-origin-probe",
        "render",
        "validate",
        "show-start-order",
        "adopt-existing",
        "rotate-secret",
        "control",
        "test-connection",
        "ssh-defaults",
        "dns-names",
        "management-tls",
        "deploy",
    }
    subparsers = next(action for action in cli._actions if isinstance(action, argparse._SubParsersAction))
    assert set(subparsers.choices) == commands
    args = cli.parse_args(["update-node", "--node", "dns-one", "--location", "New Location"])
    assert args.command == "update-node"
    assert args.node == "dns-one"
    assert args.location == "New Location"


@pytest.mark.parametrize(
    "command",
    [
        "setup",
        "status",
        "doctor",
        "init",
        "add-node",
        "update-node",
        "configure-edge-registration",
        "clear-edge-bootstrap-token",
        "set-secret",
        "remove-node",
        "list-nodes",
        "configure-monitoring",
        "configure-logs",
        "configure-backups",
        "configure-origin-probe",
        "configure-upload-scanner",
        "reconcile-origin-probe",
        "render",
        "validate",
        "show-start-order",
        "adopt-existing",
        "rotate-secret",
    ],
)
def test_every_command_supports_help(command: str) -> None:
    from cdnfoundry_fleet.cli import parser

    with pytest.raises(SystemExit) as exc:
        parser().parse_args([command, "--help"])
    assert exc.value.code == 0


def test_pdns_rotation_is_prepared_reconciled_and_committed(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-rotate", "control", "192.0.2.120"))
    current = store.read_secret("pdns-db-password", node="control-rotate")
    pending = store.prepare_secret_rotation("pdns-db-password", node="control-rotate")
    assert pending.exists()
    assert pending.read_text(encoding="utf-8").strip() != current
    assert store.read_secret("pdns-db-password", node="control-rotate") == current

    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load(), node_name="control-rotate")
    bundle = output / "control-rotate"
    assert (bundle / "reconcile-pdns-password.sh").exists()
    assert stat.S_IMODE((bundle / "reconcile-pdns-password.sh").stat().st_mode) == 0o700
    assert (bundle / "secrets/pdns-db-password.next").read_text(encoding="utf-8") == pending.read_text(encoding="utf-8")
    assert env_values(bundle / ".env.prod")["PDNS_DB_PASSWORD"] == current
    reconcile = (bundle / "reconcile-pdns-password.sh").read_text(encoding="utf-8")
    implementation = (bundle / "reconcile-pdns-password.py").read_text(encoding="utf-8")
    assert 'exec python3 ./reconcile-pdns-password.py' in reconcile
    assert 'setting(config, "gpgsql-password=", pending)' in implementation
    assert 'python3 - "$next_password"' not in reconcile
    assert '"--force-recreate", "--wait", "--wait-timeout", "180", "pdns-primary"' in implementation

    next_value = pending.read_text(encoding="utf-8").strip()
    store.commit_secret_rotation("pdns-db-password", node="control-rotate")
    assert store.read_secret("pdns-db-password", node="control-rotate") == next_value
    assert not pending.exists()


def test_pdns_rotation_can_be_aborted_without_changing_current_secret(store: FleetState) -> None:
    add(store, node("control-abort", "control", "192.0.2.121"))
    current = store.read_secret("pdns-db-password", node="control-abort")
    pending = store.prepare_secret_rotation("pdns-db-password", node="control-abort")
    store.abort_secret_rotation("pdns-db-password", node="control-abort")
    assert not pending.exists()
    assert store.read_secret("pdns-db-password", node="control-abort") == current


def test_disabled_monitoring_bundle_does_not_receive_metrics_secret(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("edge-no-metrics", "edge", "192.0.2.122"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    assert not (output / "edge-no-metrics/secrets/metrics-token").exists()


def test_common_cli_options_work_before_or_after_subcommand() -> None:
    from cdnfoundry_fleet.cli import parser

    before = parser().parse_args(
        [
            "--state-dir",
            "/tmp/state-before",
            "--repo-root",
            "/tmp/repo-before",
            "validate",
        ]
    )
    after = parser().parse_args(
        [
            "validate",
            "--state-dir",
            "/tmp/state-after",
            "--repo-root",
            "/tmp/repo-after",
        ]
    )
    assert before.state_dir == "/tmp/state-before"
    assert before.repo_root == "/tmp/repo-before"
    assert after.state_dir == "/tmp/state-after"
    assert after.repo_root == "/tmp/repo-after"


def test_cli_end_to_end_dns_nodes_keep_separate_api_keys(source_repo: Path, tmp_path: Path) -> None:
    import subprocess

    cli = Path(__file__).resolve().parents[2] / "scripts/cdnfoundry-fleet"
    state_dir = tmp_path / "cli-state"
    output_dir = tmp_path / "cli-bundles"

    def run(*args: str) -> subprocess.CompletedProcess[str]:
        return subprocess.run(
            [
                str(cli),
                "--state-dir",
                str(state_dir),
                "--output-dir",
                str(output_dir),
                "--repo-root",
                str(source_repo),
                *args,
            ],
            check=True,
            text=True,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
        )

    run(
        "init",
        "--operator-domain",
        "ops.example.com",
        "--platform-domain",
        "example.net",
        "--release",
        "v1.2.1",
        "--non-interactive",
    )
    run(
        "add-node",
        "--node",
        "dns-one",
        "--role",
        "dns",
        "--region",
        "eu",
        "--location",
        "frankfurt",
        "--public-ipv4",
        "192.0.2.130",
        "--non-interactive",
    )
    run(
        "add-node",
        "--node",
        "dns-two",
        "--role",
        "dns",
        "--region",
        "asia",
        "--location",
        "singapore",
        "--public-ipv4",
        "192.0.2.131",
        "--non-interactive",
    )
    run("validate")
    run("render")

    one = env_values(output_dir / "dns-one/.env.prod")
    two = env_values(output_dir / "dns-two/.env.prod")
    assert one["PDNS_API_KEY"] != two["PDNS_API_KEY"]
    assert "PDNS_DB_PASSWORD" not in one and "PDNS_DB_PASSWORD" not in two
    assert "CONTROL_DB_PASSWORD" not in one
    assert "CONTROL_DB_PASSWORD" not in two


def test_production_docs_match_generated_bundle_workflow() -> None:
    root = Path(__file__).resolve().parents[2]
    quick = (root / "docs/deployment/production-quick-start.md").read_text(encoding="utf-8")
    reference = (root / "docs/deployment/production-fleet.md").read_text(encoding="utf-8")
    assert reference.count("```mermaid") >= 7
    assert "git clone https://github.com/CDNFoundry/CDNFoundry.git" in quick
    assert "starter-fleet.json" in quick
    assert "--config fleet.json" in quick
    assert "the first four" in quick
    assert "Each PoP management name points to its own host" in quick
    assert "edge-control.ops.example.com" in quick
    assert "curl --fail --show-error https://control.ops.example.com/api/health" in quick
    assert "curl --fail --show-error https://control.ops.example.com/api/ready" in quick
    assert "ERR_SSL_PROTOCOL_ERROR" in quick
    assert "php artisan cdnf:admin:create" in quick
    assert "https://control.ops.example.com/admin" in quick
    assert "password twice without placing it in shell history" in quick
    assert "click the red _Save DNS identity and queue update_ button" in quick
    assert "EDGE_GATEWAY_ADDRESS_MAP" in quick
    assert "EDGE_ID=11111111-2222-3333-4444-555555555555" in quick
    assert "EDGE_BOOTSTRAP_TOKEN=the-one-time-token" in quick
    assert "No second bundle transfer" in quick
    assert "--profile edge up -d" in " ".join(quick.split())
    assert "local SQLite store" in reference
    assert "never uses the control-plane" in reference
    assert "docker compose down -v" in quick


def test_multi_region_json_example_builds_complete_fleet(source_repo: Path, tmp_path: Path) -> None:
    import shutil
    import subprocess

    patch_root = Path(__file__).resolve().parents[2]
    shutil.copytree(patch_root / "scripts", source_repo / "scripts", dirs_exist_ok=True)
    example_target = source_repo / "deploy/production/examples/multi-region-fleet.json"
    example_target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(patch_root / "deploy/production/examples/multi-region-fleet.json", example_target)
    state_dir = tmp_path / "multi-region-state"
    subprocess.run(
        [str(source_repo / "scripts/cdnfoundry-fleet"), "--config", str(example_target),
         "--state-dir", str(state_dir), "--output-dir", str(state_dir / "bundles"),
         "--repo-root", str(source_repo), "--non-interactive", "setup"],
        cwd=source_repo, check=True, text=True, capture_output=True,
    )
    state = json.loads((state_dir / "fleet.json").read_text(encoding="utf-8"))
    assert len(state["nodes"]) == 18
    assert len([n for n in state["nodes"].values() if n["role"] == "dns"]) == 4
    assert len([n for n in state["nodes"].values() if n["role"] == "edge"]) == 10
    assert len([n for n in state["nodes"].values() if n["role"] == "monitoring"]) == 3
    assert len([p for p in (state_dir / "bundles").iterdir() if p.is_dir() and not p.name.endswith(".previous")]) == 18



def test_compose_loader_supports_reset_and_override_tags(tmp_path: Path) -> None:
    from cdnfoundry_fleet.compose import load_yaml, merge_compose

    base_path = tmp_path / "base.yml"
    overlay_path = tmp_path / "overlay.yml"
    base_path.write_text(
        "services:\n  app:\n    command: [old]\n    ports: [80:80]\n    environment:\n      OLD: value\n",
        encoding="utf-8",
    )
    overlay_path.write_text(
        "services:\n  app:\n    command: !override [new]\n    ports: !reset []\n    environment: !override\n      NEW: value\n",
        encoding="utf-8",
    )
    merged = merge_compose(load_yaml(base_path), load_yaml(overlay_path))
    assert merged["services"]["app"]["command"] == ["new"]
    assert merged["services"]["app"]["ports"] == []
    assert merged["services"]["app"]["environment"] == {"NEW": "value"}


def test_control_monitoring_bundle_uses_project_pki_contract(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.140"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "colocated", "host": None})
        store.configure_feature(
            store.load(),
            "logs",
            {"mode": "centralized", "host": "control-1", "endpoint": None},
        )
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    bundle = output / "control-1"
    env = env_values(bundle / ".env.prod")
    assert env["EDGE_IDENTITY_CA_CERTIFICATE"] == "./pki/edge-identity-ca.crt"
    assert env["EDGE_IDENTITY_CA_PRIVATE_KEY"] == "./pki/edge-identity-ca.key"
    assert "PDNS_CA_CERTIFICATE" not in env, "the primary's API is plain HTTP on the private control network"
    assert env["EDGE_CONTROL_SERVER_CERTIFICATE"] == "./pki/node.crt"
    assert env["CLICKHOUSE_URL"] == "http://clickhouse:8123"
    assert env["LOKI_ENDPOINT"] == "http://loki:3100"
    assert (bundle / "pki/edge-identity-ca.crt").exists()
    assert (bundle / "pki/edge-identity-ca.key").exists()
    assert (bundle / "pki/edge-server-ca.crt").exists()
    certificate = subprocess.run(
        ["openssl", "x509", "-in", str(bundle / "pki/node.crt"), "-noout", "-ext", "subjectAltName"],
        check=True, text=True, capture_output=True,
    ).stdout
    assert "DNS:edge-control.ops.example.com" in certificate
    readme = (bundle / "README.md").read_text(encoding="utf-8")
    assert re.search(r"(?<![\w.-])edge-control\.ops\.example\.com(?![\w.-])", readme)


    assert "https://control.ops.example.com/api/ready" in readme
    assert "https://control.ops.example.com/health" in readme
    assert "php artisan cdnf:admin:create" in readme
    compose = yaml.safe_load((bundle / "compose.yml").read_text(encoding="utf-8"))
    assert "core" in compose["services"]
    assert "clickhouse" in compose["services"]
    assert "prometheus" in compose["services"]
    assert "LOG_AUTH_TOKEN" in compose["services"]["log-collector"]["environment"]
    collector = compose["services"]["log-collector"]
    assert collector["command"] == ["--config", "/etc/vector/operational.yaml"]
    assert all("generated-node" not in str(volume) for volume in collector["volumes"])
    assert "type: journald" not in (bundle / "docker/vector/operational.yaml").read_text(encoding="utf-8")
    assert yaml.safe_load(bundle.joinpath("generated/prometheus-edge-targets.yml").read_text(encoding="utf-8")) == []
    log_targets = yaml.safe_load(bundle.joinpath("generated/prometheus-log-targets.yml").read_text(encoding="utf-8"))
    node_targets = yaml.safe_load(bundle.joinpath("generated/prometheus-node-targets.yml").read_text(encoding="utf-8"))
    assert log_targets[0]["labels"]["node"] == "control-1"
    assert log_targets[0]["targets"] == ["log-collector:9599"]
    assert node_targets[0]["targets"] == ["node-exporter:9100"]
    assert env["LOG_METRICS_BIND"] == "0.0.0.0:9599"
    assert env["LOG_AUTH_TOKEN"]


def test_monitoring_bundle_probes_every_pop_and_nameserver_over_both_ip_versions(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.140"))
    add(store, {**node("pop-fra", "edge", "192.0.2.51", region="eu"), "public_ipv6": "2001:db8::51"})
    add(store, node("dns-sin", "dns", "192.0.2.52", region="apac"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "colocated", "host": None})
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load())
    generated = output / "control-1/generated"

    probes = yaml.safe_load((generated / "prometheus-probe-targets.yml").read_text(encoding="utf-8"))
    by_pop = {(group["labels"]["pop"], group["labels"]["probe"], group["labels"]["ip_version"]): group["targets"][0] for group in probes}
    assert by_pop[("pop-fra", "http", "4")] == "http://192.0.2.51/"
    assert by_pop[("pop-fra", "http", "6")] == "http://[2001:db8::51]/"
    assert by_pop[("pop-fra", "tcp", "6")] == "[2001:db8::51]:443"
    assert by_pop[("dns-sin", "dns_udp", "4")] == "192.0.2.52:53"
    assert ("dns-sin", "dns_tcp", "4") in by_pop
    assert not any(pop == "dns-sin" and probe in {"http", "tcp"} for pop, probe, _ in by_pop)
    assert not any(pop == "control-1" for pop, _, _ in by_pop)

    collectors = yaml.safe_load((generated / "prometheus-vector-targets.yml").read_text(encoding="utf-8"))
    assert sorted(group["labels"]["node"] for group in collectors) == ["dns-sin", "pop-fra"]
    assert all(group["targets"][0].endswith(":9598") for group in collectors)
    assert env_values(output / "control-1/.env.prod")["VECTOR_METRICS_BIND"] == "0.0.0.0:9598"


def test_real_control_bundle_serves_scheduled_public_health(store: FleetState, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.140"))
    output = tmp_path / "real-bundles"
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="control-1")
    bundle = output / "control-1"
    compose = yaml.safe_load((bundle / "compose.yml").read_text(encoding="utf-8"))
    env = env_values(bundle / ".env.prod")
    assert "scheduler" in compose["services"]
    assert "web" in compose["services"]
    assert "CDNF_CORE_IMAGE" in env
    assert "CDNF_WEB_IMAGE" in env
    assert "https://control.ops.example.com/health" in (bundle / "README.md").read_text(encoding="utf-8")


def test_real_edge_bundle_carries_runtime_security_configuration(store: FleetState, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.140"))
    add(store, node("edge-1", "dns-edge", "192.0.2.141"))
    output = tmp_path / "real-bundles"
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="edge-1")
    bundle = output / "edge-1"
    compose = yaml.safe_load((bundle / "compose.yml").read_text(encoding="utf-8"))
    assert compose["volumes"]["edge-runtime-memory"]["driver_opts"]["type"] == "tmpfs"
    assert compose["services"]["cell-01"]["environment"]["EDGE_REQUIRE_MEMORY_TLS"] == "true"
    assert compose["services"]["edge-agent"]["environment"]["EDGE_STATE_ENCRYPTION_KEY_FILE"] == "/run/secrets/edge-state-encryption.key"
    assert not (bundle / "pki/node.key").exists()
    assert "DNS_API_SERVER_PRIVATE_KEY" not in env_values(bundle / ".env.prod")
    assert "MaxQPSIPRule" in (bundle / "docker/dnsdist/dnsdist.conf").read_text(encoding="utf-8")
    assert "security_edge_events" in (REPO_PATCH / "docker/vector/vector.yaml").read_text(encoding="utf-8")
    assert "CDNF_EDGE_RUNTIME_IMAGE" in env_values(bundle / ".env.prod")
    assert "traffic_limits" in (REPO_PATCH / "docker/nginx/edge-runtime.conf").read_text(encoding="utf-8")


def test_dedicated_monitoring_uses_private_local_and_stable_remote_clickhouse_urls(
    store: FleetState, source_repo: Path, tmp_path: Path
) -> None:
    add(store, {**node("control-1", "control", "192.0.2.145"), "extra_env": {
        "DB_HOST": "postgres.ops.example.com", "DB_PORT": "5432", "DB_SSLMODE": "verify-full"
    }})
    add(store, node("monitor-1", "monitoring", "192.0.2.146"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "dedicated", "host": "monitor-1"})
        store.configure_feature(
            store.load(), "logs", {"mode": "centralized", "host": "monitor-1", "endpoint": None}
        )
    output = tmp_path / "bundles"
    state = store.load()
    renderer = Renderer(source_repo, store, output)
    renderer.render(state)

    assert env_values(output / "monitor-1/.env.prod")["CLICKHOUSE_URL"] == "http://clickhouse:8123"
    assert env_values(output / "monitor-1/.env.prod")["LOKI_ENDPOINT"] == "http://loki:3100"
    dedicated_env = renderer._environment(
        state, state["nodes"]["monitor-1"], {"GRAFANA_POSTGRES_HOST"}, monitoring_host=True
    )
    assert dedicated_env["GRAFANA_POSTGRES_HOST"] == "postgres.ops.example.com"
    assert renderer._clickhouse_url(state, state["nodes"]["control-1"]) == "https://telemetry.ops.example.com:8444"
    assert env_values(output / "control-1/.env.prod")["LOKI_ENDPOINT"] == "https://telemetry.ops.example.com:8444"


def test_production_log_collector_passes_auth_token_to_vector() -> None:
    from cdnfoundry_fleet.compose import load_yaml

    compose = load_yaml(REPO_PATCH / "compose.prod.yml")
    assert compose["services"]["log-collector"]["environment"]["LOG_AUTH_TOKEN"] == (
        "${LOG_AUTH_TOKEN:?LOG_AUTH_TOKEN is required for the logs profile}"
    )
    vector = (REPO_PATCH / "docker/vector/operational.yaml").read_text(encoding="utf-8")
    assert 'strategy: bearer' in vector
    assert 'token: "${LOG_AUTH_TOKEN}"' in vector
    assert 'header Authorization "Bearer {$LOG_AUTH_TOKEN}"' in (
        REPO_PATCH / "deploy/production/Caddyfile.telemetry"
    ).read_text(encoding="utf-8")


def test_production_gateways_are_dual_homed_for_ingress_and_private_backends() -> None:
    from cdnfoundry_fleet.compose import load_yaml

    compose = load_yaml(REPO_PATCH / "compose.prod.yml")
    assert "dns-api" not in compose["services"], "the per-host DNS API gateway is gone"
    assert set(compose["services"]["pdns-primary"]["networks"]) == {"ingress", "control", "dns-private"}
    assert set(compose["services"]["dnsdist"]["networks"]) == {"ingress", "dns-private"}
    assert set(compose["services"]["telemetry-gateway"]["networks"]) == {"ingress", "telemetry"}
    assert compose["networks"]["dns-private"]["internal"] is True
    assert compose["networks"]["telemetry"]["internal"] is True


def test_production_edge_gateway_keeps_narrow_privileged_port_capability() -> None:
    from cdnfoundry_fleet.compose import load_yaml

    compose = load_yaml(REPO_PATCH / "compose.prod.yml")
    gateway = compose["services"]["edge-gateway"]
    assert gateway["network_mode"] == "host"
    assert gateway["cap_drop"] == ["ALL"]
    assert gateway["cap_add"] == ["NET_BIND_SERVICE"]

    dockerfile = (REPO_PATCH / "edge-gateway/Dockerfile").read_text(encoding="utf-8")
    assert "setcap cap_net_bind_service=+ep /usr/local/bin/edge-gateway" in dockerfile
    assert "USER gateway" in dockerfile


def test_pdns_activation_repairs_interrupted_schema_and_reconciles_password() -> None:
    import re

    from cdnfoundry_fleet.compose import load_yaml

    schema = (REPO_PATCH / "docker/postgres/pdns-schema.sql").read_text(encoding="utf-8")
    assert not re.search(r"^CREATE TABLE (?!IF NOT EXISTS)", schema, re.MULTILINE)
    assert not re.search(r"^CREATE (?:UNIQUE )?INDEX (?!IF NOT EXISTS)", schema, re.MULTILINE)

    helper = (REPO_PATCH / "docker/postgres/ensure-pdns-runtime.sh").read_text(encoding="utf-8")
    assert "-f /docker-entrypoint-initdb.d/10-schema.sql" in helper
    assert "ALTER ROLE pdns PASSWORD :'new_password';" in helper
    assert "set -x" not in helper

    compose = load_yaml(REPO_PATCH / "compose.prod.yml")
    assert (
        "./docker/postgres/ensure-pdns-runtime.sh:/usr/local/bin/ensure-pdns-runtime.sh:ro"
        in compose["services"]["pdns-db"]["volumes"]
    )


def test_dedicated_monitoring_fails_closed_without_external_control_database(
    store: FleetState, source_repo: Path, tmp_path: Path
) -> None:
    add(store, node("control-1", "control", "192.0.2.147"))
    add(store, node("monitor-1", "monitoring", "192.0.2.148"))
    monitor = store.load()["nodes"]["monitor-1"]
    renderer = Renderer(source_repo, store, tmp_path / "bundles")
    with pytest.raises(RenderError, match="externally reachable control PostgreSQL"):
        renderer._environment(
            store.load(), monitor, {"GRAFANA_POSTGRES_HOST"}, monitoring_host=True
        )


def test_a_monitoring_role_node_is_refused_while_monitoring_is_colocated(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.147"))
    add(store, node("monitor-1", "monitoring", "192.0.2.148"))
    assert store.load()["features"]["monitoring"]["mode"] != "dedicated"
    with pytest.raises(RenderError, match="configure-monitoring --mode dedicated --host monitor-1"):
        Renderer(source_repo, store, tmp_path / "bundles")._render_node(
            {**store.load(), "features": {**store.load()["features"], "monitoring": {"mode": "colocated"}}}, store.load()["nodes"]["monitor-1"]
        )


def test_edge_bundle_has_control_url_and_server_ca(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.141"))
    add(store, node("edge-1", "edge", "192.0.2.142"))
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load(), node_name="edge-1")
    env = env_values(output / "edge-1/.env.prod")
    assert env["EDGE_CONTROL_URL"] == "https://edge-control.ops.example.com:8443"
    assert env["EDGE_CONTROL_CA_CERTIFICATE"] == "./pki/edge-server-ca.crt"
    assert (output / "edge-1/pki/edge-server-ca.crt").exists()


def test_setup_command_generates_control_monitoring_fleet(source_repo: Path, tmp_path: Path) -> None:
    import subprocess

    cli = Path(__file__).resolve().parents[2] / "scripts/cdnfoundry-fleet"
    state_dir = tmp_path / "setup-state"
    output_dir = tmp_path / "setup-bundles"
    result = subprocess.run(
        [
            str(cli),
            "--state-dir", str(state_dir),
            "--output-dir", str(output_dir),
            "--repo-root", str(source_repo),
            "setup",
            "--operator-domain", "ops.example.com",
            "--platform-domain", "example.net",
            "--release", "v1.2.1",
            "--preset", "control-monitoring",
            "--control-ipv4", "192.0.2.150",
            "--non-interactive",
        ],
        check=True,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )
    assert "Generated 1 node bundle" in result.stdout
    assert (output_dir / "control-1/compose.yml").exists()
    state = json.loads((state_dir / "fleet.json").read_text(encoding="utf-8"))
    assert state["features"]["monitoring"]["mode"] == "colocated"
    assert state["features"]["logs"]["mode"] == "centralized" and state["features"]["logs"]["host"] == "control-1"


def test_status_and_doctor_are_actionable(source_repo: Path, tmp_path: Path) -> None:
    import subprocess

    cli = REPO_PATCH / "scripts/cdnfoundry-fleet"
    state_dir = tmp_path / "status-state"
    output_dir = tmp_path / "status-bundles"
    common = [
        str(cli),
        "--state-dir", str(state_dir),
        "--output-dir", str(output_dir),
        "--repo-root", str(source_repo),
    ]
    subprocess.run(
        common
        + [
            "setup",
            "--operator-domain", "ops.example.com",
            "--platform-domain", "example.net",
            "--release", "v1.2.1",
            "--preset", "control-monitoring",
            "--control-ipv4", "192.0.2.161",
            "--non-interactive",
        ],
        check=True,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )
    status = subprocess.run(common + ["status"], check=True, text=True, stdout=subprocess.PIPE)
    assert "Monitoring: colocated" in status.stdout
    assert "control-1: control" in status.stdout
    # A node without stored SSH access cannot be checked: doctor says so and names the command that fixes it.
    doctor = subprocess.run(common + ["doctor"], check=False, text=True, stdout=subprocess.PIPE)
    assert doctor.returncode == 3
    assert "FAIL  control-1: SSH access stored" in doctor.stdout and "run node-ssh" in doctor.stdout
    assert "Doctor result: problems found" in doctor.stdout


def test_optional_extra_env_is_preserved_for_manual_edge_registration(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.170"))
    payload = node("edge-1", "edge", "192.0.2.171")
    payload["extra_env"] = {
        "EDGE_ID": "11111111-2222-3333-4444-555555555555",
        "EDGE_BOOTSTRAP_TOKEN": "one-time-token",
        "EDGE_GATEWAY_ADDRESS_MAP": '{"198.51.100.10":"198.51.100.10"}',
    }
    add(store, payload)
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load(), node_name="edge-1")
    env = env_values(output / "edge-1/.env.prod")
    assert env["EDGE_ID"] == "11111111-2222-3333-4444-555555555555"
    assert env["EDGE_BOOTSTRAP_TOKEN"] == "one-time-token"
    assert json.loads(env["EDGE_GATEWAY_ADDRESS_MAP"]) == {"198.51.100.10": "198.51.100.10"}


def test_dedicated_usage_database_reaches_the_control_bundle_with_its_password_from_the_vault(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    control = node("control-1", "control", "192.0.2.180")
    control["extra_env"] = {"USAGE_DB_HOST": "usage-db.example.net", "USAGE_DB_PORT": "5433"}
    add(store, control)
    store.write_secret("usage-db-password", "generated-usage-password", node="control-1")
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="control-1")
    env = env_values(output / "control-1/.env.prod")
    assert env["USAGE_DB_HOST"] == "usage-db.example.net"
    assert env["USAGE_DB_PORT"] == "5433"
    assert env["USAGE_DB_PASSWORD"] == "generated-usage-password"
    compose = yaml.safe_load((output / "control-1/compose.yml").read_text(encoding="utf-8"))
    assert compose["services"]["migrate"]["environment"]["USAGE_DB_HOST"] == "${USAGE_DB_HOST:-}"
    assert "php artisan cdnf:usage:migrate" in " ".join(compose["services"]["migrate"]["command"])


def test_a_colocated_control_bundle_carries_no_usage_database_values(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.181"))
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="control-1")
    env = env_values(output / "control-1/.env.prod")
    assert not [key for key in env if key.startswith("USAGE_DB_")]


def test_inspected_edge_host_gateway_is_embedded_in_rendered_bundle(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.174"))
    edge = node("edge-1", "edge", "192.0.2.175")
    edge["extra_env"] = {"EDGE_HOST_GATEWAY_IPV4": "172.18.0.1"}
    add(store, edge)
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load(), node_name="edge-1")
    compose = yaml.safe_load((output / "edge-1/compose.yml").read_text(encoding="utf-8"))
    assert compose["services"]["edge-agent"]["extra_hosts"] == ["host-gateway:172.18.0.1"]
    real_output = tmp_path / "real-bundles"
    Renderer(REPO_PATCH, store, real_output).render(store.load(), node_name="edge-1")
    real_compose = yaml.safe_load((real_output / "edge-1/compose.yml").read_text(encoding="utf-8"))
    assert real_compose["services"]["edge-agent"]["extra_hosts"] == ["host-gateway:172.18.0.1"]

    for invalid in ("0.0.0.0", "127.0.0.1", "169.254.1.1", "2001:db8::1", "8.8.8.8"):
        candidate = node("edge-2", "edge", "192.0.2.176")
        candidate["extra_env"] = {"EDGE_HOST_GATEWAY_IPV4": invalid}
        with pytest.raises(ValidationError, match="EDGE_HOST_GATEWAY_IPV4"):
            add(store, candidate)


def test_edge_registration_command_uses_protected_token_file(source_repo: Path, tmp_path: Path) -> None:
    import subprocess

    cli = REPO_PATCH / "scripts/cdnfoundry-fleet"
    state_dir = tmp_path / "edge-registration-state"
    output_dir = tmp_path / "edge-registration-bundles"
    common = [
        str(cli),
        "--state-dir", str(state_dir),
        "--output-dir", str(output_dir),
        "--repo-root", str(source_repo),
    ]
    subprocess.run(
        common + [
            "init", "--operator-domain", "ops.example.com", "--platform-domain", "example.net",
            "--release", "v1.2.1", "--non-interactive",
        ],
        check=True,
    )
    subprocess.run(
        common + [
            "add-node", "--node", "control-1", "--role", "control", "--region", "global",
            "--location", "primary", "--public-ipv4", "192.0.2.172", "--non-interactive",
        ],
        check=True,
    )
    subprocess.run(
        common + [
            "add-node", "--node", "edge-1", "--role", "dns-edge", "--region", "eu",
            "--location", "ams", "--public-ipv4", "192.0.2.173", "--non-interactive",
        ],
        check=True,
    )
    token_file = tmp_path / "bootstrap-token"
    token_file.write_text("protected-one-time-token\n", encoding="utf-8")
    token_file.chmod(0o600)
    subprocess.run(
        common + [
            "configure-edge-registration", "--node", "edge-1",
            "--edge-id", "11111111-2222-3333-4444-555555555555",
            "--bootstrap-token-file", str(token_file), "--non-interactive",
        ],
        check=True,
    )
    subprocess.run(
        common + [
            "update-node", "--node", "edge-1",
            "--extra-env", 'EDGE_GATEWAY_ADDRESS_MAP={"192.0.2.173":"192.0.2.173"}',
            "--non-interactive",
        ],
        check=True,
    )
    subprocess.run(common + ["render", "--node", "edge-1"], check=True)
    env = env_values(output_dir / "edge-1/.env.prod")
    assert env["EDGE_ID"] == "11111111-2222-3333-4444-555555555555"
    assert env["EDGE_BOOTSTRAP_TOKEN"] == "protected-one-time-token"
    assert env["EDGE_RUNTIME_TLS_CERTIFICATE"] == "/dev/shm/cdnfoundry/edge-runtime.crt"
    assert env["EDGE_RUNTIME_TLS_PRIVATE_KEY"] == "/dev/shm/cdnfoundry/edge-runtime.key"
    assert env["EDGE_STATE_ENCRYPTION_KEY_FILE"] == "/dev/shm/cdnfoundry/edge-state-encryption.key"
    assert "DNS_API_SERVER_PRIVATE_KEY" not in env
    assert json.loads(env["EDGE_GATEWAY_ADDRESS_MAP"]) == {"192.0.2.173": "192.0.2.173"}
    validation = (output_dir / "edge-1/validate.sh").read_text(encoding="utf-8")
    assert "stat -f -c '%T'" in validation
    assert "certificate_public" in validation
    assert "Do not copy" in (output_dir / "edge-1/README.md").read_text(encoding="utf-8")
    edge_compose = yaml.safe_load((output_dir / "edge-1/compose.yml").read_text(encoding="utf-8"))
    assert edge_compose["volumes"]["edge-runtime-memory"]["driver_opts"]["type"] == "tmpfs"
    start = (output_dir / "edge-1/start.sh").read_text(encoding="utf-8")
    assert "docker compose --env-file .env.prod --profile dns --profile edge up -d --wait" in start
    assert "scrub_bootstrap_token" not in start
    secret_path = state_dir / "secrets/nodes/edge-1/edge-bootstrap-token"
    assert stat.S_IMODE(secret_path.stat().st_mode) == 0o600

    subprocess.run(common + ["clear-edge-bootstrap-token", "--node", "edge-1", "--non-interactive"], check=True)
    subprocess.run(common + ["render", "--node", "edge-1"], check=True)
    env = env_values(output_dir / "edge-1/.env.prod")
    assert env["EDGE_ID"] == "11111111-2222-3333-4444-555555555555"
    assert "EDGE_BOOTSTRAP_TOKEN" not in env
    assert not secret_path.exists()


def test_remote_control_postgres_removes_embedded_database(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    payload = node("control-1", "control", "192.0.2.174")
    payload["extra_env"] = {
        "DB_HOST": "postgres.internal.example",
        "DB_PORT": "5432",
        "DB_SSLMODE": "verify-full",
    }
    add(store, payload)
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "colocated", "host": None})
    output = tmp_path / "bundles"
    Renderer(source_repo, store, output).render(store.load(), node_name="control-1")
    compose = yaml.safe_load((output / "control-1/compose.yml").read_text(encoding="utf-8"))
    assert "control-db" not in compose["services"]
    for service in compose["services"].values():
        depends = service.get("depends_on", {})
        if isinstance(depends, dict):
            assert "control-db" not in depends
        elif isinstance(depends, list):
            assert "control-db" not in depends
    env = env_values(output / "control-1/.env.prod")
    assert env["DB_HOST"] == "postgres.internal.example"
    assert env["DB_PORT"] == "5432"
    assert env["DB_SSLMODE"] == "verify-full"
    assert env["GRAFANA_POSTGRES_HOST"] == "postgres.internal.example"
    assert env["GRAFANA_POSTGRES_PROVISION_HOST"] == "postgres.internal.example"
    start = (output / "control-1/start.sh").read_text(encoding="utf-8")
    assert "up -d --wait --wait-timeout 180 redis" in start
    assert "up -d --wait --wait-timeout 180 control-db redis" not in start


def test_set_secret_replaces_external_database_password(source_repo: Path, tmp_path: Path) -> None:
    import subprocess

    cli = REPO_PATCH / "scripts/cdnfoundry-fleet"
    state_dir = tmp_path / "secret-state"
    common = [str(cli), "--state-dir", str(state_dir), "--repo-root", str(source_repo)]
    subprocess.run(
        common + [
            "init", "--operator-domain", "ops.example.com", "--platform-domain", "example.net",
            "--release", "v1.2.1", "--non-interactive",
        ],
        check=True,
    )
    password_file = tmp_path / "postgres-password"
    password_file.write_text("remote-database-password\n", encoding="utf-8")
    password_file.chmod(0o600)
    subprocess.run(
        common + [
            "set-secret", "--secret", "control-db-password", "--from-file", str(password_file),
            "--non-interactive",
        ],
        check=True,
    )
    stored = state_dir / "secrets/global/control-db-password"
    assert stored.read_text(encoding="utf-8").strip() == "remote-database-password"
    assert stat.S_IMODE(stored.stat().st_mode) == 0o600


def test_starter_json_example_builds_control_and_two_combined_pops(source_repo: Path, tmp_path: Path) -> None:
    import shutil
    import subprocess

    shutil.copytree(REPO_PATCH / "scripts", source_repo / "scripts", dirs_exist_ok=True)
    target = source_repo / "deploy/production/examples/starter-fleet.json"
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(REPO_PATCH / "deploy/production/examples/starter-fleet.json", target)
    state_dir = tmp_path / "three-node-state"
    subprocess.run(
        [str(source_repo / "scripts/cdnfoundry-fleet"), "--config", str(target),
         "--state-dir", str(state_dir), "--output-dir", str(state_dir / "bundles"),
         "--repo-root", str(source_repo), "--non-interactive", "setup"],
        cwd=source_repo, check=True, text=True, capture_output=True,
    )
    state = json.loads((state_dir / "fleet.json").read_text(encoding="utf-8"))
    assert len(state["nodes"]) == 3
    assert len([n for n in state["nodes"].values() if n["role"] == "control"]) == 1
    assert len([n for n in state["nodes"].values() if n["role"] == "dns-edge"]) == 2
    assert state["features"]["monitoring"]["mode"] == "colocated"
    assert state["features"]["logs"]["host"] == "control-1"

    app_key = env_values(state_dir / "bundles/control-1/.env.prod")["APP_KEY"]
    assert app_key.startswith("base64:")
    assert len(base64.b64decode(app_key.removeprefix("base64:"), validate=True)) == 32


def test_quick_starts_document_json_setup_mtls_and_remote_postgres() -> None:
    root = Path(__file__).resolve().parents[2]
    small = (root / "docs/deployment/production-quick-start.md").read_text(encoding="utf-8")
    multi_region = (root / "docs/deployment/production-quick-start-multi-region.md").read_text(encoding="utf-8")
    assert "EDGE_ID=" in small
    assert "EDGE_BOOTSTRAP_TOKEN=" in small
    assert "No second bundle transfer" in small
    assert "starter-fleet.json" in small
    assert "multi-region-fleet.json" in multi_region
    assert "four authoritative DNS nodes" in multi_region
    assert "ten edge nodes" in multi_region
    assert "three monitoring-role nodes" in multi_region
    assert "remote PostgreSQL" in multi_region
    assert "set-secret --from-file" in multi_region


def test_production_compose_uses_env_file_contract_and_control_has_mmdb_updater() -> None:
    root = Path(__file__).resolve().parents[2]
    compose_text = (root / "compose.prod.yml").read_text(encoding="utf-8")
    for overlay in (root / "deploy/production").glob("*.yml"):
        compose_text += overlay.read_text(encoding="utf-8")
    assert "${" in compose_text
    # Only these optional settings may fall back to a documented default; everything else must come from the env file.
    optional_defaults = ("${CORS_ALLOWED_ORIGINS:-}", "${CONTENT_SECURITY_POLICY:-enforce}",
                         "${EDGE_CELL_CPUS:-1}", "${EDGE_CELL_MEMORY:-512m}", "${EDGE_CACHE_MAX_SIZE:-}",
                         "${EDGE_AGENT_CPUS:-1}", "${EDGE_AGENT_MEMORY:-1g}", "${EDGE_GATEWAY_CPUS:-2}", "${EDGE_GATEWAY_MEMORY:-1g}", "${EDGE_USAGE_COUNTERS_DISABLED:-false}", "${UPLOAD_SCANNER_CPUS:-1}", "${UPLOAD_SCANNER_MEMORY:-3g}",
                         # The pinned scanner, which a component update replaces on its own.
                         "${CDNF_UPLOAD_SCANNER_IMAGE:-clamav/clamav@sha256:918b668d446b43590ab99ed418b987b38dd8785a938a8d6e15f6836961458a83}",
                         # The dedicated usage database is optional: unset, usage stays on the control database.
                         "${USAGE_DB_HOST:-}", "${USAGE_DB_PORT:-5432}", "${USAGE_DB_DATABASE:-cdnfoundry_usage}", "${USAGE_DB_USERNAME:-cdnfoundry_usage}",
                         "${USAGE_DB_PASSWORD:-}", "${USAGE_DB_SSLMODE:-verify-full}", "${USAGE_DB_SSLROOTCERT:-/run/secrets/usage-db-ca.crt}",
                         "${USAGE_DB_CA_FILE:-./pki/edge-server-ca.crt}",
                         # An administrator can point the control database at a remote server; these are the in-fleet defaults.
                         "${DB_DATABASE:-cdnf}", "${DB_USERNAME:-cdnf}", "${DB_SSLROOTCERT:-}", "${DB_CA_FILE:-./pki/edge-server-ca.crt}",
                         "${GRAFANA_POSTGRES_SSLROOTCERT:-}", "${GRAFANA_USAGE_POSTGRES_SSLROOTCERT:-}",
                         "${GRAFANA_USAGE_PROVISION_HOST:-}", "${GRAFANA_USAGE_PROVISION_PORT:-5432}", "${GRAFANA_USAGE_PROVISION_DATABASE:-}",
                         "${GRAFANA_USAGE_PROVISION_USER:-}", "${GRAFANA_USAGE_PROVISION_PASSWORD:-}", "${GRAFANA_USAGE_PROVISION_SSLMODE:-verify-full}")
    unexplained = compose_text
    for allowed in optional_defaults:
        unexplained = unexplained.replace(allowed, "")
    assert ":-" not in unexplained
    assert "${CDNF_CORE_IMAGE:?" in compose_text
    assert "grafana/grafana:12.4.11@sha256:" in compose_text
    assert "${CDNF_GRAFANA_IMAGE" not in compose_text
    assert "ghcr.io/cdnfoundry/cdnfoundry-core:${CDNF_RELEASE" not in compose_text

    compose = yaml.safe_load((root / "compose.prod.yml").read_text(encoding="utf-8"))
    updater = compose["services"]["mmdb-updater"]
    assert set(updater["profiles"]) == {"control", "dns", "edge"}
    assert "mmdb-updater" in compose["services"]["core"]["depends_on"]


def test_setup_config_rejects_unknown_fields(source_repo: Path, tmp_path: Path) -> None:
    import subprocess

    config = tmp_path / "fleet.json"
    config.write_text(json.dumps({
        "global": {
            "operator_domain": "ops.example.com",
            "platform_domain": "example.net",
            "release": "v1.2.1",
        },
        "nodes": [{
            "name": "control-1", "role": "control", "region": "global", "location": "primary",
            "public_ipv4": "192.0.2.10", "public_ip4": "192.0.2.11",
        }],
    }), encoding="utf-8")
    result = subprocess.run(
        [str(REPO_PATCH / "scripts/cdnfoundry-fleet"), "--config", str(config),
         "--state-dir", str(tmp_path / "state"), "--output-dir", str(tmp_path / "bundles"),
         "--repo-root", str(source_repo), "--non-interactive", "setup"],
        text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
    )
    assert result.returncode == 3
    assert "Unknown node 0 field(s): public_ip4" in result.stderr


def test_literal_environment_survives_real_compose_and_adoption(tmp_path: Path) -> None:
    from cdnfoundry_fleet.common import quote_env
    from cdnfoundry_fleet.cli import parse_env
    values = {'TOKEN': 'fixture-$CDNF_AUDIT_UNSET-${HOME}-value',
              'QUOTED': "fixture 'quoted' # value", 'SLASH': r'fixture\path\\name',
              'DOUBLE': 'fixture "text"', 'EMPTY': ''}
    env = tmp_path / '.env.prod'
    env.write_text(''.join(f'{key}={quote_env(value)}\n' for key, value in values.items()))
    compose = tmp_path / 'compose.yml'
    compose.write_text(yaml.safe_dump({'services': {'probe': {'image': 'postgres@sha256:9a8afca54e7861fd90fab5fdf4c42477a6b1cb7d293595148e674e0a3181de15', 'environment': {key: '${'+key+'}' for key in values}}}}))
    result = subprocess.run(['docker', 'compose', '--env-file', str(env), '-f', str(compose), 'config', '--format', 'json'], check=True, capture_output=True, text=True)
    # Compose config escapes literal dollars for reserialization. Observe the
    # actual container environment rather than mistaking $$ output for mutation.
    actual = subprocess.run(['docker', 'compose', '--env-file', str(env), '-f', str(compose), 'run', '--rm', '--no-deps', '--entrypoint', 'env', 'probe', '-0'], check=True, capture_output=True)
    environment = dict(item.decode().split('=', 1) for item in actual.stdout.split(b'\0') if item)
    assert {key: environment[key] for key in values} == values
    assert parse_env(env) == values


def test_incomplete_ca_preserves_surviving_private_key(tmp_path: Path) -> None:
    from cdnfoundry_fleet.certs import PKI
    pki = PKI(tmp_path / 'pki')
    pki.ensure()
    key = pki.root / 'edge-server-ca.key'
    original = key.read_bytes()
    (pki.root / 'edge-server-ca.crt').unlink()
    with pytest.raises(RenderError, match='restore'):
        pki.ensure()
    assert key.read_bytes() == original


def test_render_failure_on_later_node_preserves_entire_active_fleet(store: FleetState, source_repo: Path, tmp_path: Path, monkeypatch) -> None:
    with store.locked():
        state = store.add_node(store.load(), node('dns-a', 'dns', '192.0.2.191'))
        state = store.add_node(state, node('dns-b', 'dns', '192.0.2.192'))
    renderer = Renderer(source_repo, store, tmp_path / 'bundles')
    renderer.render(state)
    def snapshot():
        return {str(path.relative_to(renderer.output_dir)): path.read_bytes() for path in renderer.output_dir.rglob('*') if path.is_file()}
    previous = snapshot()
    original = renderer._render_node
    def fail_later(state, candidate):
        if candidate['name'] == 'dns-b':
            raise RenderError('injected later-node failure')
        return original(state, candidate)
    monkeypatch.setattr(renderer, '_render_node', fail_later)
    with pytest.raises(RenderError, match='injected'):
        renderer.render(state)
    assert snapshot() == previous


def test_json_status_never_prints_extra_environment_credentials(store: FleetState, capsys) -> None:
    from cdnfoundry_fleet.cli import _status
    state = store.load()
    state['nodes']['fixture'] = {'extra_env': {'DB_URL': 'postgres://private-fixture-secret', 'CUSTOM_TOKEN': 'fixture-token'}}
    _status(state, Path('/bundles'), as_json=True)
    output = capsys.readouterr().out
    assert 'private-fixture-secret' not in output
    assert 'fixture-token' not in output
    assert '<redacted>' in output


def test_post_exchange_fsync_failure_retains_recovery_generation(store: FleetState, source_repo: Path, tmp_path: Path, monkeypatch) -> None:
    import cdnfoundry_fleet.render as rendering
    with store.locked():
        state = store.add_node(store.load(), node('dns-a', 'dns', '192.0.2.191'))
    active = tmp_path / 'bundles'
    renderer = Renderer(source_repo, store, active)
    renderer.render(state)
    marker = active / 'recovery-marker'
    marker.write_text('previous usable fleet')
    before = {str(path.relative_to(active)): path.read_bytes() for path in active.rglob('*') if path.is_file()}
    def fail_sync(path):
        raise OSError('injected directory fsync failure')
    monkeypatch.setattr(rendering, 'sync_directory', fail_sync)
    with pytest.raises(OSError, match='injected'):
        renderer.render(state)
    assert active.is_dir()
    recovery = list(tmp_path.glob('.bundles.candidate-*'))
    assert len(recovery) == 1
    assert {str(path.relative_to(recovery[0])): path.read_bytes() for path in recovery[0].rglob('*') if path.is_file()} == before


def test_invalid_later_setup_node_does_not_commit_earlier_updates(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    from cdnfoundry_fleet.cli import main
    before = store.state_file.read_bytes()
    config = tmp_path / 'candidate.json'
    config.write_text(json.dumps({'nodes': [node('dns-a', 'dns', '192.0.2.210'), node('dns-b', 'dns', 'invalid-ip')]}))
    assert main(['--config', str(config), '--state-dir', str(store.state_dir), '--repo-root', str(source_repo),
                 '--output-dir', str(tmp_path / 'bundles'), '--non-interactive', 'setup']) == 3
    assert store.state_file.read_bytes() == before
    assert not store.secret_path('pdns-api-key', node='dns-a').exists()


def test_generated_validation_rejects_mutable_images_before_starting_containers(tmp_path: Path) -> None:
    # Execute the real generated script with a small Docker command boundary.
    # A mutable reference must stop before even the Caddy validation container.
    from cdnfoundry_fleet.render import Renderer
    script = Renderer._validate_script(None, {'role': 'dns'}, {'services': {}})
    (tmp_path / 'validate.sh').write_text(script)
    (tmp_path / '.env.prod').touch(mode=0o600)
    (tmp_path / 'pki').mkdir()
    (tmp_path / 'pki/node.key').touch(mode=0o600)
    (tmp_path / 'docker/pdns').mkdir(parents=True)
    (tmp_path / 'docker/pdns/pdns.conf').touch(mode=0o600)
    bin_dir = tmp_path / 'bin'
    bin_dir.mkdir()
    (bin_dir / 'docker').write_text('#!/bin/sh\ncase "$*" in *--images*) echo "alpine:latest";; *--quiet*) exit 0;; *) exit 99;; esac\n')
    (bin_dir / 'docker').chmod(0o700)
    result = subprocess.run(['sh', 'validate.sh'], cwd=tmp_path, env={**os.environ, 'PATH': str(bin_dir)+os.pathsep+os.environ['PATH']}, capture_output=True, text=True)
    assert result.returncode == 1
    assert 'Mutable bundle image rejected' in result.stderr


def test_setup_rejects_conflicting_global_release_without_writing(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    from cdnfoundry_fleet.cli import main
    before = store.state_file.read_bytes()
    config = tmp_path / 'candidate.json'
    config.write_text(json.dumps({'global': {'release': 'different-release'}}))
    assert main(['--config', str(config), '--state-dir', str(store.state_dir), '--repo-root', str(source_repo),
                 '--non-interactive', 'setup']) == 3
    assert store.state_file.read_bytes() == before


def test_fleet_rejects_wrong_address_families_and_string_booleans(store: FleetState) -> None:
    before = store.state_file.read_bytes()
    for field, value in [('public_ipv4', '2001:db8::1'), ('public_ipv6', '192.0.2.2'),
                         ('enabled', 'false'), ('draining', 0)]:
        payload = {**node('invalid-node', 'dns', '192.0.2.212'), field: value}
        with pytest.raises(ValidationError):
            store.add_node(store.load(), payload)
        assert store.state_file.read_bytes() == before


@pytest.mark.parametrize('command', ['setup', 'update-node'])
def test_explicit_null_clears_optional_addresses_without_resetting_omitted_fields(
    store: FleetState, source_repo: Path, tmp_path: Path, command: str,
) -> None:
    from cdnfoundry_fleet.cli import main
    addresses = {
        'public_ipv6': '2001:db8::211', 'bind_ipv6': '::',
        'monitor_ipv4': '192.0.2.212', 'monitor_ipv6': '2001:db8::212',
        'log_ipv4': '192.0.2.213', 'log_ipv6': '2001:db8::213',
    }
    with store.locked():
        with store.transaction() as candidate:
            candidate['global']['ipv6'] = True
    add(store, {**node('edge-clear', 'edge', '192.0.2.211'), **addresses})
    add(store, node('control-clear', 'control', '192.0.2.210'))
    with store.locked():
        store.configure_feature(store.load(), 'monitoring', {'mode': 'colocated', 'host': None})
    common = ['--state-dir', str(store.state_dir), '--repo-root', str(source_repo), '--non-interactive']
    assert main([*common, 'update-node', '--node', 'edge-clear', '--location', 'changed']) == 0
    current = store.load()['nodes']['edge-clear']
    assert {key: current[key] for key in addresses} == addresses
    config = tmp_path / 'clear.json'
    cleared = dict.fromkeys(addresses)
    config.write_text(json.dumps({'nodes': [{'name': 'edge-clear', **cleared}]} if command == 'setup' else {'node': cleared}))
    arguments = ['setup', '--no-render'] if command == 'setup' else ['update-node', '--node', 'edge-clear']
    assert main([*common, '--config', str(config), *arguments]) == 0
    state = store.load()
    current = state['nodes']['edge-clear']
    assert state['global']['acme_email'] == 'ops@example.com'
    assert {key: current[key] for key in addresses} == cleared
    assert current['public_ipv4'] == '192.0.2.211'
    assert current['location'] == 'changed'
    output = tmp_path / 'bundles'
    Renderer(source_repo, store, output).render(state)
    compose = yaml.safe_load((output / 'edge-clear/compose.yml').read_text())
    assert not any(str(port).startswith('[') for service in compose['services'].values() for port in service.get('ports', []))
    policy = json.loads((output / 'control-clear/generated/geo-routing-policy.json').read_text())
    assert policy['edges'][0]['ipv6'] is None


def test_ipv6_is_published_for_control_dns_and_edge_services(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    """Resolvers and PoPs that prefer IPv6 must reach DNS, the control ingress, edge-control, and the gateway."""
    with store.locked():
        with store.transaction() as candidate:
            candidate['global']['ipv6'] = True
    add(store, {**node('control-v6', 'control', '192.0.2.220'), 'public_ipv6': '2001:db8::220', 'bind_ipv6': '::'})
    add(store, {**node('edge-v6', 'edge', '192.0.2.221'), 'public_ipv6': '2001:db8::221', 'bind_ipv6': '::'})
    add(store, {**node('dns-v6', 'dns', '192.0.2.222'), 'public_ipv6': '2001:db8::222', 'bind_ipv6': '::'})
    state = store.load()
    output = tmp_path / 'bundles'
    Renderer(source_repo, store, output).render(state)

    def published(node_name: str, service: str) -> list[str]:
        compose = yaml.safe_load((output / node_name / 'compose.yml').read_text())
        return [str(port) for port in compose['services'][service].get('ports', []) if str(port).startswith('[')]

    assert any(port.endswith(':8443/tcp') for port in published('control-v6', 'edge-control'))
    assert any(':5300:' in port for port in published('control-v6', 'pdns-primary'))
    assert any(':53:' in port for port in published('dns-v6', 'dnsdist'))


def _usage_fleet(store: FleetState) -> None:
    add(store, node("control-1", "control", "192.0.2.190"))
    add(store, node("usage-1", "usage", "192.0.2.191"))


def test_a_usage_node_bundle_runs_only_the_usage_database_with_tls_and_a_closed_access_list(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    _usage_fleet(store)
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="usage-1")
    compose = yaml.safe_load((output / "usage-1/compose.yml").read_text(encoding="utf-8"))
    assert "usage-db" in compose["services"]
    assert not {"core", "control-db", "redis", "caddy", "pdns-db"} & set(compose["services"])
    database = compose["services"]["usage-db"]
    assert "ssl=on" in database["command"][-1] and "hba_file=/etc/postgresql/pg_hba.conf" in database["command"][-1]
    assert database["ports"] == ["0.0.0.0:5432:5432/tcp"]  # the test node binds the wildcard; the firewall below limits it to the fleet
    hba = (output / "usage-1/usage/pg_hba.conf").read_text(encoding="utf-8")
    assert "hostssl cdnfoundry_usage cdnfoundry_usage 192.0.2.190/32 scram-sha-256" in hba
    assert "0.0.0.0/0" not in hba
    env = env_values(output / "usage-1/.env.prod")
    assert env["USAGE_DB_PASSWORD"] == store.read_secret("usage-db-password", node="usage-1")
    assert "--profile usage" in (output / "usage-1/start.sh").read_text(encoding="utf-8")
    firewall = (output / "usage-1/firewall.sh").read_text(encoding="utf-8")
    assert "5432/tcp" in firewall
    assert (output / "usage-1/pki/node.key").exists()


def test_the_control_bundle_follows_the_usage_node_and_shares_its_password(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    _usage_fleet(store)
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load())
    env = env_values(output / "control-1/.env.prod")
    assert env["USAGE_DB_HOST"] == "192.0.2.191"
    assert env["USAGE_DB_SSLMODE"] == "verify-full"
    assert env["USAGE_DB_PASSWORD"] == store.read_secret("usage-db-password", node="usage-1")
    assert (output / "control-1/pki/edge-server-ca.crt").exists()
    # The control bundle never carries the usage server's own service or key.
    compose = yaml.safe_load((output / "control-1/compose.yml").read_text(encoding="utf-8"))
    assert "usage-db" not in compose["services"]


def test_only_one_usage_node_is_accepted_and_it_starts_before_the_control_plane(store: FleetState) -> None:
    _usage_fleet(store)
    with pytest.raises(ValidationError):
        add(store, node("usage-2", "usage", "192.0.2.192"))
    order = [group["label"] for group in Renderer.start_order(store.load())]
    assert order.index("Dedicated usage database") < order.index("Control-plane database, Valkey, migrations, and control services")


def _pem_authority(tmp_path: Path) -> Path:
    import subprocess
    key, cert = tmp_path / "ca.key", tmp_path / "ca.crt"
    subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-keyout", str(key), "-out", str(cert),
                    "-subj", "/CN=test database authority", "-days", "2"], check=True, capture_output=True)
    return cert


def test_a_remote_control_database_replaces_the_embedded_one_and_carries_its_ca(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.200"))
    store.configure_feature(store.load(), "databases", {"target": "control", "mode": "remote", "host": "db.example.net", "port": 6432,
                                                       "database": "cdnf_prod", "username": "cdnf_app", "ca_file": str(_pem_authority(tmp_path))})
    store.write_secret("control-db-password", "remote-control-password")
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="control-1")
    env = env_values(output / "control-1/.env.prod")
    assert (env["DB_HOST"], env["DB_PORT"], env["DB_DATABASE"], env["DB_USERNAME"]) == ("db.example.net", "6432", "cdnf_prod", "cdnf_app")
    assert env["DB_SSLMODE"] == "verify-full"
    assert env["DB_SSLROOTCERT"] == "/run/secrets/control-db-ca.crt"
    assert env["GRAFANA_POSTGRES_SSLROOTCERT"] == "/run/secrets/control-db-ca.crt"
    assert env["GRAFANA_POSTGRES_HOST"] == "db.example.net" and env["GRAFANA_POSTGRES_SSLMODE"] == "verify-full"
    assert env["CONTROL_DB_PASSWORD"] == "remote-control-password"
    assert (output / "control-1/databases/control-ca.crt").read_text().startswith("-----BEGIN CERTIFICATE-----")
    compose = yaml.safe_load((output / "control-1/compose.yml").read_text(encoding="utf-8"))
    assert "control-db" not in compose["services"]


def test_a_remote_usage_database_uses_its_own_password_and_leaves_control_embedded(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.201"))
    store.configure_feature(store.load(), "databases", {"target": "usage", "mode": "remote", "host": "2001:db8::50"})
    output = tmp_path / "bundles"
    with pytest.raises(RenderError, match="usage-db-password"):
        Renderer(REPO_PATCH, store, output).render(store.load(), node_name="control-1")
    store.write_secret("usage-db-password", "remote-usage-password")
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="control-1")
    env = env_values(output / "control-1/.env.prod")
    assert env["USAGE_DB_HOST"] == "2001:db8::50"
    assert env["USAGE_DB_DATABASE"] == "cdnfoundry_usage"
    assert env["USAGE_DB_PASSWORD"] == "remote-usage-password"
    assert env["USAGE_DB_SSLROOTCERT"] == "system"
    assert "DB_HOST" not in env or env["DB_HOST"] == "control-db"
    compose = yaml.safe_load((output / "control-1/compose.yml").read_text(encoding="utf-8"))
    assert "control-db" in compose["services"]


def test_both_databases_can_be_remote_and_a_node_setting_still_wins(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    control = node("control-1", "control", "192.0.2.202")
    control["extra_env"] = {"DB_PORT": "7432"}
    add(store, control)
    state = store.configure_feature(store.load(), "databases", {"target": "control", "mode": "remote", "host": "10.20.30.40"})
    store.configure_feature(state, "databases", {"target": "usage", "mode": "remote", "host": "10.20.30.41", "sslmode": "verify-ca"})
    store.write_secret("usage-db-password", "u")
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="control-1")
    env = env_values(output / "control-1/.env.prod")
    assert (env["DB_HOST"], env["DB_PORT"], env["USAGE_DB_HOST"], env["USAGE_DB_SSLMODE"]) == ("10.20.30.40", "7432", "10.20.30.41", "verify-ca")


@pytest.mark.parametrize("config, message", [
    ({"target": "control", "mode": "remote"}, "needs a host"),
    ({"target": "control", "mode": "remote", "host": "127.0.0.1"}, "loopback"),
    ({"target": "control", "mode": "remote", "host": "db.example.net", "sslmode": "disable"}, "unverified"),
    ({"target": "control", "mode": "remote", "host": "db.example.net", "port": 70000}, "port"),
    ({"target": "control", "mode": "remote", "host": "db.example.net", "database": "x;drop"}, "database"),
    ({"target": "control", "mode": "embedded", "host": "db.example.net"}, "only apply to a remote"),
    ({"target": "usage", "mode": "node"}, "usage-role node"),
    ({"target": "control", "mode": "colocated"}, "Invalid control"),
])
def test_database_settings_reject_unsafe_or_inconsistent_input(store: FleetState, config: dict, message: str) -> None:
    add(store, node("control-1", "control", "192.0.2.203"))
    with pytest.raises(ValidationError, match=message):
        store.configure_feature(store.load(), "databases", config)


def test_a_remote_usage_database_cannot_coexist_with_a_usage_node(store: FleetState) -> None:
    _usage_fleet(store)
    with pytest.raises(ValidationError, match="usage-role node"):
        store.configure_feature(store.load(), "databases", {"target": "usage", "mode": "remote", "host": "db.example.net"})


def test_a_ca_file_with_a_private_key_is_refused(store: FleetState, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.204"))
    bad = tmp_path / "bad.pem"
    bad.write_text("-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----\n")
    with pytest.raises(ValidationError, match="private key"):
        store.configure_feature(store.load(), "databases", {"target": "control", "mode": "remote", "host": "db.example.net", "ca_file": str(bad)})


def test_a_dedicated_monitoring_host_reads_a_remote_control_database_with_the_same_ca(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.205"))
    add(store, node("monitor-1", "monitoring", "192.0.2.206"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "dedicated", "host": "monitor-1"})
        store.configure_feature(store.load(), "databases", {"target": "control", "mode": "remote", "host": "db.example.net", "database": "cdnf_prod",
                                                           "ca_file": str(_pem_authority(tmp_path))})
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load())
    env = env_values(output / "monitor-1/.env.prod")
    assert (env["GRAFANA_POSTGRES_HOST"], env["GRAFANA_POSTGRES_DATABASE"], env["GRAFANA_POSTGRES_SSLMODE"]) == ("db.example.net", "cdnf_prod", "verify-full")
    assert env["GRAFANA_POSTGRES_SSLROOTCERT"] == "/run/secrets/control-db-ca.crt"
    assert env["DB_CA_FILE"] == "./databases/control-ca.crt"
    assert (output / "monitor-1/databases/control-ca.crt").exists()


def test_grafana_reads_usage_from_the_control_database_unless_usage_has_its_own_server(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.207"))
    output = tmp_path / "colocated"
    Renderer(REPO_PATCH, store, output).render(store.load(), node_name="control-1")
    env = env_values(output / "control-1/.env.prod")
    assert (env["GRAFANA_USAGE_POSTGRES_HOST"], env["GRAFANA_USAGE_POSTGRES_DATABASE"], env["GRAFANA_USAGE_POSTGRES_SSLMODE"]) == ("control-db", "cdnf", "disable")
    assert env.get("GRAFANA_USAGE_PROVISION_HOST", "") == ""


def test_grafana_reads_usage_from_the_usage_node_and_its_role_is_admitted(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    _usage_fleet(store)
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load())
    env = env_values(output / "control-1/.env.prod")
    assert (env["GRAFANA_USAGE_POSTGRES_HOST"], env["GRAFANA_USAGE_POSTGRES_DATABASE"], env["GRAFANA_USAGE_POSTGRES_SSLMODE"]) == ("192.0.2.191", "cdnfoundry_usage", "verify-full")
    assert env["GRAFANA_USAGE_POSTGRES_SSLROOTCERT"] == "/run/secrets/usage-db-ca.crt"
    assert env["GRAFANA_USAGE_PROVISION_HOST"] == "192.0.2.191" and env["GRAFANA_USAGE_PROVISION_USER"] == "cdnfoundry_usage"
    assert env["GRAFANA_USAGE_PROVISION_PASSWORD"] == store.read_secret("usage-db-password", node="usage-1")
    hba = (output / "usage-1/usage/pg_hba.conf").read_text()
    assert "hostssl cdnfoundry_usage cdnf_grafana 192.0.2.190/32 scram-sha-256" in hba


def test_grafana_reads_usage_from_a_remote_usage_server_on_the_monitoring_host_too(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    add(store, node("control-1", "control", "192.0.2.208"))
    add(store, node("monitor-1", "monitoring", "192.0.2.209"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "dedicated", "host": "monitor-1"})
        store.configure_feature(store.load(), "databases", {"target": "control", "mode": "remote", "host": "db.example.net"})
        store.configure_feature(store.load(), "databases", {"target": "usage", "mode": "remote", "host": "usage.example.net", "database": "usage_prod", "username": "usage_app",
                                                           "ca_file": str(_pem_authority(tmp_path))})
    store.write_secret("usage-db-password", "remote-usage-password")
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load())
    for name in ("control-1", "monitor-1"):
        env = env_values(output / name / ".env.prod")
        assert (env["GRAFANA_USAGE_POSTGRES_HOST"], env["GRAFANA_USAGE_POSTGRES_DATABASE"]) == ("usage.example.net", "usage_prod"), name
        assert env["GRAFANA_USAGE_POSTGRES_SSLROOTCERT"] == "/run/secrets/usage-db-ca.crt"
        assert env["GRAFANA_USAGE_PROVISION_USER"] == "usage_app" and env["GRAFANA_USAGE_PROVISION_PASSWORD"] == "remote-usage-password"
        assert (output / name / "databases/usage-ca.crt").exists()


def test_the_monitoring_host_has_the_fleet_ca_that_verifies_the_usage_node(store: FleetState, source_repo: Path, tmp_path: Path) -> None:
    _usage_fleet(store)
    add(store, node("monitor-1", "monitoring", "192.0.2.192"))
    with store.locked():
        store.configure_feature(store.load(), "monitoring", {"mode": "dedicated", "host": "monitor-1"})
        store.configure_feature(store.load(), "databases", {"target": "control", "mode": "remote", "host": "db.example.net"})
    output = tmp_path / "bundles"
    Renderer(REPO_PATCH, store, output).render(store.load())
    env = env_values(output / "monitor-1/.env.prod")
    assert env["GRAFANA_USAGE_POSTGRES_HOST"] == "192.0.2.191" and env["GRAFANA_USAGE_POSTGRES_SSLROOTCERT"] == "/run/secrets/usage-db-ca.crt"
    assert (output / "monitor-1/pki/edge-server-ca.crt").exists(), "the default CA file path must exist in the monitoring bundle"
    assert "hostssl cdnfoundry_usage cdnf_grafana 192.0.2.192/32 scram-sha-256" in (output / "usage-1/usage/pg_hba.conf").read_text()
