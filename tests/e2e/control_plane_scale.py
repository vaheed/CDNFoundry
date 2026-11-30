#!/usr/bin/env python3
"""Bounded control-plane dataset and DNS mutation qualification."""

from __future__ import annotations

import json
import argparse
import os
from pathlib import Path
import secrets
import signal
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
import uuid

BASE = ""
DATABASE = "cdnf_scale_qualification"
CONTAINER = ""
ENVIRONMENT: dict[str, str] = {}
STORAGE = ""
ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "../.."))
RUN = f"{int(time.time())}{secrets.token_hex(3)}"
PREFIX = f"scale-{RUN}"
EMAIL = f"{PREFIX}@example.test"
PASSWORD = f"Scale-2-{secrets.token_urlsafe(20)}"


def sql(statement: str) -> str:
    if not CONTAINER.startswith('cdnf-scale-qualification-'):
        raise RuntimeError('Disposable PostgreSQL identity guard failed')
    return subprocess.check_output(['docker', 'exec', CONTAINER, 'psql', '-U', 'postgres', '-d', DATABASE,
                                    '-v', 'ON_ERROR_STOP=1', '-Atc', statement], text=True, timeout=600).strip()


def artisan(step: str, expression: str) -> None:
    bootstrap = ("require 'core/vendor/autoload.php'; $app=require 'core/bootstrap/app.php'; "
                 "$app->useStoragePath(getenv('CDNF_SCALE_STORAGE')); "
                 "$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); "
                 "if(app()->environment()!=='qualification'||config('database.default')!=='pgsql'"
                 "||config('database.connections.pgsql.database')!=='cdnf_scale_qualification'"
                 "||config('database.connections.pgsql.host')!=='127.0.0.1')"
                 "{throw new RuntimeException('Isolated scale database guard failed');}")
    result = subprocess.run(['php', '-r', bootstrap + expression], cwd=ROOT, env=ENVIRONMENT,
                            capture_output=True, text=True, timeout=600)
    if result.returncode:
        output = (result.stdout + result.stderr).replace(PASSWORD, '[redacted]')
        print('\n'.join(output.splitlines()[-12:]), file=sys.stderr, flush=True)
        raise RuntimeError(f'{step} failed with PHP exit status {result.returncode}')


def quote(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def api(method: str, path: str, payload: object, token: str | None = None) -> object:
    headers = {"Accept": "application/json", "Content-Type": "application/json", "Idempotency-Key": str(uuid.uuid4())}
    if token:
        headers["Authorization"] = f"Bearer {token}"
    request = urllib.request.Request(BASE + path, data=json.dumps(payload).encode(), headers=headers, method=method)
    with urllib.request.urlopen(request, timeout=180) as response:
        return json.loads(response.read())


def scenario() -> None:
    dataset_started = time.monotonic()
    sql(f"INSERT INTO domains(name,display_name,lifecycle_state,revision,created_at,updated_at) SELECT '{PREFIX}-'||g||'.example','{PREFIX}-'||g||'.example','disabled',1,now(),now() FROM generate_series(1,500000) g")
    sql(f"INSERT INTO dns_records(domain_id,type,name,content,content_hash,ttl,priority,weight,port,mode,created_at,updated_at) SELECT d.id,v.type,v.label||'.'||d.name,v.content,md5(v.content)||md5(v.content),300,0,0,0,'dns_only',now(),now() FROM domains d CROSS JOIN (VALUES ('A','a','192.0.2.1'),('AAAA','aaaa','2001:db8::1')) v(type,label,content) WHERE d.name LIKE '{PREFIX}-%'")
    counts = sql(f"SELECT count(*)||(SELECT ':'||count(*) FROM dns_records r JOIN domains d ON d.id=r.domain_id WHERE d.name LIKE '{PREFIX}-%') FROM domains WHERE name LIKE '{PREFIX}-%'")
    assert counts == "500000:1000000", counts
    dataset_seconds = time.monotonic() - dataset_started

    artisan('Create fixture administrator', "App\\Models\\User::query()->create(['name'=>'Scale','email'=>" + quote(EMAIL) + ",'password'=>Illuminate\\Support\\Facades\\Hash::make(" + quote(PASSWORD) + "),'type'=>'admin']);")
    login = api("POST", "/api/auth/login", {"email": EMAIL, "password": PASSWORD, "device_name": "e2e-scale"})
    token = login["data"]["token"]
    domains: list[int] = []
    for index in range(10):
        created = api("POST", "/api/domains", {"name": f"{PREFIX}-mut-{index}.test"}, token)
        domains.append(created["data"]["id"])

    mutation_started = time.monotonic()
    processed = 0
    for domain_offset, domain_id in enumerate(domains):
        actions = []
        for index in range(5000):
            address = f"198.51.{domain_offset}.{(index % 250) + 1}"
            actions.append({"action": "create", "record": {"type": "A", "name": f"h-{index}", "content": address, "ttl": 60}})
        result = api("POST", f"/api/domains/{domain_id}/dns/records/bulk", {"actions": actions}, token)
        assert result["data"]["changed"] == 5000
        processed += 5000
    mutation_seconds = time.monotonic() - mutation_started
    assert processed == 50000
    assert sql(f"SELECT count(*) FROM dns_records r JOIN domains d ON d.id=r.domain_id WHERE d.name LIKE '{PREFIX}-mut-%'") == "50000"
    print(f"control_plane_scale=passed zones=500000 records=1000000 changes=50000 burst_first_two=10000 dataset_seconds={dataset_seconds:.2f} mutation_seconds={mutation_seconds:.2f}")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--postgres-image', default='postgres@sha256:9a8afca54e7861fd90fab5fdf4c42477a6b1cb7d293595148e674e0a3181de15')
    args = parser.parse_args()
    global BASE, CONTAINER, ENVIRONMENT, STORAGE
    CONTAINER = 'cdnf-scale-qualification-' + uuid.uuid4().hex[:12]
    server = None
    with tempfile.TemporaryDirectory(prefix=CONTAINER) as directory:
        root = Path(directory)
        STORAGE = str(root / 'storage')
        for name in ['framework/cache/data', 'framework/sessions', 'framework/views', 'logs']:
            (root / 'storage' / name).mkdir(parents=True)
        log_path = root / 'http.log'
        with log_path.open('w') as log:
            try:
                subprocess.run(['docker', 'run', '-d', '--name', CONTAINER,
                                '--label', 'cdnfoundry.qualification=control-plane-scale',
                                '--memory', '2g', '--cpus', '2', '--tmpfs', '/var/lib/postgresql:rw,size=4g',
                                '-p', '127.0.0.1::5432', '-e', 'POSTGRES_PASSWORD=isolated-fixture-only',
                                '-e', 'POSTGRES_DB='+DATABASE, args.postgres_image],
                               check=True, capture_output=True, timeout=300)
                port = subprocess.check_output(['docker', 'port', CONTAINER, '5432/tcp'], text=True).strip().rsplit(':', 1)[1]
                for _ in range(120):
                    if subprocess.run(['docker', 'exec', CONTAINER, 'pg_isready', '-h', '127.0.0.1', '-U', 'postgres'], capture_output=True).returncode == 0:
                        break
                    time.sleep(.5)
                else:
                    raise RuntimeError('Disposable PostgreSQL did not become ready')
                ENVIRONMENT = {**os.environ, 'APP_ENV': 'qualification', 'APP_DEBUG': 'false',
                               'APP_KEY': 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                               'APP_CONFIG_CACHE': str(root/'config.php'), 'APP_PACKAGES_CACHE': str(root/'packages.php'),
                               'APP_SERVICES_CACHE': str(root/'services.php'), 'DB_CONNECTION': 'pgsql', 'DB_URL': '',
                               'DB_HOST': '127.0.0.1', 'DB_PORT': port, 'DB_DATABASE': DATABASE,
                               'DB_USERNAME': 'postgres', 'DB_PASSWORD': 'isolated-fixture-only',
                               'CACHE_STORE': 'array', 'QUEUE_CONNECTION': 'database', 'SESSION_DRIVER': 'array',
                               'LOG_CHANNEL': 'stderr', 'CDNF_SCALE_STORAGE': STORAGE, 'PHP_CLI_SERVER_WORKERS': '4'}
                artisan('Migrate isolated scale database',
                        "$artisan=Illuminate\\Support\\Facades\\Artisan::getFacadeRoot(); "
                        "$status=$artisan->call('migrate',['--force'=>true]); "
                        "echo $artisan->output(); exit($status);")
                with socket.socket() as listener:
                    listener.bind(('127.0.0.1', 0)); http_port = listener.getsockname()[1]
                BASE = f'http://127.0.0.1:{http_port}'
                router = root/'router.php'
                router.write_text("<?php require "+quote(ROOT+'/core/vendor/autoload.php')+"; "
                                  "$app=require "+quote(ROOT+'/core/bootstrap/app.php')+"; "
                                  "$app->useStoragePath(getenv('CDNF_SCALE_STORAGE')); "
                                  "$app->handleRequest(Illuminate\\Http\\Request::capture());")
                server = subprocess.Popen(['php', '-S', f'127.0.0.1:{http_port}', str(router)],
                                          cwd=ROOT, env=ENVIRONMENT, stdout=log, stderr=log, start_new_session=True)
                for _ in range(60):
                    try:
                        with urllib.request.urlopen(BASE+'/api/health', timeout=2) as response:
                            if response.status == 200:break
                    except (OSError, urllib.error.URLError):
                        time.sleep(.5)
                else:
                    raise RuntimeError('Disposable scale API did not become ready')
                scenario()
            except Exception:
                log.flush()
                # This stack contains generated fixtures only; expose bounded diagnostics, never request headers.
                print('Disposable scale qualification failed; HTTP log tail:', flush=True)
                print('\n'.join(log_path.read_text(errors='replace').splitlines()[-12:]), flush=True)
                raise
            finally:
                if server is not None:
                    try:os.killpg(server.pid, signal.SIGTERM)
                    except ProcessLookupError:pass
                    server.wait(timeout=20)
                result = subprocess.run(['docker', 'rm', '-f', CONTAINER], capture_output=True, text=True)
                if result.returncode and 'No such container' not in result.stderr:
                    raise RuntimeError('Disposable scale database cleanup failed')


if __name__ == '__main__':
    main()
