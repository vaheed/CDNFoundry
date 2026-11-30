#!/usr/bin/env python3
"""Measure the real Laravel HTTP deadline, shared failure memory and recovery on an isolated network."""
from __future__ import annotations

from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
from pathlib import Path
import subprocess
import tempfile
import threading
import time
import uuid

ROOT = Path(__file__).resolve().parents[2]
PHP = r'''<?php
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Isolated analytics qualification database guard failed');
}
config(['cache.default'=>'array', 'services.clickhouse.url'=>getenv('CDNF_ANALYTICS_FIXTURE_URL')]);
$store = app(App\Support\AnalyticsStore::class);
$range = ['from'=>Carbon\CarbonImmutable::now()->subHour(), 'to'=>Carbon\CarbonImmutable::now()];
$elapsed = [];
foreach (['traffic', 'cache'] as $view) {
    $started = hrtime(true);
    try {
        $store->aggregate(null, $range, $view);
        throw new RuntimeException('A delayed store must remain explicitly unavailable');
    } catch (App\Exceptions\AnalyticsUnavailableException) {
        $elapsed[] = (hrtime(true)-$started)/1e9;
    }
}
if ($elapsed[0] < 3.5 || $elapsed[0] > 6.0 || $elapsed[1] > 1.0) {
    throw new RuntimeException('The HTTP deadline or shared failure bound failed: '.json_encode($elapsed));
}
Carbon\Carbon::setTestNow(now()->addSeconds(11));
$rows = $store->aggregate(null, $range, 'traffic');
if ($rows !== [['requests'=>17]]) { throw new RuntimeException('Recovery did not read the actual endpoint'); }
echo json_encode(['analytics_availability'=>'passed', 'http_timeout_seconds'=>round($elapsed[0],3), 'remembered_failure_seconds'=>round($elapsed[1],3), 'recovery'=>'passed']).PHP_EOL;
'''


def run(*args: str, **kwargs: object) -> subprocess.CompletedProcess:
    result = subprocess.run(args, cwd=ROOT, text=True, capture_output=True, timeout=120, **kwargs)
    if result.returncode:
        raise RuntimeError(f'{args[0]} failed ({result.returncode}): {result.stderr[-1600:]} {result.stdout[-1600:]}')
    return result


def main() -> None:
    network = 'cdnf-analytics-availability-'+uuid.uuid4().hex[:12]
    container = network+'-core'
    server = None
    served = 0
    lock = threading.Lock()

    class Endpoint(BaseHTTPRequestHandler):
        def log_message(self, *_: object) -> None:
            pass

        def do_POST(self) -> None:
            nonlocal served
            self.rfile.read(int(self.headers.get('Content-Length', '0')))
            with lock:
                served += 1
                ordinal = served
            if ordinal == 1:
                time.sleep(7)
            body = b'{"requests":17}\n'
            try:
                self.send_response(200)
                self.send_header('Content-Type', 'application/x-ndjson')
                self.send_header('Content-Length', str(len(body)))
                self.end_headers()
                self.wfile.write(body)
            except (BrokenPipeError, ConnectionResetError):
                pass

    try:
        run('docker', 'network', 'create', '--internal', network)
        gateway = json.loads(run('docker', 'network', 'inspect', network).stdout)[0]['IPAM']['Config'][0]['Gateway']
        server = ThreadingHTTPServer((gateway, 0), Endpoint)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        with tempfile.TemporaryDirectory(prefix=network) as directory:
            override = Path(directory)/'compose.yml'
            override.write_text('services:\n  core:\n    networks: !override [analytics_availability]\nnetworks:\n  analytics_availability:\n    external: true\n    name: '+network+'\n')
            result = run('docker', 'compose', '-f', 'compose.dev.yml', '-f', 'compose.test.yml', '-f', str(override),
                'run', '--rm', '--no-deps', '-T', '--name', container, '-e', f'CDNF_ANALYTICS_FIXTURE_URL=http://{gateway}:{server.server_port}', 'core', 'php', input=PHP)
            lines = [line for line in result.stdout.splitlines() if line.startswith('{"analytics_availability"')]
            if len(lines) != 1:
                raise AssertionError('The guarded PHP fixture did not produce its qualification result')
            with lock:
                if served != 2:
                    raise AssertionError(f'Expected one timed-out query and one recovered query, observed {served}')
            print(lines[0])
    finally:
        if server is not None:
            server.shutdown()
            server.server_close()
        subprocess.run(['docker', 'rm', '-f', container], capture_output=True, text=True, timeout=30)
        removed = subprocess.run(['docker', 'network', 'rm', network], capture_output=True, text=True, timeout=30)
        if removed.returncode and subprocess.run(['docker', 'network', 'inspect', network], capture_output=True, timeout=30).returncode == 0:
            raise RuntimeError('Failed to remove the isolated analytics qualification network')


if __name__ == '__main__':
    main()
