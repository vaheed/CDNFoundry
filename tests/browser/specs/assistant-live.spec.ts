import { expect, test, type Page } from '@playwright/test';
import { adminPassword, expectAccessible, signIn, userPassword } from './helpers';

test.skip(process.env.CDNF_BROWSER_ASSISTANT_LIVE !== 'true', 'Requires an isolated browser stack with an inference provider and a running assistant worker.');

async function answer(page: Page, topic: string, question: string | null, expected: RegExp): Promise<string> {
    await page.getByRole('combobox', { name: 'Topic' }).selectOption(topic);
    const input = page.getByRole('textbox', { name: 'Question' });
    let submitted: string;
    if (question === null) {
        // The first suggestion is the topic's example question, and choosing it sends it.
        const suggestion = page.getByTestId('assistant-suggestion').first();
        submitted = (await suggestion.innerText()).trim();
        await suggestion.click();
    } else {
        await input.fill(question);
        submitted = await input.inputValue();
        await page.getByRole('button', { name: 'Send question' }).click();
    }
    const turn = page.getByRole('region', { name: 'Conversation transcript' }).locator(':scope > ol > li').last();
    await expect(turn).toContainText(submitted);
    const reply = turn.locator('[wire\\:stream]');
    await expect(reply).toContainText(expected, { timeout: 45_000 });
    return reply.innerText();
}

test('administrator receives different replies for status, priority, diagnosis and documentation', async ({ page }) => {
    test.setTimeout(150_000);
    await signIn(page, 'admin', 'admin@browser.test', adminPassword);
    await page.goto('/admin/assistant');

    await test.step('Cancel the seeded reply before starting a new conversation', async () => {
        await page.getByTestId('assistant-history-button').click();
        await page.getByRole('menuitem', { name: /General · / }).click();
        await page.getByRole('button', { name: 'Cancel reply' }).click();
        await expect(page.getByText('Reply cancelled')).toBeVisible();
        await page.getByRole('button', { name: 'New conversation' }).click();
    });
    await test.step('Platform health summarizes two known incidents', async () => {
        const status = await answer(page, 'platform', null, /DNS/i);
        expect(status).toMatch(/edge/i);
    });
    await test.step('Priority recommends checking DNS first', async () => {
        const priority = await answer(page, 'platform', 'Which service should I investigate first?', /DNS/i);
        expect(priority).toMatch(/first|start|check/i);
        expect(priority).not.toMatch(/edge.*degraded/i);
    });
    await test.step('TLS diagnosis reports the healthy certificate category', async () => {
        const focused = await answer(page, 'platform', 'Why is TLS failing?', /TLS|certificate/i);
        expect(focused).toMatch(/operational|healthy|no .*issue|no .*failure/i);
        expect(focused).not.toMatch(/DNS.*outage/i);
    });
    await test.step('Documentation answers a managed certificate question', async () => {
        await answer(page, 'documentation', 'How do managed certificates use DNS-01?', /DNS-01/i);
    });
    await test.step('Naming a domain switches from platform data to that domain', async () => {
        await answer(page, 'platform', 'Check origin health for alpha-browser.example.', /origin/i);
        await expect(page.getByRole('heading', { name: 'alpha-browser.example' })).toBeVisible();
        await expect(page.getByRole('combobox', { name: 'Topic' })).toHaveValue('domain');
    });
    await expectAccessible(page);
});

test('domain user receives scoped replies for domain health and traffic', async ({ page }) => {
    test.setTimeout(100_000);
    await signIn(page, 'app', 'user@browser.test', userPassword);
    await page.goto('/app/assistant');
    await page.getByRole('menuitem', { name: /alpha-browser.example/ }).click();
    await page.getByRole('button', { name: 'Cancel reply' }).click();
    await expect(page.getByText('Reply cancelled')).toBeVisible();
    await page.getByRole('button', { name: 'Change domain' }).click();
    const picker = page.getByRole('combobox', { name: 'Domain', exact: true });
    await expect(picker.getByRole('option', { name: 'private-browser.example' })).toHaveCount(0);
    await picker.selectOption({ label: 'alpha-browser.example' });
    await expect(page.getByRole('heading', { name: 'alpha-browser.example' })).toBeVisible();
    await expect(page.getByRole('option', { name: 'Platform health' })).toHaveCount(0);

    await test.step('Certificate expiry returns the exact full days and UTC timestamp', async () => {
        const expiry = await answer(page, 'domain', 'How many days reamin on the TLS cert?', /23 full days remaining/);
        expect(expiry).toMatch(/^23 full days remaining\. Expires at \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC\.$/);
    });
    await test.step('Domain health responds to the selected origin', async () => {
        await answer(page, 'domain', null, /origin/i);
    });
    await test.step('Domain traffic reports the observed 502 responses', async () => {
        const traffic = await answer(page, 'traffic', null, /502/);
        expect(traffic).toMatch(/12|twelve/i);
    });
    await test.step('Naming an unassigned domain returns scoped guidance', async () => {
        await page.getByRole('textbox', { name: 'Question' }).fill('What is the health of private-browser.example?');
        await page.getByRole('button', { name: 'Send question' }).click();
        await expect(page.getByText('Choose one domain you can access, then ask again.')).toBeVisible();
        await expect(page.getByRole('heading', { name: 'alpha-browser.example' })).toBeVisible();
    });
    await expectAccessible(page);
});
