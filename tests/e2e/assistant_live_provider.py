#!/usr/bin/env python3
"""Qualify a real inference provider through CDNFoundry's isolated queue worker."""

import argparse
import base64
import json
import os
from pathlib import Path
import re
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

QUEUE_CONVERSATION = r"""
$actor = App\Models\User::query()->sole();
$settings = App\Models\AssistantSetting::query()->findOrFail(App\Models\AssistantSetting::ID);
app(App\Ai\ManageAssistantSettings::class)->save($actor, [
    'provider' => $settings->provider, 'model' => $settings->model, 'credential' => null,
    'enabled' => true, 'admin_enabled' => true, 'domain_enabled' => false, 'external_sharing' => true,
    'timeout_seconds' => 30, 'daily_requests' => 2, 'daily_user_requests' => 2, 'daily_tokens' => 13312,
]);
$service = app(App\Ai\AssistantConversations::class);
$conversation = $service->start($actor);
$turn = $service->send($actor, $conversation, App\Enums\AssistantTopic::Documentation,
    'How does CDNFoundry use DNS-01 for managed certificates?', (string) Illuminate\Support\Str::uuid());
if ($turn->status !== 'pending') {
    exit(93);
}
"""

CONVERSATION_RESULT = r"""
$turn = App\Models\AssistantTurn::query()->sole();
$operation = App\Models\Operation::query()->findOrFail($turn->operation_id);
echo json_encode([
    'status' => $turn->status, 'error' => $turn->error, 'operation_status' => $operation->status,
    'answer_mentions_dns' => is_string($turn->answer) && stripos($turn->answer, 'DNS') !== false,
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
        for line in process.stderr.splitlines():
            diagnostic = re.search(
                r'Assistant reply (?:failed\. (\{"stage":"(?:context|provider)","exception_type":"[A-Za-z0-9_\\\\]+"\})'
                r'|response rejected\. (\{"finish_reason":"[a-z_]+","answer_bytes":\d+,"tool_calls":\d+\}))', line,
            )
            if diagnostic:
                print(diagnostic.group(1) or diagnostic.group(2))
        return process.stdout.strip()

    php('Database isolation guard', '-r', BOOT)
    php('Disposable database migration', 'artisan', 'migrate', '--force', '--no-interaction')
    php('Enqueue connection test', '-r', BOOT + ENQUEUE, extra_env={'CDNF_ASSISTANT_TEST_API_KEY': credential})
    worker = ('artisan', 'queue:work', 'redis', '--queue=assistant', '--once', '--stop-when-empty', '--no-interaction')
    php('Run connection worker', *worker)
    result = json.loads(php('Read operation', '-r', BOOT + RESULT))
    print(json.dumps({'provider': args.provider, **result}))
    if result['status'] != 'succeeded' or not isinstance(result['latency_ms'], int):
        return 1
    if args.conversation:
        php('Queue documentation reply', '-r', BOOT + QUEUE_CONVERSATION)
        php('Run conversation worker', *worker)
        result = json.loads(php('Read conversation result', '-r', BOOT + CONVERSATION_RESULT))
        print(json.dumps({'conversation': 'documentation', **result}))
        if result['status'] != 'succeeded' or result['operation_status'] != 'succeeded' or not result['answer_mentions_dns']:
            return 1
    return 0


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--provider', choices=('openai', 'private'), required=True)
    parser.add_argument('--model', required=True)
    parser.add_argument('--ca-file', type=Path, help='CA bundle for the private HTTPS fixture')
    parser.add_argument('--conversation', action='store_true', help='also run one synthetic documentation conversation')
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
