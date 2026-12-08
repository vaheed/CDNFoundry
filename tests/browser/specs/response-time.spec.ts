import { expect, test, type Page } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';

// The response time card on the Analytics and Telemetry pages: total and origin percentiles, and one breakdown at a time.

// The card is taller than a phone screen, where the sticky top bar would otherwise be drawn over its heading.
const noStickyBar = '.fi-topbar-ctn, .fi-topbar { visibility: hidden !important; }';
const noPageScroll = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test('a domain user reads response times without edge names', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/analytics');
    await settle(page);
    const card = page.getByTestId('response-time');
    await expect(card.getByText('Total time includes sending the response to the client.')).toBeVisible();
    const overall = card.getByTestId('response-time-overall');
    await expect(overall.locator('thead th')).toHaveText(['Percentile', 'Total time', 'Origin time']);
    const measured = overall.locator('tbody tr').filter({ hasText: 'Requests measured' });
    await expect(measured).toContainText('1,284,903');
    await expect(measured).toContainText('98,211');
    await expect(card.getByTestId('response-time-tab-edge')).toHaveCount(0);

    const rows = card.getByTestId('response-time-breakdown').locator('tbody tr');
    await expect(rows).toHaveCount(2);
    await expect(rows.nth(0)).toContainText('2,210');
    await card.getByTestId('response-time-measure').selectOption('origin');
    await expect(rows.nth(0)).toContainText('3,105');
    // A group without an origin time is ranked out by the real query, so only the measured one is listed.
    await expect(rows).toHaveCount(1);
    await card.getByTestId('response-time-tab-path').click();
    await expect(card.getByText('Paths cover the last 24 hours of the range.')).toBeVisible();
    await expect(rows).toHaveCount(1);

    expect(await noPageScroll(page)).toBe(true);
    await expectAccessible(page);
    await page.addStyleTag({ content: noStickyBar });
    await expect(card).toHaveScreenshot('response-time-domain.png');
});

test('an administrator also breaks response time down by edge', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/telemetry');
    await settle(page);
    const card = page.getByTestId('response-time');
    await card.getByTestId('response-time-tab-edge').click();
    await expect(card.getByTestId('response-time-breakdown').locator('tbody tr').filter({ hasText: 'edge-without-a-registration' })).toBeVisible();

    expect(await noPageScroll(page)).toBe(true);
    await expectAccessible(page);
    await page.addStyleTag({ content: noStickyBar });
    await expect(card).toHaveScreenshot('response-time-admin.png');
});
