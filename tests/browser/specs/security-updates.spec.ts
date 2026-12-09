import { expect, test } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn } from './helpers';

// The panel records update requests and shows what Fleet reported. It never deploys.
test('an administrator sees running versions, requests an update and cannot ask twice', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/security-updates');
    await settle(page);

    await expect(page.getByText('OWASP CRS 4.30.0')).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: 'Upload scanner' }).getByText('Failed')).toBeVisible();
    await expect(page.getByRole('row').filter({ hasText: 'Deployed' }).filter({ hasText: 'Managed WAF' })).toBeVisible();
    await expect(page.getByRole('link', { name: '4.31.0' })).toHaveAttribute('href', 'https://github.com/coreruleset/coreruleset/releases/tag/v4.31.0');
    await expect(page.getByText('Not what the fleet runs, published 20 Nov 2026')).toHaveCount(2);
    await expect(page.getByText('The fleet runs this release, published 20 Nov 2026')).toBeVisible();
    await expectAccessible(page);
    await expect(page).toHaveScreenshot('security-updates.png', { fullPage: true, mask: [page.locator('time, .fi-ta-text:has-text(" ago"), .fi-section-header-description')] });

    await page.getByRole('row').filter({ hasText: 'Upload scanner' }).getByTestId('update-row-deployment').click();
    const deployment = page.locator('.fi-modal-window:visible');
    await expect(deployment.getByText('edge-frankfurt-a: rolled back')).toBeVisible();
    await expectAccessible(page);
    await expect(deployment).toHaveScreenshot('security-updates-deployment.png');
    await deployment.getByRole('button', { name: 'Close' }).last().click();
    await expect(deployment).toBeHidden();

    await page.getByTestId('update-create-button').click();
    const dialog = page.locator('.fi-modal-window:visible');
    await dialog.getByRole('button', { name: 'Request update' }).click();
    await expect(page.getByText('This component already has an unfinished request')).toBeVisible();
    await expectAccessible(page);
});
