<?php

namespace Tests\Feature;

use App\Filament\Domain\Resources\Domains\Pages\ViewDomain;
use App\Filament\Domain\Resources\Domains\RelationManagers\DnsRecordsRelationManager;
use App\Models\Domain;
use App\Models\User;
use App\Support\OriginHealth;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OriginHealthPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_user_can_inspect_individually_aged_probe_groups(): void
    {
        $this->freezeTime();
        $this->enableOriginMonitoring();
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'health-panel.example', 'display_name' => 'Health panel', 'revision' => 1, 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user);
        $record = $domain->dnsRecords()->create(['name' => 'www.health-panel.example', 'type' => 'A', 'content' => '8.8.8.8', 'content_hash' => hash('sha256', '8.8.8.8'), 'ttl' => 60, 'mode' => 'proxied',
            'origin' => ['host' => '8.8.8.8', 'port' => 443, 'scheme' => 'https', 'health_check' => ['enabled' => true, 'interval_seconds' => 60]]]);
        OriginHealth::record($record, 'primary', 'active', ['status' => 'healthy', 'at' => now()->toIso8601String(), 'checksum' => OriginHealth::checksum($record->origin),
            'regions' => [
                ['group' => 'Frankfurt', 'state' => 'healthy', 'at' => now()->subSeconds(30)->toIso8601String(), 'address_family' => 4, 'latency_ms' => 0],
                ['group' => 'Tehran', 'state' => 'unhealthy', 'at' => now()->subHour()->toIso8601String(), 'address_family' => 6],
                ['group' => '<script>unobserved</script>', 'state' => 'unknown', 'address_family' => 6],
            ]]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs($user);
        $this->assertTrue($user->can('view', $domain));

        $component = Livewire::test(DnsRecordsRelationManager::class, ['ownerRecord' => $domain, 'pageClass' => ViewDomain::class])
            ->assertTableActionVisible('originHealth', $record)
            ->mountTableAction('originHealth', $record)
            ->assertSet('mountedActions.0.name', 'originHealth');
        $html = $component->instance()->getMountedAction()->getModalContent()->render();
        foreach (['Frankfurt', 'Tehran', 'Stale', 'No observation', '0 ms', '&lt;script&gt;unobserved&lt;/script&gt;'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
        $this->assertStringNotContainsString('<script>unobserved</script>', $html);
    }

    public function test_origin_details_remain_scoped_to_the_assigned_domain(): void
    {
        $user = User::factory()->create();
        $foreign = Domain::query()->create(['name' => 'foreign-health.example', 'display_name' => 'Foreign health', 'revision' => 1]);
        $this->actingAs($user)->get('/app/domains/'.$foreign->id)->assertNotFound();
    }

    public function test_a_stale_reading_keeps_what_it_last_reported(): void
    {
        $this->freezeTime();
        $this->enableOriginMonitoring();
        $domain = Domain::query()->create(['name' => 'stale-origins.example', 'display_name' => 'Stale', 'revision' => 1, 'nameservers_verified_at' => now()]);
        $record = $domain->dnsRecords()->create(['name' => 'www.stale-origins.example', 'type' => 'A', 'content' => '8.8.8.8', 'content_hash' => hash('sha256', 'stale'), 'ttl' => 60, 'mode' => 'proxied',
            'origin' => ['host' => '8.8.8.8', 'port' => 443, 'scheme' => 'https', 'health_check' => ['enabled' => true, 'interval_seconds' => 60]]]);
        OriginHealth::record($record, 'primary', 'passive', ['status' => 'unhealthy', 'at' => now()->subHours(17)->toIso8601String(), 'checksum' => OriginHealth::checksum($record->origin)]);

        $passive = OriginHealth::summarize($record->refresh())['roles']['primary']['signals']['passive'];

        $this->assertSame('stale', $passive['state']);
        $this->assertSame('unhealthy', $passive['last_result']);
        $html = view('filament.domain.origin-health', ['health' => OriginHealth::summarize($record)])->render();
        $this->assertStringContainsString('Last result: Unhealthy', $html);
    }

    public function test_a_disabled_origin_shows_one_line_instead_of_empty_signal_rows(): void
    {
        $html = view('filament.domain.origin-health', ['health' => ['status' => 'disabled', 'state' => 'disabled', 'roles' => ['primary' => ['state' => 'disabled', 'monitoring' => 'enabled', 'signals' => [
            'active' => ['state' => 'disabled'], 'manual' => ['state' => 'none'], 'passive' => ['state' => 'none'],
        ]]]]])->render();

        $this->assertStringContainsString('Health check is off for this origin', $html);
        $this->assertStringNotContainsString('Scheduled probes', $html);
        $this->assertStringNotContainsString('Live traffic', $html);
    }
}
