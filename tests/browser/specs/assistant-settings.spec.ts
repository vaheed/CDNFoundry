import { expect, test } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';

test('administrators can configure the disabled assistant and validate a connection request', async ({ page }, testInfo) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/assistant-settings');
    await settle(page);

    await expect(page.getByRole('heading', { name: 'Assistant settings' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'OpenAI-compatible endpoint' })).toBeVisible();
    const endpoint = page.getByRole('textbox', { name: 'Endpoint URL' });
    const privateAddress = page.getByRole('textbox', { name: 'Private IP address' });
    await expect(endpoint).toHaveValue('');
    await expect(privateAddress).toHaveValue('');
    await expect(page.getByRole('combobox', { name: 'Provider' })).toHaveCount(0);
    await expect(page.getByRole('switch', { name: 'Enable assistant' })).not.toBeChecked();
    await expect(page.getByTestId('assistant-connection-status')).toHaveText('Connection has not been tested');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize()!.width);
    await expectAccessible(page);
    await expect(page).toHaveScreenshot('assistant-settings.png', { fullPage: true });

    await page.getByTestId('assistant-test-connection').click();
    await expect(page.getByText('Save a model and the required credential before testing the provider.')).toBeVisible();

    const model = page.getByRole('textbox', { name: 'Model', exact: true });
    const roleControls = ['Allow the public endpoint to process assistant context', 'Allow administrators', 'Allow domain users'];
    const limits = [
        ['Request timeout (seconds)', '15', '20'],
        ['Daily requests', '100', '90'],
        ['Daily requests per user', '10', '7'],
        ['Daily token budget', '100000', '80000'],
    ];
    const exerciseControls = testInfo.project.name === 'light-desktop';
    if (exerciseControls) {
        await endpoint.fill('http://inference.browser.test/v1');
        await page.getByTestId('assistant-save').click();
        await expect(page.getByText('Enter an HTTPS endpoint URL including the API base path.')).toBeVisible();
        await endpoint.fill('https://alternate.browser.test:52443/v1');
        await page.getByTestId('assistant-save').click();
        await expect(page.getByText('Assistant settings saved')).toBeVisible();
        await expect(page.getByRole('textbox', { name: 'Endpoint URL' })).toHaveValue('https://alternate.browser.test:52443/v1');
        await privateAddress.fill('169.254.169.254');
        await page.getByTestId('assistant-save').click();
        await expect(page.getByText('Enter a private IPv4 or IPv6 address.')).toBeVisible();
        await privateAddress.fill('10.12.0.4');
        const enabled = page.getByRole('switch', { name: 'Enable assistant' });
        await enabled.focus();
        await enabled.press('Space');
        await expect(enabled).toBeChecked();
        await page.getByTestId('assistant-save').click();
        await expect(page.getByText('Save the provider settings and run a successful connection test before enabling the assistant.')).toBeVisible();
        await enabled.press('Space');
        await expect(enabled).not.toBeChecked();
        for (const name of roleControls) await page.getByRole('switch', { name }).click();
        for (const [name, , value] of limits) await page.getByRole('spinbutton', { name, exact: true }).fill(value);
    } else {
        await endpoint.fill('https://inference.browser.test/v1');
    }

    await model.fill('browser-test-model');
    await page.getByLabel('API key').fill('generated-browser-test-key');
    await page.getByTestId('assistant-save').click();
    await expect(page.getByText('Assistant settings saved')).toBeVisible();
    await expect(page.getByLabel('API key')).toHaveValue('');
    await expect(model).toHaveValue('browser-test-model');
    if (exerciseControls) {
        await page.reload();
        await expect(endpoint).toHaveValue('https://alternate.browser.test:52443/v1');
        await expect(privateAddress).toHaveValue('10.12.0.4');
        await privateAddress.clear();
        for (const name of roleControls) {
            const control = page.getByRole('switch', { name });
            await expect(control).toBeChecked();
            await control.click();
        }
        for (const [name, initial, value] of limits) {
            const control = page.getByRole('spinbutton', { name, exact: true });
            await expect(control).toHaveValue(value);
            await control.fill(initial);
        }
    }
    await endpoint.clear();
    await model.clear();
    await page.getByTestId('assistant-save').click();
    await expect(model).toHaveValue('');
});

test('domain users cannot access assistant settings', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'light-desktop', 'Authorization is independent of viewport and theme.');
    await signIn(page, 'app', 'user@browser.test', userPassword);
    const response = await page.goto('/admin/assistant-settings');
    expect(response?.status()).toBe(403);
});
