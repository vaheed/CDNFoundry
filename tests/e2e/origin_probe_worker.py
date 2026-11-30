#!/usr/bin/env python3
"""The origin probe worker as a real container with the limits Compose gives it, driven over its unix socket.

The agent image is built from the working tree and started in worker mode exactly as `compose.prod.yml` defines the service: read-only
root, no capabilities, no new privileges, 128 MB, 0.25 CPU, 128 PIDs, a small tmpfs, and a volume for the socket. A disposable nginx
origin shares its network. The script checks a healthy probe, a refused port (blocked_destination), an expired task, a task of another
type, a burst of concurrent probes bounded by the worker's slots, and records the worker's memory and PIDs after the burst.
"""

import json
import os
import pathlib
import subprocess
import sys
import tempfile
import threading
import time
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[2]
SUFFIX = uuid.uuid4().hex[:12]
IMAGE = "cdnfoundry/edge-agent:probe-worker"
NETWORK, WORKER, ORIGIN = (f"probe-e2e-{kind}-{SUFFIX}" for kind in ("net", "worker", "origin"))


def run(*command: str, check: bool = True) -> subprocess.CompletedProcess:
    done = subprocess.run(command, capture_output=True, text=True, timeout=300)
    if check and done.returncode:
        raise SystemExit(f"{' '.join(command)}\n{done.stderr}")
    return done


def call(socket: str, task: dict) -> tuple[str, dict | str]:
    out = run("curl", "-s", "--max-time", "40", "--unix-socket", socket, "-X", "POST", "http://worker/probe", "-d", json.dumps(task), "-w", "\n%{http_code}", check=False).stdout
    body, _, code = out.rpartition("\n")
    try:
        return code, json.loads(body)
    except ValueError:
        return code, body


def main() -> None:
    run("docker", "build", "-q", "-t", IMAGE, str(ROOT / "edge-agent"))
    run("docker", "network", "create", NETWORK)
    temporary = tempfile.TemporaryDirectory(prefix="cdnf-probe-socket-")
    socket_directory = pathlib.Path(temporary.name)
    os.chown(socket_directory, 10101, 10101)  # production agent/worker identity
    socket_directory.chmod(0o750)
    try:
        run("docker", "run", "-d", "--name", WORKER, "--network", NETWORK, "--read-only", "--cap-drop", "ALL", "--security-opt", "no-new-privileges",
            "--memory", "128m", "--cpus", "0.25", "--pids-limit", "128", "--tmpfs", "/tmp:size=8m", "-e", "EDGE_PROBE_SOCKET=/run/probe/probe.sock",
            "-v", f"{socket_directory}:/run/probe", IMAGE, "--origin-probe-worker")
        run("docker", "run", "-d", "--name", ORIGIN, "--network", NETWORK, "nginx:1.30.3-alpine")
        origin_ip = run("docker", "inspect", "-f", f'{{{{(index .NetworkSettings.Networks "{NETWORK}").IPAddress}}}}', ORIGIN).stdout.strip()
        socket = str(socket_directory / "probe.sock")
        deadline = time.monotonic() + 30
        while run("docker", "exec", WORKER, "/usr/local/bin/edge-agent", "--origin-probe-worker-healthcheck", check=False).returncode and time.monotonic() < deadline:
            time.sleep(1)
        if run("docker", "exec", WORKER, "/usr/local/bin/edge-agent", "--origin-probe-worker-healthcheck", check=False).returncode:
            raise AssertionError("worker readiness failed: " + run("docker", "logs", "--tail", "20", WORKER, check=False).stderr)
        task = {"id": "t1", "type": "origin_test", "payload": {"address_family": 4, "addresses": [origin_ip], "private_allowlist": [origin_ip + "/32"], "blocked_networks": [], "probe_expires_at": int(time.time()) + 120,
                "origin": {"host": origin_ip, "scheme": "http", "host_header": "origin.example", "sni": "", "port": 80, "verify_tls": False, "connect_timeout_ms": 1000, "response_timeout_ms": 2000, "health_check": {"path": "/"}}}}

        code, result = call(socket, task)
        assert code == "200" and result["status"] == "healthy" and result["http_status"] == 200, (code, result)
        assert call(socket, task)[1]["failure_reason"] == "task_replayed"
        refused = json.loads(json.dumps(task))
        refused["id"] = "refused-port"
        refused["payload"]["origin"]["port"] = 81
        assert call(socket, refused)[1]["failure_reason"] == "blocked_destination"
        expired = json.loads(json.dumps(task))
        expired["id"] = "expired-task"
        expired["payload"]["probe_expires_at"] = int(time.time()) - 5
        assert call(socket, expired)[1]["failure_reason"] == "task_expired"
        assert call(socket, {"type": "cache_purge"})[0] == "400", "only origin tests run"

        outcomes: list[str] = []
        started = time.monotonic()
        def burst(index: int) -> None:
            code, result = call(socket, {**task, "id": f"burst-{index}"})
            if code == "429":
                outcomes.append("worker_busy")
            elif code == "200" and isinstance(result, dict):
                outcomes.append(result.get("failure_reason") or result.get("status", "invalid"))
            else:
                outcomes.append(f"unexpected_http_{code}")

        threads = [threading.Thread(target=burst, args=(index,)) for index in range(120)]
        [thread.start() for thread in threads]
        [thread.join() for thread in threads]
        elapsed = time.monotonic() - started
        assert len(outcomes) == 120 and outcomes.count("healthy") > 0 and set(outcomes) <= {"healthy", "worker_busy"}, outcomes
        stats = run("docker", "stats", "--no-stream", "--format", "{{.MemUsage}} pids={{.PIDs}}", WORKER).stdout.strip()
        print(f"120 distinct concurrent probes in {elapsed:.2f} s: healthy={outcomes.count('healthy')} busy={outcomes.count('worker_busy')}; worker {stats}")
        slow_name = ORIGIN + "-slow"
        run("docker", "run", "-d", "--name", slow_name, "--network", NETWORK, "--entrypoint", "nc", "nginx:1.30.3-alpine", "-lk", "-p", "80", "-e", "sleep", "30")
        slow_ip = run("docker", "inspect", "-f", f'{{{{(index .NetworkSettings.Networks "{NETWORK}").IPAddress}}}}', slow_name).stdout.strip()
        slow = json.loads(json.dumps(task))
        slow["payload"].update(addresses=[slow_ip], private_allowlist=[slow_ip + "/32"], probe_expires_at=int(time.time()) + 120)
        slow["payload"]["origin"].update(host=slow_ip, connect_timeout_ms=1000, response_timeout_ms=1500)
        outcomes.clear()
        barrier = threading.Barrier(120)

        def saturate(index: int) -> None:
            barrier.wait(timeout=30)
            code, result = call(socket, {**slow, "id": f"slow-{index}"})
            outcomes.append("worker_busy" if code == "429" else result.get("failure_reason", "invalid") if code == "200" and isinstance(result, dict) else f"unexpected_http_{code}")

        threads = [threading.Thread(target=saturate, args=(index,)) for index in range(120)]
        started = time.monotonic()
        [thread.start() for thread in threads]
        [thread.join() for thread in threads]
        assert len(outcomes) == 120 and outcomes.count("worker_busy") > 0 and outcomes.count("connect_timeout") > 0 and set(outcomes) <= {"connect_timeout", "worker_busy"}, outcomes
        assert call(socket, {**task, "id": "after-saturation"})[1]["status"] == "healthy"
        print(f"120 synchronized stalled probes in {time.monotonic() - started:.2f} s: timed_out={outcomes.count('connect_timeout')} busy={outcomes.count('worker_busy')}; recovery=passed")

        before = json.loads(run("docker", "inspect", WORKER).stdout)[0]
        run("docker", "stop", "--time", "2", WORKER)
        assert call(socket, {**task, "id": "worker-stopped"})[0] == "000", "A stopped worker cannot return an origin verdict"
        run("docker", "start", WORKER)
        deadline = time.monotonic() + 30
        while run("docker", "exec", WORKER, "/usr/local/bin/edge-agent", "--origin-probe-worker-healthcheck", check=False).returncode and time.monotonic() < deadline:
            time.sleep(.25)
        after = json.loads(run("docker", "inspect", WORKER).stdout)[0]
        assert before["Id"] == after["Id"] and before["State"]["StartedAt"] != after["State"]["StartedAt"]
        assert call(socket, {**task, "id": "worker-restarted"})[1]["status"] == "healthy"
        print("worker stop, socket failure, restart, readiness and fresh probe: passed")
        inspect = json.loads(run("docker", "inspect", WORKER).stdout)[0]["HostConfig"]
        assert inspect["ReadonlyRootfs"] and inspect["Memory"] == 128 * 1024 * 1024 and inspect["PidsLimit"] == 128 and inspect["CapDrop"] == ["ALL"], inspect
        print("e2e origin probe worker passed")
    finally:
        for name in (WORKER, ORIGIN, ORIGIN + "-slow"):
            run("docker", "rm", "-f", name, check=False)
        run("docker", "network", "rm", NETWORK, check=False)
        temporary.cleanup()


if __name__ == "__main__":
    sys.exit(main())
