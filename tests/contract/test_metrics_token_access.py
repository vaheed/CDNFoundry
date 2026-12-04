"""Every production service that reads the metrics bearer token file must be able to read it.

The token is mounted from a host file owned by root and group 82 with mode 0640. Prometheus reads it through
group_add. Alertmanager once ran without the group, so every webhook notification failed with "permission denied"
and no alert reached the control plane.
"""

import pathlib
import unittest

import yaml

ROOT = pathlib.Path(__file__).resolve().parents[2]
SERVICES = yaml.safe_load((ROOT / "compose.prod.yml").read_text())["services"]
TOKEN_GROUP = "82"


class MetricsTokenAccess(unittest.TestCase):
    def test_unprivileged_readers_join_the_token_group(self):
        for name in ("prometheus", "alertmanager"):
            with self.subTest(service=name):
                self.assertIn(TOKEN_GROUP, [str(group) for group in SERVICES[name].get("group_add", [])])

    def test_both_services_still_mount_the_token(self):
        for name in ("prometheus", "alertmanager"):
            with self.subTest(service=name):
                volumes = [str(volume) for volume in SERVICES[name].get("volumes", [])]
                self.assertTrue(any(volume.endswith(":/run/secrets/metrics-token:ro") for volume in volumes))
