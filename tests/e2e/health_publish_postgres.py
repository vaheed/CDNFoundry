#!/usr/bin/env python3
"""Qualify the health publisher on a disposable PostgreSQL, never PHPUnit.

The unit suite runs on SQLite, which hides queries that only PostgreSQL rejects. A JSON-path `pluck` on a failed origin
test crashed `cdnf:health:publish` on PostgreSQL every minute, so the status page and the administrator dashboard never
got a snapshot. This runs the real migrations, builds both kinds of failed origin test (one that never got an edge task,
one that did), and requires the publisher to exit 0 and count each failure once.
No existing database, container, or named volume is mutated.
"""
from __future__ import annotations

import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import uuid

ROOT = Path(__file__).resolve().parents[2]
IMAGE = 'postgres@sha256:9a8afca54e7861fd90fab5fdf4c42477a6b1cb7d293595148e674e0a3181de15'
DATABASE = 'cdnf_health_qualification'
PHP = r'''<?php
require getenv('CDNF_QUALIFICATION_ROOT').'/core/vendor/autoload.php';
$app = require getenv('CDNF_QUALIFICATION_ROOT').'/core/bootstrap/app.php';
$app->useStoragePath(getenv('CDNF_QUALIFICATION_STORAGE'));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (app()->environment() !== 'qualification' || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'cdnf_health_qualification'
    || ! str_starts_with(getenv('CDNF_QUALIFICATION_INSTANCE'), 'cdnf-health-qualification-')) {
    throw new RuntimeException('Isolated PostgreSQL identity guard failed.');
}
use Illuminate\Support\Facades\Artisan;
use App\Models\{Domain, Edge, EdgeTask, Operation};
use App\Support\SystemHealth;

$mode = $argv[1];
if ($mode === 'init') {
    if (Artisan::call('migrate', ['--force' => true]) !== 0) {
        throw new RuntimeException('Disposable PostgreSQL migration failed: '.Artisan::output());
    }
    $edge = Edge::query()->create(['name' => 'edge-x', 'country_code' => 'DE', 'continent_code' => 'EU']);
    $make = function (string $name) {
        $domain = Domain::query()->create(['name' => $name, 'display_name' => $name, 'lifecycle_state' => 'pending_verification', 'revision' => 1]);

        return Operation::query()->create([
            'type' => 'edge.origin_test', 'status' => 'failed', 'domain_id' => $domain->id, 'input' => ['domain_id' => $domain->id],
            'error' => 'No selected worker has fresh compatible egress and available capacity.', 'finished_at' => now(),
        ]);
    };
    $undispatched = $make('undispatched.example.test');
    $dispatched = $make('dispatched.example.test');
    EdgeTask::query()->create(['edge_id' => $edge->id, 'type' => 'origin_test', 'status' => 'failed',
        'payload' => ['operation_id' => $dispatched->id], 'finished_at' => now()]);
    echo "initialized\n";
} elseif ($mode === 'publish') {
    $code = Artisan::call('cdnf:health:publish');
    $health = app(SystemHealth::class);
    echo json_encode([
        'exit' => $code, 'output' => trim(Artisan::output()),
        'origin_tests_failed' => $health->customerHealth()['origin_tests_failed'],
        'operations' => $health->components()['operations']['status'],
    ])."\n";
}
'''


def main() -> None:
    identifier = 'cdnf-health-qualification-' + uuid.uuid4().hex[:12]
    with tempfile.TemporaryDirectory(prefix=identifier) as directory:
        root = Path(directory)
        script = root / 'qualification.php'
        script.write_text(PHP)
        for path in ('framework/cache', 'framework/sessions', 'framework/views', 'logs'):
            (root / 'storage' / path).mkdir(parents=True, exist_ok=True)
        subprocess.run(['docker', 'run', '-d', '--name', identifier, '--label', 'cdnfoundry.qualification=health-publish',
                        '--tmpfs', '/var/lib/postgresql:rw,size=512m', '--memory', '512m', '--cpus', '1',
                        '-p', '127.0.0.1::5432', '-e', 'POSTGRES_PASSWORD=isolated-fixture-only',
                        '-e', f'POSTGRES_DB={DATABASE}', IMAGE], check=True, capture_output=True)
        try:
            port = subprocess.check_output(['docker', 'port', identifier, '5432/tcp'], text=True).strip().rsplit(':', 1)[1]
            for _ in range(60):
                if subprocess.run(['docker', 'exec', identifier, 'pg_isready', '-h', '127.0.0.1', '-U', 'postgres'], capture_output=True).returncode == 0:
                    break
                time.sleep(0.5)
            else:
                raise RuntimeError('Disposable PostgreSQL did not become ready')
            env = {**os.environ, 'APP_ENV': 'qualification', 'APP_KEY': 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                   'APP_CONFIG_CACHE': str(root / 'config.php'), 'DB_CONNECTION': 'pgsql', 'DB_URL': '',
                   'DB_HOST': '127.0.0.1', 'DB_PORT': port, 'DB_DATABASE': DATABASE,
                   'DB_USERNAME': 'postgres', 'DB_PASSWORD': 'isolated-fixture-only',
                   'CACHE_STORE': 'array', 'QUEUE_CONNECTION': 'sync', 'SESSION_DRIVER': 'array', 'LOG_CHANNEL': 'stderr',
                   'CDNF_QUALIFICATION_INSTANCE': identifier, 'CDNF_QUALIFICATION_ROOT': str(ROOT),
                   'CDNF_QUALIFICATION_STORAGE': str(root / 'storage')}
            initialized = subprocess.run(['php', str(script), 'init'], env=env, capture_output=True, text=True)
            assert initialized.stdout.strip() == 'initialized', {'stdout': initialized.stdout[-800:], 'stderr': initialized.stderr[-800:]}
            published = subprocess.run(['php', str(script), 'publish'], env=env, capture_output=True, text=True)
            assert published.returncode == 0, {'stdout': published.stdout[-800:], 'stderr': published.stderr[-1500:]}
            lines = published.stdout.strip().splitlines()
            assert lines and lines[-1].startswith('{'), {'stdout': published.stdout[-800:], 'stderr': published.stderr[-1500:]}
            result = json.loads(lines[-1])
            assert result['exit'] == 0, result
            # Two failed tests: one never got an edge task, one did. Each is customer health, counted once.
            assert result['origin_tests_failed'] == 2, result
            # A worker-less origin test never holds the platform at degraded.
            assert result['operations'] == 'healthy', result
            print(f"health_publish_postgres=passed origin_tests_failed={result['origin_tests_failed']} operations={result['operations']}")
        finally:
            subprocess.run(['docker', 'rm', '-f', '-v', identifier], capture_output=True)


if __name__ == '__main__':
    main()
