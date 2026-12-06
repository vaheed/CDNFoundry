import { expect, test } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';

test.describe('administrator overview', () => {
    test('shows status, KPI strip, and recent operations', async ({ page }) => {
        await signIn(page, 'admin', 'admin@browser.test', adminPassword);
        await page.goto('/admin');
        await settle(page);
        await expect(page.getByTestId('overview-status')).toBeVisible();
        await expect(page.getByTestId('overview-live')).toHaveText('Polling active');
        await expect(page.getByText('Healthy PoPs')).toBeVisible({ timeout: 20_000 });
        await expect(page.getByText('DNS success', { exact: true })).toBeVisible();
        await expect(page.getByTestId('overview-recent')).toBeVisible({ timeout: 20_000 });
        await expect(page.getByTestId('sidebar-version')).toHaveText(/^v\d+\.\d+\.\d+/);
        await expectAccessible(page);
        // Other specs change this list. Fix the masked region's height so its row wrapping cannot shift the panels below it.
        await page.addStyleTag({ content: '[data-testid="overview-recent"] { height: 400px !important; min-height: 0 !important; max-height: 400px !important; overflow: hidden !important; }' });
        await expect(page).toHaveScreenshot('overview.png', {
            fullPage: true,
            mask: [page.getByTestId('overview-recent')],
        });
    });

    test('opens global search with the keyboard', async ({ page, isMobile }) => {
        test.skip(isMobile === true || page.viewportSize()!.width < 600, 'keyboard shortcut is a desktop affordance');
        await signIn(page, 'admin', 'admin@browser.test', adminPassword);
        await page.goto('/admin');
        await page.keyboard.press('Control+k');
        await expect(page.getByRole('searchbox').first()).toBeFocused();
    });
});

test.describe('domains', () => {
    test('administrator lists domains and opens a domain with tabs', async ({ page }) => {
        await signIn(page, 'admin', 'admin@browser.test', adminPassword);
        await page.goto('/admin/domains');
        await settle(page);
        await expect(page.getByTestId('domain-create-button')).toBeVisible();
        await expect(page.getByText('alpha-browser.example')).toBeVisible();
        await expectAccessible(page);
        await expect(page).toHaveScreenshot('domains-list.png', { fullPage: true });

        await page.getByText('alpha-browser.example').first().click();
        await settle(page);
        await expect(page.getByRole('tab', { name: 'Overview' })).toBeVisible();
        await expect(page.getByRole('tab', { name: /DNS records/ })).toBeVisible();
        await expect(page.getByTestId('domain-attention')).toBeVisible();
        await expect(page.getByTestId('domain-overview')).toBeVisible();
        await expect(page.getByTestId('overview-section-protection')).toBeVisible();
        await expect(page.getByTestId('domain-quick-actions')).toHaveCount(0);
        await expectAccessible(page);
        await expect(page).toHaveScreenshot('domain-detail.png', { fullPage: true });
    });

    test('delete domain asks for confirmation and can be cancelled', async ({ page }) => {
        await signIn(page, 'admin', 'admin@browser.test', adminPassword);
        await page.goto('/admin/domains');
        await settle(page);
        await page.getByText('alpha-browser.example').first().click();
        await settle(page);
        await page.getByTestId('domain-more-actions').click();
        await page.getByTestId('domain-delete-action').click();
        const dialog = page.getByRole('alertdialog');
        await expect(dialog.getByText('Delete alpha-browser.example?')).toBeVisible();
        await expect(dialog.getByText(/removed after \d+ days/)).toBeVisible();
        await expectAccessible(page);
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(dialog).toBeHidden();
        await expect(page.getByTestId('domain-status')).not.toHaveText(/Deprovisioning/);
    });

    test('domain user sees only assigned domains', async ({ page }) => {
        await signIn(page, 'app', 'user@browser.test', userPassword);
        await page.goto('/app/domains');
        await settle(page);
        await expect(page.getByText('alpha-browser.example')).toBeVisible();
        await expect(page.getByText('private-browser.example')).toHaveCount(0);
        await expectAccessible(page);
        await expect(page).toHaveScreenshot('app-domains-list.png', { fullPage: true });
    });

    test('adding a domain opens in a side sheet', async ({ page }) => {
        await signIn(page, 'app', 'user@browser.test', userPassword);
        await page.goto('/app/domains');
        await settle(page);
        await page.getByTestId('domain-create-button').click();
        await expect(page.getByRole('heading', { name: 'Add domain', level: 2 })).toBeVisible();
        await expect(page.getByRole('textbox', { name: 'Domain' })).toBeFocused();
    });
});

test('a section action opens its form, and each action is shown once', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/domains');
    await page.getByText('alpha-browser.example').first().click();
    await settle(page);
    for (const action of ['purge-cache', 'cache-settings', 'development-mode', 'waf-profile', 'ai-protection', 'proxy-defaults']) {
        await expect(page.getByTestId(`overview-action-${action}`)).toHaveCount(1);
    }
    await page.getByTestId('overview-action-purge-cache').click();
    await expect(page.getByRole('heading', { name: 'Purge cache', level: 2 })).toBeVisible();
});

test.describe('platform settings', () => {
    test('public header switches persist the master control and serving location', async ({ page }) => {
        await signIn(page, 'admin', 'admin@browser.test', adminPassword);
        await page.goto('/admin/platform-settings#settings-public-headers');
        await settle(page);
        const master = page.getByRole('switch', { name: /^Send public response headers/ });
        const location = page.getByRole('switch', { name: /^Show serving PoP location/ });
        const save = page.getByTestId('settings-save-button');
        await expect(master).toHaveAttribute('aria-checked', 'true');
        await expect(location).toHaveAttribute('aria-checked', 'false');
        await master.click();
        await location.click();
        await expect(save).toBeEnabled();
        await save.click();
        await expect(page.getByText('Platform settings saved', { exact: true })).toBeVisible();
        await page.reload();
        await settle(page);
        await expect(master).toHaveAttribute('aria-checked', 'false');
        await expect(location).toHaveAttribute('aria-checked', 'true');
        await expect(save).toBeDisabled();
        await expectAccessible(page);
        await master.click();
        await location.click();
        await save.click();
        await expect(page.getByText('Platform settings saved', { exact: true })).toBeVisible();
        await page.reload();
        await settle(page);
        await expect(master).toHaveAttribute('aria-checked', 'true');
        await expect(location).toHaveAttribute('aria-checked', 'false');
    });

    test('save is disabled until a value changes, and reset restores the default', async ({ page }) => {
        await signIn(page, 'admin', 'admin@browser.test', adminPassword);
        await page.goto('/admin/platform-settings');
        await settle(page);
        await expect(page.getByText('Show serving PoP location', { exact: true })).toBeVisible();
        await expect(page.getByText('Send public response headers', { exact: true })).toBeVisible();
        await expect(page.getByText('Force diagnostic headers off everywhere', { exact: true })).toHaveCount(0);
        await expect(page.getByRole('textbox', { name: /^PoP label/ })).toHaveCount(0);
        const save = page.getByTestId('settings-save-button');
        await expect(save).toBeDisabled();
        await expectAccessible(page);
        await expect(page).toHaveScreenshot('platform-settings.png', { fullPage: true });
        const firstNumber = page.locator('[data-testid^="setting-"] input[inputmode="numeric"]').first();
        const original = await firstNumber.inputValue();
        await firstNumber.fill(String(Number(original) + 1));
        await expect(save).toBeEnabled();
    });
});

test('platform settings categories scroll to their section and search filters settings', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/platform-settings');
    await settle(page);
    await page.getByTestId('settings-category-settings-proxy-defaults').click();
    await expect(page.locator('[data-settings-section="settings-proxy-defaults"]')).toBeInViewport();
    await page.getByTestId('settings-search').fill('audit retention');
    await expect(page.locator('[data-settings-section="settings-operations"]')).toBeVisible();
    await expect(page.locator('[data-settings-section="settings-proxy-defaults"]')).toBeHidden();
    await expect(page.getByTestId('settings-save-button')).toBeDisabled();
});

test('editing a DNS record opens a grouped single-column sheet', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/domains/1');
    await settle(page);
    await page.getByRole('tab', { name: /DNS records/ }).click();
    await settle(page);
    await page.locator('.fi-ta input[type=search]').first().fill('geo-routed');
    await settle(page);
    const row = page.locator('tr', { hasText: 'geo-routed' });
    await row.getByRole('button', { name: /edit/i }).click();
    await expect(page.getByRole('heading', { name: /edit/i, level: 2 })).toBeVisible();
    await expect(page.getByText('Geo-DNS routing')).toBeVisible();
    await settle(page);
    await expectAccessible(page);
    await expect(page).toHaveScreenshot('dns-record-edit.png');
});

test('Geo-DNS preview shows the selected DNS answer for an IP', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/domains/1');
    await page.getByRole('tab', { name: /DNS records/ }).click();
    await page.locator('.fi-ta input[type=search]').first().fill('geo-routed');
    await page.locator('tr', { hasText: 'geo-routed' }).getByRole('button', { name: 'Preview', exact: true }).click();
    const sheet = page.locator('.fi-modal-window:visible');
    await expect(sheet.getByRole('heading', { name: 'Geo-DNS preview', exact: true })).toBeVisible();
    await sheet.getByLabel('IP address').fill('2001:db8::1');
    await sheet.getByRole('button', { name: 'Preview route' }).click();
    await expect(page.getByText('203.0.113.10. Runtime uses trusted ECS', { exact: false })).toBeVisible();
    await expectAccessible(page);
});
