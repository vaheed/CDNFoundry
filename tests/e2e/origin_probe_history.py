#!/usr/bin/env python3
"""Qualify the production origin-observation pipeline on isolated Vector and ClickHouse."""
from __future__ import annotations

import base64
import datetime as dt
import json
from pathlib import Path
import secrets
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

import yaml

from docker_images import ensure_image

ROOT = Path(__file__).resolve().parents[2]
VECTOR = 'timberio/vector:0.58.0-debian@sha256:1c1ea358c617ea0b23003d5af87f7a678b30f8f7096437e680380c47fc13d2d9'


def run(*args: str, check: bool = True) -> subprocess.CompletedProcess:
    result = subprocess.run(args, capture_output=True, text=True, timeout=180)
    if check and result.returncode:
        raise RuntimeError(f'{args[0]} failed ({result.returncode}): {result.stderr[-800:]}')
    return result


def main() -> None:
    name = 'cdnf-probe-history-' + uuid.uuid4().hex[:12]
    database, collector = name+'-db', name+'-vector'
    image = yaml.safe_load((ROOT/'compose.prod.yml').read_text())['services']['clickhouse']['image']
    for reference in (image, VECTOR):
        ensure_image(reference)
    password, token = secrets.token_hex(24), secrets.token_hex(24)
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    with tempfile.TemporaryDirectory(prefix=name) as directory:
        root = Path(directory)
        root.chmod(0o755)
        for child in ('data', 'vector-data', 'results'):
            (root/child).mkdir(mode=0o777)
            (root/child).chmod(0o777)
        environment = root/'environment'
        environment.write_text('\n'.join(f'{key}={password}' for key in (
            'CLICKHOUSE_PASSWORD', 'CLICKHOUSE_INGEST_PASSWORD', 'CLICKHOUSE_READER_PASSWORD',
            'CLICKHOUSE_ZONES_PASSWORD', 'GRAFANA_CLICKHOUSE_PASSWORD'))+'\nCLICKHOUSE_USER=cdnf\n')
        environment.chmod(0o600)
        document = yaml.safe_load((ROOT/'docker/vector/vector.yaml').read_text())
        document['data_dir'] = '/vector-data'
        document['sinks'] = {
            'observations': document['sinks']['clickhouse_origin_probes'],
            'traffic': {'type': 'file', 'inputs': ['billing_edge_events'], 'path': '/results/traffic.json', 'encoding': {'codec': 'json'}},
        }
        document.pop('tests', None)
        (root/'vector.yaml').write_text(yaml.safe_dump(document))
        (root/'vector-environment').write_text('\n'.join([
            'VECTOR_DANGEROUSLY_ALLOW_ENV_VAR_INTERPOLATION=true',
            f'CLICKHOUSE_ENDPOINT=http://{database}:8123', 'CLICKHOUSE_USER=cdnf_ingest', f'CLICKHOUSE_PASSWORD={password}',
            f'EDGE_STATUS_TOKEN={token}', 'CDNF_TELEMETRY_EDGE_ID=', 'CDNF_TELEMETRY_POP=', 'CDNF_TELEMETRY_REGION=',
        ])+'\n')
        (root/'vector-environment').chmod(0o600)
        try:
            run('docker', 'network', 'create', name)
            run('docker', 'run', '-d', '--name', database, '--network', name, '--memory', '1536m', '--cpus', '1',
                '--env-file', str(environment), '-p', '127.0.0.1::8123',
                '-v', f'{root}/data:/var/lib/clickhouse', '-v', f'{ROOT}/docker/clickhouse/init.sql:/docker-entrypoint-initdb.d/10-init.sql:ro',
                '-v', f'{ROOT}/docker/clickhouse/users.d/telemetry.xml:/etc/clickhouse-server/users.d/telemetry.xml:ro',
                '-v', f'{ROOT}/docker/clickhouse/users.d/grafana.xml:/etc/clickhouse-server/users.d/grafana.xml:ro', image)
            db_port = run('docker', 'port', database, '8123/tcp').stdout.strip().rsplit(':', 1)[1]

            def query(sql: str, *, body: str = '', user: str = 'cdnf', **parameters: object) -> str:
                args = {'query': sql, **{'param_'+key: str(value) for key, value in parameters.items()}}
                request = urllib.request.Request('http://127.0.0.1:'+db_port+'/?'+urllib.parse.urlencode(args), data=body.encode(),
                    headers={'Authorization': 'Basic '+base64.b64encode((user+':'+password).encode()).decode()})
                with opener.open(request, timeout=20) as response:
                    return response.read().decode().strip()

            for _ in range(120):
                try:
                    if query('EXISTS TABLE cdnf.origin_probe_observations') == '1':
                        break
                except (OSError, urllib.error.HTTPError):
                    pass
                time.sleep(.5)
            else:
                raise RuntimeError('Disposable ClickHouse did not initialize')
            run('docker', 'run', '-d', '--name', collector, '--network', name, '--memory', '256m', '--cpus', '1',
                '--env-file', str(root/'vector-environment'), '-p', '127.0.0.1::8686',
                '-v', f'{root}/vector.yaml:/etc/vector/vector.yaml:ro', '-v', f'{root}/vector-data:/vector-data',
                '-v', f'{root}/results:/results', VECTOR)
            published = run('docker', 'port', collector, '8686/tcp', check=False)
            if published.returncode:
                diagnostics = run('docker', 'logs', '--tail', '30', collector, check=False)
                raise RuntimeError('Collector exited before publishing: '+diagnostics.stderr[-4000:]+diagnostics.stdout[-1000:])
            port = published.stdout.strip().rsplit(':', 1)[1]

            def submit(event: dict, *, authenticated: bool = True) -> int:
                headers = {'Content-Type': 'application/json'}
                if authenticated:
                    headers['Authorization'] = 'Basic '+base64.b64encode(('cdnf:'+token).encode()).decode()
                request = urllib.request.Request('http://127.0.0.1:'+port, data=json.dumps(event).encode(), headers=headers)
                try:
                    with opener.open(request, timeout=3) as response:
                        return response.status
                except urllib.error.HTTPError as error:
                    return error.code

            traffic = {'event_type': 'request', 'security_action': 'allow', 'domain_id': 41,
                'hostname': 'history-fixture.invalid', 'path': '/', 'method': 'GET', 'status': 200, 'cache_status': 'MISS'}
            for _ in range(80):
                try:
                    if submit(traffic) in (200, 202):
                        break
                except OSError:
                    pass
                time.sleep(.25)
            else:
                diagnostics = run('docker', 'logs', '--tail', '20', collector, check=False)
                raise RuntimeError('Vector did not become ready: '+diagnostics.stderr[-1800:])
            now = dt.datetime.now(dt.timezone.utc)
            event = {'event_type': 'origin_probe', 'observed_at': now.isoformat(), 'probe_expires_at': (now+dt.timedelta(seconds=30)).isoformat(),
                'probe_id': str(uuid.uuid4()), 'edge_id': str(uuid.uuid4()), 'domain_id': 41, 'record_id': 82, 'origin_role': 'primary',
                'signal': 'active', 'probe_group': 'continent:EU|egress:4', 'origin_checksum': 'a'*64, 'address_family': 4,
                'status': 'healthy', 'latency_ms': 12, 'http_status': 200, 'path': '/private?token=must-not-persist', 'resolved_address': '192.0.2.1'}
            for _ in range(3):
                assert submit(event) in (200, 202)
            other = {**event, 'probe_id': str(uuid.uuid4()), 'domain_id': 42, 'record_id': 83, 'signal': 'manual', 'origin_role': 'backup',
                'address_family': 6, 'status': 'unhealthy', 'failure_reason': 'connect_timeout'}
            other.pop('latency_ms')
            other.pop('http_status')
            assert submit(other) in (200, 202)
            assert submit(event, authenticated=False) == 401
            for invalid in ({'domain_id': 0}, {'address_family': 9}, {'probe_group': 'x'*129}, {'origin_checksum': 'bad'},
                            {'probe_id': 'not-a-uuid'}, {'signal': 'passive'}, {'failure_reason': 'worker_busy'},
                            {'observed_at': (now+dt.timedelta(days=8)).isoformat()}):
                assert submit({**event, **invalid}) in (200, 202)

            def count(expected: int) -> None:
                for _ in range(120):
                    if query('SELECT count() FROM cdnf.origin_probe_observations FINAL') == str(expected):
                        return
                    time.sleep(.5)
                raise AssertionError('Unexpected logical probe count')

            count(2)
            rows = [json.loads(line) for line in query('SELECT * FROM cdnf.origin_probe_observations FINAL ORDER BY domain_id FORMAT JSONEachRow').splitlines()]
            assert [int(row['domain_id']) for row in rows] == [41, 42]
            assert rows[1]['latency_ms'] is None and rows[1]['http_status'] is None, 'missing measurements became zero'
            assert 'must-not-persist' not in json.dumps(rows) and '192.0.2.1' not in json.dumps(rows)
            assert query('SELECT count() FROM cdnf.origin_probe_observations FINAL WHERE domain_id={domain:UInt64}', domain=41) == '1'
            assert query('SELECT count() FROM cdnf.origin_probe_observations FINAL', user='cdnf_grafana') == '2'
            try:
                query('SELECT count() FROM cdnf.origin_probe_observations', user='cdnf_ingest')
            except urllib.error.HTTPError as error:
                assert error.code in (403, 500), error.code
            else:
                raise AssertionError('The ingestion role can read history')
            traffic_path = root/'results/traffic.json'
            time.sleep(1)
            assert len(traffic_path.read_text().splitlines()) == 1, 'probe observations polluted traffic accounting'
            run('docker', 'stop', '-t', '10', database)
            during_outage = {**event, 'probe_id': str(uuid.uuid4())}
            started = time.monotonic()
            assert submit(during_outage) in (200, 202) and submit(traffic) in (200, 202)
            assert time.monotonic()-started < 3, 'collector waited for ClickHouse'
            run('docker', 'start', database)
            db_port = run('docker', 'port', database, '8123/tcp').stdout.strip().rsplit(':', 1)[1]
            for _ in range(120):
                try:
                    count_value = query('SELECT count() FROM cdnf.origin_probe_observations FINAL')
                    if count_value == '3':
                        break
                except OSError:
                    pass
                time.sleep(.5)
            else:
                raise AssertionError('Buffered history did not recover')
            assert submit(during_outage) in (200, 202)
            count(3)
            old = {**rows[0], 'probe_id': str(uuid.uuid4()), 'domain_id': 43,
                'observed_at': (now-dt.timedelta(days=8)).strftime('%Y-%m-%d %H:%M:%S.000'),
                'probe_expires_at': (now-dt.timedelta(days=8)).strftime('%Y-%m-%d %H:%M:%S')}
            query('INSERT INTO cdnf.origin_probe_observations FORMAT JSONEachRow', body=json.dumps(old)+'\n')
            query('ALTER TABLE cdnf.origin_probe_observations MATERIALIZE TTL SETTINGS mutations_sync=1')
            assert query('SELECT count() FROM cdnf.origin_probe_observations FINAL WHERE domain_id={domain:UInt64}', domain=43) == '0'
            assert len(traffic_path.read_text().splitlines()) == 2
            print(json.dumps({'origin_probe_history': 'passed', 'images': [image, VECTOR], 'logical_rows': 3,
                'duplicate_delivery': 'passed', 'tenant_scope': 'passed', 'null_measurements': 'passed', 'redaction': 'passed',
                'authentication': 'passed', 'role_permissions': 'passed', 'traffic_isolation': 'passed',
                'clickhouse_outage_and_buffer_recovery': 'passed', 'seven_day_ttl': 'passed'}))
        finally:
            for container in (collector, database):
                run('docker', 'rm', '-f', container, check=False)
            run('docker', 'network', 'rm', name, check=False)


if __name__ == '__main__':
    main()
