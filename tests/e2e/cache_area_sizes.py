#!/usr/bin/env python3
"""Check that EDGE_CACHE_MAX_SIZE sizes the four cache areas of a real cell image.

Starts the edge-runtime image's own entrypoint with several values, reads the cache
areas it wrote, and runs `openresty -t` on the result. Invalid values must stop the
cell before OpenResty starts. Uses a throwaway self-signed certificate and no network.
"""
from __future__ import annotations

import argparse
import re
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PATTERN = re.compile(r"content/(\w+) levels=1:2 keys_zone=cache_\1:(\d+)m max_size=(\d+)m inactive=(\w+) min_free=(\d+)m")


def run(*command: str, check: bool = True) -> subprocess.CompletedProcess:
    return subprocess.run(command, check=check, text=True, capture_output=True)


def areas(image: str, certificates: Path, value: str | None) -> tuple[int, dict, str]:
    environment = ["-e", f"EDGE_CACHE_MAX_SIZE={value}"] if value is not None else []
    result = run("docker", "run", "--rm", "--network", "none", "--add-host", "vector:127.0.0.1", *environment,
                 "-v", f"{certificates}:/run/edge:ro", "--entrypoint", "sh", image, "-c",
                 "/usr/local/bin/cdnfoundry-edge-entrypoint /usr/local/openresty/bin/openresty -t >/tmp/out 2>&1; "
                 "code=$?; cat /var/lib/nginx/tmp/cache-paths.conf 2>/dev/null; echo ---; cat /tmp/out; exit $code", check=False)
    rendered, _, output = result.stdout.partition("---")
    parsed = {match[0]: {"keys": int(match[1]), "size": int(match[2]), "inactive": match[3], "min_free": int(match[4])}
              for match in PATTERN.findall(rendered)}
    return result.returncode, parsed, output


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--image", help="Existing edge-runtime image; built from this checkout when omitted")
    args = parser.parse_args()
    image = args.image or "cdnfoundry/edge-runtime:cache-area-sizes"
    if args.image is None:
        run("docker", "build", "-f", "docker/openresty/Dockerfile", "-t", image, str(ROOT))
    with tempfile.TemporaryDirectory(prefix="cdnf-cache-areas-") as directory:
        certificates = Path(directory)
        run("openssl", "req", "-x509", "-newkey", "ec", "-pkeyopt", "ec_paramgen_curve:P-256", "-nodes", "-days", "1",
            "-subj", "/CN=cache-areas.test", "-keyout", str(certificates / "tls.key"), "-out", str(certificates / "tls.crt"))
        for item in certificates.iterdir():
            item.chmod(0o644)
        certificates.chmod(0o755)

        code, default, output = areas(image, certificates, None)
        assert code == 0, output
        assert default == {
            "small": {"keys": 8, "size": 256, "inactive": "30m", "min_free": 32},
            "standard": {"keys": 16, "size": 1024, "inactive": "1h", "min_free": 64},
            "large": {"keys": 32, "size": 4096, "inactive": "6h", "min_free": 256},
            "streaming": {"keys": 32, "size": 8192, "inactive": "24h", "min_free": 512},
        }, default

        code, large, output = areas(image, certificates, "200g")
        assert code == 0, output
        assert abs(sum(area["size"] for area in large.values()) - 200 * 1024) < 8, large
        assert [large[name]["keys"] for name in ("small", "standard", "large", "streaming")] == [32, 128, 64, 64], large
        assert all(large[name]["min_free"] == default[name]["min_free"] for name in default), large
        assert all(large[name]["inactive"] == default[name]["inactive"] for name in default), large

        code, small, output = areas(image, certificates, "1g")
        assert code == 0 and all(area["size"] >= 16 and area["keys"] >= 1 for area in small.values()), (small, output)

        for invalid in ("500m", "65t", "10", "x5g", "5gb", "-1g"):
            code, rendered, output = areas(image, certificates, invalid)
            assert code != 0 and not rendered and "EDGE_CACHE_MAX_SIZE" in output, (invalid, code, output)
    print("cache_area_sizes=passed default=unchanged sized=200g bounds=1g..64t invalid_rejected=6")


if __name__ == "__main__":
    main()
