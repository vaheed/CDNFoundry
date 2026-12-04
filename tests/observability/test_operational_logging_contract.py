#!/usr/bin/env python3
"""Static contracts for bounded, independent operational logging."""

from __future__ import annotations

import json
import pathlib
import re
import subprocess
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[2]


class OperationalLoggingContractTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls) -> None:
        cls.vector = (ROOT / "docker/vector/operational.yaml").read_text()
        cls.loki = (ROOT / "docker/loki/loki.yml").read_text()
        completed = subprocess.run(
            ["docker", "compose", "--env-file", ".env.prod.example", "-f", "compose.prod.yml", "--profile", "logs", "--profile", "telemetry", "config", "--format", "json"],
            cwd=ROOT, check=True, capture_output=True, text=True,
        )
        cls.production = json.loads(completed.stdout)

    def test_every_compose_service_has_bounded_docker_logs(self) -> None:
        for filename, extra in (("compose.prod.yml", ["--env-file", ".env.prod.example"]), ("compose.dev.yml", [])):
            completed = subprocess.run(
                ["docker", "compose", *extra, "-f", filename, "--profile", "control", "--profile", "dns", "--profile", "edge", "--profile", "telemetry", "--profile", "logs", "--profile", "tools", "config", "--format", "json"],
                cwd=ROOT, check=True, capture_output=True, text=True,
            )
            services = json.loads(completed.stdout)["services"]
            self.assertTrue(services)
            for name, service in services.items():
                with self.subTest(compose=filename, service=name):
                    self.assertEqual({"driver": "json-file", "options": {"max-size": "10m", "max-file": "3"}}, service.get("logging"))

    def test_loki_is_private_persistent_pinned_and_bounded(self) -> None:
        service = self.production["services"]["loki"]
        self.assertNotIn("ports", service)
        self.assertTrue(service["read_only"])
        self.assertEqual(128, service["pids_limit"])
        self.assertTrue(any(volume.get("source") == "loki-data" and volume.get("target") == "/loki" for volume in service["volumes"]))
        self.assertRegex(
            service["image"],
            re.compile(r"^grafana/loki:\d+\.\d+\.\d+@sha256:[0-9a-f]{64}$"),
        )
        for contract in ("store: tsdb", "object_store: filesystem", "retention_enabled: true", "max_line_size: 65536", "query_timeout: 30s"):
            self.assertIn(contract, self.loki)

    def test_one_host_collector_is_bounded_and_independent(self) -> None:
        service = self.production["services"]["log-collector"]
        self.assertEqual(["logs"], service["profiles"])
        self.assertTrue(service["read_only"])
        self.assertEqual(["ALL"], service["cap_drop"])
        self.assertFalse([v for v in service["volumes"] if v.get("target") == "/var/run/docker.sock"], "the collector reaches Docker only through the proxy")
        self.assertIn("docker-socket-proxy", service["depends_on"])
        self.assertIn("docker_host: tcp://docker-socket-proxy:2375", self.vector)
        proxy = self.production["services"]["docker-socket-proxy"]
        socket = next(volume for volume in proxy["volumes"] if volume.get("target") == "/var/run/docker.sock")
        self.assertTrue(socket["read_only"])
        allowlist = next((v for v in proxy["volumes"] if v.get("target") == "/usr/local/etc/haproxy/haproxy.cfg.template"), None)
        self.assertIsNotNone(allowlist, "the proxy must run the repository allowlist, not the upstream default")
        self.assertTrue(allowlist["read_only"])
        self.assertTrue(allowlist["source"].endswith("docker/docker-socket-proxy/haproxy.cfg.template"))
        self.assertEqual("2147483648", service["environment"]["LOG_BUFFER_BYTES"])
        self.assertIn("when_full: drop_newest", self.vector)
        self.assertIn("retry_attempts: 10", self.vector)
        self.assertNotIn("type: clickhouse", self.vector.lower())

    def test_combined_control_host_can_enable_monitoring_after_serving(self) -> None:
        caddy = (ROOT / "deploy/production/Caddyfile").read_text()
        overlay = (ROOT / "compose.prod.yml").read_text()
        generator = (ROOT / "scripts/generate-production-env.sh").read_text()
        self.assertIn("path /loki/api/v1/push", caddy)
        self.assertIn("reverse_proxy loki:3100", caddy)
        self.assertIn("/etc/caddy/allowlists/log-sources.caddy", caddy)
        self.assertIn("./generated/allowlists:/etc/caddy/allowlists:ro", overlay)
        for variable in (
            "CLICKHOUSE_URL", "GRAFANA_ADMIN_PASSWORD", "GRAFANA_CLICKHOUSE_PASSWORD",
            "GRAFANA_POSTGRES_PASSWORD", "LOG_ROLE", "LOG_HOST", "LOG_COLLECTOR_ID",
            "LOKI_ENDPOINT",
        ):
            self.assertIn(f'values["{variable}"]', generator)

    def test_only_low_cardinality_labels_are_configured(self) -> None:
        label_block = self.vector.split("    labels:\n", 1)[1].split("    # Identifiers", 1)[0]
        labels = {line.strip().split(":", 1)[0] for line in label_block.splitlines() if line.strip()}
        self.assertEqual({"environment", "host", "role", "service", "level"}, labels)
        self.assertNotIn("structured_metadata", self.vector, "Loki lists structured metadata names beside labels")
        for field in ("domain_id", "operation_id", "request_id", "task_id", "revision_id"):
            self.assertNotIn(field, labels)

    def test_normalized_envelope_contains_every_required_field(self) -> None:
        for field in (
            "timestamp", "level", "environment", "service", "role", "host", "event", "message",
            "request_id", "operation_id", "job_id", "task_id", "domain_id", "edge_id", "cell_id",
            "revision_id", "duration_ms", "error_code", "parse_error",
        ):
            self.assertIn(f'"{field}"', self.vector)

    def test_access_and_dns_query_shapes_are_excluded_and_redaction_is_central(self) -> None:
        self.assertIn('parsed.event_type == "request"', self.vector)
        self.assertIn("nginx_access = match", self.vector)
        for field in ("parsed.qname", "parsed.qtype", "parsed.rcode"):
            self.assertIn(field, self.vector)
        for secret in ("authorization", "cookie", "password", "bootstrap[_-]?token", "private[_-]?key", "database[_-]?(url|password)"):
            self.assertIn(secret, self.vector)
        self.assertIn("redact_representative_secrets_before_loki", self.vector)

    def test_application_logs_are_structured_without_secret_context(self) -> None:
        logging = (ROOT / "core/config/logging.php").read_text()
        self.assertIn("OperationalJsonFormatter", logging)
        self.assertIn("ConfigureStructuredLogging", logging)
        for path in (ROOT / "edge-agent/main.go", ROOT / "edge-gateway/main.go"):
            source = path.read_text()
            self.assertIn("slog.NewJSONHandler", source)
        formatter = (ROOT / "core/app/Logging/OperationalJsonFormatter.php").read_text()
        self.assertNotIn("authorization", formatter.lower())
        self.assertNotIn("request_body", formatter.lower())

    def test_prometheus_alerts_cover_storage_collectors_buffers_and_log_rates(self) -> None:
        alerts = (ROOT / "docker/prometheus/telemetry-alerts.yml").read_text()
        for name in (
            "LokiUnavailable", "OperationalLogCollectorUnavailable", "OperationalLogsDropped",
            "OperationalLogDeliveryFailures", "OperationalLogBufferNearLimit", "LokiIngestionRejected",
            "LokiCompactorRetentionStalled",
            "OperationalErrorLogSpike", "OperationalCriticalServiceSilent",
            "LokiHostFilesystemPressure", "LokiHostFilesystemCritical",
        ):
            self.assertIn(f"alert: {name}", alerts)
        self.assertIn('intentional!="true"', alerts)


if __name__ == "__main__":
    unittest.main()
