import { expect, test } from '@playwright/test';
import { expectAccessible, settle, signIn, userPassword, adminPassword } from './helpers';

// Why requests miss the cache or fail at the origin: the card on the domain Analytics page and the administrator focus view.

// The card is taller than a phone screen, where the sticky top bar would otherwise be drawn over its heading.
const noStickyBar = '.fi-topbar-ctn, .fi-topbar { visibility: hidden !important; }';

test('a domain user diagnoses cache misses and origin failures', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/analytics');
    await settle(page);
    const card = page.getByTestId('analytics-diagnosis');
    const outcomes = card.getByTestId('investigation-table-outcomes').locator('tbody tr');
    await expect(outcomes).toHaveCount(3);
    await expect(outcomes.nth(0)).toContainText('Hit');
    await expect(outcomes.nth(2)).toContainText('Not looked up');
    await expect(card.getByTestId('investigation-table-hostnames').locator('tbody tr').nth(0)).toContainText('98,211');
    await expect(card.getByTestId('investigation-table-paths').locator('tbody tr')).toHaveCount(2);
    await expect(page.getByTestId('analytics-breakdown-cache')).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await expectAccessible(page);
    await page.addStyleTag({ content: noStickyBar });
    await expect(card).toHaveScreenshot('analytics-diagnosis-cache.png');

    await card.getByTestId('analytics-diagnosis-tab-origin').click();
    await expect(card.getByTestId('investigation-table-failures').locator('tbody tr').nth(0)).toContainText('504 Gateway timeout');
    await expect(card.getByTestId('investigation-table-reasons').locator('tbody tr').nth(1)).toContainText('502 Bad gateway, then 200');
    await expect(card.getByTestId('investigation-table-slowest').locator('tbody tr').nth(0)).toContainText('3,105');
    await expect(card.getByTestId('investigation-table-failed-paths').locator('tbody tr')).toHaveCount(1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await expectAccessible(page);
    await expect(card).toHaveScreenshot('analytics-diagnosis-origin.png');
});

test('an administrator reads the same tables in the origin focus', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/telemetry?view=origin');
    await settle(page);
    const details = page.getByTestId('telemetry-investigation');
    await expect(details.getByTestId('investigation-table-reasons').locator('tbody tr').nth(0)).toContainText('504 Gateway timeout');
    await expectAccessible(page);
    await page.addStyleTag({ content: noStickyBar });
    await expect(details).toHaveScreenshot('analytics-diagnosis-admin-origin.png');
});
