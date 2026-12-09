import { expect, test, type Page } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';

// The Request logs page of both panels: typed filters, the outcome chart that narrows the window, rows that open to every
// field the viewer may see, the column picker, cursor paging, and the unavailable state.

const noPageScroll = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
// A whole hour a little in the past, so the chart has the same thirty bars on every run.
const hour = () => {
    const end = new Date();
    end.setUTCMinutes(0, 0, 0);
    const text = (date: Date) => date.toISOString().slice(0, 19).replace('T', ' ');

    return new URLSearchParams({ range: 'custom', from: text(new Date(end.getTime() - 3_600_000)), to: text(end) }).toString();
};
// Clock times differ on every run; everything else is fixed by the stub.
const times = (page: Page) => [page.locator('.cdn-log-time'), page.locator('.cdn-outcome-axis'), page.locator('[data-testid=logs-window] input')];
const rows = (page: Page) => page.getByTestId('logs-row');
const isPhone = (page: Page) => page.viewportSize()!.width < 640;

async function open(page: Page, path: string): Promise<void> {
    const response = await page.goto(path);
    expect(response?.status()).toBe(200);
    await settle(page);
    // A time of an earlier day carries the date; one fixed width keeps the columns still when a run crosses midnight.
    await page.addStyleTag({ content: '.cdn-log-time { width: 4.5rem; overflow: hidden; white-space: nowrap; vertical-align: bottom } @media (min-width: 768px) { .cdn-log-toggle .cdn-log-time { display: inline-block !important } } @media (max-width: 767px) { .cdn-row-meta .cdn-log-time { display: inline-block } }' });
}

test('a domain user reads a request without platform names', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await open(page, `/app/logs?${hour()}`);
    await expect(page.getByRole('heading', { name: 'Request logs' })).toBeVisible();
    await expect(page.getByTestId('logs-chart-legend')).toContainText('Served from cache');
    await expect(rows(page)).toHaveCount(50);
    expect(await noPageScroll(page)).toBe(true);
    await expectAccessible(page);
    await expect(page).toHaveScreenshot('request-logs.png', { mask: times(page) });
    await expect(page.getByTestId('logs-chart')).toHaveScreenshot('request-logs-chart.png', { mask: times(page) });

    // A row opens from the keyboard to every field, with the address masked and no edge, cell or region.
    const toggle = page.getByTestId('logs-row-toggle').nth(1);
    await toggle.focus();
    await page.keyboard.press('Enter');
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    const detail = page.getByTestId('logs-row-detail').nth(1);
    await expect(detail).toContainText('2001:db8:abcd::/48');
    await expect(detail).toContainText('Origin time (ms)');
    await expect(detail).toContainText('No value recorded:');
    await expect(page.locator('body')).not.toContainText('edge-without-a-registration');
    await expect(page.locator('body')).not.toContainText('2001:db8:abcd:12::77');
    expect(await noPageScroll(page)).toBe(true);
    await expectAccessible(page);
    await detail.evaluate((node) => node.closest('tbody')!.scrollIntoView({ block: 'start' }));
    await expect(page).toHaveScreenshot('request-logs-detail.png', { mask: [...times(page), detail.locator('dd').filter({ hasText: /\d{4}-\d{2}-\d{2} / })] });
    await toggle.click();
    await expect(detail).toBeHidden();
    await page.getByTestId('logs-events').evaluate((node) => node.scrollIntoView({ block: 'start' }));
    await expect(page).toHaveScreenshot('request-logs-table.png', { mask: times(page) });
});

test('a domain user pages, filters, picks columns and narrows the window', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await open(page, `/app/logs?${hour()}`);
    await expect(rows(page)).toHaveCount(50);

    await page.getByTestId('logs-older').click();
    await expect(rows(page)).toHaveCount(10);
    await expect(page.getByTestId('logs-events')).toContainText('Page 2');
    await page.getByTestId('logs-newer').click();
    await expect(rows(page)).toHaveCount(50);

    await page.getByTestId('logs-add-filter').click();
    const modal = page.locator('.fi-modal-window:visible');
    await modal.getByRole('combobox', { name: /^Field/ }).selectOption('status');
    await modal.getByRole('combobox', { name: /^Operator/ }).selectOption('at_least');
    await modal.getByRole('textbox', { name: /^Value/ }).fill('high');
    await modal.getByRole('button', { name: 'Add filter' }).click();
    await expect(modal).toContainText('Status code is a whole number');
    await expectAccessible(page);
    await expect(modal).toHaveScreenshot('request-logs-add-filter.png');
    await modal.getByRole('textbox', { name: /^Value/ }).fill('500');
    await modal.getByRole('button', { name: 'Add filter' }).click();
    await expect(page.getByTestId('logs-filters')).toContainText('Status code');
    await expect(rows(page)).toHaveCount(10);
    await expect(page).toHaveURL(/filters/);
    await page.getByTestId('logs-filter-remove').click();
    await expect(page.getByTestId('logs-filters')).toHaveCount(0);
    await expect(rows(page)).toHaveCount(50);

    // The column picker is for wide screens; a phone shows time, request and status, and the rest in the opened row.
    if (isPhone(page)) {
        await expect(page.getByTestId('logs-columns')).toBeHidden();
    } else {
        await page.getByTestId('logs-columns').click();
        await expect(page.getByTestId('logs-column-edge')).toHaveCount(0);
        await page.getByTestId('logs-column-user_agent').check();
        await expect(page.getByTestId('logs-table').locator('thead')).toContainText('User agent');
        await page.keyboard.press('Escape');
        expect(await noPageScroll(page)).toBe(true);
    }

    // A bar of the chart narrows the window to its two minutes.
    const bar = page.getByTestId('logs-chart-bar').first();
    await expect(bar).toHaveAttribute('aria-label', /Narrow to .*served from cache/);
    const before = page.url();
    await bar.click();
    await expect.poll(() => page.url()).not.toBe(before);
    await expect(page.getByTestId('logs-chart')).toContainText('One bar per 5 seconds');
});

test('the remaining controls work: domain, range, copy and clear all', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await signIn(page, 'app', 'user@browser.test', userPassword);
    const two = new URLSearchParams([['filters[0][field]', 'status'], ['filters[0][operator]', 'at_least'], ['filters[0][value]', '500'], ['filters[1][field]', 'method'], ['filters[1][operator]', 'equals'], ['filters[1][value]', 'POST']]);
    await open(page, `/app/logs?${hour()}&${two}`);
    await page.getByTestId('logs-filters-clear').click();
    await expect(page.getByTestId('logs-filters')).toHaveCount(0);
    await expect(rows(page)).toHaveCount(50);

    await page.getByTestId('logs-row-toggle').first().click();
    await page.getByTestId('logs-row-detail').first().getByRole('button', { name: 'Copy request ID' }).click();
    expect(await page.evaluate(() => navigator.clipboard.readText())).toMatch(/^4fa1c2d9e0b34a7d/);

    const query = page.getByTestId('logs-window');
    await query.getByRole('combobox', { name: /^Time range/ }).selectOption('24h');
    await expect(page).toHaveURL(/range=24h/);
    await expect(page.getByTestId('logs-chart')).toContainText('One bar per hour');
    await query.locator('.fi-select-input-btn').click();
    await page.getByRole('option', { name: 'alpha-browser.example' }).click();
    await expect(page).toHaveURL(/domain=\d+/);
    await expect(rows(page)).toHaveCount(50);
});

test('an administrator also reads and filters by edge and cell', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await open(page, `/admin/logs?${hour()}`);
    await expect(rows(page)).toHaveCount(50);
    await page.getByTestId('logs-row-toggle').first().click();
    const detail = page.getByTestId('logs-row-detail').first();
    await expect(detail).toContainText('edge-without-a-registration');
    await expect(detail.getByRole('button', { name: 'Copy request ID' })).toBeVisible();
    if (!isPhone(page)) {
        await page.getByTestId('logs-columns').click();
        await page.getByTestId('logs-column-edge').check();
        await expect(page.getByTestId('logs-table').locator('thead')).toContainText('Edge');
        await page.keyboard.press('Escape');
        await page.getByTestId('logs-columns').click();
        await page.getByTestId('logs-column-edge').uncheck();
        await page.keyboard.press('Escape');
        // The table is dimmed while the column choice reloads, which would be measured as low contrast.
        await expect(page.getByTestId('logs-table').locator('thead')).not.toContainText('Edge');
        await expect(page.locator('.opacity-60')).toHaveCount(0);
    }
    expect(await noPageScroll(page)).toBe(true);
    await expectAccessible(page);
    await expect(page).toHaveScreenshot('request-logs-admin.png', { mask: [...times(page), detail.locator('dd').filter({ hasText: /\d{4}-\d{2}-\d{2} / })] });
});

for (const panel of ['app', 'admin'] as const) {
    test(`the ${panel} page stays up and says so when analytics fail`, async ({ page }) => {
        await signIn(page, panel, panel === 'app' ? 'user@browser.test' : 'admin@browser.test', panel === 'app' ? userPassword : adminPassword);
        const failing = new URLSearchParams([['filters[0][field]', 'path'], ['filters[0][operator]', 'contains'], ['filters[0][value]', 'outage-drill']]);
        await open(page, `/${panel}/logs?${hour()}&${failing}`);
        await expect(page.getByTestId('logs-unavailable')).toContainText('Serving is not affected');
        await expect(page.getByTestId('logs-chart')).toContainText('The chart could not be loaded');
        await page.getByTestId('logs-refresh').click();
        await expect(page.getByTestId('logs-unavailable')).toBeVisible();
        await expect(page.locator('.fi-modal-window:visible')).toHaveCount(0);
        await expectAccessible(page);
        if (panel === 'app') {
            await expect(page).toHaveScreenshot('request-logs-unavailable.png', { mask: times(page) });
        }
        await page.getByTestId('logs-filter-remove').click();
        await expect(rows(page)).toHaveCount(50);
    });
}
