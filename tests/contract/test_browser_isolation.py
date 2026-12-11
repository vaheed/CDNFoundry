"""Protect development data and dependencies from browser qualification."""
import json
import os
from pathlib import Path
import secrets
import subprocess
import unittest

ROOT = Path(__file__).resolve().parents[2]


class BrowserIsolationTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        result = subprocess.run(
            ["docker", "compose", "-f", "compose.dev.yml", "-f", "compose.browser.yml",
             "config", "--format", "json"],
            cwd=ROOT, check=True, capture_output=True, text=True, timeout=30,
            env={**os.environ, "CDNF_BROWSER_ADMIN_PASSWORD": secrets.token_urlsafe(24),
                 "CDNF_BROWSER_USER_PASSWORD": secrets.token_urlsafe(24)},
        )
        cls.browser = json.loads(result.stdout)["services"]["browser-app"]

    def test_browser_cannot_mount_persistent_development_data(self):
        self.assertEqual(self.browser["environment"]["DB_CONNECTION"], "sqlite")
        self.assertEqual(self.browser["environment"]["DB_DATABASE"], "/tmp/browser.sqlite")
        self.assertEqual(self.browser["environment"]["DB_URL"], "")
        self.assertEqual(self.browser.get("depends_on", {}), {})
        self.assertTrue(all(mount["type"] != "volume" for mount in self.browser["volumes"]))
        mounts = {mount.split(":", 1)[0] for mount in self.browser["tmpfs"]}
        self.assertTrue({"/tmp", "/app/storage", "/app/bootstrap/cache"} <= mounts)

    def test_browser_dependencies_are_private_and_bounded(self):
        self.assertFalse(any(mount["target"] == "/app/vendor" for mount in self.browser["volumes"]))
        vendor = [mount for mount in self.browser["tmpfs"] if mount.split(":", 1)[0] == "/app/vendor"]
        self.assertEqual(len(vendor), 1)
        options = set(vendor[0].split(":", 1)[1].split(","))
        self.assertIn("rw", options)
        self.assertTrue(any(option.startswith("size=") for option in options))

    def test_rich_analytics_rows_are_opt_in_for_documentation_captures(self):
        compose = (ROOT / "compose.browser.yml").read_text()
        stub = (ROOT / "tests/browser/clickhouse-stub.php").read_text()
        self.assertIn("CDNF_BROWSER_ANALYTICS_DATA: ${CDNF_BROWSER_ANALYTICS_DATA:-false}", compose)
        self.assertIn("getenv('CDNF_BROWSER_ANALYTICS_DATA') === 'true'", stub)
