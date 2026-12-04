import { expect, test, type Page } from '@playwright/test';
import { expectAccessible, settle, signIn, userPassword } from './helpers';

// The Security events tab on a domain page: mitigated requests with their rule, the filters, and the two shortcuts.

async function openEvents(page: Page): Promise<void> {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/domains');
    await settle(page);
    await page.locator('table tbody tr a').first().click();
    await settle(page);
    await page.getByRole('tab', { name: /Security events/ }).click();
    await settle(page);
}

test('the list shows each mitigated request with its rule, action, score, and path', async ({ page }) => {
    await openEvents(page);
    const rows = page.locator('table tbody tr');
    await expect(rows).toHaveCount(4);
    await expect(rows.nth(0)).toContainText('Block the admin area for visitors');
    await expect(rows.nth(0)).toContainText('Blocked');
    await expect(rows.nth(1)).toContainText('Managed WAF');
    await expect(rows.nth(1)).toContainText('Over the anomaly threshold');
    // A platform rule is named by its ruleset only, and a rule that was deleted says so.
    await expect(rows.nth(2)).toContainText('Platform ruleset: Known scanner paths');
    await expect(rows.nth(2)).not.toContainText('/wp-admin');
    await expect(rows.nth(3)).toContainText('A rule that no longer exists');
    await expect(rows.nth(3)).toContainText('Logged');
    // Long paths are cut, never widen the table, and the rows keep their actions.
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await expect(rows.nth(0).getByRole('button', { name: 'Create rule' })).toBeVisible();
    await expectAccessible(page);
});

test('filters narrow the list and every filter input has an example', async ({ page }) => {
    await openEvents(page);
    await page.getByRole('button', { name: /Filters?/ }).first().click();
    const panel = page.locator('.fi-ta-filters-dropdown:visible, .fi-dropdown-panel:visible').first();
    const inputs = panel.locator('input[type=text]:visible, input[type=number]:visible');
    const count = await inputs.count();
    expect(count).toBeGreaterThanOrEqual(6);
    for (let index = 0; index < count; index += 1) {
        const placeholder = (await inputs.nth(index).getAttribute('placeholder')) ?? '';
        expect(placeholder, `filter input ${index} needs an example placeholder`).not.toEqual('');
    }
    expect(await panel.locator('[x-tooltip]').count()).toBeGreaterThanOrEqual(2);
    await expectAccessible(page);
    await panel.getByPlaceholder('DE').fill('FR');
    await settle(page);
    await expect(page.locator('table tbody tr')).toHaveCount(1);
    await expect(page.locator('table tbody tr').first()).toContainText('Platform ruleset');
});

test('create rule starts from the request, and an exception is offered only where a domain can pass the rule', async ({ page }) => {
    await openEvents(page);
    const rows = page.locator('table tbody tr');
    await rows.nth(0).getByRole('button', { name: 'Create rule' }).click();
    const sheet = page.locator('.fi-modal-window:visible');
    await expect(sheet.getByRole('heading', { name: 'Create a rule from this request' })).toBeVisible();
    await expect(sheet.getByRole('textbox', { name: 'Value', exact: true }).first()).toHaveValue('/admin/login');
    await expect(sheet.getByRole('heading', { name: 'Path equals /admin/login' })).toBeVisible();
    await expect(sheet.getByTestId('rule-reads-as')).toContainText('Path equals /admin/login');
    await expectAccessible(page);
    await sheet.getByRole('button', { name: 'Cancel' }).click();
    // The request stopped by a platform rule has no exception: platform rules run before the domain's own.
    await expect(rows.nth(2).getByRole('button', { name: 'Create exception' })).toHaveCount(0);
    await expect(rows.nth(1).getByRole('button', { name: 'Create exception' })).toBeVisible();
});

test('the trace explains the stage and lists the signals a request does not record', async ({ page }) => {
    await openEvents(page);
    await page.locator('table tbody tr').nth(1).getByRole('button', { name: 'Trace' }).click();
    const sheet = page.locator('.fi-modal-window:visible');
    await expect(sheet.getByRole('heading', { name: 'Why this request was mitigated' })).toBeVisible();
    await expect(sheet).toContainText('Managed WAF');
    await expect(sheet).toContainText('Reputation band');
    await expect(sheet).toContainText('Platform datasets');
    await expectAccessible(page);
    await sheet.getByRole('button', { name: 'Close', exact: true }).last().click();
    await expect(sheet).toBeHidden();
});

test('the episodes sheet lists an attack with its top sources', async ({ page }) => {
    await openEvents(page);
    await page.getByRole('button', { name: 'Attack episodes' }).click();
    const sheet = page.locator('.fi-modal-window:visible');
    await expect(sheet.getByRole('heading', { name: 'Attack episodes, last 24 hours' })).toBeVisible();
    const row = sheet.getByTestId('attack-episodes').locator('tbody tr');
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('150');
    await expect(row).toContainText('0a1b2c3d4e5f (120)');
    await expect(row).toContainText('/wp-login.php (140)');
    // The 150 blocked requests are accounted for in every column: the ones with no rule, and the ones below the listed rows.
    await expect(row.getByTestId('attack-episode-rules')).toContainText('r1 (50)');
    await expect(row.getByTestId('attack-episode-rules-unattributed')).toHaveText('No rule recorded (100)');
    await expect(row.getByTestId('attack-episode-paths-other')).toHaveText('Other paths (10)');
    await expect(row.getByTestId('attack-episode-client_keys-other')).toHaveText('Other client keys (30)');
    await expect(row.getByTestId('attack-episode-paths-unattributed')).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await expectAccessible(page);
    await sheet.getByRole('button', { name: 'Close', exact: true }).last().click();
    await expect(sheet).toBeHidden();
});

test('the false positives sheet lists a client blocked and then proven to be a browser', async ({ page }) => {
    await openEvents(page);
    await page.getByRole('button', { name: 'Possible false positives' }).click();
    const sheet = page.locator('.fi-modal-window:visible');
    await expect(sheet.getByRole('heading', { name: 'Possible false positives, last 24 hours' })).toBeVisible();
    const row = sheet.getByTestId('false-positive-candidates').locator('tbody tr');
    await expect(row).toHaveCount(1);
    await expect(row).toContainText('0a1b2c3d4e5f');
    await expect(row).toContainText('7');
    await expect(row).toContainText('r1');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await expectAccessible(page);
    await sheet.getByRole('button', { name: 'Close', exact: true }).last().click();
    await expect(sheet).toBeHidden();
});

for (const [action, marker, snapshot] of [
    ['Attack episodes', 'attack-episodes-empty', 'empty-attack-episodes.png'],
    ['Possible false positives', 'false-positive-candidates-empty', 'empty-false-positive-candidates.png'],
]) {
    test(`${action} shows a concise empty investigation`, async ({ page }) => {
        await signIn(page, 'app', 'user@browser.test', userPassword);
        await page.goto('/app/domains/3?relation=events');
        await settle(page);
        await page.getByRole('button', { name: action, exact: true }).click();
        const sheet = page.locator('.fi-modal-window:visible');
        await expect(sheet.getByTestId(marker)).toHaveText('No data');
        await expect(sheet.locator('table')).toHaveCount(0);
        await expectAccessible(page);
        await expect(page).toHaveScreenshot(snapshot);
    });
}
