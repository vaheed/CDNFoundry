import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, test, type Page } from '@playwright/test';
import { adminPassword, expectAccessible, settle, signIn, userPassword } from './helpers';
import { documentationCaptureDirectory as output } from './documentation-artifacts';

// Captures the screenshots of the Admin and Domain User handbooks from the disposable seeded browser stack, in both
// themes, at one desktop size. Every capture is of a real screen after a real action in that stack; nothing is drawn.
// Each scene also writes what the screen offers (menu, headings, tabs, buttons, columns, field labels) to
// tests/browser/review/documentation/inventory, which the handbook pages are checked against. Publishing captures into
// the documentation requires CDNF_BROWSER_UPDATE_DOCS=1.

type Panel = 'admin' | 'app';
type Scene = {
    name: string;
    panel: Panel;
    // A path, or a function that finds the page from the seeded data.
    path: string | ((page: Page) => Promise<string>);
    // What to do once the page has loaded, before the capture.
    act?: (page: Page) => Promise<void>;
    // Capture only this element, instead of the window.
    clip?: (page: Page) => ReturnType<Page['locator']>;
};

const inventoryDirectory = join(output.replace(/docs\/public\/screenshots$/, 'tests/browser/review/documentation'), 'inventory');

async function firstLink(page: Page, list: string, pattern: RegExp): Promise<string> {
    await page.goto(list);
    await settle(page);
    const href = await page.locator('table tbody tr a').evaluateAll(
        (links, source) => links.map((link) => link.getAttribute('href') ?? '').find((href) => new RegExp(source).test(href)) ?? '',
        pattern.source,
    );
    expect(href, `a row link on ${list}`).not.toBe('');
    return new URL(href, page.url()).pathname;
}

const domainPage = (page: Page) => firstLink(page, '/app/domains', /\/app\/domains\/\d+$/);
const adminDomainPage = (page: Page) => firstLink(page, '/admin/domains', /\/admin\/domains\/\d+$/);

async function openTab(page: Page, name: string): Promise<void> {
    const tab = page.getByRole('tab', { name: new RegExp(`^${name}`) });
    await tab.click();
    await settle(page);
    await expect(tab).toHaveAttribute('aria-selected', 'true');
}

async function openAction(page: Page, name: string | RegExp): Promise<void> {
    await page.getByRole('button', { name }).first().click();
    await expect(page.locator('.fi-modal-window:visible').first()).toBeVisible();
    await page.waitForTimeout(500);
}

// The domain overview's sections carry their own small buttons (Purge, Mode) that open the same actions.
async function openOverviewAction(page: Page, action: string): Promise<void> {
    await page.getByTestId(`overview-action-${action}`).first().click();
    await expect(page.locator('.fi-modal-window:visible').first()).toBeVisible();
    await page.waitForTimeout(500);
}

const demoDomain = 'handbook-demo.example';

const scenes: Scene[] = [
    // Domain User handbook.
    { name: 'app-home', panel: 'app', path: '/app' },
    { name: 'app-domains', panel: 'app', path: '/app/domains' },
    {
        name: 'app-add-domain', panel: 'app', path: '/app/domains',
        act: async (page) => {
            await openAction(page, 'Add domain');
            await page.getByRole('textbox', { name: 'Domain' }).fill(demoDomain);
        },
    },
    {
        // The pending domain the previous scene's flow creates: the light run adds it, the dark run reuses it.
        name: 'app-domain-pending', panel: 'app',
        path: async (page) => {
            await page.goto('/app/domains');
            await settle(page);
            // The seed holds more domains than one page shows, so look the demo domain up with the table search.
            await page.locator('.fi-ta-search-field input').fill(demoDomain);
            await page.waitForTimeout(1500);
            await settle(page);
            const existing = page.locator('table tbody tr a', { hasText: demoDomain });
            if (await existing.count() === 0) {
                await openAction(page, 'Add domain');
                await page.getByRole('textbox', { name: 'Domain' }).fill(demoDomain);
                await page.locator('.fi-modal-window:visible').getByRole('button', { name: 'Add domain' }).click();
                await page.waitForURL(/\/app\/domains\/\d+/);
                await settle(page);
                return new URL(page.url()).pathname;
            }
            return new URL((await existing.first().getAttribute('href'))!, page.url()).pathname;
        },
    },
    { name: 'app-domain-overview', panel: 'app', path: domainPage },
    {
        name: 'app-domain-more-actions', panel: 'app', path: domainPage,
        act: async (page) => {
            await page.getByRole('button', { name: 'More actions' }).click();
            await expect(page.getByRole('menuitem').first()).toBeVisible();
        },
    },
    { name: 'app-latest-change', panel: 'app', path: domainPage, clip: (page) => page.getByTestId('overview-section-latest-change') },
    { name: 'app-dns-records', panel: 'app', path: domainPage, act: (page) => openTab(page, 'DNS records') },
    {
        name: 'app-dns-record-form', panel: 'app', path: domainPage,
        act: async (page) => {
            await openTab(page, 'DNS records');
            await openAction(page, /^(Add record|New DNS record|Create)/);
        },
    },
    { name: 'app-firewall-rules', panel: 'app', path: domainPage, act: (page) => openTab(page, 'Firewall') },
    {
        name: 'app-request-rules', panel: 'app', path: domainPage,
        act: async (page) => {
            await openTab(page, 'Rules');
            await expect(page.getByRole('button', { name: /^Redirects/ })).toHaveAttribute('aria-pressed', 'true');
        },
    },
    { name: 'app-security-events', panel: 'app', path: domainPage, act: (page) => openTab(page, 'Security events') },
    { name: 'app-history', panel: 'app', path: domainPage, act: (page) => openTab(page, 'History') },
    { name: 'app-cache-purge', panel: 'app', path: domainPage, act: (page) => openOverviewAction(page, 'purge-cache') },
    { name: 'app-tls-mode', panel: 'app', path: domainPage, act: (page) => openOverviewAction(page, 'tls-mode') },
    { name: 'app-under-attack', panel: 'app', path: domainPage, act: (page) => openAction(page, 'Under attack mode') },
    { name: 'app-analytics', panel: 'app', path: '/app/analytics' },
    { name: 'app-request-logs', panel: 'app', path: '/app/logs' },
    { name: 'app-api-tokens', panel: 'app', path: '/app/tokens' },
    { name: 'app-notifications', panel: 'app', path: '/app/notifications' },
    { name: 'app-assistant', panel: 'app', path: '/app/assistant' },
    { name: 'app-profile', panel: 'app', path: '/app/profile' },
    {
        name: 'app-user-menu', panel: 'app', path: '/app/domains',
        act: async (page) => {
            await page.locator('.fi-user-menu button, .fi-user-menu-trigger').first().click();
            await page.waitForTimeout(500);
        },
    },

    // Admin handbook.
    { name: 'admin-overview', panel: 'admin', path: '/admin' },
    {
        // The four menu groups start collapsed; this capture opens them all to show every entry.
        name: 'admin-menu', panel: 'admin', path: '/admin',
        act: async (page) => {
            for (const group of ['Monitoring', 'Infrastructure', 'Security and access', 'Settings']) {
                const button = page.locator('.fi-sidebar-group-btn, .fi-sidebar-group-button').filter({ hasText: group }).first();
                if (await button.getAttribute('aria-expanded') === 'false') {
                    await button.click();
                }
            }
            await page.waitForTimeout(500);
        },
        clip: (page) => page.locator('.fi-sidebar').first(),
    },
    { name: 'admin-domains', panel: 'admin', path: '/admin/domains' },
    {
        name: 'admin-domain-more-actions', panel: 'admin', path: adminDomainPage,
        act: async (page) => {
            await page.getByRole('button', { name: 'More actions' }).click();
            await expect(page.getByRole('menuitem').first()).toBeVisible();
        },
    },
    { name: 'admin-domain-users', panel: 'admin', path: adminDomainPage, act: (page) => openTab(page, 'Users') },
    { name: 'admin-operations', panel: 'admin', path: '/admin/operations' },
    { name: 'admin-assistant', panel: 'admin', path: '/admin/assistant' },
    { name: 'admin-telemetry', panel: 'admin', path: '/admin/telemetry' },
    { name: 'admin-request-logs', panel: 'admin', path: '/admin/logs' },
    { name: 'admin-edges', panel: 'admin', path: '/admin/edges' },
    { name: 'admin-edge-view', panel: 'admin', path: (page) => firstLink(page, '/admin/edges', /\/admin\/edges\/[0-9a-f]{8}-[0-9a-f-]+$/) },
    { name: 'admin-edge-pools', panel: 'admin', path: '/admin/edge-pools' },
    { name: 'admin-edge-pool-edit', panel: 'admin', path: (page) => firstLink(page, '/admin/edge-pools', /\/admin\/edge-pools\/\d+\/edit$/) },
    { name: 'admin-dns-clusters', panel: 'admin', path: '/admin/dns-clusters' },
    { name: 'admin-dns-cluster-edit', panel: 'admin', path: (page) => firstLink(page, '/admin/dns-clusters', /\/admin\/dns-clusters\/\d+\/edit$/) },
    { name: 'admin-system-dns-identity', panel: 'admin', path: '/admin/system-dns-identity' },
    { name: 'admin-users', panel: 'admin', path: '/admin/users' },
    { name: 'admin-user-create', panel: 'admin', path: '/admin/users/create' },
    { name: 'admin-platform-rulesets', panel: 'admin', path: '/admin/platform-rulesets' },
    { name: 'admin-security-updates', panel: 'admin', path: '/admin/security-updates' },
    { name: 'admin-api-tokens', panel: 'admin', path: '/admin/tokens' },
    { name: 'admin-audit-logs', panel: 'admin', path: '/admin/audit-logs' },
    { name: 'admin-platform-settings', panel: 'admin', path: '/admin/platform-settings' },
    { name: 'admin-assistant-settings', panel: 'admin', path: '/admin/assistant-settings' },
    { name: 'admin-notifications', panel: 'admin', path: '/admin/notifications' },
];

/** What the screen offers, for checking the handbook against the real interface. */
async function inventory(page: Page): Promise<Record<string, unknown>> {
    return page.evaluate(() => {
        const visible = (element: Element) => (element as HTMLElement).offsetParent !== null || element.closest('[role=menu]') !== null;
        const texts = (selector: string) => [...new Set([...document.querySelectorAll(selector)].filter(visible).map((element) => (element.textContent ?? '').replace(/\s+/g, ' ').trim()).filter(Boolean))];
        return {
            url: location.pathname + location.search,
            navigation: texts('.fi-sidebar-nav .fi-sidebar-item-label, .fi-sidebar-nav .fi-sidebar-group-label'),
            title: texts('h1'),
            sections: texts('.fi-section-header-heading, h2, h3'),
            tabs: texts('[role=tab]'),
            buttons: texts('button, a.fi-btn, [role=menuitem]').filter((text) => text.length < 60),
            columns: texts('table thead th'),
            fields: texts('label, .fi-fo-field-label-content, dt, .fi-in-entry-label'),
            notices: texts('.fi-empty-state-heading, .fi-empty-state-description, [role=alert], [role=status]'),
        };
    });
}

for (const scene of scenes) {
    test(`handbook screenshot ${scene.name}`, async ({ page }, info) => {
        test.skip(!info.project.name.endsWith('-desktop'), 'handbook screenshots use the desktop width');
        test.setTimeout(120_000);
        // The assistant screens exist only with the assistant fixture: run the captures with CDNF_BROWSER_ASSISTANT=true.
        test.skip(['app-assistant', 'admin-assistant'].includes(scene.name) && process.env.CDNF_BROWSER_ASSISTANT !== 'true', 'needs CDNF_BROWSER_ASSISTANT=true');
        const scheme = info.project.name.startsWith('dark') ? 'dark' : 'light';
        if (scene.panel === 'admin') {
            await signIn(page, 'admin', 'admin@browser.test', adminPassword);
        } else {
            await signIn(page, 'app', 'user@browser.test', userPassword);
        }
        const path = typeof scene.path === 'string' ? scene.path : await scene.path(page);
        const response = await page.goto(path);
        // A refused or missing page must fail the capture, never become a handbook image.
        expect(response?.status(), `${path} answers`).toBeLessThan(400);
        await settle(page);
        if (scene.act) {
            await scene.act(page);
        }
        if (scheme === 'light') {
            await expectAccessible(page);
            mkdirSync(inventoryDirectory, { recursive: true });
            writeFileSync(join(inventoryDirectory, `${scene.name}.json`), JSON.stringify(await inventory(page), null, 2) + '\n');
        }
        mkdirSync(`${output}/${scheme}`, { recursive: true });
        const file = `${output}/${scheme}/${scene.name}.png`;
        if (scene.clip) {
            await scene.clip(page).screenshot({ path: file });
        } else {
            await page.screenshot({ path: file });
        }
    });
}
