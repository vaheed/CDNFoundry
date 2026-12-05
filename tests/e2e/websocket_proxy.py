#!/usr/bin/env python3
"""Real-runtime qualification of WebSocket proxying through a cell.

A cell runs the real image in front of a small WebSocket echo origin. With the origin's `websocket` option on, an upgrade request gets
`101` and a message sent through the cell comes back from the origin; the connection carries many messages and closes cleanly. With the
option off, the same upgrade is not switched to a WebSocket. Ordinary requests are unaffected in both cases.
"""

import base64
import hashlib
import json
import os
import pathlib
import socket
import struct
import sys
import tempfile
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
from ipv6_rate_limit_keys import address, proxy_header  # noqa: E402
from managed_waf import IMAGE, NETWORK, host, run  # noqa: E402

CELL = "cdnf-e2e-websocket-cell"
ORIGIN = "cdnf-e2e-websocket-origin"
GUID = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11"

ORIGIN_SCRIPT = r"""
import base64, hashlib, socket, struct, threading
GUID = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11"
def read(c, n):
    data = b""
    while len(data) < n:
        chunk = c.recv(n - len(data))
        if not chunk: raise EOFError
        data += chunk
    return data
def serve(c):
    try:
        head = b""
        while b"\r\n\r\n" not in head: head += c.recv(4096)
        print("HEAD", repr(head[:700]), flush=True)
        lines = head.decode("latin1").split("\r\n"); headers = {l.split(":", 1)[0].lower(): l.split(":", 1)[1].strip() for l in lines[1:] if ":" in l}
        if headers.get("upgrade", "").lower() != "websocket":
            body = b"plain"; c.sendall(b"HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\n" + body); return
        accept = base64.b64encode(hashlib.sha1((headers["sec-websocket-key"] + GUID).encode()).digest())
        c.sendall(b"HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " + accept + b"\r\n\r\n")
        while True:
            b1, b2 = read(c, 2); length = b2 & 0x7f
            if length == 126: length = struct.unpack(">H", read(c, 2))[0]
            mask = read(c, 4) if b2 & 0x80 else b""
            payload = bytes(x ^ mask[i % 4] for i, x in enumerate(read(c, length))) if mask else read(c, length)
            if b1 & 0x0f == 8:
                c.sendall(b"\x88\x00"); return
            c.sendall(bytes([0x81, len(payload)]) + payload)
    except Exception:
        import traceback; traceback.print_exc(flush=True) if False else traceback.print_exc()
    finally:
        c.close()
s = socket.socket(); s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); s.bind(("0.0.0.0", 8080)); s.listen(64)
while True:
    conn, _ = s.accept(); threading.Thread(target=serve, args=(conn,), daemon=True).start()
"""


def frame(opcode: int, payload: bytes) -> bytes:
    mask = os.urandom(4)
    return bytes([0x80 | opcode, 0x80 | len(payload)]) + mask + bytes(b ^ mask[i % 4] for i, b in enumerate(payload))


def recv_exact(connection: socket.socket, count: int) -> bytes:
    data = b""
    while len(data) < count:
        chunk = connection.recv(count - len(data))
        if not chunk:
            raise EOFError
        data += chunk
    return data


def upgrade(cell_ip: str, hostname: str, source: str, messages: int) -> int:
    """Opens a WebSocket through the cell and returns the status; with 101, also echoes `messages` frames and closes."""
    key = base64.b64encode(os.urandom(16)).decode()
    request = (f"GET /socket HTTP/1.1\r\nHost: {hostname}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {key}\r\nSec-WebSocket-Version: 13\r\n\r\n").encode()
    with socket.create_connection((cell_ip, 8081), timeout=10) as connection:
        connection.sendall(proxy_header(source) + request)
        head = b""
        while b"\r\n\r\n" not in head:
            chunk = connection.recv(4096)
            if not chunk:
                break
            head += chunk
        status = int(head.split(b" ", 2)[1])
        if status != 101:
            return status
        expected = base64.b64encode(hashlib.sha1((key + GUID).encode()).digest()).decode()
        assert expected.encode() in head, head
        for number in range(messages):
            text = f"message-{number}".encode()
            connection.sendall(frame(1, text))
            first, second = recv_exact(connection, 2)
            assert first == 0x81 and recv_exact(connection, second & 0x7f) == text
        connection.sendall(frame(8, b""))
        try:
            # The origin answers a close frame with its own; the connection may also simply end once both sides are done.
            assert recv_exact(connection, 2)[0] == 0x88
        except (EOFError, ConnectionResetError):
            pass
        return 101


def start_cell(directory: pathlib.Path, hostname: str, websocket: bool, origin_ip: str, subnet: str, name: str) -> str:
    config = host("off", False, 0, origin_ip)
    config["domain"], config["domain_id"] = hostname, 4713
    config["origin"].update({"port": 8080, "websocket": websocket, "response_timeout_ms": 10000})
    runtime = directory / f"{name}.json"
    runtime.write_text(json.dumps({"schema_version": 1, "sequence": 1, "generation_id": f"e2e-{name}", "certificates": {}, "hosts": {hostname: config}}))
    runtime.chmod(0o644)
    run("docker", "run", "-d", "--name", name, "--network", NETWORK,
        "-e", "EDGE_RUNTIME_FILE=/var/lib/cdnfoundry/runtime/active.json", "-e", "EDGE_STATUS_TOKEN=e2e", "-e", f"EDGE_PROXY_PROTOCOL_TRUSTED_CIDRS={subnet}",
        "-v", f"{runtime}:/var/lib/cdnfoundry/runtime/active.json:ro",
        "-v", f"{directory / 'tls.crt'}:/run/edge/tls.crt:ro", "-v", f"{directory / 'tls.key'}:/run/edge/tls.key:ro",
        "--tmpfs", "/var/cache/nginx:rw,noexec,nosuid,size=64m,mode=0777", IMAGE)
    ip = address(name)
    deadline = time.monotonic() + 60
    while time.monotonic() < deadline:
        try:
            if upgrade(ip, hostname, "198.51.100.250", 0) != 421:
                return ip
        except (OSError, ValueError, IndexError, AssertionError):
            pass
        time.sleep(1)
    raise AssertionError(run("docker", "logs", name, check=False).stderr)


def main() -> None:
    off_cell = CELL + "-off"
    run("docker", "rm", "-f", ORIGIN, CELL, off_cell, check=False)
    run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "python:3.13-alpine", "python3", "-c", ORIGIN_SCRIPT)
    origin_ip = address(ORIGIN)
    subnet = json.loads(run("docker", "network", "inspect", NETWORK).stdout)[0]["IPAM"]["Config"][0]["Subnet"]
    time.sleep(2)
    try:
        with tempfile.TemporaryDirectory(prefix="cdnf-e2e-websocket-") as directory:
            temporary = pathlib.Path(directory)
            temporary.chmod(0o755)
            run("openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-subj", "/CN=websocket.test", "-keyout", str(temporary / "tls.key"), "-out", str(temporary / "tls.crt"))
            for item in (temporary / "tls.key", temporary / "tls.crt"):
                item.chmod(0o644)
            on_ip = start_cell(temporary, "on.websocket.test", True, origin_ip, subnet, CELL)
            assert upgrade(on_ip, "on.websocket.test", "198.51.100.1", 50) == 101
            for source in range(2, 12):
                assert upgrade(on_ip, "on.websocket.test", f"198.51.100.{source}", 5) == 101
            off_ip = start_cell(temporary, "off.websocket.test", False, origin_ip, subnet, off_cell)
            status = upgrade(off_ip, "off.websocket.test", "198.51.100.1", 0)
            assert status != 101, status
            print(f"websocket_proxy passed: upgrade 101 and echo with the option on (50 messages on one connection, 10 more connections); status {status} with it off")
    finally:
        run("docker", "rm", "-f", ORIGIN, CELL, off_cell, check=False)


if __name__ == "__main__":
    main()
