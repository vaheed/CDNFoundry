import { expect, test } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn } from './helpers';

// The administrator sidebar: the daily screens (Assistant joins them when it is enabled) at the top level, everything else behind four collapsible groups.
test.describe('administrator navigation', () => {
    test.beforeEach(async ({ page, isMobile }) => {
        test.skip(isMobile === true || page.viewportSize()!.width < 1024, 'the sidebar is a drawer on narrow screens');
        await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    });

    test('a top-level page shows the daily screens and four collapsed groups', async ({ page }) => {
        await page.goto('/admin');
        await settle(page);
        const nav = page.locator('.fi-sidebar-nav');
        for (const name of ['Overview', 'Domains', 'Operations']) {
            await expect(nav.getByRole('link', { name, exact: true })).toBeVisible();
        }
        for (const label of ['Monitoring', 'Infrastructure', 'Security and access', 'Settings']) {
            await expect(nav.getByRole('button', { name: label })).toHaveAttribute('aria-expanded', 'false');
        }
        await expect(nav.getByRole('link', { name: 'Request logs' })).toBeHidden();
        await expect(page.getByTestId('sidebar-docs-link')).toBeVisible();
        await expectAccessible(page);
    });

    test('opening a page inside a group expands that group only', async ({ page }) => {
        await page.goto('/admin/logs');
        await settle(page);
        const nav = page.locator('.fi-sidebar-nav');
        await expect(nav.getByRole('button', { name: 'Monitoring' })).toHaveAttribute('aria-expanded', 'true');
        await expect(nav.getByRole('link', { name: 'Traffic analytics' })).toBeVisible();
        await expect(nav.getByRole('link', { name: 'Request logs' })).toBeVisible();
        await expect(nav.getByRole('button', { name: 'Infrastructure' })).toHaveAttribute('aria-expanded', 'false');
        await expect(nav.getByRole('link', { name: 'Edges' })).toBeHidden();
    });

    test('a group opens from the keyboard and leads to its pages', async ({ page }) => {
        await page.goto('/admin');
        await settle(page);
        const group = page.locator('.fi-sidebar-nav').getByRole('button', { name: 'Infrastructure' });
        await group.focus();
        await page.keyboard.press('Enter');
        await expect(group).toHaveAttribute('aria-expanded', 'true');
        await page.locator('.fi-sidebar-nav').getByRole('link', { name: 'Edges' }).click();
        await expect(page).toHaveURL(/\/admin\/edges/);
    });
});
