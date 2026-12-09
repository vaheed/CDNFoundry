"""The upload judge (docker/openresty/safe_upload.lua) in plain Lua, with a stub scanner socket.

Real OpenResty cosockets and a real ClamAV daemon are qualified in tests/e2e/safe_upload.py.
"""

import io
import pathlib
import shutil
import subprocess
import tempfile
import unittest
import zipfile

ROOT = pathlib.Path(__file__).resolve().parents[2]
MODULE = ROOT / "docker/openresty"
BOUNDARY = "multipart/form-data; boundary=B"
PNG = b"\x89PNG\r\n\x1a\nrest"


def interpreter() -> str | None:
    return next((shutil.which(name) for name in ("luajit", "lua5.1", "lua", "lua5.4") if shutil.which(name)), None)


def lua(value) -> str:
    if value is None:
        return "nil"
    if isinstance(value, bool):
        return str(value).lower()
    if isinstance(value, int):
        return str(value)
    if isinstance(value, (str, bytes)):
        data = value.encode() if isinstance(value, str) else value
        return '"' + "".join("\\%d" % byte for byte in data) + '"' if len(data) < 4000 or len(set(data)) > 1 else "string.rep(%s, %d)" % (lua(data[:1]), len(data))
    if isinstance(value, list):
        return "{" + ",".join(lua(item) for item in value) + "}"
    return "{" + ",".join("[%s]=%s" % (lua(key), lua(item)) for key, item in value.items()) + "}"


def part(name: str | None, data: bytes, extra: str = "", disposition: str | None = None) -> bytes:
    header = disposition or ('form-data; name="f"' + (f'; filename="{name}"' if name is not None else ""))
    return b"--B\r\nContent-Disposition: " + header.encode() + b"\r\n" + extra.encode() + b"\r\n" + data + b"\r\n"


def form(*parts: bytes) -> bytes:
    return b"".join(parts) + b"--B--\r\n"


@unittest.skipUnless(interpreter(), "a Lua interpreter is required")
class SafeUploadTest(unittest.TestCase):
    def inspect(self, body: bytes, content_type: str = BOUNDARY, *, reply: str | None = "stream: OK", connect_error: str | None = None,
                headers: dict | None = None, args: dict | None = None, **policy) -> tuple[str, str, bytes]:
        rules = {"max_files": 3, "max_file_bytes": 1000, "max_total_bytes": 1500, "denied_extensions": ["php", "exe"], "deny_executables": True, **policy}
        request = {"headers": {"content-type": content_type, **(headers or {})}, "args": args or {}, "body": body}
        script = f"""
package.path = {lua(str(MODULE))} .. "/?.lua;" .. package.path
local judge = require "safe_upload"
local sent = {{}}
local function scanner()
  if {lua(connect_error)} then return nil, {lua(connect_error)} end
  return {{
    send = function(_, data) sent[#sent + 1] = data; return #data end,
    receiveuntil = function() return function() local reply = {lua(reply)}; if not reply then return nil, "timeout" end; return reply end end,
    close = function() end,
  }}
end
local verdict, reason = judge.inspect({lua(request)}, {lua(rules)}, scanner)
io.write(verdict, "\\n", reason, "\\n", table.concat(sent))
"""
        with tempfile.TemporaryDirectory() as directory:
            run = pathlib.Path(directory) / "run.lua"
            run.write_text(script)
            result = subprocess.run([interpreter(), str(run)], capture_output=True, cwd=directory)
        self.assertEqual(result.returncode, 0, result.stderr.decode())
        verdict, reason, sent = result.stdout.split(b"\n", 2)
        return verdict.decode(), reason.decode(), sent

    def assert_verdict(self, expected: tuple[str, str], *args, **kwargs):
        self.assertEqual(self.inspect(*args, **kwargs)[:2], expected)

    def test_a_clean_file_is_streamed_whole_to_the_scanner(self):
        verdict, reason, sent = self.inspect(form(part("a.png", PNG), part(None, b"just a field")))
        self.assertEqual((verdict, reason), ("allowed", "clean"))
        self.assertEqual(sent, b"zINSTREAM\0" + len(PNG).to_bytes(4, "big") + PNG + b"\0\0\0\0")

    def test_scanner_answers_keep_their_meaning(self):
        body = form(part("a.txt", b"hello"))
        self.assert_verdict(("blocked", "malware"), body, reply="stream: Eicar-Signature FOUND")
        self.assert_verdict(("unsupported", "archive_limit"), body, reply="stream: Heuristics.Limits.Exceeded.MaxRecursion FOUND")
        self.assert_verdict(("unsupported", "encrypted_archive"), body, reply="stream: Heuristics.Encrypted.Zip FOUND")
        self.assert_verdict(("failed", "scanner_error"), body, reply="INSTREAM size limit exceeded. ERROR")
        self.assert_verdict(("timed_out", "scanner_timeout"), body, reply=None)
        self.assert_verdict(("failed", "scanner_unavailable"), body, connect_error="connection refused")

    def test_an_archive_that_expands_too_far_is_not_sent_to_the_scanner(self):
        def zipped(size: int) -> bytes:
            buffer = io.BytesIO()
            with zipfile.ZipFile(buffer, "w", zipfile.ZIP_DEFLATED) as handle:
                handle.writestr("zeros.bin", b"\0" * size)
            return buffer.getvalue()

        limits = {"max_file_bytes": 100000, "max_total_bytes": 200000}
        verdict, reason, sent = self.inspect(form(part("z.zip", zipped(6 * 1048576))), **limits)
        self.assertEqual((verdict, reason, sent), ("unsupported", "archive_limit", b""))
        # Small archives may compress as well as they like, and a damaged one is left to the scanner.
        self.assert_verdict(("allowed", "clean"), form(part("z.zip", zipped(1048576))), **limits)
        self.assert_verdict(("allowed", "clean"), form(part("z.zip", zipped(6 * 1048576)[:-10])), **limits)

    def test_every_file_must_be_clean(self):
        verdict, _, sent = self.inspect(form(part("a.txt", b"one"), part("b.txt", b"two")))
        self.assertEqual((verdict, sent.count(b"zINSTREAM")), ("allowed", 2))

    def test_policy_refuses_before_scanning(self):
        for reason, body in (
            ("denied_extension", form(part("shell.PHP.png", PNG))),
            ("denied_extension", form(part("run.exe. ", b"x"))),
            ("executable", form(part("tool.bin", b"\x7fELF\x02"))),
            ("executable", form(part("note.txt", b"#!/bin/sh\nid"))),
            ("type_mismatch", form(part("photo.png", b"<?php"))),
            ("too_many_files", form(*[part(f"{n}.txt", b"x") for n in range(4)])),
            ("file_too_large", form(part("a.txt", b"x" * 1001))),
            ("upload_too_large", form(part("a.txt", b"x" * 900), part("b.txt", b"x" * 900))),
        ):
            verdict, found, sent = self.inspect(body)
            self.assertEqual((verdict, found, sent), ("blocked", reason, b""), reason)
        self.assert_verdict(("blocked", "extension_not_allowed"), form(part("a.txt", b"x")), allowed_extensions=["png"])

    def test_ambiguous_or_broken_multipart_is_never_clean(self):
        good = part("a.txt", b"x")
        for body in (
            good,  # no closing delimiter
            b"preamble\r\n" + form(good),
            form(good) + b"--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"s.php\"\r\n\r\nx\r\n--B--\r\n",
            form(part(None, b"x", disposition='form-data; name="f"; filename="a.txt"; filename="s.php"')),
            form(part(None, b"x", disposition="form-data; name=\"f\"; filename=\"a.txt\"; filename*=UTF-8''s.php")),
            form(part("a.txt", b"x", extra='Content-Disposition: form-data; name="g"; filename="s.php"\r\n')),
        ):
            self.assert_verdict(("unsupported", "malformed"), body)
        self.assert_verdict(("unsupported", "malformed"), form(good), "multipart/form-data")
        self.assert_verdict(("unsupported", "unsupported_format"), form(part("a.txt", b"eA==", extra="Content-Transfer-Encoding: base64\r\n")))
        self.assert_verdict(("unsupported", "unsupported_format"), form(part("a.txt", b"x", extra="Content-Type: multipart/mixed; boundary=C\r\n")))

    def test_encoded_and_quoted_filenames_are_checked(self):
        self.assert_verdict(("blocked", "denied_extension"), form(part(None, b"x", disposition="form-data; name=\"f\"; filename*=UTF-8''s%2Ephp")))
        self.assert_verdict(("blocked", "denied_extension"), form(part(None, b"x", disposition='form-data; name="f"; filename="a;b\\".php"')))

    def test_split_uploads_and_other_formats_are_unsupported(self):
        body = form(part("a.txt", b"x"))
        self.assert_verdict(("unsupported", "split_upload"), body, headers={"content-range": "bytes 0-1/10"})
        self.assert_verdict(("unsupported", "split_upload"), body, headers={"tus-resumable": "1.0.0"})
        self.assert_verdict(("unsupported", "split_upload"), body, args={"partNumber": "1", "uploadId": "x"})
        self.assert_verdict(("unsupported", "unsupported_format"), b"raw", "application/octet-stream")
        self.assert_verdict(("skipped", "no_file"), b'{"a":1}', "application/json")
        self.assert_verdict(("skipped", "no_file"), form(part(None, b"field only")))

    def test_a_raw_endpoint_scans_the_whole_body(self):
        verdict, _, sent = self.inspect(b"bytes", "application/octet-stream", raw=True)
        self.assertEqual(verdict, "allowed")
        self.assertIn(b"bytes", sent)


if __name__ == "__main__":
    unittest.main()
