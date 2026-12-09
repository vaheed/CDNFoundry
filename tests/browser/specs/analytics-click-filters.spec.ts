import { expect, test } from '@playwright/test';
import { expectAccessible, settle, signIn, userPassword } from './helpers';

// Click to filter on the domain Analytics page. The ClickHouse stand-in answers the hourly rollup only while a hostname
// filter is set, and a status filter changes its numbers, so a click shows in them.

const start = '/app/analytics?filters[hostname]=alpha-browser.example';

test('choosing a status filters the page, shows a chip, and removing it restores the numbers', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto(start);
    await settle(page);

    const chips = page.getByTestId('analytics-active-filters');
    await expect(chips.getByTestId('analytics-filter-chip-hostname')).toContainText('alpha-browser.example');
    const summary = page.getByTestId('analytics-summary');
    await expect(summary).toContainText('4,200');
    // A hostname filter cannot narrow the DNS total or the cache and origin card, and each says so.
    await expect(summary).toContainText('Not filtered');
    await expect(page.getByTestId('analytics-diagnosis').getByTestId('analytics-filter-notice')).toContainText('hostname');

    await page.getByTestId('analytics-breakdowns').getByTestId('analytics-filter-status').nth(1).click();
    await expect(chips.getByTestId('analytics-filter-chip-status')).toContainText('404');
    await expect(page).toHaveURL(/filters%5Bstatus%5D=404|filters\[status\]=404/);
    await expect(summary).toContainText('126');
    await expect(summary).not.toContainText('4,200');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await expectAccessible(page);
    await expect(chips).toHaveScreenshot('analytics-active-filters.png');

    await chips.getByTestId('analytics-filter-chip-status').click();
    await expect(chips.getByTestId('analytics-filter-chip-status')).toHaveCount(0);
    await expect(summary).toContainText('4,200');

    await chips.getByTestId('analytics-filter-chip-hostname').click();
    await expect(chips).toHaveCount(0);
    await expect(page).not.toHaveURL(/hostname/);
});

test('choosing a chart point narrows the time range to that hour', async ({ page }) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto(start);
    await settle(page);

    const chart = page.getByTestId('analytics-chart').first().locator('canvas');
    await expect(chart).toBeVisible();
    const box = (await chart.boundingBox())!;
    await chart.click({ position: { x: box.width * 0.6, y: box.height * 0.5 } });
    const period = page.getByTestId('analytics-filter-chip-window');
    await expect(period).toBeVisible();
    await expect(page.getByTestId('analytics-scope')).toContainText(' to ');
    await expect(page).toHaveURL(/window_from/);
    await expectAccessible(page);

    await period.click();
    await expect(period).toHaveCount(0);
});
