import { expect, test, type Page } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';

// The 00- prefix makes this spec run first: it reads the seeded delivery state of alpha-browser.example, and later specs
// that save domain settings change it.

async function openDomain(page: Page, panel: 'admin' | 'app', name: string) {
    await page.goto(`/${panel}/domains`);
    await settle(page);
    await page.getByText(name, { exact: true }).first().click();
    await settle(page);
    const card = page.getByTestId('overview-section-latest-change');
    await expect(card).toBeVisible();
    return card;
}

async function expectNoSidewaysScroll(page: Page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
}

test('an administrator sees which edges have not applied the latest change', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    const card = await openDomain(page, 'admin', 'alpha-browser.example');
    await expect(card).toContainText('Pending');
    await expect(card).toContainText('Desired #100');
    await expect(card).toContainText('1 of 3 edges updated');
    await expect(card).toContainText('edge-frankfurt-a (not reporting)');
    await expect(card).toContainText('edge-with-a-very-long-point-of-presence-name (not reporting)');
    await expect(card).not.toContainText('edge-singapore');
    await expect(card).toContainText('Check the edges that stopped reporting.');
    await expectNoSidewaysScroll(page);
    await expectAccessible(page);
    await expect(card).toHaveScreenshot('delivery-status-admin.png');
});

test('a domain user sees progress and the next step without edge names', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    const card = await openDomain(page, 'app', 'alpha-browser.example');
    await expect(card).toContainText('1 of 3 edges updated');
    await expect(card).toContainText('No action needed while the change spreads.');
    await expect(card).not.toContainText('Waiting for');
    await expect(card).not.toContainText(/edge-(singapore|frankfurt|with)/);
    await expectNoSidewaysScroll(page);
    await expectAccessible(page);
    await expect(card).toHaveScreenshot('delivery-status-user.png');
});

test('a failed step is named with what to do next', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    const card = await openDomain(page, 'app', 'gamma-browser.example');
    await expect(card).toContainText('Failed');
    await expect(card).toContainText('Failing step');
    await expect(card).toContainText('Contact your administrator');
    await expect(card).not.toContainText('dns-primary');
    await expectNoSidewaysScroll(page);
    await expectAccessible(page);
    await expect(card).toHaveScreenshot('delivery-status-failed.png');
});

test('a domain user does not see pool, cell or edge names in the delivery card', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/domains');
    await settle(page);
    await page.getByText('alpha-browser.example', { exact: true }).first().click();
    await settle(page);
    const delivery = page.getByTestId('overview-section-delivery');
    await expect(delivery).toBeVisible();
    await expect(delivery).toContainText('Placement');
    for (const label of ['Pool', 'Cells', 'Target cells', 'DNS target']) {
        await expect(delivery.getByText(label, { exact: true })).toHaveCount(0);
    }
    await expect(delivery).not.toContainText(/cell-0\d|edge-(singapore|frankfurt|with)/);
});
