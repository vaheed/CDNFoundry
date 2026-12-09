import { expect, test } from '@playwright/test';
import { expectAccessible, settle, signIn, userPassword } from './helpers';

// Explain caching: a prediction for one URL from the saved cache settings and rules.

async function openExplain(page: import('@playwright/test').Page) {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/domains');
    await settle(page);
    await page.getByText('alpha-browser.example', { exact: true }).first().click();
    await settle(page);
    await page.getByTestId('overview-action-explain-cache').click();
    const sheet = page.locator('.fi-modal-window:visible');
    await expect(sheet.getByRole('heading', { name: 'Explain caching' })).toBeVisible();
    return sheet;
}

test('a domain user sees why a response would be stored or not', async ({ page }) => {
    const sheet = await openExplain(page);
    await sheet.getByLabel('URL').fill('https://alpha-browser.example/assets/app.css?v=3');
    await sheet.getByText('Origin response').click();
    await sheet.getByLabel('Status').fill('200');
    await sheet.getByLabel('Cache-Control').fill('private, max-age=60');
    await sheet.getByRole('button', { name: 'Explain' }).click();
    const result = page.getByTestId('cache-explanation');
    await expect(result).toBeVisible();
    await expect(result).toContainText('Would not be stored');
    await expect(result).toContainText('Cache-Control: private');
    await expect(result).toContainText('/assets/app.css?v=3');
    await expect(page.getByTestId('cache-explanation-steps').locator('li').first()).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0);
    await expectAccessible(page);
    await result.scrollIntoViewIfNeeded();
    await page.locator('.fi-modal-content:visible').first().evaluate((element) => element.scrollTo(0, 0));
    await expect(result).toHaveScreenshot('cache-explanation-private.png');
});

test('a URL of another domain is refused in the form', async ({ page }) => {
    const sheet = await openExplain(page);
    await sheet.getByLabel('URL').fill('https://elsewhere.example.net/');
    await sheet.getByRole('button', { name: 'Explain' }).click();
    await expect(page.locator('.fi-no-notification').first()).toContainText('belong to this domain');
    await expect(page.getByTestId('cache-explanation')).toHaveCount(0);
});
