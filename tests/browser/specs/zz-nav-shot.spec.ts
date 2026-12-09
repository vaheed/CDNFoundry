import { test } from '@playwright/test';
import { adminPassword, settle, signIn } from './helpers';

test('sidebar shots', async ({ page }, info) => {
    test.skip(page.viewportSize()!.width < 1024);
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin');
    await settle(page);
    await page.locator('.fi-sidebar').screenshot({ path: `/tmp/claude-0/s/985873225839/scratchpad/top-${info.project.name}.png` });
    await page.goto('/admin/logs');
    await settle(page);
    await page.locator('.fi-sidebar').screenshot({ path: `/tmp/claude-0/s/985873225839/scratchpad/inside-${info.project.name}.png` });
});
