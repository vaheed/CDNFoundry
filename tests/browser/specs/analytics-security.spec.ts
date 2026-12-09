import { expect, test } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';

// The Security card on the analytics page: every request by attack score band, action, country, network, path, and user agent.

test('the security card shows each breakdown with its mitigated share', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/analytics');
    await settle(page);
    const card = page.getByTestId('analytics-security');
    await expect(card.getByRole('heading', { name: 'Security' })).toBeVisible();
    // Attack score bands, with the scale explained.
    await expect(card.getByText('The attack score runs from 1 (attack) to 99 (clean).')).toBeVisible();
    const bands = card.locator('table tbody tr');
    await expect(bands).toHaveCount(4);
    await expect(bands.nth(1)).toContainText('1 to 19: attack');
    await expect(bands.nth(1)).toContainText('100.0%');
    await expect(bands.nth(3)).toContainText('80 to 99: clean');
    await expect(bands.nth(3)).toContainText('0.0%');
    await page.getByTestId('analytics-security-actions').click();
    await settle(page);
    await expect(card.locator('table tbody tr').filter({ hasText: 'Blocked' })).toContainText('725');
    await page.getByTestId('analytics-security-asns').click();
    await settle(page);
    await expect(card.locator('table tbody tr').filter({ hasText: 'AS15169' })).toContainText('540');
    await expect(card.locator('table tbody tr').filter({ hasText: 'Unknown network' })).toBeVisible();
    await page.getByTestId('analytics-security-agents').click();
    await settle(page);
    await expect(card.getByText('Paths and user agents cover the last 24 hours')).toBeVisible();
    await expect(card.locator('table tbody tr').filter({ hasText: 'No user agent' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await expectAccessible(page);
});

test('stored usage shows incomplete coverage and the build age', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/analytics');
    await settle(page);
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    const coverage = page.getByTestId('analytics-usage-coverage');
    await expect(coverage).toContainText(/Coverage incomplete\. 1 of \d+ closed hours finalized\./);
    const builtAt = coverage.locator('time');
    await expect(builtAt).toHaveAttribute('datetime', /^\d{4}-\d\d-\d\dT/);
    await expect(builtAt).toContainText('ago');
    const counters = page.getByTestId('analytics-usage-coverage-counters');
    await expect(counters).toContainText('Cell counters');
    await expect(counters).toContainText('3 hours covered');
    await expect(counters).toContainText('1 partial');
    await expect(counters).toContainText('1 agree with analytics');
    await expect(counters).toContainText('1 differ from analytics');
    await expect(counters).toContainText('1 counted from cells');
    const states = page.getByTestId('analytics-usage-state');
    await expect(states.filter({ hasText: 'Reconciled' })).toHaveCount(1);
    await expect(states.filter({ hasText: 'Differs' })).toHaveCount(1);
    await expect(states.filter({ hasText: 'Counted' })).toHaveCount(1);
    await expect(states.filter({ hasText: 'Corrected' })).toHaveCount(1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    // The seed is relative to now, so the interval times differ every day.
    const intervals = page.getByTestId('analytics-usage').locator('tbody td').filter({ hasText: /\d{2}-\d{2} \d{2}:\d{2}/ });
    await expect(page.getByTestId('analytics-usage')).toHaveScreenshot('analytics-usage-coverage.png', { mask: [builtAt, intervals] });
    await expectAccessible(page);
});

test('administrator telemetry shows the age of stored usage coverage', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/telemetry');
    await settle(page);
    const coverage = page.getByTestId('admin-usage-coverage');
    await expect(coverage).toContainText('Coverage incomplete. 1 of 24 closed hours finalized.');
    await expect(coverage.locator('time')).toHaveAttribute('datetime', /^\d{4}-\d\d-\d\dT/);
    const counters = page.getByTestId('admin-usage-coverage-counters');
    await expect(counters).toContainText('3 hours covered');
    await expect(counters).toContainText('1 differ from analytics');
    await expect(page.getByTestId('admin-usage-coverage-counters')).toHaveScreenshot('admin-usage-counters.png');
    await expectAccessible(page);
});

test('administrator telemetry keeps available sections after a query error', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/telemetry');
    await settle(page);
    await expect(page.getByText('Some analytics unavailable')).toBeVisible();
    await expect(page.getByRole('row', { name: 'AAAA NOERROR 27' })).toBeVisible();
    const compression = page.getByTestId('telemetry-compression');
    await expect(compression.getByRole('status')).toContainText('Compression analytics unavailable');
    await expect(compression).toHaveScreenshot('admin-telemetry-compression-unavailable.png');
    await expectAccessible(page);
});
