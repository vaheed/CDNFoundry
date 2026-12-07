import { expect, test } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn } from './helpers';

// The failed-operation links open only what counts against health, not the whole failure history.
test('the failed operations link opens the unresolved failures', async ({ page }, info) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/operations?filters[unresolved][isActive]=true');
    await settle(page);

    const indicators = page.locator('.fi-ta-filter-indicators');
    await expect(indicators).toContainText('Unresolved failures');
    await expect(page.getByRole('button', { name: 'Acknowledge all failures' })).toBeVisible();
    await expect(page.getByRole('row').getByText('Succeeded', { exact: true })).toHaveCount(0);
    await expectAccessible(page);
    await expect(indicators).toHaveScreenshot('operations-unresolved-filter.png');
    if (process.env.CDNF_BROWSER_REVIEW) {
        await page.screenshot({ path: `review/${info.project.name}-operations-unresolved.png`, fullPage: true });
    }
});
