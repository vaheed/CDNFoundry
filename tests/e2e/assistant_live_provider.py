#!/usr/bin/env python3
"""Qualify a real inference provider through CDNFoundry's isolated queue worker."""

import argparse
import base64
import json
import os
from pathlib import Path
import secrets
import subprocess
import tempfile
import time
import uuid


ROOT = Path(__file__).resolve().parents[2]
VALKEY = 'valkey/valkey:9.1.2-alpine3.24@sha256:a0dbf4c1d5708782907c10e2c72deff317518518b5288a58416981d9db95d30b'

BOOT = r"""
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('qualification') || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== getenv('DB_DATABASE')
    || !str_starts_with(getenv('DB_DATABASE'), '/tmp/cdnf-assistant-live-')
    || config('database.connections.sqlite.url') || config('database.redis.default.host') !== '127.0.0.1'
    || (string) config('database.redis.default.port') !== getenv('REDIS_PORT') || config('database.redis.default.url')) {
    exit(91);
}
"""

ENQUEUE = r"""
$actor = App\Models\User::factory()->admin()->create();
$settings = app(App\Ai\ManageAssistantSettings::class);
$settings->save($actor, [
    'provider' => getenv('CDNF_ASSISTANT_TEST_PROVIDER'),
    'model' => getenv('CDNF_ASSISTANT_TEST_MODEL'),
    'credential' => getenv('CDNF_ASSISTANT_TEST_API_KEY') ?: null,
    'enabled' => false, 'admin_enabled' => false, 'domain_enabled' => false, 'external_sharing' => false,
    'timeout_seconds' => 30, 'daily_requests' => 1, 'daily_user_requests' => 1, 'daily_tokens' => 1024,
]);
if ($settings->queueConnectionTest($actor)->status !== 'pending') {
    exit(92);
}
"""

RESULT = r"""
$operation = App\Models\Operation::query()->where('type', App\Ai\ManageAssistantSettings::CONNECTION_TEST)->sole();
echo json_encode([
    'status' => $operation->status,
    'error' => $operation->error,
    'latency_ms' => $operation->result['latency_ms'] ?? null,
], JSON_THROW_ON_ERROR);
"""


def docker(*args):
    return subprocess.run(['docker', *args], capture_output=True, text=True, timeout=60, check=True).stdout.strip()


def start_valkey(name):
    docker('run', '--rm', '-d', '--name', name, '--tmpfs', '/data', '-p', '127.0.0.1::6379', VALKEY)
    for _ in range(25):
        try:
            if docker('exec', name, 'valkey-cli', 'ping') == 'PONG':
                break
        except subprocess.CalledProcessError:
            pass
        time.sleep(1)
    else:
        raise RuntimeError('Disposable Valkey did not start.')
    address, port = docker('port', name, '6379/tcp').rsplit(':', 1)
    if address != '127.0.0.1' or not port.isdecimal():
        raise RuntimeError('Disposable Valkey is missing its loopback binding.')
    return port


def qualify(args, work, redis_port):
    storage = work / 'storage'
    for folder in ('app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'):
        (storage / folder).mkdir(parents=True)
    database = work / 'assistant.sqlite'
    database.touch()
    env = {
        **os.environ,
        'APP_ENV': 'qualification', 'APP_DEBUG': 'false',
        'APP_KEY': 'base64:' + base64.b64encode(secrets.token_bytes(32)).decode(),
        'APP_CONFIG_CACHE': str(work / 'config.php'),
        'DB_CONNECTION': 'sqlite', 'DB_DATABASE': str(database), 'DB_URL': '',
        'LARAVEL_STORAGE_PATH': str(storage), 'VIEW_COMPILED_PATH': str(storage / 'framework/views'),
        'CACHE_STORE': 'array', 'SESSION_DRIVER': 'array', 'QUEUE_CONNECTION': 'redis', 'LOG_CHANNEL': 'stderr',
        'REDIS_CLIENT': 'predis', 'REDIS_URL': '', 'REDIS_HOST': '127.0.0.1', 'REDIS_PORT': redis_port,
        'REDIS_USERNAME': 'null', 'REDIS_PASSWORD': 'null', 'REDIS_DB': '0',
        'CDNF_ASSISTANT_TEST_PROVIDER': args.provider, 'CDNF_ASSISTANT_TEST_MODEL': args.model,
    }

    credential = env.pop('CDNF_ASSISTANT_TEST_API_KEY', '')

    def php(label, *command, extra_env=None):
        ca_option = ['-d', f'curl.cainfo={args.ca_file.resolve()}'] if args.ca_file else []
        process = subprocess.run(
            ['php', *ca_option, *command], cwd=ROOT / 'core', env={**env, **(extra_env or {})},
            text=True, capture_output=True, timeout=60,
        )
        if process.returncode:
            raise RuntimeError(f'{label} exited with status {process.returncode}.')
        return process.stdout.strip()

    php('Database isolation guard', '-r', BOOT)
    php('Disposable database migration', 'artisan', 'migrate', '--force', '--no-interaction')
    php('Enqueue connection test', '-r', BOOT + ENQUEUE, extra_env={'CDNF_ASSISTANT_TEST_API_KEY': credential})
    php('Run connection worker', 'artisan', 'queue:work', 'redis', '--queue=assistant', '--once', '--stop-when-empty', '--no-interaction')
    result = json.loads(php('Read operation', '-r', BOOT + RESULT))
    print(json.dumps({'provider': args.provider, **result}))
    return 0 if result['status'] == 'succeeded' and isinstance(result['latency_ms'], int) else 1


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--provider', choices=('openai', 'private'), required=True)
    parser.add_argument('--model', required=True)
    parser.add_argument('--ca-file', type=Path, help='CA bundle for the private HTTPS fixture')
    args = parser.parse_args()
    if args.provider == 'openai' and (args.ca_file or not os.environ.get('CDNF_ASSISTANT_TEST_API_KEY')):
        parser.error('OpenAI requires CDNF_ASSISTANT_TEST_API_KEY and the system trust store.')
    if args.provider == 'private' and not all(os.environ.get(key) for key in ('ASSISTANT_PRIVATE_URL', 'ASSISTANT_PRIVATE_ADDRESS')):
        parser.error('Private inference requires ASSISTANT_PRIVATE_URL and ASSISTANT_PRIVATE_ADDRESS.')

    name = 'cdnf-assistant-qualification-' + uuid.uuid4().hex[:12]
    with tempfile.TemporaryDirectory(prefix='cdnf-assistant-live-', dir='/tmp') as directory:
        try:
            return qualify(args, Path(directory), start_valkey(name))
        finally:
            subprocess.run(['docker', 'stop', name], capture_output=True, timeout=30)


if __name__ == '__main__':
    raise SystemExit(main())
