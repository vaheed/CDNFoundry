import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from '@playwright/test';
import { documentationCaptureDirectory as output, documentationPublicDirectory } from './documentation-artifacts';

// Renders the documentation's social card and records the release its screenshots were taken for.
// Publishing into the documentation requires CDNF_BROWSER_UPDATE_DOCS=1.

// The panel screenshots of the handbooks are taken by docs-handbook.spec.ts.

// The social card search engines and link previews show: the SVG card rendered at 1200 by 630, since they do not read SVG.
test('documentation social card', async ({ page }, info) => {
    test.skip(info.project.name !== 'light-desktop', 'the card is rendered once');
    await page.setViewportSize({ width: 1200, height: 630 });
    await page.setContent(readFileSync(resolve(documentationPublicDirectory, 'social-card.svg'), 'utf8'));
    mkdirSync(output, { recursive: true });
    await page.screenshot({ path: `${output}/social-card.png`, clip: { x: 0, y: 0, width: 1200, height: 630 } });
});

// The release these screenshots were taken for. scripts/ci/check_no_screenshots.py fails when it differs from VERSION.
test('documentation screenshots record their release', async () => {
    const version = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../../VERSION'), 'utf8').trim();
    mkdirSync(output, { recursive: true });
    writeFileSync(`${output}/release.txt`, `${version}\n`);
});
