import copy
import importlib.util
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch


SPEC = importlib.util.spec_from_file_location(
    'release_gate_runner', Path(__file__).resolve().parents[2] / 'tests/e2e/production_qualification.py',
)
runner = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = runner
SPEC.loader.exec_module(runner)


class ReleaseGateTests(unittest.TestCase):
    def setUp(self):
        self.context = {'commit': 'a' * 40, 'source_sha256': 'b' * 64, 'environment_id': 'staging-review'}
        self.check = runner.Check('external-review', 'Independent security review', None, 'owner')
        self.document = {
            'schema': 1, 'check_id': 'external-review', **self.context,
            'kind': 'operator_attestation', 'operator': 'qualification-owner',
            'topology': 'control and two independent PoPs',
            'recorded_at': '2026-01-01T00:00:00Z', 'outcome': 'passed',
            'steps': [{'action': 'Review the published findings', 'expected': 'No open release blockers',
                       'actual': 'No open release blockers', 'outcome': 'passed'}],
            'images': ['example.invalid/core@sha256:' + 'c' * 64],
            'measurements': {'review': {
                'reviewer': 'independent-reviewer', 'independent': True,
                'report': 'https://example.invalid/review',
                'scope': ['challenge_tokens_and_keys', 'dataset_signing', 'tenant_isolation', 'bypass_corpus'],
                'findings': [],
            }},
        }

    def validate(self, document):
        return runner.validate_owner_evidence(document, self.check, self.context)

    def test_external_review_is_a_required_release_check(self):
        self.assertIn('external-review', {check.identifier for check in runner.CHECKS})

    def test_an_owner_attestation_cannot_replace_a_failed_browser_execution(self):
        browser = next(check for check in runner.CHECKS if check.identifier == 'browser')
        failed = runner.Result('browser', browser.description, 'agent', 'failed', None, None, 'browser.log', 1, 'browser failure')
        attested = runner.Result('browser', browser.description, 'owner', 'passed', None, None, None, None, 'manual attestation')
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'report.json'
            with patch.object(sys, 'argv', ['qualification', '--only', 'browser', '--output', str(path)]), \
                    patch.object(runner, 'source_identity', return_value={k: self.context[k] for k in ('commit', 'source_sha256')}), \
                    patch.object(runner, 'run_check', return_value=failed) as execute, \
                    patch.object(runner, 'owner_result', return_value=attested) as attest:
                self.assertEqual(runner.main(), 1)
            result = next(result for result in json.loads(path.read_text())['results'] if result['identifier'] == 'browser')
        self.assertEqual(result['status'], 'failed')
        execute.assert_called_once()
        attest.assert_not_called()

    def test_a_scoped_independent_review_with_no_findings_is_valid(self):
        self.assertEqual(self.validate(self.document)['outcome'], 'passed')

    def test_missing_review_scope_and_independence_cannot_pass(self):
        for change in ({'scope': ['tenant_isolation']}, {'independent': False}, {'report': ''}, {'reviewer': ''}):
            document = copy.deepcopy(self.document)
            document['measurements']['review'].update(change)
            with self.subTest(change=change), self.assertRaises(ValueError):
                self.validate(document)

    def test_open_release_blockers_cannot_pass(self):
        self.document['measurements']['review']['findings'] = [
            {'id': 'SEC-1', 'release_blocking': True, 'status': 'open', 'resolution': ''},
        ]
        with self.assertRaises(ValueError):
            self.validate(self.document)

    def test_fixed_findings_require_a_resolution_and_unique_ids(self):
        finding = {'id': 'SEC-1', 'release_blocking': True, 'status': 'fixed', 'resolution': 'Verified in the tested image'}
        self.document['measurements']['review']['findings'] = [finding]
        self.validate(self.document)
        for findings in ([{**finding, 'resolution': ''}], [finding, finding]):
            document = copy.deepcopy(self.document)
            document['measurements']['review']['findings'] = findings
            with self.subTest(findings=findings), self.assertRaises(ValueError):
                self.validate(document)

    def test_a_failed_review_can_record_its_open_blockers(self):
        self.document['outcome'] = 'failed'
        self.document['steps'][0]['outcome'] = 'failed'
        self.document['measurements']['review']['findings'] = [
            {'id': 'SEC-1', 'release_blocking': True, 'status': 'open', 'resolution': ''},
        ]
        self.assertEqual(self.validate(self.document)['outcome'], 'failed')


if __name__ == '__main__':
    unittest.main()
