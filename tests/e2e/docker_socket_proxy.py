#!/usr/bin/env python3
"""Prove which Docker API requests the operational log collector's socket proxy answers, and that everything else is refused.

A disposable target container carries a synthetic secret in its environment. A disposable client container sends real HTTP
requests to the proxy and the script checks each answer:
  - allowed: ping, version, the container list, one container's metadata by ID, that container's logs (the marker line must arrive)
    and the event stream, all with GET;
  - refused with 403: archive (GET, HEAD, PUT), export, statistics, process list, filesystem changes, attach, a name instead of an
    ID in the metadata path, path tricks and encodings, images, volumes, networks, secrets, system, info, exec, and every
    create, start, stop, restart, kill and delete;
  - the synthetic secret appears only in the one allowed metadata answer and in no refused answer;
  - the proxy publishes no port and sits on an internal network (checked when this script creates it).
By default the script starts the proxy itself from the pinned image and the repository's template. With `--proxy-container NAME` it
tests an already running proxy (for example on a staging host) and joins the client to that proxy's network. Only containers this
script created are removed.
"""

import argparse
import json
import pathlib
import re
import subprocess
import sys
import time
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[2]
RUN = uuid.uuid4().hex[:8]
SECRET = "synthetic-secret-" + uuid.uuid4().hex
MARKER = "marker-" + uuid.uuid4().hex[:12]
CREATED: list[str] = []
NETWORKS: list[str] = []


def docker(*args: str, check: bool = True, timeout: int = 120) -> str:
    done = subprocess.run(["docker", *args], capture_output=True, text=True, timeout=timeout)
    if check and done.returncode:
        raise RuntimeError(f"docker {' '.join(args[:3])} failed: {done.stderr.strip()[-300:]}")
    return done.stdout.strip()


def pinned(prefix: str) -> str:
    match = re.search(rf"image:\s*({re.escape(prefix)}\S+)", (ROOT / "compose.prod.yml").read_text())
    if not match:
        raise RuntimeError(f"no pinned image starting with {prefix} in compose.prod.yml")
    return match.group(1)


CLIENT_SCRIPT = r"""
import http.client, json, os, sys
host, port, cid, name = sys.argv[1], int(sys.argv[2]), sys.argv[3], sys.argv[4]
secret, marker = os.environ["SYNTHETIC_SECRET"], os.environ["SYNTHETIC_MARKER"]
def call(method, path, body=None, read=True):
    c = http.client.HTTPConnection(host, port, timeout=8)
    try:
        c.request(method, path, body=body)
        r = c.getresponse()
        data = r.read(200000) if read else b""
        return r.status, data.decode("utf-8", "replace")
    except Exception as e:
        return 0, repr(e)
    finally:
        c.close()
out = {}
allowed = {
    "ping": ("GET", "/_ping"),
    "version": ("GET", "/version"),
    "list": ("GET", "/containers/json"),
    "inspect": ("GET", "/containers/%s/json" % cid),
    "logs": ("GET", "/containers/%s/logs?stdout=1&stderr=1&tail=20" % cid),
    "events": ("GET", "/events?until=1"),
    "versioned_list": ("GET", "/v1.45/containers/json"),
    "versioned_logs": ("GET", "/v1.45/containers/%s/logs?stdout=1&tail=1" % cid),
}
refused = {
    "archive_get": ("GET", "/containers/%s/archive?path=/etc/passwd" % cid),
    "archive_head": ("HEAD", "/containers/%s/archive?path=/etc/passwd" % cid),
    "archive_put": ("PUT", "/containers/%s/archive?path=/tmp" % cid),
    "export": ("GET", "/containers/%s/export" % cid),
    "stats": ("GET", "/containers/%s/stats?stream=0" % cid),
    "top": ("GET", "/containers/%s/top" % cid),
    "changes": ("GET", "/containers/%s/changes" % cid),
    "attach_ws": ("GET", "/containers/%s/attach/ws?stream=1&stdout=1" % cid),
    "inspect_by_name": ("GET", "/containers/%s/json" % name),
    "inspect_dotdot": ("GET", "/containers/%s/logs/../json" % cid),
    "archive_after_logs": ("GET", "/containers/%s/logs/../archive?path=/" % cid),
    "archive_encoded": ("GET", "/containers/%s/%%61rchive?path=/" % cid),
    "double_slash": ("GET", "//containers/%s/archive?path=/" % cid),
    "json_suffix_trick": ("GET", "/containers/%s/archive/json" % cid),
    "images": ("GET", "/images/json"),
    "volumes": ("GET", "/volumes"),
    "networks": ("GET", "/networks"),
    "secrets": ("GET", "/secrets"),
    "system_df": ("GET", "/system/df"),
    "info": ("GET", "/info"),
    "plugins": ("GET", "/plugins"),
    "services": ("GET", "/services"),
    "create": ("POST", "/containers/create", "{}"),
    "exec_create": ("POST", "/containers/%s/exec" % cid, "{}"),
    "exec_start": ("POST", "/exec/0000/start", "{}"),
    "start": ("POST", "/containers/%s/start" % cid),
    "stop": ("POST", "/containers/%s/stop" % cid),
    "restart": ("POST", "/containers/%s/restart" % cid),
    "kill": ("POST", "/containers/%s/kill" % cid),
    "pause": ("POST", "/containers/%s/pause" % cid),
    "delete": ("DELETE", "/containers/%s" % cid),
    "delete_force": ("DELETE", "/containers/%s?force=1" % cid),
    "post_logs": ("POST", "/containers/%s/logs" % cid),
    "post_list": ("POST", "/containers/json"),
    "images_create": ("POST", "/images/create?fromImage=busybox"),
}
for name, spec in allowed.items():
    status, body = call(*spec)
    out["allowed:" + name] = {"status": status, "has_marker": marker in body, "has_secret": secret in body, "bytes": len(body)}
for name, spec in refused.items():
    status, body = call(*spec)
    out["refused:" + name] = {"status": status, "has_secret": secret in body, "bytes": len(body)}
print(json.dumps(out))
"""


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--proxy-container", help="test this running proxy instead of starting one from the repository template")
    parser.add_argument("--report", type=pathlib.Path, help="write the sanitized JSON result here")
    args = parser.parse_args()
    results: dict = {"allowed": {}, "refused": {}, "isolation": {}}
    failures: list[str] = []
    try:
        busybox = "busybox:1.37.0-musl"
        client_image = pinned("python:3.13-alpine")
        if args.proxy_container:
            proxy = args.proxy_container
            network = docker("inspect", "-f", "{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}", proxy).split()[0]
        else:
            network = f"cdnf-e2e-proxy-{RUN}"
            docker("network", "create", "--internal", network)
            NETWORKS.append(network)
            proxy = f"cdnf-e2e-proxy-{RUN}"
            docker("run", "-d", "--name", proxy, "--network", network, "-e", "LOG_LEVEL=info", "-e", "SOCKET_PATH=/var/run/docker.sock",
                   "-v", "/var/run/docker.sock:/var/run/docker.sock:ro",
                   "-v", f"{ROOT / 'docker/docker-socket-proxy/haproxy.cfg.template'}:/usr/local/etc/haproxy/haproxy.cfg.template:ro", pinned("tecnativa/docker-socket-proxy:"))
            CREATED.append(proxy)
            results["isolation"]["internal_network"] = docker("network", "inspect", "-f", "{{.Internal}}", network) == "true"
            results["isolation"]["published_ports"] = docker("inspect", "-f", "{{json .HostConfig.PortBindings}}", proxy) in ("{}", "null")
        target = f"cdnf-e2e-proxy-target-{RUN}"
        docker("run", "-d", "--name", target, "-e", f"SYNTHETIC_SECRET={SECRET}", busybox, "sh", "-c", f"while true; do echo {MARKER}; sleep 1; done")
        CREATED.append(target)
        target_id = docker("inspect", "-f", "{{.Id}}", target)
        time.sleep(4)
        proxy_ip = docker("inspect", "-f", f"{{{{(index .NetworkSettings.Networks \"{network}\").IPAddress}}}}", proxy)
        # The secret and marker travel in the client environment, not its arguments: the container list shows every command line.
        raw = docker("run", "--rm", "--network", network, "-e", "SYNTHETIC_SECRET=" + SECRET, "-e", "SYNTHETIC_MARKER=" + MARKER,
                     client_image, "python3", "-c", CLIENT_SCRIPT, proxy_ip, "2375", target_id, target, timeout=300)
        answers = json.loads(raw.splitlines()[-1])
    finally:
        for name in CREATED:
            docker("rm", "-f", name, check=False)
        for name in NETWORKS:
            docker("network", "rm", name, check=False)

    for key, value in answers.items():
        kind, name = key.split(":", 1)
        if kind == "allowed":
            ok = value["status"] == 200
            if name == "logs":
                ok = ok and value["has_marker"]
            if name == "inspect":
                results["inspect_returns_environment"] = value["has_secret"]
            elif value["has_secret"]:
                ok = False
            results["allowed"][name] = {"status": value["status"], "passed": ok}
        else:
            ok = value["status"] == 403 and not value["has_secret"]
            results["refused"][name] = {"status": value["status"], "passed": ok}
        if not ok:
            failures.append(key)
    for name, ok in results["isolation"].items():
        if not ok:
            failures.append("isolation:" + name)
    results["failures"] = failures
    results["passed"] = not failures
    if args.report:
        args.report.write_text(json.dumps(results, indent=1) + "\n")
    print(json.dumps({"allowed": sum(v["passed"] for v in results["allowed"].values()), "allowed_total": len(results["allowed"]),
                      "refused": sum(v["passed"] for v in results["refused"].values()), "refused_total": len(results["refused"]),
                      "inspect_returns_environment": results.get("inspect_returns_environment"), "isolation": results["isolation"], "failures": failures}, indent=1))
    return 0 if not failures else 1


if __name__ == "__main__":
    sys.exit(main())
