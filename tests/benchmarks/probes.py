#!/usr/bin/env python3
"""Run the component probes of the performance audit and record each in the shared result format.

    python3 tests/benchmarks/probes.py agent_scale --sizes 1000,10000 --runs 3
    python3 tests/benchmarks/probes.py cell_state_decode --sizes 1000,10000 --image cdnfoundry/edge-runtime:bench-candidate
    python3 tests/benchmarks/probes.py gateway_relay --gib 4 --runs 3

agent_scale    edge-agent TestAgentScaleProbe: compile, serialize and stored-state load time and allocation per domain count.
cell_state_decode  one cell's runtime file of N synthetic hosts decoded by the cell's LuaJIT: decode time, Lua heap, and a
               host lookup, as a worker does on every state change.
gateway_relay  edge-gateway TestRelayThroughputProbe: relay throughput and CPU per gigabyte beside a plain io.Copy floor.

Each run prints one JSON line per size; the result (every run's values, the host profile, the parameters) goes to
storage/benchmarks/ and, with --update-baseline, sanitized to tests/benchmarks/baselines/. These probes have no gate
yet: they are compared by reading, against the baseline of the same host profile.
"""
from __future__ import annotations

import argparse
import json
import pathlib
import subprocess
import sys
import tempfile
import time

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import benchlib  # noqa: E402

ROOT = benchlib.ROOT
GO_IMAGE = "golang:1.26.12"
VERSION = 1
DECODE_LUA = r"""
package.cpath = "/usr/local/openresty/lualib/?.so;" .. package.cpath
local cjson = require "cjson.safe"
local clock = require("os").clock
collectgarbage("collect")
local base = collectgarbage("count")
local file = io.open(arg[1], "rb"); local raw = file:read("*a"); file:close()
local started = clock()
local decoded = cjson.decode(raw)
local decode_seconds = clock() - started
raw = nil
collectgarbage("collect")
local heap = collectgarbage("count") - base
local hosts, found = decoded.hosts, 0
started = clock()
for index = 1, 200000 do
    if hosts["www.d" .. (100000 + index % tonumber(arg[2])) .. ".probe.test"] then found = found + 1 end
end
local lookup = clock() - started
assert(found == 200000, "a host is missing")
print(string.format('{"decode_ms":%.1f,"lua_heap_mib":%.1f,"lookup_ns":%.0f}', decode_seconds * 1000, heap / 1024, lookup / 200000 * 1e9))
"""


def json_lines(text: str) -> list[dict]:
    return [json.loads(line) for line in text.splitlines() if line.startswith("{")]


def go_probe(module: str, test: str, environment: dict[str, str]) -> list[dict]:
    command = ["docker", "run", "--rm", "-v", f"{ROOT / module}:/src", "-w", "/src"]
    for name, value in environment.items():
        command += ["-e", f"{name}={value}"]
    command += [GO_IMAGE, "go", "test", "-run", f"^{test}$", "-count=1", "-v", "."]
    completed = subprocess.run(command, check=True, capture_output=True, text=True, timeout=3600)
    return json_lines(completed.stdout)


def synthetic_cell_state(count: int, path: pathlib.Path) -> None:
    """A cell runtime file of `count` hosts shaped like a real one, written without holding it all in memory."""
    host = ('{"domain_id":%d,"domain":"d%d.probe.test","settings":{"enabled":true,"http_versions":["1.1","2"]},'
            '"tls":{"mode":"managed","certificate_id":"c%d"},"waf":{"name":"off","off_rules":[],"exclusions":[]},'
            '"cache":{"enabled":true,"mode":"normal","epoch":1,"edge_ttl_seconds":3600,"query_policy":"include_all",'
            '"status_ttl_seconds":{"200":3600,"404":60},"maximum_object_bytes":104857600,"profile_name":"standard"},'
            '"security":{"state":"normal","rules":[],"limits":{"requests_per_second":100,"request_burst":200},'
            '"allowed_methods":["GET","HEAD","POST"]},"rules":{"caches":[],"headers":[],"rewrites":[],"redirects":[]},'
            '"origin":{"host":"origin.probe.test","port":80,"scheme":"http","connect_timeout_ms":1000,"response_timeout_ms":5000}}')
    certificate = '{"id":"c%d","names":["d%d.probe.test"],"certificate_pem":"' + "A" * 1300 + '"}'
    with path.open("w") as output:
        output.write('{"schema_version":1,"sequence":1,"generation_id":"probe","ip_lists":{},"hosts":{')
        for index in range(count):
            identifier = 100000 + index
            output.write(("," if index else "") + f'"www.d{identifier}.probe.test":' + host % (identifier, identifier, identifier))
        output.write('},"certificates":{')
        for index in range(count):
            identifier = 100000 + index
            output.write(("," if index else "") + f'"c{identifier}":' + certificate % (identifier, identifier))
        output.write("}}")


def decode_probe(sizes: list[int], image: str) -> list[dict]:
    lines = []
    with tempfile.TemporaryDirectory(prefix="cdnf-decode-probe-") as directory:
        folder = pathlib.Path(directory)
        (folder / "decode.lua").write_text(DECODE_LUA)
        for size in sizes:
            state = folder / "state.json"
            synthetic_cell_state(size, state)
            completed = subprocess.run(["docker", "run", "--rm", "-v", f"{folder}:/probe:ro", "--entrypoint", "luajit", image,
                                        "/probe/decode.lua", "/probe/state.json", str(size)],
                                       check=True, capture_output=True, text=True, timeout=1800)
            line = json_lines(completed.stdout)[-1]
            lines.append({"hosts": size, "state_mib": round(state.stat().st_size / 1048576, 1), **line})
    return lines


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("probe", choices=["agent_scale", "cell_state_decode", "gateway_relay"])
    parser.add_argument("--sizes", default="1000,10000")
    parser.add_argument("--gib", type=int, default=4)
    parser.add_argument("--runs", type=int, default=3)
    parser.add_argument("--image", default="cdnfoundry/edge-runtime:bench-candidate")
    parser.add_argument("--update-baseline", action="store_true")
    args = parser.parse_args()
    sizes = [int(value) for value in args.sizes.split(",") if value.strip()]
    runs: list[dict] = []
    for _ in range(args.runs):
        if args.probe == "agent_scale":
            lines = go_probe("edge-agent", "TestAgentScaleProbe", {"CDNF_AGENT_SCALE_DOMAINS": args.sizes})
            key = "domains"
        elif args.probe == "cell_state_decode":
            lines = decode_probe(sizes, args.image)
            key = "hosts"
        else:
            lines = go_probe("edge-gateway", "TestRelayThroughputProbe", {"CDNF_RELAY_PROBE_GIB": str(args.gib)})
            key = "relay"
        run: dict[str, float] = {}
        for line in lines:
            label = line.pop(key)
            for name, value in line.items():
                if isinstance(value, (int, float)):
                    run[f"{label}.{name}"] = value
        runs.append(run)
        print(json.dumps(run, sort_keys=True), flush=True)
    parameters = {"sizes": sizes} if args.probe != "gateway_relay" else {"gib": args.gib}
    document = benchlib.result(args.probe, VERSION, parameters, runs, image=args.image if args.probe == "cell_state_decode" else "")
    path = benchlib.write_raw(document, f"{args.probe}-{time.strftime('%Y%m%dT%H%M%S')}")
    print(f"raw result: {path.relative_to(ROOT)}", file=sys.stderr)
    if args.update_baseline:
        benchlib.BASELINE_DIRECTORY.mkdir(parents=True, exist_ok=True)
        (benchlib.BASELINE_DIRECTORY / f"{args.probe}.json").write_text(json.dumps(benchlib.sanitize(document), indent=2, sort_keys=True) + "\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
