#!/usr/bin/env python3
"""Fill a real Vector disk buffer of the edge event sink while ClickHouse is unreachable, and record what the operator can see.

A disposable Vector runs the repository's `docker/vector/vector.yaml` (with the edge sink's buffer at Vector's 256 MiB minimum, so the run
takes minutes) with its own data directory and a ClickHouse endpoint that never answers. Events are posted to the authenticated edge
source until the buffer stops growing. The run checks and records that
  1. Vector stays up, its memory stays inside the container limit and a wrong secret is still refused while the buffer is full,
  2. the buffer on disk stays within its configured maximum,
  3. the buffer stops accepting events one data file (128 MiB) short of its maximum, so the usable capacity is the maximum minus 134217728
     bytes, and the alert expression in docker/prometheus/telemetry-alerts.yml, which divides by that capacity, is true,
  4. how many accepted events were lost without any discard metric (the measured loss window), and whether any metric counted them.
Nothing from the development stack is touched. The disposable container, network and data directory are removed at the end.
"""

import http.client
import json
import pathlib
import re
import subprocess
import tempfile
import time
import uuid
import base64

ROOT = pathlib.Path(__file__).resolve().parents[2]
NAME, NETWORK = "cdnf-e2e-saturation-vector", "cdnf-e2e-saturation"
TOKEN = "saturation-" + uuid.uuid4().hex
BUFFER_BYTES = 268435488  # Vector's smallest disk buffer; the production edge sink uses 1 GiB with the same drop_newest rule
BATCH = 500
DATA_FILE_BYTES = 134217728
LIMIT_BYTES = 12 * BUFFER_BYTES  # stop sending after this much traffic whatever happens


def run(*command: str, check: bool = True, timeout: int = 120) -> subprocess.CompletedProcess[str]:
    result = subprocess.run(command, capture_output=True, text=True, timeout=timeout)
    if check and result.returncode:
        raise RuntimeError(f"{' '.join(command[:4])} failed: {result.stderr[-400:]}")
    return result


def metrics(ip: str) -> str:
    connection = http.client.HTTPConnection(ip, 9598, timeout=10)
    connection.request("GET", "/metrics")
    return connection.getresponse().read().decode()


def post(ip: str, body: bytes, token: str = TOKEN) -> int:
    connection = http.client.HTTPConnection(ip, 8686, timeout=30)
    authorization = "Basic " + base64.b64encode(f"cdnf:{token}".encode()).decode()
    connection.request("POST", "/", body=body, headers={"Content-Type": "application/json", "Authorization": authorization})
    response = connection.getresponse()
    response.read()
    connection.close()
    return response.status


def events(count: int, padding: str) -> bytes:
    return json.dumps([{
        "occurred_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()), "event_id": str(uuid.uuid4()), "domain_id": 1, "hostname": "saturation.test",
        "method": "GET", "path": "/" + padding, "status": 200, "bytes_in": 100, "bytes_out": 2000, "cache_status": "MISS",
        "client_ip": "198.51.100.7", "edge_id": "saturation-edge", "event_type": "request", "security_action": "allow",
    } for _ in range(count)]).encode()


def memory_mib() -> int:
    usage = run("docker", "stats", "--no-stream", "--format", "{{.MemUsage}}", NAME).stdout.split("/")[0].strip()
    number, unit = re.match(r"([\d.]+)\s*([A-Za-z]+)", usage).groups()
    return int(float(number) * {"kib": 1 / 1024, "mib": 1, "gib": 1024, "b": 1 / 1048576}[unit.lower()])


def directory_bytes(path: pathlib.Path) -> int:
    return sum(item.stat().st_size for item in path.rglob("*") if item.is_file())


def series(text: str, name: str) -> list[str]:
    return [line for line in text.splitlines() if line.startswith(name + "{") or line.startswith(name + " ")]


def value(line: str) -> float:
    """The sample of one exposition line; Vector appends a millisecond timestamp after it."""
    parts = line.split()
    return float(parts[-2] if len(parts) >= 3 and parts[-1].isdigit() and len(parts[-1]) >= 12 else parts[-1])


def total(text: str, name: str, component: str | None = None) -> float:
    return sum(value(line) for line in series(text, name) if component is None or f'component_id="{component}"' in line)


def main() -> None:
    image = run("docker", "inspect", "cdnfoundry-dev-vector-1", "--format", "{{.Config.Image}}").stdout.strip()
    run("docker", "rm", "-f", NAME, check=False)
    run("docker", "network", "rm", NETWORK, check=False)
    run("docker", "network", "create", NETWORK)
    report: dict = {}
    with tempfile.TemporaryDirectory(prefix="cdnf-e2e-saturation-") as directory:
        data = pathlib.Path(directory) / "data"
        data.mkdir()
        # The repository's configuration with only the edge sink's buffer size lowered, so the run fills it in minutes.
        config = pathlib.Path(directory) / "vector.yaml"
        text = (ROOT / "docker/vector/vector.yaml").read_text()
        assert "max_size: 1073741824" in text
        config.write_text(text.replace("max_size: 1073741824", f"max_size: {BUFFER_BYTES}"))
        try:
            run("docker", "run", "-d", "--name", NAME, "--network", NETWORK, "--memory", "1g", "--cpus", "2",
                "-e", f"EDGE_STATUS_TOKEN={TOKEN}", "-e", "VECTOR_DANGEROUSLY_ALLOW_ENV_VAR_INTERPOLATION=true", "-e", "CLICKHOUSE_ENDPOINT=http://clickhouse-down:8123", "-e", "CLICKHOUSE_USER=saturation", "-e", "CLICKHOUSE_PASSWORD=saturation",
                "-v", f"{config}:/etc/vector/vector.yaml:ro", "-v", f"{data}:/vector-data-dir", image, "--config", "/etc/vector/vector.yaml")
            ip = json.loads(run("docker", "inspect", NAME).stdout)[0]["NetworkSettings"]["Networks"][NETWORK]["IPAddress"]
            deadline = time.monotonic() + 60
            while True:
                try:
                    metrics(ip)
                    break
                except OSError:
                    assert time.monotonic() < deadline, run("docker", "logs", NAME, check=False).stderr[-800:]
                    time.sleep(1)
            assert post(ip, events(1, "x"), "wrong-secret") in (401, 403), "a wrong secret was accepted"
            padding = "p" * 3000
            body = events(BATCH, padding)
            usable = BUFFER_BYTES - DATA_FILE_BYTES
            sent_bytes = sent = polls = 0
            peak_memory = 0
            saturated_at = None
            while sent_bytes < LIMIT_BYTES:
                status = post(ip, body)
                assert status == 200, f"the source answered {status}"
                sent += BATCH
                sent_bytes += len(body)
                if sent % (BATCH * 20) == 0:
                    now = metrics(ip)
                    polls += 1
                    peak_memory = max(peak_memory, memory_mib())
                    if total(now, "vector_buffer_size_bytes", "clickhouse_edge") >= 0.98 * usable:
                        saturated_at = saturated_at or sent
                        if sent >= saturated_at + BATCH * 100:
                            break
            time.sleep(10)
            final = metrics(ip)
            disk = directory_bytes(data)
            state = json.loads(run("docker", "inspect", NAME).stdout)[0]["State"]
            assert state["Running"] and not state["OOMKilled"], state
            assert saturated_at is not None, "the buffer never reached its usable capacity before the traffic limit"
            size = total(final, "vector_buffer_size_bytes", "clickhouse_edge")
            buffered = total(final, "vector_buffer_received_events_total", "clickhouse_edge")
            discarded = sum(value(line) for line in series(final, "vector_buffer_discarded_events_total") + series(final, "vector_component_discarded_events_total") if 'component_id="clickhouse_edge"' in line)
            report = {
                "events_accepted": sent, "events_buffered": int(buffered), "events_lost_uncounted": int(sent - buffered - discarded), "events_counted_as_discarded": int(discarded),
                "buffer_bytes": int(size), "buffer_max_bytes": BUFFER_BYTES, "usable_bytes": usable, "usable_share_used": round(size / usable, 4), "data_dir_bytes": disk,
                "peak_memory_mib": peak_memory, "alert_expression_true": size / usable > 0.98,
            }
            assert disk <= BUFFER_BYTES + 64 * 1024 * 1024, f"the buffer grew past its configured maximum: {disk}"
            assert size <= BUFFER_BYTES, size
            assert report["alert_expression_true"], "the buffer is full and the alert expression does not see it"
            assert size / BUFFER_BYTES < 0.6, "the minimum buffer is expected to stop at one data file; a different Vector version needs the alert reviewed"
            assert post(ip, events(1, "x"), "wrong-secret") in (401, 403), "a wrong secret was accepted while the buffer was full"
        finally:
            run("docker", "rm", "-f", NAME, check=False)
            run("docker", "network", "rm", NETWORK, check=False)
    print(json.dumps(report, indent=2))
    print("e2e telemetry buffer saturation passed")


if __name__ == "__main__":
    main()
