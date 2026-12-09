import { expect, test } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';

test.skip(process.env.CDNF_BROWSER_ASSISTANT !== 'true', 'Uses the isolated assistant qualification fixture.');

test('domain assistant opens scoped history and displays the queued and validated reply states', async ({ page }, testInfo) => {
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/assistant');
    await settle(page);
    await expect(page.getByRole('heading', { name: 'Assistant', exact: true })).toBeVisible();
    await expect(page.getByRole('option', { name: 'Platform health' })).toHaveCount(0);
    await page.getByTestId('assistant-history-button').click();
    await page.getByRole('menuitem', { name: /alpha-browser.example/ }).click();
    await expect(page.locator('strong').filter({ hasText: 'The selected domain is active.' })).toBeVisible();
    if (testInfo.project.name === 'light-desktop') {
        const ids = await page.getByText('The selected domain is active.').evaluate(answer => {
            const component = answer.closest('[wire\\:id]')?.getAttribute('wire:id');
            const turn = answer.closest('li')?.getAttribute('wire:key')?.replace(/^turn-/, '');
            return { component, turn };
        });
        expect(ids.component).toBeTruthy();
        expect(ids.turn).toBeTruthy();
        const response = page.waitForResponse(candidate => {
            const payload = candidate.request().postData() ?? '';
            return payload.includes('"method":"streamReply"') && payload.includes(ids.turn!);
        });
        await page.evaluate(({ component, turn }) => {
            const runtime = (window as unknown as { Livewire: { find(id: string): { $call(method: string, value: string): Promise<unknown> } } }).Livewire;
            return runtime.find(component!).$call('streamReply', turn!);
        }, ids);
        expect(await (await response).text()).toContain('"stream":true');
        await expect(page.getByText('The selected domain is active.')).toBeVisible();
    }
    await expect(page.getByText('Reply queued')).toBeVisible();
    await expect(page.getByRole('combobox', { name: 'Topic' })).toHaveValue('domain');
    // The status of the selected domain is on screen before the user asks anything.
    await expect(page.getByTestId('assistant-context')).toContainText('Domain status');
    await expect(page.getByTestId('assistant-context-fact').filter({ hasText: 'Certificate' })).toBeVisible();
    // A reply is queued in this conversation, so the suggested questions stay hidden until it finishes.
    await expect(page.getByTestId('assistant-suggestion')).toHaveCount(0);
    await expectAccessible(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize()!.width);
    await expect(page).toHaveScreenshot('assistant-history.png', { fullPage: true });

    await page.getByRole('button', { name: 'New conversation' }).click();
    // Typing before the reset is applied sends the text with it, and the server clears the field.
    await expect(page.getByRole('button', { name: 'Delete conversation' })).toHaveCount(0);
    await page.getByRole('textbox', { name: 'Question' }).fill('Why are we seeing 502 errors?');
    await page.getByRole('button', { name: 'Send question' }).click();
    await expect(page.getByText('Choose Domain traffic for this question.')).toBeVisible();
    await expect(page.getByRole('combobox', { name: 'Topic' })).toHaveValue('domain');
    await expect(page.getByRole('button', { name: 'Delete conversation' })).toHaveCount(0);
    await page.getByRole('textbox', { name: 'Question' }).fill('Write a Python calculator for DNS.');
    await page.getByRole('button', { name: 'Send question' }).click();
    await expect(page.getByText('Try a question about this topic, such as “Is my origin healthy?”')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Delete conversation' })).toHaveCount(0);
});

test('administrator assistant offers platform health', async ({ page }, testInfo) => {
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    if (testInfo.project.name === 'light-desktop') {
        const assistant = page.getByRole('link', { name: 'Assistant', exact: true });
        await expect(assistant).toHaveAttribute('href', /\/admin\/assistant$/);
        await assistant.click();
    } else {
        await page.goto('/admin/assistant');
    }
    await settle(page);
    await page.getByRole('combobox', { name: 'Topic' }).selectOption('platform');
    await expect(page.getByRole('combobox', { name: 'Topic' })).toHaveValue('platform');
    await expect(page.getByTestId('assistant-suggestion').first()).toHaveText('Which services are degraded?');
    await expect(page.getByRole('textbox', { name: 'Question' })).toHaveAttribute('placeholder', 'Which services are degraded?');
    await expect(page.getByTestId('assistant-context')).toContainText('Platform health');
    await expectAccessible(page);
    await page.goto('/admin/assistant-settings');
    await settle(page);
    await expect(page.getByRole('heading', { name: 'Usage today (UTC)' })).toBeVisible();
    await expect(page.getByText('Last completed reply duration')).toBeVisible();
    await expect(page.getByText('3,000 ms', { exact: true })).toBeVisible();
    await expectAccessible(page);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize()!.width);
    await expect(page).toHaveScreenshot('assistant-usage.png', { fullPage: true });
});

test('administrator can cancel a queued reply and delete its history', async ({ page }, testInfo) => {
    test.skip(testInfo.project.name !== 'light-desktop', 'The destructive flow uses one administrator conversation per isolated run.');
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/assistant');
    await page.getByTestId('assistant-history-button').click();
    await page.getByRole('menuitem', { name: /General · / }).click();
    await page.getByRole('button', { name: 'Cancel reply' }).click();
    await expect(page.getByText('Reply cancelled')).toBeVisible();
    await page.getByRole('button', { name: 'Edit and retry' }).click();
    await expect(page.getByRole('textbox', { name: 'Question' })).toHaveValue('Which services are unavailable?');
    await expect(page.getByRole('textbox', { name: 'Question' })).toBeFocused();
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'Delete conversation' }).click();
    await expect(page.getByRole('menuitem', { name: /General · / })).toHaveCount(0);
});
