<?php

namespace Tests\Feature;

use App\Models\UpdateRequest;
use App\Models\User;
use App\Support\InstalledSecurityVersions;
use App\Support\ManagedWafTuning;
use App\Support\RulesetPins;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Tests\TestCase;

class UpdateRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_administrator_may_read_or_ask_and_each_component_has_one_open_request(): void
    {
        $this->actingAs(User::factory()->create(['type' => 'user']))->getJson('/api/admin/updates')->assertForbidden();
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/admin/updates', ['component' => 'managed_waf'])->assertForbidden();
        $this->assertSame(0, UpdateRequest::query()->count());

        $admin = User::factory()->create(['type' => 'admin']);
        $key = (string) Str::uuid();
        $first = $this->actingAs($admin)->withHeader('Idempotency-Key', $key)->postJson('/api/admin/updates', ['component' => 'managed_waf', 'note' => 'New rules'])
            ->assertCreated()->assertJsonPath('data.status', 'requested')->json('data.id');
        $this->withHeader('Idempotency-Key', $key)->postJson('/api/admin/updates', ['component' => 'managed_waf', 'note' => 'New rules'])->assertCreated()->assertJsonPath('data.id', $first);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/admin/updates', ['component' => 'managed_waf'])
            ->assertConflict()->assertJsonPath('code', 'update_already_open');
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson('/api/admin/updates', ['component' => 'kernel'])->assertUnprocessable();
        $this->getJson('/api/admin/updates')->assertOk()->assertJsonPath('installed.platform', config('release.version'))
            ->assertJsonPath('installed.managed_waf.ruleset', 'owasp-crs/4.30.0')->assertJsonCount(1, 'data.data');
        $this->assertDatabaseHas('audit_logs', ['action' => 'update.requested']);

        $this->actingAs(User::factory()->create(['type' => 'user']))->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/admin/updates/{$first}/cancel")->assertForbidden();
        $this->assertSame('requested', UpdateRequest::query()->findOrFail($first)->status);
    }

    public function test_a_waf_update_of_this_release_changes_what_cells_are_expected_to_run(): void
    {
        $admin = User::factory()->create(['type' => 'admin']);
        $update = UpdateRequest::open('managed_waf', null, $admin, null);
        $newer = ['crs' => str_repeat('c', 40), 'modsecurity' => str_repeat('d', 40)];
        $report = fn (array $options): int => Artisan::call('cdnf:updates', ['action' => 'report', 'id' => $update->id, ...$options]);
        $this->assertSame(0, $report(['--status' => 'deploying', '--release' => 'v'.config('release.version')]));
        $this->assertSame(1, $report(['--status' => 'succeeded', '--ruleset' => '{"crs":"short"}']));
        $this->assertSame(RulesetPins::DIFFERENT, RulesetPins::state($newer));

        $this->assertSame(0, $report(['--status' => 'succeeded', '--ruleset' => json_encode($newer)]));
        Once::flush();
        $this->assertSame(RulesetPins::MATCHING, RulesetPins::state($newer));
        config()->set('release.version', '99.0.0');
        Once::flush();
        $this->assertSame(RulesetPins::DIFFERENT, RulesetPins::state($newer), 'a later platform release is judged by its own pins');
    }

    public function test_fleet_reports_the_image_and_how_each_host_ended_up(): void
    {
        $admin = User::factory()->create(['type' => 'admin']);
        $update = UpdateRequest::open('upload_scanner', null, $admin, null);
        $report = fn (array $options): int => Artisan::call('cdnf:updates', ['action' => 'report', 'id' => $update->id, ...$options]);
        $image = 'clamav/clamav@sha256:'.str_repeat('a', 64);
        $this->assertSame(1, $report(['--status' => 'deploying', '--image' => 'clamav/clamav:latest']));
        $this->assertSame(0, $report(['--status' => 'deploying', '--image' => $image]));
        $this->assertSame(1, $report(['--status' => 'deploying', '--hosts' => '{"<b>":"updated"}']));
        $this->assertSame(1, $report(['--status' => 'deploying', '--hosts' => '{"pop-1":"exploded"}']));
        $this->assertSame(0, $report(['--status' => 'deploying', '--hosts' => '{"pop-1":"updated","pop-2":"unchanged"}', '--detail' => 'Canary on pop-1']));
        $this->assertSame($image, $update->refresh()->image);
        $this->assertSame(['pop-1' => 'updated', 'pop-2' => 'unchanged'], $update->hosts);
    }

    public function test_upstream_releases_are_stored_only_in_their_strict_shape_and_compared_with_the_fleet(): void
    {
        $release = fn (array $changes = []): array => [...['name' => 'crs', 'version' => '4.31.0', 'reference' => str_repeat('c', 40),
            'released_at' => '2026-12-01T10:00:00Z', 'source_url' => 'https://github.com/coreruleset/coreruleset/releases/tag/v4.31.0'], ...$changes];
        $available = fn (array $releases): int => Artisan::call('cdnf:updates', ['action' => 'available', '--data' => json_encode($releases)]);
        foreach ([['source_url' => 'https://evil.example.test/'], ['source_url' => 'https://github.com/coreruleset/coreruleset/releases/tag/<x>'],
            ['version' => 'latest'], ['reference' => 'main'], ['name' => 'kernel'], ['body' => 'notes']] as $changes) {
            $this->assertSame(1, $available([$release($changes)]), json_encode($changes));
        }
        $this->assertDatabaseCount('upstream_releases', 0);

        $this->assertSame(0, $available([$release()]));
        $this->assertSame(0, $available([$release(['version' => '4.32.0'])]));
        $this->assertDatabaseCount('upstream_releases', 1);
        $this->actingAs(User::factory()->create(['type' => 'admin']))->getJson('/api/admin/updates')->assertOk()
            ->assertJsonPath('upstream.0.version', '4.32.0')->assertJsonPath('upstream.0.current', false);

        $this->assertSame(0, $available([$release(['reference' => RulesetPins::pinned()['crs']])]));
        $this->getJson('/api/admin/updates')->assertJsonPath('upstream.0.current', true)
            ->assertJsonPath('compatibility.managed_waf.tunable_rules', count(ManagedWafTuning::catalog()['rules']))
            ->assertJsonPath('compatibility.upload_scanner.minimum_engine', null);
        $this->assertSame('1.10.0', InstalledSecurityVersions::compatibility(['platform' => '2.5.0', 'upload_scanner' => ['versions' => ['ClamAV 1.10.0', 'ClamAV 1.4.7']]])['upload_scanner']['minimum_engine']);
    }

    public function test_fleet_reports_move_the_request_and_cannot_skip_or_cancel(): void
    {
        $admin = User::factory()->create(['type' => 'admin']);
        $update = UpdateRequest::open('upload_scanner', null, $admin, null);
        $report = fn (array $options): int => Artisan::call('cdnf:updates', ['action' => 'report', 'id' => $update->id, ...$options]);

        $this->assertSame(0, Artisan::call('cdnf:updates', ['action' => 'list']));
        $this->assertStringContainsString($update->id, Artisan::output());
        $this->assertSame(1, $report(['--status' => 'succeeded']), 'a request cannot succeed without being deployed');
        $this->assertSame(1, $report(['--status' => 'cancelled']));
        $this->assertSame(1, $report(['--status' => 'deploying', '--release' => 'v1; rm -rf /']));
        $this->assertSame(0, $report(['--status' => 'deploying', '--release' => 'v2.5.0', '--manifest' => str_repeat('a', 64)]));
        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/admin/updates/{$update->id}/cancel")
            ->assertConflict()->assertJsonPath('code', 'update_not_cancellable');
        $this->assertSame(0, $report(['--status' => 'failed', '--detail' => 'edge-a:verify failed']));
        $this->assertSame(['failed', 'v2.5.0'], [$update->refresh()->status, $update->release]);
        $this->assertNull(UpdateRequest::open('upload_scanner', null, $admin, null), 'a failed request is still open');

        config()->set('services.metrics.token', 'updates-metrics');
        $this->withToken('updates-metrics')->get('/metrics')->assertOk()->assertSee('cdnfoundry_update_requests_failed 1', false);

        $this->assertSame(0, $report(['--status' => 'deploying']));
        $this->assertSame(0, $report(['--status' => 'succeeded']));
        $this->assertSame(0, $report(['--status' => 'rolled_back']));
        $this->assertNotNull(UpdateRequest::open('upload_scanner', null, $admin, null));
    }
}
