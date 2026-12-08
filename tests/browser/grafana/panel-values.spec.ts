import { test, expect, type Page } from '@playwright/test';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { dashboards, adminUser, adminPassword, signIn, waitForPanels } from './helpers';

// Each panel's data is checked against a committed expected-value fixture, and each dashboard's queries over its own
// default range are checked against a cost budget. The headline number of the cache, origin, traffic, security, WAF and usage
// dashboards is also compared with the same figure computed from the seeded events themselves (`computed` below). The seed is a closed-form function of time (scripts/observability/
// seed_model.py), but its rates follow a daily wave, so a recorded value band was tried and failed on an immediate re-run
// (15 of 35 dashboards). The fixture therefore holds only what is stable: how many rows each panel returns (`GRAFANA_RECORD=1`
// widens it from a run; a reviewer reads the diff). Values are checked only where the seed constants fix them, in
// `closedForm` below; a panel not listed there has a row-count check, not a value check.
//
//   make dev-observability-seed && GRAFANA_RECORD=1 tests/browser/run-grafana.sh panel-values --project=desktop
const here = dirname(fileURLToPath(import.meta.url));
const fixturePath = join(here, 'panel-fixtures.json');
const record = process.env.GRAFANA_RECORD === '1';

// Budgets for one dashboard load over its default range. A panel whose query takes longer than the per-query limit, a
// dashboard whose queries add up to more than the total, or a response over the byte limit fails the run.
const budget = {
    queryMs: Number(process.env.GRAFANA_QUERY_BUDGET_MS ?? 8_000),
    dashboardMs: Number(process.env.GRAFANA_DASHBOARD_BUDGET_MS ?? 30_000),
    responseBytes: Number(process.env.GRAFANA_RESPONSE_BUDGET_BYTES ?? 4_000_000),
    rows: Number(process.env.GRAFANA_ROW_BUDGET ?? 50_000),
};

type Band = { min: number; max: number };
type PanelExpectation = { title: string; rows: Band; value?: Band; zeroOk?: boolean };
type Fixture = Record<string, Record<string, PanelExpectation>>;
type Summary = { rows: number; frames: number; value: number | null; bytes: number; ms: number };

// Values fixed by the seed constants (seed_model.py), independent of time. Percent panels read 0 to 100.
const closedForm: { uid: string; title: string; expected: number; tolerance: number }[] = [
    { uid: 'cdnf-cache', title: 'Hit ratio (requests)', expected: 72, tolerance: 6 },
];

// The headline figures, computed again from the seeded events instead of the rollup the panel reads. A window of six whole
// hours that ends at the last full hour is fixed in the past, so both reads see the same events. `$events` is that window.
const computed: { uid: string; title: string; sql: string }[] = [
    { uid: 'cdnf-cache', title: 'Hit ratio (requests)', sql: "SELECT 100 * countIf(cache_status = 'HIT') / count() AS value FROM $events" },
    { uid: 'cdnf-global-traffic', title: 'Cache hit', sql: "SELECT 100 * countIf(cache_status = 'HIT') / count() AS value FROM $events" },
    { uid: 'cdnf-global-traffic', title: '5xx ratio', sql: 'SELECT 100 * countIf(status >= 500) / count() AS value FROM $events' },
    { uid: 'cdnf-origin-health', title: 'Failure ratio', sql: "SELECT 100 * countIf(origin_error != '') / countIf(origin_latency_ms IS NOT NULL) AS value FROM $events" },
    { uid: 'cdnf-security-overview', title: 'Blocked requests', sql: "SELECT countIf(security_action = 'block') AS value FROM $events" },
    { uid: 'cdnf-waf', title: 'WAF actions', sql: "SELECT countIf(waf_action != 'off') AS value FROM $events" },
    // Month to date, so it is read from the hourly rollup: raw events are kept for seven days only.
    { uid: 'cdnf-usage-billing', title: 'Bandwidth this month', sql: 'SELECT sum(bytes_sent) AS value FROM cdnf.edge_traffic_hourly WHERE interval_start >= toStartOfMonth(now())' },
];

const sampleInput: Record<string, string> = { 'cdnf-request-trace': '&var-request_id=cdnf-seed-request-0001', 'cdnf-waf': '&var-rule_id=942100' };

/** The last finite number of the first numeric field of the first frame, the figure a stat or gauge panel shows. */
function summarize(body: string): { rows: number; frames: number; value: number | null } {
    let rows = 0;
    let frames = 0;
    let value: number | null = null;
    let parsed: { results?: Record<string, { frames?: { schema?: { fields?: { type?: string }[] }; data?: { values?: unknown[][] } }[] }> };
    try {
        parsed = JSON.parse(body);
    } catch {
        return { rows, frames, value };
    }
    for (const result of Object.values(parsed.results ?? {})) {
        for (const frame of result.frames ?? []) {
            frames += 1;
            const columns = frame.data?.values ?? [];
            rows += columns[0]?.length ?? 0;
            if (value === null) {
                const types = frame.schema?.fields ?? [];
                const index = types.findIndex((field) => field.type === 'number');
                const numbers = (columns[index] ?? []).filter((item): item is number => typeof item === 'number' && Number.isFinite(item));
                if (index >= 0 && numbers.length > 0) value = numbers[numbers.length - 1];
            }
        }
    }
    return { rows, frames, value };
}

async function measure(page: Page, uid: string, from: string, to = 'now'): Promise<Record<string, Summary>> {
    const panels: Record<string, Summary> = {};
    page.on('response', async (response) => {
        if (!response.url().includes('/api/ds/query')) return;
        const request = response.request();
        const panelId = request.headers()['x-panel-id'];
        if (!panelId || request.headers()['x-dashboard-uid'] !== uid) return;
        const body = await response.text().catch(() => '');
        const timing = request.timing();
        // responseEnd is milliseconds from the request start; -1 means the browser never recorded it.
        const ms = timing.responseEnd > 0 ? Math.round(timing.responseEnd) : 0;
        const current = panels[panelId] ?? { rows: 0, frames: 0, value: null, bytes: 0, ms: 0 };
        const next = summarize(body);
        panels[panelId] = {
            rows: current.rows + next.rows,
            frames: current.frames + next.frames,
            value: current.value ?? next.value,
            bytes: current.bytes + Buffer.byteLength(body),
            ms: Math.max(current.ms, ms),
        };
    });
    await signIn(page, adminUser, adminPassword);
    await page.goto(`/d/${uid}?orgId=1&from=${from}&to=${to}&refresh=${sampleInput[uid] ?? ''}`);
    await waitForPanels(page);
    return panels;
}

test.describe('panel values and query cost', () => {
    test.beforeEach(({}, info) => {
        test.skip(info.project.name !== 'desktop', 'One screen is enough: the queries do not depend on the viewport.');
    });
    const fixture: Fixture = existsSync(fixturePath) ? JSON.parse(readFileSync(fixturePath, 'utf8')) : {};
    // Record mode runs with one worker, so tests read and rewrite the file in turn; reread it so each keeps the earlier ones.

    for (const uid of [...new Set(computed.map((check) => check.uid))]) {
        test(`${uid} headline figures match the seeded events`, async ({ page }) => {
            const to = Math.floor(Date.now() / 3_600_000) * 3600 - 1;
            const from = to + 1 - 6 * 3600;
            const dashboard = dashboards().find((item) => item.uid === uid)!;
            const panels = await measure(page, uid, `${from * 1000}`, `${to * 1000}`);
            const events = `cdnf.edge_events WHERE event_type != 'tls' AND occurred_at >= toDateTime(${from - 60}) AND occurred_at < toDateTime(${to + 1})`;
            for (const check of computed.filter((item) => item.uid === uid)) {
                const response = await page.request.post('/api/ds/query', {
                    data: { from: `${from * 1000}`, to: `${to * 1000}`, queries: [{ refId: 'A', datasource: { uid: 'clickhouse' }, rawSql: check.sql.replace('$events', events), format: 1, queryType: 'table' }] },
                });
                expect(response.ok(), `${check.title}: the independent query runs`).toBeTruthy();
                const expected = summarize(await response.text()).value;
                expect(expected, `${check.title}: the seed holds data for it (make dev-observability-seed)`).toBeGreaterThan(0);
                const panel = dashboard.panels.find((item) => item.title === check.title && item.type !== 'timeseries') as { id?: number } | undefined;
                const got = panels[String(panel?.id)]?.value;
                expect(got, `${check.title} has a value`).not.toBeUndefined();
                expect(Math.abs((got as number) - expected!) / expected!, `${check.title}: the panel shows ${got}, the events give ${expected}`).toBeLessThanOrEqual(0.001);
            }
        });
    }

    for (const dashboard of dashboards()) {
        test(`${dashboard.uid} matches its expected values within budget`, async ({ page }) => {
            const from = (dashboard as unknown as { time?: { from?: string } }).time?.from ?? 'now-6h';
            const panels = await measure(page, dashboard.uid, from);
            const defined = dashboard.panels.filter((panel) => panel.type !== 'row');

            // Cost budget first: it holds in record mode too.
            const overBudget: string[] = [];
            let total = 0;
            for (const [id, summary] of Object.entries(panels)) {
                total += summary.ms;
                if (summary.ms > budget.queryMs) overBudget.push(`panel ${id}: ${summary.ms} ms over ${budget.queryMs}`);
                if (summary.bytes > budget.responseBytes) overBudget.push(`panel ${id}: ${summary.bytes} bytes over ${budget.responseBytes}`);
                if (summary.rows > budget.rows) overBudget.push(`panel ${id}: ${summary.rows} rows over ${budget.rows}`);
            }
            if (total > budget.dashboardMs) overBudget.push(`dashboard: ${total} ms of queries over ${budget.dashboardMs}`);

            const titles = new Map(defined.map((panel) => [String((panel as { id?: number }).id), panel.title]));
            if (record) {
                const next: Fixture = existsSync(fixturePath) ? JSON.parse(readFileSync(fixturePath, 'utf8')) : {};
                const entries = (next[dashboard.uid] ??= {});
                for (const [id, summary] of Object.entries(panels)) {
                    const previous = entries[id];
                    entries[id] = {
                        title: titles.get(id) ?? previous?.title ?? id,
                        rows: { min: Math.min(previous?.rows.min ?? Infinity, Math.floor(summary.rows * 0.5)), max: Math.max(previous?.rows.max ?? 0, Math.ceil(summary.rows * 3) + 10) },
                    };
                }
                writeFileSync(fixturePath, JSON.stringify(next, null, 1) + '\n');
                expect(overBudget, 'query cost over budget').toEqual([]);
                return;
            }

            expect(overBudget, 'query cost over budget').toEqual([]);
            const expected = fixture[dashboard.uid] ?? {};
            expect(Object.keys(expected).length, `${dashboard.uid} has no fixture: run with GRAFANA_RECORD=1 and review the diff`).toBeGreaterThan(0);
            const wrong: string[] = [];
            for (const [id, want] of Object.entries(expected)) {
                const got = panels[id];
                if (!got) { wrong.push(`${want.title} (${id}): no query was sent`); continue; }
                if (got.rows < want.rows.min || got.rows > want.rows.max) wrong.push(`${want.title} (${id}): ${got.rows} rows outside ${want.rows.min}..${want.rows.max}`);
                if (want.value && got.value !== null && (got.value < want.value.min || got.value > want.value.max)) wrong.push(`${want.title} (${id}): value ${got.value} outside ${want.value.min}..${want.value.max}`);
                if (want.value && got.value === null) wrong.push(`${want.title} (${id}): no numeric value, expected ${want.value.min}..${want.value.max}`);
            }
            expect(wrong, 'panels outside their expected values').toEqual([]);

            for (const check of closedForm.filter((item) => item.uid === dashboard.uid)) {
                const id = [...titles.entries()].find(([, title]) => title === check.title)?.[0];
                const got = id ? panels[id]?.value : null;
                expect(got, `${check.title} has a value`).not.toBeNull();
                expect(Math.abs((got as number) - check.expected), `${check.title} against the seed constant ${check.expected}`).toBeLessThanOrEqual(check.tolerance);
            }
        });
    }
});
