#!/usr/bin/env python3
"""Refuse a committed benchmark result that has the wrong shape or names a host, an address or a local path.

Run by `make docs-check`. Raw results stay in storage/benchmarks/ (outside git); only sanitized ones are committed.
"""
from __future__ import annotations

import json
import pathlib
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import benchlib  # noqa: E402


def main() -> int:
    directory = pathlib.Path(sys.argv[1]) if len(sys.argv) > 1 else benchlib.BASELINE_DIRECTORY
    problems: list[str] = []
    files = sorted(directory.glob("*.json")) if directory.is_dir() else []
    for path in files:
        name = path.name
        try:
            document = json.loads(path.read_text())
        except ValueError as error:
            problems.append(f"{name}: not JSON ({error})")
            continue
        problems += [f"{name}: {problem}" for problem in benchlib.validate(document)]
        problems += [f"{name}: {where} names a host, an address or a local path" for where in benchlib.leaks(document)]
    if problems:
        print("\n".join(problems))
        return 1
    print(f"benchmark_results=passed files={len(files)}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
