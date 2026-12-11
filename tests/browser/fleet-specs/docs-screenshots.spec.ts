import { mkdirSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import { documentationCaptureDirectory as output } from '../specs/documentation-artifacts';

// Captures the Fleet web screenshots the documentation shows, from the disposable fixture vault, in both themes.
// Only an explicit documentation publication run writes to the documentation tree.

const scenes = [['overview', '/'], ['nodes', '/nodes'], ['backups', '/backups']] as const;

for (const [name, path] of scenes) {
    test(`documentation screenshot fleet ${name}`, async ({ page }, info) => {
        test.skip(!info.project.name.endsWith('-desktop'), 'documentation screenshots use the desktop width');
        const scheme = info.project.name.startsWith('dark') ? 'dark' : 'light';
        await page.goto(path);
        await page.waitForLoadState('networkidle');
        if (name === 'backups') {
            await page.getByRole('button', { name: 'Refresh backups' }).click();
            await expect(page.getByText('Finished', { exact: true })).toBeVisible({ timeout: 30_000 });
            await page.goto('/backups');
            await expect(page.getByRole('region', { name: 'Recent backups' })).toContainText('Succeeded');
        }
        mkdirSync(`${output}/${scheme}`, { recursive: true });
        await page.screenshot({ path: `${output}/${scheme}/fleet-${name}.png` });
    });
}

// Runs last: it starts an action that holds the fixture's write lock until the server stops.
test('documentation screenshot fleet rolling upgrade', async ({ page }, info) => {
    test.skip(!info.project.name.endsWith('-desktop'), 'documentation screenshots use the desktop width');
    const scheme = info.project.name.startsWith('dark') ? 'dark' : 'light';
    await page.goto('/fixture/rolling-upgrade');
    await page.getByRole('link', { name: 'Open the rolling upgrade' }).click();
    await expect(page.getByTestId('job-state')).toContainText('Running');
    await expect(page.locator('[data-step][data-state="running"]')).toHaveCount(1);
    await page.waitForLoadState('load');
    mkdirSync(`${output}/${scheme}`, { recursive: true });
    await page.screenshot({ path: `${output}/${scheme}/fleet-rolling-upgrade.png` });
});
