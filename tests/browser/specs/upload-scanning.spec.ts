import { expect, test, type Page } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn } from './helpers';

// The upload scanning sheet on the domain page: paths and limits appear only when the mode is on, and a save is shown on the row.

async function openSheet(page: Page) {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/domains/1');
    await settle(page);
    await page.getByTestId('overview-action-safe-upload').click();
    const modal = page.locator('.fi-modal-window:visible');
    await expect(modal.getByRole('heading', { name: 'Scan uploaded files' })).toBeVisible();
    return modal;
}

test('an off domain shows only the mode, and turning it on asks for a path', async ({ page }) => {
    const modal = await openSheet(page);
    await expect(modal.getByText('Upload paths')).toBeHidden();
    await modal.getByRole('combobox', { name: /^Mode/ }).selectOption('observe');
    await expect(modal.getByPlaceholder('/api/files')).toBeVisible();
    await expect(modal.getByText('Largest upload (MiB)')).toBeHidden();
    await modal.getByText('Limits and file types').click();
    await expect(modal.getByText('Largest upload (MiB)')).toBeVisible();
    await expectAccessible(page);
    // The seeded database is shared by every project, so an earlier run may have left a path behind.
    await modal.getByPlaceholder('/api/files').fill('');
    await modal.getByText('Scan uploaded files').click();
    await expect(modal).toHaveScreenshot('upload-scanning-form.png');
});

test('a blocking path is saved and shown on the overview', async ({ page }) => {
    const modal = await openSheet(page);
    await modal.getByRole('combobox', { name: /^Mode/ }).selectOption('block');
    await modal.getByPlaceholder('/api/files').fill('/api/files');
    await modal.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText('Upload scanning change queued')).toBeVisible();
    await expect(page.getByText('Block on 1 path')).toBeVisible();
    // Turning it off keeps the path for the next time.
    await page.getByTestId('overview-action-safe-upload').click();
    const sheet = page.locator('.fi-modal-window:visible');
    await sheet.getByRole('combobox', { name: /^Mode/ }).selectOption('off');
    await sheet.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText('Block on 1 path')).toBeHidden();
    await page.getByTestId('overview-action-safe-upload').click();
    const again = page.locator('.fi-modal-window:visible');
    await again.getByRole('combobox', { name: /^Mode/ }).selectOption('observe');
    await expect(again.getByPlaceholder('/api/files')).toHaveValue('/api/files');
});

test('an edge that offers upload scanning shows its scanner health', async ({ page }) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    for (const [edge, state, version] of [['edge-singapore-a', 'Ready', '1.4.7'], ['edge-singapore-b', 'Unavailable', 'Not reported']]) {
        await page.goto('/admin/edges');
        await page.getByRole('row').filter({ hasText: edge }).getByRole('link').first().click();
        await settle(page);
        const entry = (label: string) => page.locator('.fi-in-entry').filter({ has: page.getByText(label, { exact: true }) });
        await expect(entry('Upload scanner')).toContainText(state);
        await expect(entry('Scanner version')).toContainText(version);
        await expect(entry('Virus signatures')).toContainText(state === 'Ready' ? '1 day ago' : 'Not reported');
        await expectAccessible(page);
    }
});
