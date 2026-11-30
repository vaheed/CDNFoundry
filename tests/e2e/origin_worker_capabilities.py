#!/usr/bin/env python3
"""Qualify worker observations, origin-family cursors and rollback on disposable PostgreSQL."""
from __future__ import annotations

import argparse
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
import uuid

ROOT = Path(__file__).resolve().parents[2]
PHP = r'''<?php
require getenv('CDNF_QUALIFICATION_ROOT').'/core/vendor/autoload.php';
$app = require getenv('CDNF_QUALIFICATION_ROOT').'/core/bootstrap/app.php';
$app->useStoragePath(getenv('CDNF_QUALIFICATION_STORAGE'));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (app()->environment() !== 'qualification' || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'cdnf_origin_worker_qualification') {
    throw new RuntimeException('Disposable origin worker database identity guard failed');
}
Illuminate\Support\Facades\Queue::fake();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$edge = App\Models\Edge::query()->create(['name'=>'worker-qualification','country_code'=>'IR','continent_code'=>'AS']);
$checks = ['default_unknown' => ! $edge->fresh()->origin_probe_worker_ready && $edge->fresh()->origin_probe_reported_at === null];
foreach (['ready_without_observation' => "origin_probe_worker_ready=true, origin_probe_reported_at=null",
          'unavailable_with_family' => "origin_probe_worker_ready=false, origin_probe_ipv6=true, origin_probe_reported_at=now()"] as $name => $set) {
    try {
        Illuminate\Support\Facades\DB::update('UPDATE edges SET '.$set.' WHERE id=?', [$edge->id]);
        throw new RuntimeException('Invalid worker observation passed its database constraint');
    } catch (Illuminate\Database\QueryException $error) {
        if (($error->errorInfo[0] ?? null) !== '23514') { throw $error; }
        $checks[$name.'_rejected'] = true;
    }
}
$edge->update(['origin_probe_worker_ready'=>true, 'origin_probe_ipv4'=>false, 'origin_probe_ipv6'=>true, 'origin_probe_reported_at'=>now()]);
$checks['valid_ipv6_observation'] = $edge->fresh()->origin_probe_ipv6 === true;
$domain = App\Models\Domain::query()->create(['name'=>'family-qualification.test','display_name'=>'Family qualification','lifecycle_state'=>'disabled','revision'=>1]);
$record = $domain->dnsRecords()->create(['name'=>'www.family-qualification.test','type'=>'A','content'=>'198.51.100.1','content_hash'=>hash('sha256','198.51.100.1'),'ttl'=>300,'mode'=>'dns_only']);
$record->forceFill(['origin_probe_primary_family'=>4,'origin_probe_backup_family'=>6])->save();
$checks['independent_family_cursors'] = $record->fresh()->origin_probe_primary_family === 4 && $record->fresh()->origin_probe_backup_family === 6;
foreach (['origin_probe_primary_family','origin_probe_backup_family'] as $column) {
    try {
        Illuminate\Support\Facades\DB::update('UPDATE dns_records SET '.$column.'=5 WHERE id=?',[$record->id]);
        throw new RuntimeException('Invalid origin family passed its native constraint');
    } catch (Illuminate\Database\QueryException $error) {
        if (($error->errorInfo[0] ?? null) !== '23514') { throw $error; }
        $checks[$column.'_enum_rejected'] = true;
    }
}
$migration = require getenv('CDNF_QUALIFICATION_ROOT').'/core/database/migrations/2026_12_01_000900_add_origin_probe_family_cursors.php';
$migration->up();
$checks['family_expansion_retry'] = $record->fresh()->origin_probe_primary_family === 4;
$record->update(['mode'=>'proxied','origin'=>['host'=>'198.51.100.1','port'=>80,'scheme'=>'http','health_check'=>['enabled'=>true,'interval_seconds'=>60]]]);
$setting = App\Models\SystemSetting::query()->findOrFail('origin_monitoring');
$setting->update(['values'=>[...$setting->values,'enabled'=>true]]);
app()->forgetInstance(App\Support\PlatformSettings::class);
for ($round=0; $round<5; $round++) {
    App\Support\OriginHealth::record($record, 'primary', 'active', ['status'=>'healthy','scope'=>'reachable','regions'=>[
        ['group'=>'group:fixture-'.$round.'|egress:4','state'=>'healthy','at'=>now()->toIso8601String(),'address_family'=>4,'observer'=>$edge->id,'latency_ms'=>12],
        ['group'=>'group:unobserved|egress:6','state'=>'unknown','at'=>now()->toIso8601String(),'observer'=>$edge->id],
    ]]);
}
$shape = Illuminate\Support\Facades\DB::selectOne("SELECT jsonb_typeof(origin_signals->'primary'->'active'->'regions') AS kind, jsonb_array_length(origin_signals->'primary'->'active'->'regions') AS total FROM dns_records WHERE id=?", [$record->id]);
$regions = App\Support\OriginHealth::summarize($record->fresh())['roles']['primary']['signals']['active']['regions'];
$checks['regional_json_typed_and_bounded'] = $shape->kind === 'array' && $shape->total === 2 && App\Models\DnsRecord::query()->count() === 1;
$checks['regional_latest_replaces_history'] = $regions[0]['group'] === 'group:fixture-4|egress:4' && $regions[0]['state'] === 'healthy';
$checks['regional_unknown_has_no_fake_time'] = $regions[1]['state'] === 'unknown' && $regions[1]['at'] === null && $regions[1]['age_seconds'] === null;

$owned = Illuminate\Support\Facades\DB::table('migrations')->orderByDesc('id')->limit(2)->pluck('migration')->all();
sort($owned);
if ($owned !== ['2026_12_01_000800_add_origin_probe_worker_capabilities','2026_12_01_000900_add_origin_probe_family_cursors']) {
    throw new RuntimeException('Refusing to roll back migrations outside this qualification');
}
Illuminate\Support\Facades\Artisan::call('migrate:rollback', ['--step'=>2, '--force'=>true]);
$checks['rollback_preserves_edge'] = App\Models\Edge::query()->whereKey($edge->id)->value('name') === 'worker-qualification';
$checks['rollback_preserves_desired_dns'] = App\Models\DnsRecord::query()->whereKey($record->id)->value('content') === '198.51.100.1';
$checks['rollback_preserves_regional_state'] = count($record->fresh()->origin_signals['primary']['active']['regions']) === 2;
foreach (['origin_probe_worker_ready','origin_probe_ipv4','origin_probe_ipv6','origin_probe_reported_at'] as $column) {
    if (Illuminate\Support\Facades\Schema::hasColumn('edges', $column)) { throw new RuntimeException('Observation schema rollback did not remove its own column'); }
}
foreach (['origin_probe_primary_family','origin_probe_backup_family'] as $column) {
    if (Illuminate\Support\Facades\Schema::hasColumn('dns_records',$column)) { throw new RuntimeException('Cursor rollback left its own column'); }
}
$checks['rollback_removes_only_observations'] = true;
Illuminate\Support\Facades\Artisan::call('migrate', ['--force'=>true]);
$checks['reexpanded_unknown'] = ! $edge->fresh()->origin_probe_worker_ready && $edge->fresh()->origin_probe_reported_at === null;
$checks['reexpanded_cursors_empty'] = $record->fresh()->origin_probe_primary_family === null && $record->fresh()->origin_probe_backup_family === null;
if (in_array(false, $checks, true)) { throw new RuntimeException('Worker database qualification failed'); }
echo json_encode(['origin_worker_database'=>'passed','checks'=>$checks])."\n";
'''


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--postgres-image', default='postgres@sha256:9a8afca54e7861fd90fab5fdf4c42477a6b1cb7d293595148e674e0a3181de15')
    args = parser.parse_args()
    identifier = 'cdnf-origin-worker-qualification-' + uuid.uuid4().hex[:12]
    with tempfile.TemporaryDirectory(prefix=identifier) as directory:
        root = Path(directory)
        script = root/'qualification.php'
        script.write_text(PHP)
        for name in ['framework/cache/data', 'framework/sessions', 'framework/views', 'logs']:
            (root/'storage'/name).mkdir(parents=True)
        with socket.socket() as listener:
            listener.bind(('127.0.0.1', 0))
            port = str(listener.getsockname()[1])
        try:
            subprocess.run(['docker', 'run', '-d', '--name', identifier, '--network', 'host',
                            '--label', 'cdnfoundry.qualification=origin-worker', '--memory', '512m', '--cpus', '1',
                            '--tmpfs', '/var/lib/postgresql:rw,size=512m', '-e', 'POSTGRES_PASSWORD=isolated-fixture-only',
                            '-e', 'POSTGRES_DB=cdnf_origin_worker_qualification', args.postgres_image,
                            '-c', 'listen_addresses=127.0.0.1', '-c', 'port='+port],
                           check=True, capture_output=True, timeout=180)
            for _ in range(120):
                if subprocess.run(['docker', 'exec', identifier, 'pg_isready', '-h', '127.0.0.1', '-p', port, '-U', 'postgres'], capture_output=True).returncode == 0:
                    break
                time.sleep(.5)
            else:
                raise RuntimeError('Disposable origin-worker PostgreSQL did not become ready')
            env = {**os.environ, 'APP_ENV':'qualification', 'APP_KEY':'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                   'APP_CONFIG_CACHE':str(root/'config.php'), 'DB_CONNECTION':'pgsql', 'DB_URL':'', 'DB_HOST':'127.0.0.1',
                   'DB_PORT':port, 'DB_DATABASE':'cdnf_origin_worker_qualification', 'DB_USERNAME':'postgres',
                   'DB_PASSWORD':'isolated-fixture-only', 'CACHE_STORE':'array', 'QUEUE_CONNECTION':'database',
                   'SESSION_DRIVER':'array', 'LOG_CHANNEL':'stderr', 'CDNF_QUALIFICATION_ROOT':str(ROOT),
                   'CDNF_QUALIFICATION_STORAGE':str(root/'storage')}
            result = subprocess.run(['php', str(script)], env=env, capture_output=True, text=True, timeout=180)
            if result.returncode:
                raise RuntimeError('Isolated worker schema qualification failed:\n'+result.stderr[-2000:])
            report = json.loads(result.stdout)
            print(json.dumps(report, sort_keys=True))
        finally:
            removed = subprocess.run(['docker', 'rm', '-f', identifier], capture_output=True, text=True)
            if removed.returncode and 'No such container' not in removed.stderr:
                raise RuntimeError('Disposable origin worker database cleanup failed')


if __name__ == '__main__':
    main()
