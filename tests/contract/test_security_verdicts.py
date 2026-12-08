"""Every WAF outcome a cell can log has a place in the shared security verdict contract."""

import json
import pathlib
import re
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[2]
CONTRACT = json.loads((ROOT / "core/resources/contracts/security-verdicts.json").read_text())
RUNTIME = (ROOT / "docker/openresty/runtime.lua").read_text()
NGINX = (ROOT / "docker/nginx/edge-runtime.conf").read_text()


class SecurityVerdictContractTest(unittest.TestCase):
    def test_every_body_inspection_result_is_mapped(self):
        emitted = set(re.findall(r'telemetry = "([a-z_]+)"', RUNTIME))
        for line in re.findall(r"cdn_waf_body_limit = (.+)", RUNTIME):
            emitted |= set(re.findall(r'"(inspected|no_body|[a-z_]+)"', line.split("==")[-1].split(") and")[-1]))
        emitted |= set(re.findall(r'set \$cdn_waf_body_limit "([a-z_]+)"', NGINX))
        self.assertEqual(emitted, set(CONTRACT["crs"]["waf_body_limit"]))

    def test_every_waf_action_is_mapped(self):
        emitted = set(re.findall(r'set \$cdn_waf_action "([a-z]+)"', NGINX))
        for line in re.findall(r"ngx\.var\.cdn_waf_action = (.+)", RUNTIME):
            emitted |= set(re.findall(r'(?:and|or|^)\s*"([a-z]+)"', line))
        emitted.discard("inspect")  # in-flight only: record_waf_outcome turns it into pass or block
        self.assertEqual(emitted, set(CONTRACT["crs"]["waf_action"]))

    def test_only_a_finished_inspection_can_be_clean(self):
        self.assertEqual(sorted(CONTRACT["precedence"]), sorted(CONTRACT["verdicts"]))
        mapped = set(CONTRACT["crs"]["waf_body_limit"].values()) - {None}
        self.assertNotIn("allowed", mapped)
        self.assertLessEqual(mapped, set(CONTRACT["verdicts"]))


if __name__ == "__main__":
    unittest.main()
