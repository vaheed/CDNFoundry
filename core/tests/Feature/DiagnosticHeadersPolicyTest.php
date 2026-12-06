<?php

namespace Tests\Feature;

use App\Jobs\ReconcileAllEdgeDomains;
use App\Jobs\ReconcileEdgeDomain;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\EdgePool;
use App\Models\EdgeRevision;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\PlatformSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DiagnosticHeadersPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function domain(string $name, ?array $proxy = null): Domain
    {
        $domain = Domain::query()->create(['name' => $name, 'display_name' => 'D', 'lifecycle_state' => 'active', 'revision' => 1, 'nameservers_verified_at' => now(), 'tls_mode' => 'disabled', 'proxy_settings' => $proxy]);
        $domain->dnsRecords()->create(['name' => $name, 'type' => 'A', 'content' => '8.8.8.8', 'content_hash' => hash('sha256', '8.8.8.8'), 'mode' => 'proxied', 'ttl' => 60,
            'origin' => ['host' => '8.8.8.8', 'port' => 80, 'scheme' => 'http', 'host_header' => $name, 'sni' => null, 'verify_tls' => false, 'connect_timeout_ms' => 1000, 'response_timeout_ms' => 5000, 'retry_count' => 0, 'websocket' => false, 'health_check' => null]]);

        return $domain;
    }

    /** @return array<string, mixed> the settings the cells receive for the domain */
    private function snapshotSettings(Domain $domain): array
    {
        // A platform change reaches every domain as a new revision, so the test bumps it the way the global reconcile does.
        $domain->increment('revision');
        (new ReconcileEdgeDomain($domain->id))->handle();

        return EdgeRevision::query()->where('domain_id', $domain->id)->latest('revision')->firstOrFail()->snapshot['settings'];
    }

    private function platform(string $group, array $values): void
    {
        $row = SystemSetting::query()->findOrFail($group);
        $row->update(['values' => [...$row->values, ...$values]]);
        app()->forgetInstance(PlatformSettings::class);
    }

    private function proxy(array $over = []): array
    {
        return ['enabled' => true, 'redirect_https' => false, 'http_versions' => ['1.1', '2'], 'retry_count' => 0, 'maintenance' => null, ...$over];
    }

    public function test_the_effective_decision_follows_master_switch_then_the_domain_then_the_platform_default(): void
    {
        Queue::fake();
        $inherit = $this->domain('inherit.example');
        $on = $this->domain('on.example', $this->proxy(['diagnostics' => 'enabled']));
        $off = $this->domain('off.example', $this->proxy(['diagnostics' => 'disabled']));

        foreach ([[$inherit, false], [$on, true], [$off, false]] as [$domain, $expected]) {
            $settings = $this->snapshotSettings($domain);
            $this->assertSame($expected, $settings['public_headers']['diagnostics'], $domain->name);
            $this->assertSame($expected, $settings['diagnostic_headers'], 'a cell without public headers follows the same decision');
        }
        $this->assertSame('inherit', $this->snapshotSettings($inherit)['diagnostics'], 'a new domain inherits');

        $this->platform('proxy_defaults', ['diagnostic_response_headers' => true]);
        $this->assertTrue($this->snapshotSettings($inherit)['public_headers']['diagnostics'], 'an existing platform value that is on is kept as the default');
        $this->assertFalse($this->snapshotSettings($off)['public_headers']['diagnostics']);

        $this->platform('public_headers', ['enabled' => false]);
        foreach ([$inherit, $on, $off] as $domain) {
            $this->assertFalse($this->snapshotSettings($domain)['public_headers']['diagnostics'], 'the master switch overrides every domain');
        }
    }

    public function test_location_is_compiled_for_each_serving_pop_and_country_edits_queue_reconciliation(): void
    {
        Queue::fake();
        $this->platform('public_headers', ['show_pop_location' => true]);
        $domain = $this->domain('locations.example');
        $pool = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $edges = [];
        foreach (['DE' => 'EU', 'JP' => 'AS'] as $country => $continent) {
            $edge = Edge::query()->create(['name' => 'private-'.$country, 'country_code' => $country, 'continent_code' => $continent]);
            $edge->cells()->create(['slot' => 1, 'edge_pool_id' => $pool->id, 'status' => 'assigned']);
            $pool->endpoints()->create(['edge_id' => $edge->id, 'ipv4' => $country === 'DE' ? '9.9.9.9' : '1.0.0.1']);
            $edges[] = $edge;
        }
        $this->snapshotSettings($domain);
        foreach ($edges as $edge) {
            $payload = $edge->artifacts()->where('domain_id', $domain->id)->latest('sequence')->firstOrFail()->payload;
            $this->assertSame($edge->country_code, $payload['settings']['public_headers']['pop']);
            $this->assertStringNotContainsString($edge->name, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        $this->platform('public_headers', ['show_pop_location' => false]);
        $this->snapshotSettings($domain);
        foreach ($edges as $edge) {
            $this->assertSame('', $edge->artifacts()->latest('sequence')->firstOrFail()->payload['settings']['public_headers']['pop']);
        }
        $edges[0]->update(['country_code' => 'FR']);
        Queue::assertPushed(ReconcileAllEdgeDomains::class);
    }

    public function test_header_control_migration_preserves_a_restrictive_policy_and_discards_the_global_label(): void
    {
        Queue::fake();
        $this->domain('headers-migration.example');
        $row = SystemSetting::query()->findOrFail('public_headers');
        $row->update(['values' => ['enabled' => true, 'prefix' => 'edge-', 'diagnostics_force_off' => true, 'pop_label' => 'private-host']]);
        $migration = require database_path('migrations/2026_12_01_000700_consolidate_public_header_controls.php');
        $migration->up();
        $this->assertSame(['enabled' => false, 'prefix' => 'edge-', 'show_pop_location' => false], $row->refresh()->values);
        Queue::assertPushed(ReconcileAllEdgeDomains::class, 1);
        $migration->down();
        $this->assertSame(['enabled' => false, 'prefix' => 'edge-', 'diagnostics_force_off' => true, 'pop_label' => ''], $row->refresh()->values);
        Queue::assertPushed(ReconcileAllEdgeDomains::class, 2);
        $this->assertDatabaseHas('operations', ['type' => 'edges.global_reconcile', 'input->reason' => 'public_header_controls_rolled_back']);
    }

    public function test_the_domain_choice_is_validated_authorized_kept_when_omitted_and_restored_by_rollback(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $domain = $this->domain('policy.example', $this->proxy());
        $domain->users()->attach($owner->id);
        $other = User::factory()->create();

        $this->actingAs($owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->patchJson("/api/domains/{$domain->id}/proxy", $this->proxy(['diagnostics' => 'loud']))->assertUnprocessable();
        $this->actingAs($other)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->patchJson("/api/domains/{$domain->id}/proxy", $this->proxy(['diagnostics' => 'enabled']))->assertNotFound();

        $this->actingAs($owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->patchJson("/api/domains/{$domain->id}/proxy", $this->proxy(['diagnostics' => 'enabled']))->assertStatus(202);
        $this->assertSame('enabled', $domain->refresh()->proxy_settings['diagnostics']);
        $this->assertTrue($this->snapshotSettings($domain)['public_headers']['diagnostics']);
        $enabledRevision = EdgeRevision::query()->where('domain_id', $domain->id)->latest('revision')->firstOrFail();
        $enabledRevision->update(['status' => 'validated']);

        $this->actingAs($owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->patchJson("/api/domains/{$domain->id}/proxy", $this->proxy(['retry_count' => 1]))->assertStatus(202);
        $this->assertSame('enabled', $domain->refresh()->proxy_settings['diagnostics'], 'a request that omits the choice keeps it');

        $this->actingAs($owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->patchJson("/api/domains/{$domain->id}/proxy", $this->proxy(['diagnostics' => 'disabled']))->assertStatus(202);
        $this->assertSame('disabled', $domain->refresh()->proxy_settings['diagnostics']);

        $this->actingAs($owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/domains/{$domain->id}/rollback", ['revision' => $enabledRevision->revision])->assertStatus(202);
        $this->assertSame('enabled', $domain->refresh()->proxy_settings['diagnostics'], 'rollback restores the previous value');
    }
}
