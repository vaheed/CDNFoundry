from __future__ import annotations

import os
import subprocess
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]


def test_the_scanner_starts_the_signature_updater_again_after_it_exits(tmp_path: Path) -> None:
    # A refused download makes freshclam exit; without a restart no signature update ever happens again (seen on both staging edges).
    for name in ("compose.prod.yml", "compose.dev.yml"):
        script = yaml.safe_load((ROOT / name).read_text())["services"]["upload-scanner"]["command"][0]
        stubs = tmp_path / name
        stubs.mkdir()
        for command, body in {
            "chown": "exit 0", "rm": "exit 0",
            "freshclam": 'echo x >> "$STATE/runs"; exit 11',
            # The wait between attempts is skipped; clamd keeps the container running until the updater has run three times.
            "sleep": 'exec /bin/sleep 0.05',
            "clamd": 'for i in $(seq 1 100); do [ "$(wc -l < "$STATE/runs" 2>/dev/null || echo 0)" -ge 3 ] && exit 0; /bin/sleep 0.05; done; exit 1',
        }.items():
            (stubs / command).write_text(f"#!/bin/sh\n{body}\n")
            (stubs / command).chmod(0o755)
        done = subprocess.run(["/bin/sh", "-ec", script], env={**os.environ, "PATH": f"{stubs}:{os.environ['PATH']}", "STATE": str(stubs)}, timeout=30, check=False)
        # The updater loop outlives the stub clamd; stopping the stubs ends it.
        (stubs / "sleep").write_text('#!/bin/sh\nkill "$PPID"\n')
        assert done.returncode == 0, f"{name}: the updater ran only once"
