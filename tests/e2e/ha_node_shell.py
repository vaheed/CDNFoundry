#!/usr/bin/env python3
"""Stands in for `ssh root@ADDRESS COMMAND` in the two-node qualification.

The two "nodes" are directories on this host. The fleet tool addresses a node by IP and a fixed deploy
directory; this maps both onto that node's directory and its own Compose project, and runs the command
there with a shell, reading standard input as ssh would (the bundle archive arrives that way).
"""
from __future__ import annotations

import os
import json
from pathlib import Path
import subprocess
import sys

DEPLOY = "/opt/cdnfoundry"


def main() -> int:
    target, command = sys.argv[1], sys.argv[2]
    address = target.rsplit("@", 1)[-1]
    lab = os.environ["HA_LAB_ROOT"]
    node = {value: key for key, value in (item.split("=") for item in os.environ["HA_LAB_NODES"].split(","))}[address]
    directory = f"{lab}/{node}/cdnfoundry"
    os.makedirs(os.path.dirname(directory), exist_ok=True)
    environment = {**os.environ, "COMPOSE_PROJECT_NAME": f"{os.environ['HA_LAB_PROJECT']}-{node}"}
    code = subprocess.run(["sh", "-c", command.replace(DEPLOY, directory)], env=environment, check=False).returncode
    if code and './start.sh' in command:
        diagnostic = Path(lab) / f'{node}-start-failure'
        diagnostic.mkdir(mode=0o700, exist_ok=True)
        try:
            containers = subprocess.run(['docker', 'ps', '-aq', '--filter',
                                        'label=com.docker.compose.project='+environment['COMPOSE_PROJECT_NAME']],
                                       capture_output=True, text=True, check=True).stdout.split()
            for identifier in containers:
                raw = subprocess.run(['docker', 'inspect', identifier], capture_output=True, text=True, check=True)
                container = json.loads(raw.stdout)[0]
                service = container['Config'].get('Labels', {}).get('com.docker.compose.service', 'unknown')
                if service not in {'core', 'web', 'edge-control'}:
                    continue
                state = diagnostic / f'{service}.json'
                state.touch(mode=0o600)
                state.write_text(json.dumps({'state': container['State'], 'networks': container['NetworkSettings']['Networks']}, indent=2))
                for suffix, arguments in [('log', ['logs', '--tail', '100', identifier]),
                                          ('dns', ['exec', identifier, 'getent', 'hosts', 'core-fpm']),
                                          ('fpm', ['exec', identifier, 'cat', '/tmp/php-fpm-pool.conf'])]:
                    result = subprocess.run(['docker', *arguments], capture_output=True, text=True, timeout=10)
                    target = diagnostic / f'{service}.{suffix}'
                    target.touch(mode=0o600)
                    target.write_text(result.stdout + result.stderr)
            print(f'HA node start failure diagnostics: {diagnostic}', flush=True)
        except Exception as error:
            print(f'HA node diagnostic capture failed: {type(error).__name__}', flush=True)
    # The lab pins every network's subnet so the two projects never collide with other Docker networks on this host.
    override = f"{lab}/{node}/compose.override.yml"
    if code == 0 and os.path.exists(override) and os.path.isdir(directory):
        subprocess.run(["cp", override, f"{directory}/compose.override.yml"], check=True)
    return code


if __name__ == "__main__":
    raise SystemExit(main())
