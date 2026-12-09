#!/usr/bin/env python3
"""Open-loop load at a fixed rate, for ``edge_cell_benchmark.py --rate``. It runs inside the load generator container.

wrk can only pause between requests, so its rate falls when responses slow down. Here request ``i`` is due at ``i / rate``
seconds whatever the earlier ones did, and latency is counted from that due time, so a slow server cannot hide behind
requests that were never sent. It reads the same BENCH_ variables as the wrk script and prints the same result line.
"""

import http.client
import json
import os
import statistics
import sys
import threading
import time
import urllib.parse

WORKERS = 64


def main() -> None:
    url, rate, duration = urllib.parse.urlsplit(sys.argv[1]), float(sys.argv[2]), float(sys.argv[3])
    hosts = os.environ["BENCH_HOSTS"].split(",")
    method = os.environ.get("BENCH_METHOD", "GET")
    size = int(os.environ.get("BENCH_BODY_BYTES") or 0)
    body, content_type = None, "application/x-www-form-urlencoded"
    if size:
        body = b"field=" + b"a" * size
        if os.environ.get("BENCH_JSON_BODY") == "1":
            body, content_type = b'{"messages":"' + b"a" * size + b'"}', "application/json"
        elif os.environ.get("BENCH_LOGIN_BODY") == "1":
            body = b"user=alice&" + body

    total = int(rate * duration)
    latencies: list[float] = []
    errors = {"errors_connect": 0, "errors_read": 0, "errors_write": 0, "errors_timeout": 0, "errors_status": 0}
    lock = threading.Lock()
    position = [0]
    started = time.monotonic() + 0.2

    def worker() -> None:
        connection = None
        while True:
            with lock:
                index = position[0]
                position[0] += 1
            if index >= total:
                return
            due = started + index / rate
            time.sleep(max(0.0, due - time.monotonic()))
            headers = {"Host": hosts[index % len(hosts)], "User-Agent": "Mozilla/5.0 (X11; Linux x86_64) bench"}
            if body:
                headers["Content-Type"] = content_type
            try:
                if connection is None:
                    connection = http.client.HTTPConnection(url.hostname, url.port, timeout=5)
                connection.request(method, url.path, body=body, headers=headers)
                response = connection.getresponse()
                response.read()
                with lock:
                    latencies.append((time.monotonic() - due) * 1000)
                    errors["errors_status"] += response.status >= 400
                if response.will_close:
                    connection = None
            except TimeoutError:
                connection = None
                with lock:
                    errors["errors_timeout"] += 1
            except (OSError, http.client.HTTPException):
                connection = None
                with lock:
                    errors["errors_read"] += 1

    threads = [threading.Thread(target=worker) for _ in range(WORKERS)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()
    cuts = statistics.quantiles(latencies, n=100)
    result = {"requests": len(latencies), "duration_us": (time.monotonic() - started) * 1e6, **errors,
              "p50_ms": cuts[49], "p95_ms": cuts[94], "p99_ms": cuts[98], "max_ms": max(latencies)}
    print("BENCH_RESULT " + json.dumps(result))


if __name__ == "__main__":
    main()
