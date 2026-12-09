import { mkdirSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, test, type Page } from '@playwright/test';
import { signIn, teamPassword, waitForPanels } from './helpers';
import { documentationCaptureDirectory as output } from '../specs/documentation-artifacts';

// Captures the Grafana screenshots the documentation shows, from the seeded development stack, in both themes.
// scripts/ci/generate_grafana_reference.py writes documentation-scenes.json: per dashboard, the top of the page and
// the bands of panels each reference page shows, with each band's height in pixels so the page can reserve its box.
// Only an explicit documentation publication run (CDNF_BROWSER_UPDATE_DOCS=1) writes to the documentation tree.

type Band = { name: string; top: number; height: number; anchor: { id: number; y: number }; panels: number[] };
type Scene = { uid: string; overview: string; bands: Band[] };

const here = dirname(fileURLToPath(import.meta.url));
const scenes = JSON.parse(readFileSync(join(here, 'documentation-scenes.json'), 'utf8')) as Scene[];
const width = 1280;
const height = 800;
const gridUnit = 38;
const bandPadding = 6;
// The platform-admin team sees every folder; its viewer stands in for an operator reading the dashboards.
const reader = 'platform-admin-user';

// UTC and one locale keep the captures free of the capturing machine's time zone and reproducible between runs.
// Run with GRAFANA_BROWSER_WORKERS=1: parallel sign-ins as the same viewer end each other's sessions.
test.use({ timezoneId: 'UTC', locale: 'en-US' });

async function open(page: Page, scheme: string, path: string): Promise<void> {
    // Keep the side menu closed, so captures show the dashboard at the width a reader gets with the menu folded.
    await page.addInitScript(() => window.localStorage.setItem('grafana.navigation.docked', 'false'));
    await page.setViewportSize({ width, height });
    await signIn(page, reader, teamPassword);
    const separator = path.includes('?') ? '&' : '?';
    await page.goto(`${path}${separator}theme=${scheme}`);
    if (path.startsWith('/d/')) await hideCriticalAlerts(page);
}

// The development stack always has critical alerts firing (parts of the serving stack do not run there), and the
// Critical alerts annotation shades every time series red from start to end. The captures switch that annotation off,
// as a reader can, so the series stay readable; the page explains the toggle and the red shading.
async function hideCriticalAlerts(page: Page): Promise<void> {
    const toggle = page.getByRole('switch', { name: 'Critical alerts' });
    await expect(toggle).toBeAttached({ timeout: 30_000 });
    if (await toggle.isChecked()) await page.locator(`label[for="${await toggle.getAttribute('id')}"]`).last().click();
    await expect(toggle).not.toBeChecked();
    // The switch keeps the focus, and Grafana ignores its keyboard shortcuts (such as i to inspect) while a control has it.
    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
}

async function autoRefreshOff(page: Page): Promise<void> {
    await page.getByTestId('data-testid RefreshPicker interval button').first().click();
    await page.getByRole('menuitemradio', { name: 'Off' }).or(page.getByRole('option', { name: 'Off' })).first().click();
    // With auto-refresh off, Grafana drops refresh from the address.
    await expect(page).not.toHaveURL(/[?&]refresh=/);
}

async function settledPanels(page: Page, scheme?: string, path?: string): Promise<void> {
    for (let attempt = 1; ; attempt++) {
        try {
            await waitForPanels(page);
            return;
        } catch (error) {
            if (attempt >= 6) throw error;
            // Another browser run signing in as the same viewer ends this session; sign in again and reopen the dashboard.
            if (scheme && path && (await page.getByTestId('data-testid Username input field').count()) > 0) {
                await open(page, scheme, path);
                if (path === '/d/cdnf-logs-explorer') await autoRefreshOff(page);
            }
        }
    }
}

function file(scheme: string, name: string): string {
    mkdirSync(join(output, scheme), { recursive: true });
    return join(output, scheme, `${name}.png`);
}

for (const scheme of ['light', 'dark'] as const) {
    for (const scene of scenes) {
        test(`documentation screenshot ${scene.overview} ${scheme}`, async ({ page }, info) => {
            test.skip(info.project.name !== 'desktop', 'documentation screenshots use the desktop project');
            // Logs explorer runs over twenty Loki queries at once and the development Loki answers them in turn, so its
            // panels can take several minutes to settle; every dashboard gets the same patience.
            test.setTimeout(900_000);
            const path = `/d/${scene.uid}`;
            await open(page, scheme, path);
            // Logs explorer reloads every 30 seconds, and its Loki panels take longer than that on the development Loki, so
            // with auto-refresh on they never all finish. Its capture turns auto-refresh off, as a reader can, and the page
            // says so. (A refresh= URL parameter does not turn it off.)
            if (scene.uid === 'cdnf-logs-explorer') await autoRefreshOff(page);
            await settledPanels(page, scheme, path);
            // waitForPanels grows the viewport to draw every panel; the overview is the first screen a reader sees.
            await page.evaluate(() => window.scrollTo(0, 0));
            await page.screenshot({ path: file(scheme, scene.overview), clip: { x: 0, y: 0, width, height } });
            for (const band of scene.bands) {
                const anchor = await page.locator(`[data-viz-panel-key="panel-${band.anchor.id}"]`).first().boundingBox();
                expect(anchor, `${scene.uid} panel ${band.anchor.id} is drawn`).not.toBeNull();
                const top = anchor!.y - (band.anchor.y - band.top) * gridUnit - bandPadding;
                await page.screenshot({ path: file(scheme, band.name), clip: { x: 0, y: Math.max(0, top), width, height: band.height } });
            }
        });
    }

    // The pages of Using Grafana: finding a dashboard, the time range, a variable, the panel menu, and inspecting a panel.
    test(`documentation screenshot grafana-browse ${scheme}`, async ({ page }, info) => {
        test.skip(info.project.name !== 'desktop', 'documentation screenshots use the desktop project');
        await open(page, scheme, '/dashboards/f/cdnf-folder-noc/');
        await expect(page.getByRole('link', { name: 'Global traffic' }).first()).toBeVisible({ timeout: 30_000 });
        await page.waitForTimeout(1000);
        await page.screenshot({ path: file(scheme, 'grafana-browse') });
    });

    test(`documentation screenshot grafana-time-range ${scheme}`, async ({ page }, info) => {
        test.skip(info.project.name !== 'desktop', 'documentation screenshots use the desktop project');
        await open(page, scheme, '/d/cdnf-global-traffic');
        await settledPanels(page);
        await page.setViewportSize({ width, height });
        await page.getByTestId('data-testid TimePicker Open Button').click();
        await expect(page.getByText('Absolute time range')).toBeVisible();
        await page.screenshot({ path: file(scheme, 'grafana-time-range') });
    });

    test(`documentation screenshot grafana-variable ${scheme}`, async ({ page }, info) => {
        test.skip(info.project.name !== 'desktop', 'documentation screenshots use the desktop project');
        await open(page, scheme, '/d/cdnf-global-traffic');
        await settledPanels(page);
        await page.setViewportSize({ width, height });
        // The third filter is PoP.
        await page.getByTestId('data-testid Dashboard template variables Variable Value DropDown value link text $__all-input').nth(2).click();
        await expect(page.getByRole('option').first()).toBeVisible();
        await page.screenshot({ path: file(scheme, 'grafana-variable') });
    });

    test(`documentation screenshot grafana-panel-menu ${scheme}`, async ({ page }, info) => {
        test.skip(info.project.name !== 'desktop', 'documentation screenshots use the desktop project');
        await open(page, scheme, '/d/cdnf-global-traffic');
        await settledPanels(page);
        await page.setViewportSize({ width, height });
        const panel = page.locator('[data-viz-panel-key]').filter({ has: page.locator('section h2') }).nth(4);
        await panel.hover();
        await panel.getByTestId(/Panel menu/).first().click({ force: true });
        await expect(page.getByRole('menuitem', { name: /^Inspect/ }).first()).toBeVisible();
        await page.screenshot({ path: file(scheme, 'grafana-panel-menu') });
    });

    test(`documentation screenshot grafana-inspect ${scheme}`, async ({ page }, info) => {
        test.skip(info.project.name !== 'desktop', 'documentation screenshots use the desktop project');
        await open(page, scheme, '/d/cdnf-global-traffic');
        await settledPanels(page);
        await page.setViewportSize({ width, height });
        const panel = page.locator('[data-viz-panel-key]').filter({ has: page.locator('section h2') }).nth(4);
        // The panel menu's Inspect item opens a submenu on click; its keyboard shortcut, i over a panel, opens the drawer.
        await panel.hover();
        await page.keyboard.press('i');
        await expect(page.getByRole('heading', { name: /^Inspect: / })).toBeVisible({ timeout: 30_000 });
        await expect(page.getByRole('button', { name: /Download CSV/ })).toBeVisible();
        await page.waitForTimeout(2000);
        await page.screenshot({ path: file(scheme, 'grafana-inspect') });
    });
}
