#!/usr/bin/env python3
"""Fail when a tracked file names real staging infrastructure.

Real addresses and domains never belong in git. The values come from the untracked `.stage` folder on the machine that
has it (public IPs in servers.json and fleet.json, plus one name per line in `.stage/denylist.txt`). Without `.stage`
there is nothing to compare, so the check passes and says so. It prints only file and line, never the value.
"""
from __future__ import annotations

import ipaddress
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
STAGE = ROOT / '.stage'
IPV4 = re.compile(r'\b(?:\d{1,3}\.){3}\d{1,3}\b')


def secrets() -> set[str]:
    found: set[str] = set()
    for name in ('servers.json', 'fleet/fleet.json'):
        path = STAGE / name
        if path.is_file():
            for raw in IPV4.findall(path.read_text(errors='ignore')):
                try:
                    address = ipaddress.ip_address(raw)
                except ValueError:
                    continue
                if address.is_global:
                    found.add(raw)
    denylist = STAGE / 'denylist.txt'
    if denylist.is_file():
        found.update(line.strip().lower() for line in denylist.read_text().splitlines() if line.strip() and not line.startswith('#'))
    return found


def main() -> int:
    values = secrets()
    if not values:
        print('no_real_infrastructure=skipped (no .stage values on this machine)')
        return 0
    files = subprocess.check_output(['git', '-C', str(ROOT), 'ls-files', '-z'], text=True).split('\0')
    hits: list[str] = []
    for name in filter(None, files):
        path = ROOT / name
        if not path.is_file() or path.stat().st_size > 5_000_000:
            continue
        try:
            text = path.read_text(errors='ignore').lower()
        except OSError:
            continue
        for number, line in enumerate(text.splitlines(), 1):
            if any(value in line for value in values):
                hits.append(f'{name}:{number}')
    if hits:
        print('Real staging infrastructure appears in tracked files (values not printed):')
        print('\n'.join(hits[:50]))
        return 1
    print(f'no_real_infrastructure=passed values={len(values)}')
    return 0


if __name__ == '__main__':
    sys.exit(main())
