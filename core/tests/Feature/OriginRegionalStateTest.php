<?php

namespace Tests\Feature;

use App\Models\DnsRecord;
use App\Models\Domain;
use App\Support\OriginHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OriginRegionalStateTest extends TestCase
{
    use RefreshDatabase;

    private DnsRecord $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->enableOriginMonitoring();
        $domain = Domain::query()->create(['name' => 'regions.example', 'display_name' => 'Regions', 'lifecycle_state' => 'active', 'revision' => 1]);
        $this->record = $domain->dnsRecords()->create(['name' => 'regions.example', 'type' => 'A', 'content' => '8.8.8.8', 'content_hash' => hash('sha256', '8.8.8.8'), 'mode' => 'proxied', 'ttl' => 60,
            'origin' => ['host' => '8.8.8.8', 'port' => 80, 'scheme' => 'http', 'health_check' => ['enabled' => true, 'interval_seconds' => 60]]]);
    }

    private function reading(string $group = 'continent:EU|egress:4', string $state = 'healthy'): array
    {
        return ['group' => $group, 'state' => $state, 'at' => now()->toIso8601String(), 'address_family' => 4,
            'observer' => 'a8c33ad0-103e-4e48-b380-b365d80e110f', 'latency_ms' => 23, 'http_status' => 200];
    }

    private function store(array $readings): void
    {
        OriginHealth::record($this->record, 'primary', 'active', ['status' => 'healthy', 'scope' => 'reachable', 'regions' => $readings]);
    }

    public function test_latest_readings_are_available_without_clickhouse_and_replace_previous_groups(): void
    {
        Http::preventStrayRequests();
        $this->store([$this->reading(), $this->reading('continent:AS|egress:6', 'unhealthy')]);
        $regions = OriginHealth::summarize($this->record->refresh())['roles']['primary']['signals']['active']['regions'];
        $this->assertSame(['healthy', 'unhealthy'], array_column($regions, 'state'));
        $this->assertSame([0, 0], array_column($regions, 'age_seconds'));
        $this->store([$this->reading('continent:NA|egress:4')]);
        $regions = $this->record->refresh()->origin_signals['primary']['active']['regions'];
        $this->assertCount(1, $regions);
        $this->assertSame('continent:NA|egress:4', $regions[0]['group']);
        Http::assertNothingSent();
    }

    public function test_unmonitored_regions_have_no_fabricated_observer_or_timestamp(): void
    {
        $this->store([$this->reading(state: 'unknown')]);
        $region = OriginHealth::summarize($this->record->refresh())['roles']['primary']['signals']['active']['regions'][0];
        $this->assertSame('unknown', $region['state']);
        $this->assertNull($region['at']);
        $this->assertNull($region['age_seconds']);
        $this->assertArrayNotHasKey('observer', $region);
        $this->assertArrayNotHasKey('latency_ms', $region);
    }

    public function test_region_age_and_origin_change_invalidate_a_reading_independently_of_a_new_parent_timestamp(): void
    {
        $old = [...$this->reading(), 'at' => now()->subHour()->toIso8601String()];
        $this->store([$old, $this->reading('continent:AS|egress:6')]);
        $regions = OriginHealth::summarize($this->record->refresh())['roles']['primary']['signals']['active']['regions'];
        $this->assertSame('stale', $regions[0]['state']);
        $this->assertSame(3600, $regions[0]['age_seconds']);
        $this->assertSame('healthy', $regions[1]['state']);
        $this->record->update(['origin' => [...$this->record->origin, 'host' => '1.1.1.1']]);
        $regions = OriginHealth::summarize($this->record->refresh())['roles']['primary']['signals']['active']['regions'];
        $this->assertSame(['stale', 'stale'], array_column($regions, 'state'));
    }

    public function test_region_input_is_typed_bounded_and_cannot_leak_arbitrary_fields(): void
    {
        $this->store([
            [...$this->reading(), 'token' => 'must-not-persist', 'failure_reason' => 'https://secret.invalid', 'latency_ms' => -1],
            $this->reading('continent:AS|egress:6'),
            $this->reading('continent:NA|egress:4'),
            $this->reading('continent:AF|egress:4'),
            $this->reading('continent:OC|egress:4'),
        ]);
        $regions = $this->record->refresh()->origin_signals['primary']['active']['regions'];
        $this->assertCount(4, $regions);
        $this->assertArrayNotHasKey('token', $regions[0]);
        $this->assertArrayNotHasKey('failure_reason', $regions[0]);
        $this->assertArrayNotHasKey('latency_ms', $regions[0]);
        $this->assertLessThan(1500, strlen(json_encode($regions)));
        $this->store([[...$this->reading(), 'at' => 'tomorrow'], $this->reading("bad\ngroup"), [...$this->reading(), 'state' => ['healthy']]]);
        $this->assertArrayNotHasKey('regions', $this->record->refresh()->origin_signals['primary']['active']);
    }

    public function test_roles_and_manual_signals_do_not_overwrite_scheduled_regional_state(): void
    {
        $this->record->update(['origin' => [...$this->record->origin, 'backup' => ['host' => '1.1.1.1', 'port' => 80, 'scheme' => 'http']]]);
        $this->store([$this->reading()]);
        OriginHealth::record($this->record, 'backup', 'active', ['status' => 'healthy', 'regions' => [$this->reading('continent:AS|egress:6')]]);
        OriginHealth::record($this->record, 'primary', 'manual', ['status' => 'unhealthy', 'regions' => [$this->reading()]]);
        $signals = $this->record->refresh()->origin_signals;
        $this->assertSame('continent:EU|egress:4', $signals['primary']['active']['regions'][0]['group']);
        $this->assertSame('continent:AS|egress:6', $signals['backup']['active']['regions'][0]['group']);
        $this->assertArrayNotHasKey('regions', $signals['primary']['manual']);
    }
}
