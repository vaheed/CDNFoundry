"""The shared benchmark result, its sanitizer and the regression gate (tests/benchmarks/benchlib.py)."""

import json
import pathlib
import random
import subprocess
import sys
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tests/benchmarks"))
import benchlib  # noqa: E402

ENVIRONMENT = {"commit": "0" * 40, "image_digest": "sha256:" + "a" * 64, "cpu_model": "Example CPU @ 2.30GHz", "logical_cpus": 32,
               "kernel": "6.8.0-151-generic", "docker": "29.1.3"}


class ResultFormat(unittest.TestCase):
    def test_a_result_carries_the_host_profile_parameters_and_every_run(self):
        document = benchlib.result("edge_cell", 1, {"case": "hit", "path": "/f10k.bin"},
                                   [{"rps": 2500.0, "cell_cpu_us_per_request": 400.0}, {"rps": 2400.0}], environment_values=ENVIRONMENT)
        self.assertEqual([], benchlib.validate(document))
        self.assertEqual({"cell_cpu_us_per_request": None, "rps": 2400.0}, document["runs"][1])
        self.assertEqual(1, document["schema_version"])

    def test_a_result_without_runs_or_profile_is_invalid(self):
        with self.assertRaises(ValueError):
            benchlib.result("edge_cell", 1, {}, [], environment_values=ENVIRONMENT)
        broken = benchlib.result("edge_cell", 1, {}, [{"rps": 1.0}], environment_values={"commit": "x"})
        self.assertIn("environment.cpu_model is missing", benchlib.validate(broken))
        broken["runs"] = [{"rps": "fast"}]
        self.assertIn("run 0 is not a mapping of metric to number", benchlib.validate(broken))


class Sanitizer(unittest.TestCase):
    def test_addresses_host_names_and_local_paths_are_removed(self):
        raw = {"environment": ENVIRONMENT, "parameters": {"target": "edge-7.customer-cdn.net", "peer": "203.0.113.9", "peer6": "2001:db8::5",
                                                          "log": "/root/work/run.log", "path": "/f10k.bin", "host": "bench-1.bench.test"},
               "notes": "measured from 198.51.100.4 against origin.customer-cdn.net"}
        self.assertEqual(["parameters.target", "parameters.peer", "parameters.peer6", "parameters.log", "notes"], benchlib.leaks(raw))
        clean = benchlib.sanitize(raw)
        self.assertEqual([], benchlib.leaks(clean))
        self.assertEqual("<host>", clean["parameters"]["target"])
        self.assertEqual("<address>", clean["parameters"]["peer"])
        self.assertEqual("<address>", clean["parameters"]["peer6"])
        self.assertEqual("<path>", clean["parameters"]["log"])
        self.assertEqual("measured from <address> against <host>", clean["notes"])

    def test_versions_digests_test_names_and_request_paths_are_kept(self):
        raw = {"environment": ENVIRONMENT, "parameters": {"path": "/f10k.bin", "host": "bench-1.bench.test", "arguments": ["--waf", "off"]}}
        self.assertEqual([], benchlib.leaks(raw))
        self.assertEqual(raw, benchlib.sanitize(raw))

    def test_the_committed_result_check_refuses_a_leaking_file(self):
        script = ROOT / "tests/benchmarks/check_results.py"
        self.assertEqual(0, subprocess.run([sys.executable, str(script)], capture_output=True).returncode)
        with tempfile.TemporaryDirectory() as directory:
            document = benchlib.result("edge_cell", 1, {"peer": "203.0.113.9"}, [{"rps": 1.0}], environment_values=ENVIRONMENT)
            (pathlib.Path(directory) / "edge_cell-hit.json").write_text(json.dumps(document))
            refused = subprocess.run([sys.executable, str(script), directory], capture_output=True, text=True)
            self.assertEqual(1, refused.returncode)
            self.assertIn("parameters.peer names a host", refused.stdout)
            self.assertNotIn("203.0.113.9", refused.stdout, "the check never prints the value")
            (pathlib.Path(directory) / "edge_cell-hit.json").write_text(json.dumps(benchlib.sanitize(document)))
            self.assertEqual(0, subprocess.run([sys.executable, str(script), directory], capture_output=True).returncode)


class Gate(unittest.TestCase):
    def test_the_threshold_is_the_larger_of_ten_percent_and_twice_the_spread(self):
        quiet = benchlib.gate([100, 101, 100, 99, 100], [109, 109, 108, 110, 109])
        self.assertEqual(0.1, quiet["threshold"])
        self.assertTrue(quiet["passed"])
        noisy = benchlib.gate([85, 90, 100, 110, 115], [125, 124, 126, 125, 125])
        self.assertEqual(0.4, noisy["threshold"])
        self.assertTrue(noisy["passed"], "a noisy baseline widens the gate")
        self.assertFalse(benchlib.gate([100, 101, 100, 99, 100], [116, 115, 115, 114, 115])["passed"])

    def test_one_disturbed_run_does_not_widen_the_threshold(self):
        verdict = benchlib.gate([100, 101, 100, 99, 140], [116, 115, 115, 114, 115])
        self.assertEqual(0.1, verdict["threshold"])
        self.assertFalse(verdict["passed"])

    def test_throughput_regresses_downwards(self):
        self.assertFalse(benchlib.gate([2500] * 5, [2100] * 5, lower_is_better=False)["passed"])
        self.assertTrue(benchlib.gate([2500] * 5, [2900] * 5, lower_is_better=False)["passed"])

    def test_the_gate_needs_five_runs_a_side(self):
        with self.assertRaises(ValueError):
            benchlib.gate([1, 1, 1, 1], [1, 1, 1, 1, 1])

    def test_ten_unchanged_runs_pass_and_fifteen_percent_more_cpu_fails(self):
        generator = random.Random(7)

        def series(centre):
            return [centre * (1 + generator.gauss(0, 0.015)) for _ in range(5)]

        self.assertTrue(all(benchlib.gate(series(400), series(400))["passed"] for _ in range(10)))
        self.assertFalse(benchlib.gate(series(400), series(460))["passed"])

    def test_the_gate_self_test_passes(self):
        completed = subprocess.run([sys.executable, str(ROOT / "tests/benchmarks/bench_check.py"), "--self-test"], capture_output=True, text=True)
        self.assertEqual(0, completed.returncode, completed.stdout + completed.stderr)
        self.assertEqual({"unchanged_passed": 10, "regressed_15_percent_passed": False}, json.loads(completed.stdout))


if __name__ == "__main__":
    unittest.main()
