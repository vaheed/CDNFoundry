"""The large scale fixture must never select the persistent development database."""
import importlib.util
from pathlib import Path
import unittest
from unittest.mock import patch


class ScaleIsolationTests(unittest.TestCase):
    def setUp(self):
        source = Path(__file__).resolve().parents[1] / 'e2e/control_plane_scale.py'
        spec = importlib.util.spec_from_file_location('control_scale', source)
        self.module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.module)

    def test_help_does_not_start_or_clean_up_a_database(self):
        with patch('sys.argv', ['control_plane_scale.py', '--help']), \
                patch.object(self.module.subprocess, 'run') as run, \
                patch.object(self.module.subprocess, 'check_output') as output:
            with self.assertRaises(SystemExit) as stopped:
                self.module.main()
            self.assertEqual(stopped.exception.code, 0)
            run.assert_not_called()
            output.assert_not_called()

    def test_sql_refuses_a_development_container_before_execution(self):
        self.module.CONTAINER = 'cdnfoundry-control-db'
        with patch.object(self.module.subprocess, 'check_output') as output:
            with self.assertRaisesRegex(RuntimeError, 'identity guard'):
                self.module.sql('DELETE FROM domains')
            output.assert_not_called()
