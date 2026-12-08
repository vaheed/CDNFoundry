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
    await expectAccessible(page);
    await expect(page).toHaveScreenshot('security-updates.png', { fullPage: true, mask: [page.locator('time, .fi-ta-text:has-text(" ago")')] });

    await page.getByTestId('update-create-button').click();
    const dialog = page.locator('.fi-modal-window:visible');
    await dialog.getByRole('button', { name: 'Request update' }).click();
    await expect(page.getByText('This component already has an unfinished request')).toBeVisible();
    await expectAccessible(page);
});
