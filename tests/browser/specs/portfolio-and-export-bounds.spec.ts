import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';
import { expectAccessible, settle, userPassword } from './helpers';

// Two bounds a reader must be told about: Analytics and Request logs cover at most 5,000 domains, and an export
// says why it failed or which limit stopped it. The account and its rows exist only while this file runs, so no
// other screen's counts or snapshots change.

const email = 'portfolio@browser.test';
const run = (php: string): void => {
    const output = execFileSync('docker', ['exec', '-e', 'HOME=/tmp', 'cdnfoundry-browser-app', 'php', 'artisan', 'tinker', `--execute=${php} echo 'seeded';`], { encoding: 'utf8', timeout: 120_000 });
    // Tinker reports an exception as text, so the last statement is the proof that every one before it ran.
    expect(output).toContain('seeded');
};

const create = `
$user = App\\Models\\User::query()->create(['name' => 'Portfolio User', 'email' => '${email}', 'type' => App\\Enums\\UserType::User,
    'password' => Illuminate\\Support\\Facades\\Hash::make(getenv('CDNF_BROWSER_USER_PASSWORD')), 'email_verified_at' => now()]);
$first = App\\Models\\Domain::createPendingFor($user, 'portfolio-0000.example', '127.0.0.1');
$row = (array) Illuminate\\Support\\Facades\\DB::table('domains')->find($first->id);
unset($row['id']);
foreach (array_chunk(range(1, 5000), 200) as $chunk) {
    Illuminate\\Support\\Facades\\DB::table('domains')->insert(array_map(fn ($n) => [...$row, 'name' => sprintf('portfolio-%04d.example', $n), 'display_name' => sprintf('portfolio-%04d.example', $n), 'delegation_token' => md5('portfolio-'.$n)], $chunk));
}
$link = (array) Illuminate\\Support\\Facades\\DB::table('domain_user')->where('domain_id', $first->id)->first();
unset($link['id']);
foreach (Illuminate\\Support\\Facades\\DB::table('domains')->where('name', 'like', 'portfolio-%')->where('id', '!=', $first->id)->pluck('id')->chunk(200) as $ids) {
    Illuminate\\Support\\Facades\\DB::table('domain_user')->insert($ids->map(fn ($id) => [...$link, 'domain_id' => $id])->values()->all());
}
$export = fn (string $status, ?string $error, array $result, int $hour) => App\\Models\\Operation::query()->create(['type' => App\\Jobs\\ExportRequestLogs::TYPE, 'status' => $status,
    'error' => $error, 'result' => $result, 'input' => ['user_id' => $user->id, 'format' => 'csv', 'from' => sprintf('2026-01-01T%02d:00:00+00:00', $hour), 'to' => sprintf('2026-01-01T%02d:30:00+00:00', $hour)]]);
$export('failed', 'export_stalled', [], 1);
$export('failed', 'export_storage_failed', [], 2);
$export('succeeded', null, ['rows' => 100000, 'bytes' => 1048576, 'truncated' => true, 'stopped_by' => 'rows', 'domains_total' => 5000, 'domains_complete' => 12], 3);
$export('succeeded', null, ['rows' => 900, 'bytes' => 67108864, 'truncated' => true, 'stopped_by' => 'bytes', 'domains_total' => 1, 'covered_from' => '2026-01-01T04:10:00+00:00', 'covered_to' => '2026-01-01T04:30:00+00:00'], 4);
`;

const remove = `
$ids = Illuminate\\Support\\Facades\\DB::table('domains')->where('name', 'like', 'portfolio-%')->pluck('id');
foreach ($ids->chunk(500) as $chunk) {
    Illuminate\\Support\\Facades\\DB::table('domain_user')->whereIn('domain_id', $chunk)->delete();
}
$user = App\\Models\\User::query()->where('email', '${email}')->first();
if ($user) {
    App\\Models\\Operation::query()->where('input->user_id', $user->id)->delete();
    Illuminate\\Support\\Facades\\DB::table('domains')->where('name', 'like', 'portfolio-%')->delete();
    $user->delete();
}
`;

test.describe.configure({ mode: 'serial' });
test.beforeAll(() => run(create));
test.afterAll(() => run(remove));

// Not the shared sign-in helper: it keeps one session per panel, and this file needs its own account.
async function signInPortfolio(page: Page): Promise<void> {
    await page.goto('/app/login');
    await page.getByLabel('Email address').fill(email);
    await page.locator('input[type=password]').fill(userPassword);
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.waitForURL((url) => url.pathname.startsWith('/app') && !url.pathname.endsWith('/login'));
}

test('analytics and request logs say that only the first 5,000 domains are covered, and exports say what happened', async ({ page }) => {
    test.slow();
    await signInPortfolio(page);

    await page.goto('/app/analytics');
    await settle(page);
    await expect(page.getByText('The first 5000 of 5001 domains by name. Choose domains in the filter to see the others.').first()).toBeVisible();

    await page.goto('/app/logs');
    await settle(page);
    await expect(page.getByText('Showing your first 5000 domains. Choose a domain to see another.')).toBeVisible();
    const exports = page.getByTestId('log-exports');
    await expect(exports).toContainText('The export stopped making progress. Try again.');
    await expect(exports).toContainText('The file could not be stored. Try again later.');
    await expect(exports).toContainText('stopped at the 100,000 request limit, 12 of 5,000 domains complete');
    await expect(exports).toContainText('size limit, covers 04:10 to 04:30 UTC');
    await expect(page.getByTestId('log-export-download')).toHaveCount(0);
    await expectAccessible(page);
});
