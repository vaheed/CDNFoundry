import io
from pathlib import Path
import sys
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'e2e'))
import staging_health


class ManagementBoundaryTests(unittest.TestCase):
    def response(self, body=b'Forbidden', status=403, **headers):
        response = io.BytesIO(body)
        response.code = status
        response.headers = {'Cache-Control': 'no-store', **headers}
        return response

    def check(self, response):
        with patch.object(staging_health.urllib.request, 'build_opener') as opener:
            opener.return_value.open.return_value = response
            return staging_health.check_http('https://control.example/api/admin/system/health', 403, bare_denial=True)

    def test_bare_uncacheable_denial_is_the_outside_management_contract(self):
        self.assertEqual(self.check(self.response())['status'], 403)

    def test_denial_rejects_cookies_redirects_verbose_bodies_and_cacheability(self):
        cases = [self.response(**{'Set-Cookie': 'session=fixture'}),
                 self.response(**{'Location': '/admin/login'}),
                 self.response(b'<html>Administrative login</html>'),
                 self.response(**{'Cache-Control': 'public, max-age=300'})]
        for response in cases:
            with self.subTest(headers=response.headers):
                with self.assertRaisesRegex(ValueError, 'bare, uncacheable'):
                    self.check(response)

    def test_successful_management_access_cannot_be_reported_as_denied(self):
        with self.assertRaisesRegex(ValueError, 'observed 200'):
            self.check(self.response(b'{}', status=200))

    def test_allowed_source_still_requires_json(self):
        with patch.object(staging_health.urllib.request, 'build_opener') as opener:
            opener.return_value.open.return_value = self.response(b'Forbidden', status=401)
            with self.assertRaises(ValueError):
                staging_health.check_http('https://control.example/api/admin/system/health', 401)
