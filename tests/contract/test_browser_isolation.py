"""Keep browser dependencies independent of development refreshes."""
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[2]


class BrowserIsolationTest(unittest.TestCase):
    def test_browser_initializes_private_dependencies_from_its_image(self):
        compose = (ROOT / "compose.browser.yml").read_text()
        self.assertNotIn("core-vendor:/app/vendor", compose)
        self.assertIn("/app/vendor:rw,nosuid,size=512m", compose)
        self.assertIn("cp -a /opt/cdnf-vendor/. /app/vendor/", compose)
        self.assertNotIn("vendor-init", (ROOT / "tests/browser/run.sh").read_text())

    def test_one_deterministic_clickhouse_stand_in_owns_the_port(self):
        compose = (ROOT / "compose.browser.yml").read_text()
        self.assertIn("php -S 127.0.0.1:8123 /tests/browser/clickhouse-stub.php", compose)
        self.assertNotIn("clickhouse-fixture.php", compose)
        self.assertNotIn("127.0.0.1:8123", (ROOT / "tests/browser/run.sh").read_text())
