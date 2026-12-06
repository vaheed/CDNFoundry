import { expect, test } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';

test('administrators can configure the disabled assistant and validate a connection request', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/assistant-settings');
    await settle(page);

    await expect(page.getByRole('heading', { name: 'Assistant settings' })).toBeVisible();
    await expect(page.getByRole('switch', { name: 'Enable assistant' })).not.toBeChecked();
    await expect(page.getByTestId('assistant-connection-status')).toHaveText('Connection has not been tested');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize()!.width);
    await expectAccessible(page);
    await expect(page).toHaveScreenshot('assistant-settings.png', { fullPage: true });

    await page.getByTestId('assistant-test-connection').click();
    await expect(page.getByText('Save a model and the required credential before testing the provider.')).toBeVisible();

    await page.getByRole('textbox', { name: 'Model', exact: true }).fill('browser-test-model');
    await page.getByLabel('API key').fill('generated-browser-test-key');
    await page.getByTestId('assistant-save').click();
    await expect(page.getByText('Assistant settings saved')).toBeVisible();
    await expect(page.getByLabel('API key')).toHaveValue('');
    await expect(page.getByRole('textbox', { name: 'Model', exact: true })).toHaveValue('browser-test-model');
    await page.getByRole('textbox', { name: 'Model', exact: true }).clear();
    await page.getByTestId('assistant-save').click();
    await expect(page.getByRole('textbox', { name: 'Model', exact: true })).toHaveValue('');
});

test('domain users cannot access assistant settings', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'light-desktop', 'Authorization is independent of viewport and theme.');
    await signIn(page, 'app', 'user@browser.test', userPassword);
    const response = await page.goto('/admin/assistant-settings');
    expect(response?.status()).toBe(403);
});
