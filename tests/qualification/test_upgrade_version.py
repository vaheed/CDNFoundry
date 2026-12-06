import importlib.util
from pathlib import Path
import tempfile
import unittest
from subprocess import CompletedProcess
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('upgrade', Path(__file__).resolve().parents[1] / 'e2e/mixed_version_upgrade.py')
upgrade = importlib.util.module_from_spec(spec)
spec.loader.exec_module(upgrade)


class UpgradeVersionTest(unittest.TestCase):
    def version(self, declaration):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'edge-agent').mkdir()
            (root / 'edge-agent/main.go').write_text('package main\n' + declaration + '\n')
            return upgrade.source_version(root)

    def test_release_versions_support_build_time_variables_and_earlier_constants(self):
        for kind in ('const', 'var'):
            with self.subTest(kind=kind):
                self.assertEqual(self.version(f'{kind} version = "2.1.5"'), '2.1.5')

    def test_comments_and_unrelated_variables_cannot_supply_the_release_version(self):
        for declaration in ('// const version = "0.0.0"', 'var old_version = "0.0.0"'):
            with self.subTest(declaration=declaration), self.assertRaises(RuntimeError):
                self.version(declaration)

    def test_the_prior_baseline_is_a_tagged_ancestor(self):
        current, prior = 'a' * 40, 'b' * 40

        def git(*arguments, **kwargs):
            if arguments[:2] == ('git', 'tag'):
                return CompletedProcess(arguments, 0, 'v2.1.5\nv2.1.4\n', '')
            if arguments[:2] == ('git', 'rev-parse'):
                return CompletedProcess(arguments, 0, current if 'v2.1.5' in arguments[-1] else prior, '')
            if arguments[:2] == ('git', 'merge-base'):
                return CompletedProcess(arguments, 0, '', '')
            if arguments[:2] == ('git', 'show'):
                version = '2.1.5' if current in arguments[-1] else '2.1.4'
                return CompletedProcess(arguments, 0, f'var version = "{version}"', '')
            self.fail(f'Unexpected baseline discovery: {arguments}')

        with patch.dict(upgrade.os.environ, {}, clear=True), patch.object(upgrade, 'run', side_effect=git):
            self.assertEqual(upgrade.prior_release('2.1.5'), (prior, '2.1.4'))


if __name__ == '__main__':
    unittest.main()
