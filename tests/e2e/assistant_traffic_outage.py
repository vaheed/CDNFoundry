#!/usr/bin/env python3
"""Verify assistant traffic isolation and fallback on disposable ClickHouse and PostgreSQL."""

import base64
import os
from pathlib import Path
import re
import secrets
import subprocess
import tempfile
import time
import urllib.request
import uuid


ROOT = Path(__file__).resolve().parents[2]
POSTGRES = 'postgres:18.6-alpine3.24@sha256:6c538e7206ea40ff740ef27883529390a690b6ead6ba96b44c67a9f7c638e8fd'
CLICKHOUSE = 'clickhouse/clickhouse-server:26.8.7.19-alpine@sha256:2bece7c646f08865eadc2000a60427e2964adf2b46908a6d476dfa7cc5408720'
PHP = r"""
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! $app->environment('qualification') || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.database') !== 'assistant_qualification') {
    exit(90);
}
$mode = $argv[1];
if ($mode === 'seed') {
    $actor = App\Models\User::factory()->create();
    $hour = now('UTC')->startOfHour()->subHour();
    foreach (['selected' => 12, 'other' => 900] as $label => $requests) {
        $domain = App\Models\Domain::query()->create([
            'name' => "$label.assistant.example", 'display_name' => $label, 'lifecycle_state' => 'active',
        ]);
        App\Models\UsageRollup::query()->create([
            'domain_id' => $domain->id, 'interval_start' => $hour, 'interval_end' => $hour->copy()->addHour(),
            'granularity' => 'hour', 'requests' => $requests,
        ]);
        if ($label === 'selected') {
            $domain->users()->attach($actor);
        }
        echo $domain->id, ' ';
    }

    return;
}
$actor = App\Models\User::query()->sole();
$domain = App\Models\Domain::query()->where('name', 'selected.assistant.example')->sole();
$tool = App\Ai\PlatformAssistant::forPanelUser($actor, $domain)->toolFor(App\Enums\AssistantTopic::Traffic);
if ($mode === 'revoked') {
    $domain->users()->detach($actor);
}
$data = json_decode($tool->handle(new Laravel\Ai\Tools\Request), true, flags: JSON_THROW_ON_ERROR);
$ok = match ($mode) {
    'healthy' => ($data['source'] ?? null) === 'analytics' && $data['requests'] === 25
        && $data['responses_502'] === 25 && $data['cache_misses'] === 25,
    'outage' => ($data['source'] ?? null) === 'accounting' && $data['requests'] === 12
        && $data['partial'] === true && ! array_key_exists('security_blocks', $data),
    'revoked' => $data === ['availability' => 'unavailable'],
};
if (! $ok) {
    fwrite(STDERR, json_encode(array_diff_key($data, ['domain' => true])).PHP_EOL);
    exit(92);
}
echo "assistant_traffic_{$mode}=passed\n";
"""


def run(label, *command, env=None, sql=None, check=True):
    result = subprocess.run(command, cwd=ROOT / 'core', env=env, input=sql, text=True, capture_output=True, timeout=90)
    if check and result.returncode:
        raise RuntimeError(f'{label} exited with status {result.returncode}: {result.stderr[-700:]}')
    return result


def loopback_port(container, port):
    binding = run('check fixture binding', 'docker', 'port', container, port).stdout.strip()
    if not re.fullmatch(r'127\.0\.0\.1:[0-9]+', binding):
        raise RuntimeError('A fixture was not bound to loopback')
    return binding.rsplit(':', 1)[1]


def main():
    identifier = uuid.uuid4().hex[:12]
    postgres = f'cdnf-assistant-traffic-pg-{identifier}'
    clickhouse = f'cdnf-assistant-traffic-ch-{identifier}'
    env = {
        **os.environ,
        'POSTGRES_DB': 'assistant_qualification', 'POSTGRES_PASSWORD': secrets.token_hex(20),
        'CLICKHOUSE_DATABASE': 'cdnf', 'CLICKHOUSE_USER': 'cdnf', 'CLICKHOUSE_PASSWORD': secrets.token_hex(20),
    }
    with tempfile.TemporaryDirectory(prefix='cdnf-assistant-traffic-') as work:
        try:
            run('start PostgreSQL', 'docker', 'run', '-d', '--name', postgres, '--tmpfs', '/var/lib/postgresql',
                '-e', 'POSTGRES_DB', '-e', 'POSTGRES_PASSWORD', '-p', '127.0.0.1::5432', POSTGRES, env=env)
            run('start ClickHouse', 'docker', 'run', '-d', '--name', clickhouse, '--tmpfs', '/var/lib/clickhouse',
                '-e', 'CLICKHOUSE_USER', '-e', 'CLICKHOUSE_PASSWORD', '-p', '127.0.0.1::8123', CLICKHOUSE, env=env)
            env.update({
                'APP_ENV': 'qualification', 'APP_CONFIG_CACHE': f'{work}/config.php', 'CACHE_STORE': 'array',
                'APP_KEY': 'base64:' + base64.b64encode(secrets.token_bytes(32)).decode(), 'APP_DEBUG': 'false',
                'LOG_CHANNEL': 'stderr',
                'DB_CONNECTION': 'pgsql', 'DB_URL': '', 'DB_HOST': '127.0.0.1',
                'DB_PORT': loopback_port(postgres, '5432/tcp'), 'DB_USERNAME': 'postgres',
                'DB_PASSWORD': env['POSTGRES_PASSWORD'], 'DB_DATABASE': env['POSTGRES_DB'], 'USAGE_DB_HOST': '',
                'CLICKHOUSE_URL': f'http://127.0.0.1:{loopback_port(clickhouse, "8123/tcp")}',
            })
            for _ in range(40):
                postgres_ready = run('check PostgreSQL', 'docker', 'exec', postgres, 'pg_isready', '-q', check=False)
                try:
                    with urllib.request.urlopen(f'{env["CLICKHOUSE_URL"]}/ping', timeout=1) as response:
                        if postgres_ready.returncode == 0 and response.read() == b'Ok.\n':
                            break
                except OSError:
                    pass
                time.sleep(1)
            else:
                raise RuntimeError('The disposable database containers did not become ready')

            def ch(sql):
                run('apply ClickHouse fixture', 'docker', 'exec', '-i', clickhouse, 'sh', '-ec',
                    'clickhouse-client --user "$CLICKHOUSE_USER" --password "$CLICKHOUSE_PASSWORD" --multiquery', sql=sql)

            ch((ROOT / 'docker/clickhouse/init.sql').read_text())
            run('migrate PostgreSQL', 'php', 'artisan', 'migrate', '--force', '--no-interaction', env=env)
            selected, other = map(int, run('seed domains', 'php', '-r', PHP, 'seed', env=env).stdout.split())
            ch('INSERT INTO cdnf.edge_hourly (interval_start, domain_id, status, cache_status, requests) VALUES '
               f"(toStartOfHour(now('UTC')) - INTERVAL 1 HOUR, {selected}, 502, 'MISS', 25), "
               f"(toStartOfHour(now('UTC')) - INTERVAL 1 HOUR, {other}, 502, 'MISS', 700);")
            print(run('healthy traffic check', 'php', '-r', PHP, 'healthy', env=env).stdout.strip())
            run('stop disposable ClickHouse', 'docker', 'stop', clickhouse)
            for mode in ('outage', 'revoked'):
                print(run(f'{mode} traffic check', 'php', '-r', PHP, mode, env=env).stdout.strip())
        finally:
            run('remove disposable databases', 'docker', 'rm', '-f', postgres, clickhouse, check=False)


if __name__ == '__main__':
    main()
