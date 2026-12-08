#!/usr/bin/env python3
"""Real SafeUpload qualification: an OpenResty cell and a ClamAV daemon that share only a Unix socket.

A stub origin records every request, so each case asserts what the origin did or did not receive, not a status code alone.
The only malicious fixture is the harmless EICAR test file. Everything runs in throwaway containers on a test network.
"""

import concurrent.futures
import io
import json
import pathlib
import socket
import sys
import tempfile
import time
import uuid
import zipfile

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from managed_waf import NETWORK, ROOT, host, run  # noqa: E402
import waf_body_inspection as body  # noqa: E402

SCANNER = "cdnf-e2e-upload-scanner"
CELL = "cdnf-e2e-upload-cell"
FULL_CELL = "cdnf-e2e-upload-cell-full"
# The temporary storage a production cell has for request bodies, and one too small to hold an upload.
TEMPORARY = "/var/lib/nginx/tmp:rw,noexec,nosuid,size={},mode=0777"
SOCKETS = "cdnf-e2e-upload-socket"
SCANNER_IMAGE = "clamav/clamav@sha256:918b668d446b43590ab99ed418b987b38dd8785a938a8d6e15f6836961458a83"
# Split so that this source file is not itself a detection.
EICAR = ("X5O!P%@AP[4\\PZX54(P^)7CC)7}$" + "EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*").encode()
BOUNDARY = "multipart/form-data; boundary=B"


def form(*files: tuple[str, bytes]) -> bytes:
    parts = [b'--B\r\nContent-Disposition: form-data; name="f"; filename="%s"\r\n\r\n%s\r\n' % (name.encode(), data) for name, data in files]
    return b"".join(parts) + b"--B--\r\n"


def archive(name: str, data: bytes) -> bytes:
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, "w", zipfile.ZIP_DEFLATED) as handle:
        handle.writestr(name, data)
    return buffer.getvalue()


def encrypted(data: bytes) -> bytes:
    """A zip whose one entry is marked as encrypted, in both its local header and the central directory."""
    marked = bytearray(archive("secret.txt", data))
    marked[6] |= 1
    marked[marked.index(b"PK\x01\x02") + 8] |= 1
    return bytes(marked)


def upload(ip: str, hostname: str, data: bytes, *, protocol: str = "http1", content_type: str = BOUNDARY, path: str = "/upload", headers: tuple = ()):
    marker = uuid.uuid4().hex[:10]
    result = body.send(ip, hostname, marker, method="POST", body=data, protocol=protocol, content_type=content_type, headers=headers, prefix=path)
    return marker, result


def scanner_report(cell: str) -> dict:
    status = run("docker", "exec", cell, "wget", "-qO-", "--header", "X-Edge-Status-Token: e2e", "http://127.0.0.1:9080/passive-failures")
    return json.loads(status.stdout)["cell"]["upload_scanner"]


def await_report(cell: str, ready: bool) -> dict:
    deadline = time.monotonic() + 90
    while True:
        report = scanner_report(cell)
        if report["ready"] is ready:
            return report
        assert time.monotonic() < deadline, f"the cell still reports {report}"
        time.sleep(3)


def temporary_files(cell: str) -> str:
    # The top level holds the configuration the entrypoint writes; request bodies are spooled below it.
    return run("docker", "exec", cell, "find", "/var/lib/nginx/tmp", "-mindepth", "2", "-type", "f").stdout.strip()


def abandon(ip: str, hostname: str, data: bytes, marker: str) -> None:
    """Sends part of an upload and disconnects."""
    head = (f"POST /upload/{marker} HTTP/1.1\r\nHost: {hostname}\r\nUser-Agent: CDNFoundry-WAF-Test/1.0\r\n"
            f"Content-Type: {BOUNDARY}\r\nContent-Length: {len(data)}\r\n\r\n").encode()
    with socket.create_connection((ip, 8080), timeout=10) as connection:
        connection.sendall(head + data[: len(data) // 2])
        time.sleep(1)


def start_scanner() -> None:
    run("docker", "run", "-d", "--name", SCANNER, "--network", "none", "--memory", "3g",
        "-v", f"{SOCKETS}:/run/clamav", "-v", f"{ROOT / 'docker/clamav/clamd.conf'}:/etc/clamav/clamd.conf:ro",
        "--entrypoint", "sh", SCANNER_IMAGE, "-c", "chown clamav:clamav /run/clamav && exec clamd")
    deadline = time.monotonic() + 180
    while time.monotonic() < deadline:
        if run("docker", "exec", SCANNER, "clamdscan", "--ping", "1", check=False).returncode == 0:
            return
        time.sleep(2)
    raise AssertionError(run("docker", "logs", SCANNER, check=False).stdout)


def main() -> None:
    names = [CELL, FULL_CELL, SCANNER, body.ORIGIN]
    run("docker", "rm", "-f", *names, check=False)
    run("docker", "volume", "rm", SOCKETS, check=False)
    try:
        with tempfile.TemporaryDirectory(prefix="cdnf-e2e-upload-") as directory:
            qualify(pathlib.Path(directory))
    finally:
        run("docker", "rm", "-f", *names, check=False)
        run("docker", "volume", "rm", SOCKETS, check=False)


def qualify(temporary: pathlib.Path) -> None:
    temporary.chmod(0o755)
    (temporary / "origin.py").write_text(body.ORIGIN_SOURCE)
    run("docker", "run", "-d", "--name", body.ORIGIN, "--network", NETWORK, "-v", f"{temporary / 'origin.py'}:/origin.py:ro",
        "python:3.13-alpine3.22", "python", "/origin.py")
    origin = body.address(body.ORIGIN)
    policy = {"mode": "block", "endpoints": [{"path_prefix": "/upload", "methods": ["POST", "PUT"], "raw": False},
                                            {"path_prefix": "/raw", "methods": ["PUT", "POST"], "raw": True}],
              "max_files": 3, "max_file_bytes": 4194304, "max_total_bytes": 6291456, "denied_extensions": ["php", "exe"],
              "allowed_extensions": [], "deny_executables": True}
    hosts = {}
    for name, mode in (("block.waf.test", "block"), ("observe.waf.test", "observe"), ("off.waf.test", "off")):
        hosts[name] = {**host("off", False, 0, origin), "safe_upload": {**policy, "mode": mode}}
        hosts[name]["security"].setdefault("limits", {})["maximum_request_body_size"] = 8388608
    run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=waf.test",
        "-addext", "subjectAltName=DNS:block.waf.test", "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
    for entry in hosts.values():
        entry["tls"] = {"mode": "custom", "certificate_id": "cert-1"}
    certificates = {"cert-1": {"id": "cert-1", "certificate_pem": (temporary / "tls.crt").read_text(), "chain_pem": "",
                               "private_key_pem": (temporary / "tls.key").read_text(), "names": ["block.waf.test"], "expires_at": int(time.time()) + 86400}}
    runtime = temporary / "runtime.json"
    runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": "e2e-upload-1", "certificates": certificates, "hosts": hosts}))
    for file in temporary.iterdir():
        file.chmod(0o644)
    start_scanner()
    ip = body.start_cell(CELL, runtime, temporary, volumes=(f"{SOCKETS}:/run/clamav",), options=("--tmpfs", TEMPORARY.format("64m")))

    report = await_report(CELL, True)
    assert report["engine"].startswith("1.4.") and report["signatures"] > 20000, report
    assert 0 < time.time() - report["signatures_at"] < 400 * 86400, report
    print(f"cell reports the scanner: ClamAV {report['engine']}, signatures {report['signatures']}")

    def refused(data: bytes, status: int, reason: str, label: str, **options) -> None:
        marker, result = upload(ip, "block.waf.test", data, **options)
        assert result.status == status, (label, result.status)
        row = body.cell_row(CELL, marker)
        assert row["security_action"] == "block" and row["security_reason"] == reason, (label, row)
        expected = {403: {"blocked"}, 415: {"unsupported"}, 503: {"failed", "timed_out"}}[status]
        assert row["upload_verdict"] in expected and row["upload_reason"], (label, row)
        assert not body.origin_rows(marker), f"{label}: the upload reached the origin"
        print(f"refused {status} {reason}: {label}")

    def forwarded(data: bytes, label: str, hostname: str = "block.waf.test", **options) -> dict:
        marker, result = upload(ip, hostname, data, **options)
        assert result.status == 200, (label, result.status)
        received = body.origin_rows(marker)
        assert len(received) == 1 and received[0]["body"].encode("latin1") == data, f"{label}: the origin did not receive the whole upload"
        print(f"forwarded: {label}")
        return body.cell_row(CELL, marker)

    png = b"\x89PNG\r\n\x1a\n" + b"\0" * 64
    for protocol in ("http1", "chunked", "h2"):
        refused(form(("virus.txt", EICAR)), 403, "upload_blocked", f"EICAR over {protocol}", protocol=protocol)
        forwarded(form(("photo.png", png), ("notes.txt", b"hello")), f"clean files over {protocol}", protocol=protocol)
    refused(form(("a.txt", b"clean"), ("b.txt", EICAR)), 403, "upload_blocked", "second of two files infected")
    refused(form(("bundle.zip", archive("inner.txt", EICAR))), 403, "upload_blocked", "EICAR inside a zip")
    refused(EICAR, 403, "upload_blocked", "EICAR on a raw endpoint", content_type="application/octet-stream", path="/raw")
    refused(form(("shell.php.png", png)), 403, "upload_blocked", "denied extension")
    refused(form(("tool.bin", b"\x7fELF" + b"\0" * 20)), 403, "upload_blocked", "executable")
    refused(form(("photo.png", b"<?php")), 403, "upload_blocked", "content that does not match its extension")
    refused(form(("a.txt", b"x" * 4194305)), 403, "upload_blocked", "file over the limit")
    refused(form(("big.txt", b"x" * 120000), ("virus.txt", EICAR)), 403, "upload_blocked", "spooled upload, infected file last")
    nested = b"x"
    for level in range(12):
        nested = archive(f"level-{level}.zip", nested)
    refused(form(("deep.zip", nested)), 415, "upload_unsupported", "archive nested past the limit")
    refused(form(("zeros.zip", archive("zeros.bin", b"\0" * 20 * 1048576))), 415, "upload_unsupported", "archive expanding past the ratio")
    refused(form(("locked.zip", encrypted(b"hidden"))), 415, "upload_unsupported", "encrypted archive")
    refused(form(("a.txt", b"x"))[:-8], 415, "upload_unsupported", "multipart without its closing delimiter")
    refused(form(("a.txt", b"x")), 415, "upload_unsupported", "resumable part", headers=("Content-Range: bytes 0-0/10",))
    refused(b"\x1f\x8b\x08\x00junk", 415, "upload_unsupported", "compressed body", headers=("Content-Encoding: gzip",))

    infected = form(("virus.txt", EICAR))
    row = forwarded(infected, "Observe forwards and records a detection", hostname="observe.waf.test")
    assert row["security_action"] != "block", row
    assert (row["upload_verdict"], row["upload_reason"]) == ("detected", "malware") and row["upload_engine"].startswith("clamav 1.4."), row
    for options in ({"hostname": "off.waf.test"}, {"path": "/other"}):
        row = forwarded(infected, f"not inspected: {options}", **options)
        assert (row["upload_verdict"], row["upload_reason"], row["upload_engine"]) == ("", "", ""), row

    large = b"\x89PNG\r\n\x1a\n" + b"x" * (4194304 - 8)
    forwarded(form(("large.png", large)), "a file at the 4 MiB limit")

    abandoned = uuid.uuid4().hex[:10]
    abandon(ip, "block.waf.test", form(("big.txt", b"x" * 2000000)), abandoned)
    time.sleep(2)
    assert not body.origin_rows(abandoned), "an abandoned upload reached the origin"
    assert not temporary_files(CELL), f"temporary files were left behind: {temporary_files(CELL)}"
    print("no temporary file is left after forwarded, refused and abandoned uploads")

    # A paused scanner accepts connections and never answers, so scans hold their slots until they time out.
    run("docker", "pause", SCANNER)

    def timed(_: int) -> tuple[float, int, str]:
        started = time.monotonic()
        marker, result = upload(ip, "block.waf.test", form(("a.txt", b"clean")))
        return time.monotonic() - started, result.status, marker

    with concurrent.futures.ThreadPoolExecutor(max_workers=7) as pool:
        results = list(pool.map(timed, range(7)))
    run("docker", "unpause", SCANNER)
    assert all(status == 503 for _, status, _ in results), results
    assert not [marker for _, _, marker in results if body.origin_rows(marker)], "a saturated or timed out upload reached the origin"
    refused_at_once = sum(1 for seconds, _, _ in results if seconds < 2)
    assert refused_at_once == 3, f"4 scans per domain: expected 3 of 7 refused at once, got {refused_at_once}: {results}"
    assert max(seconds for seconds, _, _ in results) < 18, results
    print("saturated: 4 scans wait and time out, 3 are refused at once, none reaches the origin")
    time.sleep(2)
    forwarded(form(("a.txt", b"clean")), "the slots are free again")

    full = body.start_cell(FULL_CELL, runtime, temporary, volumes=(f"{SOCKETS}:/run/clamav",), options=("--tmpfs", TEMPORARY.format("1m")))
    marker, result = upload(full, "block.waf.test", form(("big.txt", b"x" * 3000000)))
    assert result.status == 500, result.status
    assert not body.origin_rows(marker), "an upload that did not fit in temporary storage reached the origin"
    assert not temporary_files(FULL_CELL), temporary_files(FULL_CELL)
    marker, result = upload(full, "block.waf.test", form(("virus.txt", EICAR)))
    assert result.status == 403, result.status
    print("full temporary storage: 500, nothing forwarded, the cell keeps scanning small uploads")

    run("docker", "stop", SCANNER)
    await_report(CELL, False)
    print("cell reports the stopped scanner")
    refused(form(("a.txt", b"clean")), 503, "upload_scan_unavailable", "scanner stopped")
    forwarded(b'{"q":"hello"}', "a request without a file needs no scanner", content_type="application/json")
    forwarded(form(("a.txt", b"clean")), "Observe keeps serving without a scanner", hostname="observe.waf.test")
    run("docker", "start", SCANNER)
    deadline = time.monotonic() + 180
    while run("docker", "exec", SCANNER, "clamdscan", "--ping", "1", check=False).returncode:
        assert time.monotonic() < deadline, "the scanner did not come back"
        time.sleep(2)
    forwarded(form(("a.txt", b"clean")), "the scanner is used again after a restart")
    logs = run("docker", "logs", CELL, check=False)
    events = run("docker", "exec", CELL, "wget", "-qO-", "--header", "X-Edge-Status-Token: e2e", "http://127.0.0.1:9080/passive-failures").stdout
    reported = {event["reason_code"] for event in json.loads(events)["security"]}
    assert {"upload_blocked", "upload_detected", "upload_unsupported", "upload_scan_unavailable"} <= reported, reported
    # Neither the logs nor the events the control plane receives carry a file's contents or its name.
    for text in ("EICAR-STANDARD", "virus.txt", "shell.php", "photo.png", "bundle.zip"):
        assert text not in logs.stdout + logs.stderr + events, f"{text} from an upload was recorded"
    print("events carry reason codes only: no file name or content")
    print("safe_upload=passed")


if __name__ == "__main__":
    main()
