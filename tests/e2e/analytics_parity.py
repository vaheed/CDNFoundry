#!/usr/bin/env python3
"""The panel, the API and Grafana must count the same requests for the same range.

Seeds a disposable ClickHouse (production schema and accounts) with request events at random times over five days, then
generates 200 windows: whole hours, unaligned times, and days and times in the +05:30 and +05:45 display timezones. For
each window it reads

- the panel summary, through the Analytics page's own range and scope code with that display timezone,
- the API summary, through the HTTP kernel with an API token,
- the Grafana "Requests" query of the domain overview dashboard, totalled instead of divided by the seconds, with Grafana's
  macros filled in for the effective range and run as the Grafana ClickHouse account,
- the hourly rollup and the raw events over the effective range,

and requires all of them to be equal. The development ClickHouse and databases are never touched. Run from the repository
root:

    python3 tests/e2e/analytics_parity.py
"""
from __future__ import annotations

import base64
import datetime as dt
import json
from pathlib import Path
import random
import re
import subprocess
import time
import uuid

import yaml

from docker_images import ensure_image

ROOT = Path(__file__).resolve().parents[2]
COMPOSE = ['docker', 'compose', '-f', 'compose.dev.yml', '-f', 'compose.test.yml']
PASSWORDS = {'cdnf': 'parity-admin', 'cdnf_reader': 'parity-reader', 'cdnf_grafana': 'parity-grafana'}
DOMAIN, OTHER = 701, 702
EVENTS = 60_000
WINDOWS = 200
TIMEZONES = {'UTC': dt.timezone.utc, 'Asia/Kolkata': dt.timezone(dt.timedelta(hours=5, minutes=30)), 'Asia/Kathmandu': dt.timezone(dt.timedelta(hours=5, minutes=45))}

PHP = r"""
use App\Filament\Domain\Widgets\AnalyticsSummary;
use App\Models\Domain;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\AnalyticsStore;
use App\Support\PlatformSettings;
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
    throw new RuntimeException('Refusing to run outside in-memory SQLite.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
foreach ([%(domain)d, %(other)d] as $id) {
    Domain::query()->forceCreate(['id' => $id, 'name' => "d{$id}.parity.test", 'display_name' => "d{$id}", 'revision' => 1,
        'lifecycle_state' => 'active', 'nameservers_verified_at' => now()->subDays(30), 'created_at' => now()->subDays(30)]);
}
$user = User::query()->forceCreate(['name' => 'parity', 'email' => 'parity@example.test', 'password' => bcrypt(Illuminate\Support\Str::random(32)), 'type' => 'user']);
Domain::query()->findOrFail(%(domain)d)->users()->attach($user, ['created_at' => now()]);
$token = $user->createToken('parity')->plainTextToken;
auth()->setUser($user);
foreach (json_decode(base64_decode('%(windows)s'), true) as $index => $window) {
    // The panel: the page's own range and scope code, with the display timezone of the window.
    SystemSetting::query()->updateOrCreate(['group' => 'display'], ['values' => ['timezone' => $window['timezone']], 'revision' => 1]);
    app()->forgetInstance(PlatformSettings::class);
    request()->attributes->replace([]);
    $widget = new AnalyticsSummary;
    $widget->pageFilters = $window['filters'];
    $range = (fn () => $this->analyticsRange())->call($widget);
    $scope = (fn () => $this->analyticsScope())->call($widget);
    $panel = app(AnalyticsStore::class)->summary($scope['domains'], $range);
    // The API, through the HTTP kernel as a client calls it.
    $request = Illuminate\Http\Request::create('/api/domains/%(domain)d/analytics/summary', 'GET', ['from' => $window['api_from'], 'to' => $window['api_to']]);
    $request->headers->set('Authorization', "Bearer {$token}");
    $request->headers->set('Accept', 'application/json');
    $response = app(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    $body = json_decode($response->getContent(), true);
    echo 'WINDOW ' . json_encode([
        'index' => $index, 'panel' => (int) ($panel['requests'] ?? 0), 'panel_error' => $range['error'] ?? null,
        'panel_from' => $range['from']->toIso8601String(), 'panel_to' => $range['to']->toIso8601String(),
        'api_status' => $response->getStatusCode(), 'api' => (int) ($body['data']['requests'] ?? -1),
        'api_from' => $body['meta']['effective_from'] ?? null, 'api_to' => $body['meta']['effective_to'] ?? null,
    ]) . "\n";
}
"""


def run(*args: str, check: bool = True, timeout: int = 900, stdin: str | None = None) -> subprocess.CompletedProcess[str]:
    return subprocess.run(args, check=check, text=True, capture_output=True, timeout=timeout, cwd=ROOT, input=stdin)


def grafana_requests_sql() -> str:
    """The domain overview's Requests stat, as a total over $__fromTime..$__toTime instead of a rate."""
    dashboard = json.loads((ROOT / 'docker/grafana/dashboards/50-domains/cdnf-domain-overview.json').read_text())

    def panels(items):
        for item in items:
            yield item
            yield from panels(item.get('panels', []))

    panel = next(p for p in panels(dashboard['panels']) if p.get('title') == 'Requests' and p.get('type') == 'stat')
    sql = panel['targets'][0]['rawSql']
    # Each branch reads the rollup its range length picks (minute, hour or day) and divides by the seconds; the others
    # return nothing for that range. Keep the branches and their bounds, and total the requests instead of the rate.
    branches = re.sub(r"SELECT sum\(requests\) / greatest\(1, dateDiff\('second', \$__fromTime, \$__toTime\)\) AS rps FROM", 'SELECT sum(requests) AS requests FROM', sql)
    assert branches.count('SELECT sum(requests) AS requests FROM') == 3, sql
    return f'SELECT sum(requests) FROM ({branches})'


def fill_macros(sql: str, start: dt.datetime, end: dt.datetime, domain: int) -> str:
    stamp = lambda moment: f"toDateTime64('{moment.strftime('%Y-%m-%d %H:%M:%S')}', 3, 'UTC')"
    sql = sql.replace('$__fromTime', stamp(start)).replace('$__toTime', stamp(end))

    def conditional(match: re.Match) -> str:
        condition, variable = match.group(1), match.group(2)
        if variable == 'domain':
            return re.sub(r'\$\{domain(:[a-z]+)?\}', str(domain), condition)
        return '1'

    sql = re.sub(r'\$__conditionalAll\((.+?), \$(\w+)\)', conditional, sql)
    sql = re.sub(r'\$\{domain(:[a-z]+)?\}|\$domain\b', str(domain), sql)
    assert '$' not in sql, sql
    return sql


def windows(now: dt.datetime) -> list[dict]:
    chooser = random.Random(20261210)
    result = []
    names = list(TIMEZONES)
    for index in range(WINDOWS):
        timezone = names[index % len(names)]
        kind = ('aligned', 'unaligned', 'day')[index % 3]
        if kind == 'day':
            # A custom range of whole days in the display timezone; days start off the UTC hour in +05:30 and +05:45.
            local = (now - dt.timedelta(days=chooser.randint(1, 4))).astimezone(TIMEZONES[timezone]).date()
            span = chooser.randint(0, 1)
            filters = {'range': 'custom', 'from': local.isoformat(), 'to': (local + dt.timedelta(days=span)).isoformat(), 'domains': [DOMAIN]}
            start = dt.datetime.combine(local, dt.time(), TIMEZONES[timezone]).astimezone(dt.timezone.utc)
            end = min(dt.datetime.combine(local + dt.timedelta(days=span + 1), dt.time(), TIMEZONES[timezone]).astimezone(dt.timezone.utc), now)
        else:
            start = now - dt.timedelta(minutes=chooser.randint(90, 4 * 24 * 60))
            end = start + dt.timedelta(minutes=chooser.randint(10, 40 * 60))
            if kind == 'aligned':
                start, end = start.replace(minute=0, second=0, microsecond=0), end.replace(minute=0, second=0, microsecond=0) + dt.timedelta(hours=1)
            else:
                start += dt.timedelta(seconds=chooser.randint(1, 59))
            end = min(end, now - dt.timedelta(minutes=5))
            local = lambda moment: moment.astimezone(TIMEZONES[timezone]).isoformat(timespec='seconds')
            filters = {'range': 'window', 'window_from': local(start), 'window_to': local(end), 'domains': [DOMAIN]}
        result.append({'kind': kind, 'timezone': timezone, 'filters': filters,
                       'api_from': start.astimezone(TIMEZONES[timezone]).isoformat(timespec='seconds'),
                       'api_to': end.astimezone(TIMEZONES[timezone]).isoformat(timespec='seconds')})
    return result


def main() -> None:
    image = yaml.safe_load((ROOT / 'compose.prod.yml').read_text())['services']['clickhouse']['image']
    ensure_image(image)
    name = 'cdnf-parity-' + uuid.uuid4().hex[:10]
    app = name + '-app'

    def query(sql: str, user: str = 'cdnf', stdin: str | None = None) -> str:
        return run('docker', 'exec', *(['-i'] if stdin is not None else []), name, 'clickhouse-client', '--user', user, '--password', PASSWORDS[user], '--query', sql, stdin=stdin).stdout.strip()

    run('docker', 'network', 'create', '--internal', name)
    try:
        run('docker', 'run', '-d', '--name', name, '--network', name, '--memory', '2g',
            '-e', 'CLICKHOUSE_DB=cdnf', '-e', 'CLICKHOUSE_USER=cdnf', '-e', f"CLICKHOUSE_PASSWORD={PASSWORDS['cdnf']}",
            '-e', 'CLICKHOUSE_DEFAULT_ACCESS_MANAGEMENT=1', '-e', f"GRAFANA_CLICKHOUSE_PASSWORD={PASSWORDS['cdnf_grafana']}",
            '-e', 'CLICKHOUSE_INGEST_PASSWORD=parity-ingest', '-e', f"CLICKHOUSE_READER_PASSWORD={PASSWORDS['cdnf_reader']}",
            '-e', 'CLICKHOUSE_ZONES_PASSWORD=parity-zones',
            '-v', f'{ROOT}/docker/clickhouse/init.sql:/docker-entrypoint-initdb.d/10-init.sql:ro',
            '-v', f'{ROOT}/docker/clickhouse/users.d/grafana.xml:/etc/clickhouse-server/users.d/grafana.xml:ro',
            '-v', f'{ROOT}/docker/clickhouse/users.d/telemetry.xml:/etc/clickhouse-server/users.d/telemetry.xml:ro', image)
        for _ in range(90):
            if run('docker', 'exec', name, 'clickhouse-client', '--user', 'cdnf', '--password', PASSWORDS['cdnf'], '--query', 'SELECT count() FROM cdnf.edge_traffic_daily', check=False).returncode == 0:
                break
            time.sleep(1)
        else:
            raise RuntimeError('Isolated ClickHouse did not initialize')
        time.sleep(5)
        run(*COMPOSE, 'run', '-d', '--no-deps', '--name', app, '--entrypoint', 'sleep', 'core', '1800')
        run('docker', 'network', 'connect', name, app)

        now = dt.datetime.now(dt.timezone.utc).replace(microsecond=0)
        # Events at random milliseconds over five days, for the domain and for another one that must never be counted.
        query('INSERT INTO cdnf.edge_events (occurred_at, event_id, domain_id, hostname, method, path, status, cache_status, country, edge_id, event_type, security_action) '
              f"SELECT toDateTime64('{now.strftime('%Y-%m-%d %H:%M:%S')}', 3, 'UTC') - toIntervalMillisecond(cityHash64(number) % (5 * 86400000)), generateUUIDv4(), "
              f"if(number % 3 = 0, {OTHER}, {DOMAIN}), 'parity.test', 'GET', '/', 200, 'MISS', 'DE', 'edge-1', 'request', 'allow' FROM numbers({EVENTS})")
        generated = windows(now)
        output = run('docker', 'exec', '-e', f'CLICKHOUSE_URL=http://{name}:8123', '-e', 'CLICKHOUSE_USER=cdnf_reader', '-e', f"CLICKHOUSE_PASSWORD={PASSWORDS['cdnf_reader']}",
                     app, 'php', 'artisan', 'tinker', '--execute', PHP % {'domain': DOMAIN, 'other': OTHER, 'windows': base64.b64encode(json.dumps(generated).encode()).decode()},
                     check=False)
        assert output.returncode == 0, (output.stdout[-3000:], output.stderr[-3000:])
        rows = [json.loads(line.removeprefix('WINDOW ')) for line in output.stdout.splitlines() if line.startswith('WINDOW ')]
        assert len(rows) == WINDOWS, output.stdout[-3000:]

        grafana = grafana_requests_sql()
        wrong, compared, grafana_compared = [], 0, 0
        for row in rows:
            window = generated[row['index']]
            assert row['api_status'] == 200 and row['panel_error'] is None, (window, row)
            parse = lambda text: dt.datetime.fromisoformat(text.replace('Z', '+00:00')).astimezone(dt.timezone.utc)
            start, end = parse(row['api_from']), parse(row['api_to'])
            assert start.minute == start.second == 0 and end.minute == end.second == 0, ('the effective range is not whole hours', row)
            # The panel's range is the same window, so the effective ranges must agree too.
            assert (parse(row['panel_from']), parse(row['panel_to'])) == (start, end), ('the panel and the API cover different hours', window, row)
            text = lambda moment: moment.strftime('%Y-%m-%d %H:%M:%S')
            hourly = int(query(f"SELECT sum(requests) FROM cdnf.edge_hourly WHERE domain_id = {DOMAIN} AND interval_start >= '{text(start)}' AND interval_start < '{text(end)}'") or 0)
            raw = int(query(f"SELECT count() FROM cdnf.edge_events WHERE domain_id = {DOMAIN} AND event_type = 'request' AND occurred_at >= '{text(start)}' AND occurred_at < '{text(end)}'"))
            counts = {'panel': row['panel'], 'api': row['api'], 'hourly rollup': hourly, 'raw events': raw}
            counts['grafana'] = int(query(fill_macros(grafana, start, end, DOMAIN), 'cdnf_grafana') or 0)
            grafana_compared += 1
            compared += 1
            if len(set(counts.values())) != 1:
                wrong.append((window['kind'], window['timezone'], window['api_from'], window['api_to'], counts))
        assert not wrong, f'{len(wrong)} windows differ:\n' + '\n'.join(map(str, wrong[:20]))
        kinds = {kind: sum(w['kind'] == kind for w in generated) for kind in ('aligned', 'unaligned', 'day')}
        print(f'windows compared: {compared} {json.dumps(kinds)}, Grafana on {grafana_compared}')
        print('e2e analytics parity passed')
    finally:
        run('docker', 'rm', '-f', app, check=False)
        run('docker', 'rm', '-f', name, check=False)
        run('docker', 'network', 'rm', name, check=False)


if __name__ == '__main__':
    main()
