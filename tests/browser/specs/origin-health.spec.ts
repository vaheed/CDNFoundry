import { expect, test, type Page } from '@playwright/test';
import { expectAccessible, settle, signIn, userPassword } from './helpers';

async function openRecords(page: Page): Promise<void> {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/domains');
    await settle(page);
    await page.getByPlaceholder('Search domains', { exact: true }).fill('tenant-30.example.net');
    await settle(page);
    await page.getByRole('link', { name: 'tenant-30.example.net', exact: true }).click();
    await settle(page);
    await page.getByRole('tab', { name: /DNS records/ }).click();
    await settle(page);
}

test('origin details show regional health, stale and missing readings without widening the page', async ({ page }) => {
    await openRecords(page);
    const row = page.locator('table tbody tr').filter({ has: page.getByText('observed', { exact: true }) });
    await row.getByText('Degraded', { exact: true }).click();
    const sheet = page.locator('.fi-modal-window:visible');
    await expect(sheet.getByRole('heading', { name: 'Origin health', exact: true })).toBeVisible();
    const groups = sheet.getByTestId('origin-health-groups-primary');
    await expect(groups.locator('thead th')).toHaveCount(3);
    await expect(groups.locator('tbody tr')).toHaveCount(4);
    await expect(groups.locator('tbody tr').nth(0)).toContainText('Healthy');
    await expect(groups.locator('tbody tr').nth(0)).toContainText('0 ms');
    await expect(groups.locator('tbody tr').nth(1)).toContainText('Unhealthy');
    await expect(groups.locator('tbody tr').nth(1)).toContainText('IPv6');
    await expect(groups.locator('tbody tr').nth(2)).toContainText('Stale');
    await expect(groups.locator('tbody tr').nth(3)).toContainText('No observation');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    expect(await groups.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
    await expectAccessible(page);
    await sheet.getByRole('heading', { name: 'Primary origin', exact: true }).scrollIntoViewIfNeeded();
    // Each reading prints as "x minutes ago", which gains a character as the run goes on and rewraps the rows under
    // it. A mask hides those pixels but not their width, so the text itself is pinned before the shot is taken.
    await sheet.locator('time').evaluateAll((elements) => {
        for (const element of elements) {
            element.textContent = '3 minutes ago';
        }
    });
    await expect(page).toHaveScreenshot('origin-health-details.png');
    await page.keyboard.press('Escape');
    await expect(sheet).toBeHidden();
    await expect(row.getByRole('button', { name: 'Degraded', exact: true })).toBeFocused();
});

test('pending and disabled checks keep their empty evidence explicit', async ({ page }) => {
    await openRecords(page);
    for (const [record, state] of [['pending', 'Pending'], ['disabled', 'Health check disabled']]) {
        const row = page.locator('table tbody tr').filter({ has: page.getByText(record, { exact: true }) });
        await row.getByText(state, { exact: true }).click();
        const sheet = page.locator('.fi-modal-window:visible');
        await expect(sheet.getByTestId('origin-health-details')).toContainText(record === 'pending' ? 'No observation' : 'Health check is off');
        await expect(sheet.getByTestId('origin-health-groups-primary')).toHaveCount(0);
        await expectAccessible(page);
        await sheet.getByRole('button', { name: 'Close', exact: true }).last().click();
        await expect(sheet).toBeHidden();
    }
});
