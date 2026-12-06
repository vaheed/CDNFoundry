<?php

namespace Tests\Feature;

use App\Jobs\DispatchOriginTest;
use App\Models\DnsRecord;
use App\Models\Domain;
use App\Models\DomainEdgeCell;
use App\Models\Edge;
use App\Models\EdgeTask;
use App\Models\Operation;
use App\Support\OriginHealth;
use App\Support\OriginMonitoring;
use App\Support\OriginProbeOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class OriginProbeFamilySchedulingTest extends TestCase
{
    use RefreshDatabase;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->freezeTime();
        $this->enableOriginMonitoring();
        $this->domain = Domain::query()->create(['name' => 'family.example', 'display_name' => 'Family', 'lifecycle_state' => 'active', 'revision' => 1, 'nameservers_verified_at' => now()]);
    }

    private function record(): DnsRecord
    {
        return $this->domain->dnsRecords()->create(['name' => Str::lower(Str::random(8)).'.family.example', 'type' => 'A', 'content' => '8.8.8.8', 'content_hash' => hash('sha256', '8.8.8.8'), 'mode' => 'proxied', 'ttl' => 60,
            'origin' => ['host' => 'origin.example', 'port' => 443, 'scheme' => 'https', 'host_header' => 'origin.example', 'sni' => 'origin.example', 'verify_tls' => true,
                'connect_timeout_ms' => 1000, 'response_timeout_ms' => 5000, 'retry_count' => 0, 'websocket' => false, 'health_check' => ['enabled' => true, 'path' => '/health', 'interval_seconds' => 60]]]);
    }

    private function worker(bool $ipv4 = true, bool $ipv6 = true): Edge
    {
        $edge = Edge::query()->create(['name' => 'family-'.Str::uuid(), 'country_code' => 'IR', 'continent_code' => 'AS', 'enabled' => true, 'registered_at' => now(), 'last_heartbeat_at' => now(),
            'origin_probe_worker_ready' => true, 'origin_probe_ipv4' => $ipv4, 'origin_probe_ipv6' => $ipv6, 'origin_probe_reported_at' => now()]);
        DomainEdgeCell::query()->create(['domain_id' => $this->domain->id, 'edge_id' => $edge->id, 'desired_revision' => 1, 'state' => 'active']);

        return $edge;
    }

    private function scheduled(DnsRecord $record, array $addresses = ['8.8.8.8', '2001:4860:4860::8888'], string $role = 'primary'): Operation
    {
        $origin = OriginHealth::originFor($record, $role);
        $operation = Operation::query()->create(['type' => 'edge.origin_test', 'status' => 'pending', 'input' => ['domain_id' => $record->domain_id, 'record_id' => $record->id,
            'origin_role' => $role, 'edge_ids' => [], 'addresses' => $addresses, 'scheduled' => true, 'origin_checksum' => OriginHealth::checksum($origin)]]);
        (new DispatchOriginTest($operation->id))->handle();

        return $operation->refresh();
    }

    public function test_dual_stack_intervals_alternate_durably_and_a_dispatch_retry_does_not_advance_twice(): void
    {
        $record = $this->record();
        $this->worker();
        $first = $this->scheduled($record);
        $this->assertSame(4, $first->input['address_family']);
        $this->assertSame(4, $record->fresh()->origin_probe_primary_family);
        (new DispatchOriginTest($first->id))->handle();
        $this->assertSame(4, $record->fresh()->origin_probe_primary_family);
        $this->assertSame(1, EdgeTask::query()->where('payload->operation_id', $first->id)->count());
        $second = $this->scheduled(DnsRecord::query()->findOrFail($record->id));
        $third = $this->scheduled(DnsRecord::query()->findOrFail($record->id));
        $this->assertSame([4, 6, 4], [$first->input['address_family'], $second->input['address_family'], $third->input['address_family']]);
        $this->assertSame(4, $record->fresh()->origin_probe_primary_family);
    }

    public function test_primary_and_backup_have_independent_family_cursors(): void
    {
        $record = $this->record();
        $backup = [...$record->origin, 'host' => 'backup.example', 'host_header' => 'backup.example', 'sni' => 'backup.example'];
        $record->update(['origin' => [...$record->origin, 'backup' => $backup]]);
        $this->worker();
        $values = [];
        foreach (['primary', 'backup', 'primary', 'backup'] as $role) {
            $values[] = $this->scheduled($record->fresh(), role: $role)->input['address_family'];
        }
        $this->assertSame([4, 4, 6, 6], $values);
        $this->assertSame(6, $record->fresh()->origin_probe_primary_family);
        $this->assertSame(6, $record->fresh()->origin_probe_backup_family);
    }

    public function test_ipv6_only_origins_with_no_compatible_worker_are_unknown_and_not_monitored(): void
    {
        $record = $this->record();
        $this->worker(true, false);
        $operation = $this->scheduled($record, ['2001:4860:4860::8888']);
        $this->assertSame('failed', $operation->status);
        $this->assertSame(6, $operation->input['address_family']);
        $this->assertSame(0, EdgeTask::query()->count());
        $state = OriginHealth::summarize($record->fresh())['roles']['primary'];
        $this->assertSame('unknown', $state['state']);
        $this->assertSame('worker', $state['signals']['active']['scope']);
        $this->assertSame(['unknown'], array_column($state['signals']['active']['regions'], 'state'));
        $this->assertNull($state['signals']['active']['regions'][0]['at']);
        $this->assertStringContainsString('egress:4', $state['signals']['active']['not_monitored']);
    }

    public function test_an_unmonitored_family_interval_does_not_stop_the_alternation(): void
    {
        $record = $this->record();
        $this->worker(true, false);
        $first = $this->scheduled($record);
        $missing = $this->scheduled($record->fresh());
        $next = $this->scheduled($record->fresh());
        $this->assertSame([4, 6, 4], [$first->input['address_family'], $missing->input['address_family'], $next->input['address_family']]);
        $this->assertSame('failed', $missing->status);
        $this->assertSame(2, EdgeTask::query()->count());
    }

    public function test_unknown_worker_capabilities_never_create_a_task(): void
    {
        $record = $this->record();
        $edge = $this->worker();
        $edge->update(['origin_probe_worker_ready' => false, 'origin_probe_ipv4' => false, 'origin_probe_ipv6' => false, 'origin_probe_reported_at' => null]);
        $this->assertSame('failed', $this->scheduled($record)->status);
        $this->assertSame(0, EdgeTask::query()->count());
        $this->assertSame('unknown', OriginHealth::summarize($record->fresh())['roles']['primary']['state']);
    }

    public function test_a_confirmation_never_falls_back_to_an_incompatible_worker(): void
    {
        $record = $this->record();
        $ipv6 = $this->worker(false, true);
        $ipv4 = $this->worker(true, false);
        $operation = $this->scheduled($record, ['2001:4860:4860::8888']);
        $task = EdgeTask::query()->sole();
        $this->assertSame($ipv6->id, $task->edge_id);
        $task->update(['status' => 'failed', 'result' => ['status' => 'unhealthy', 'failure_reason' => 'connect_timeout']]);
        OriginProbeOutcome::taskAnswered($task, $operation, $record->fresh());
        $this->assertSame(1, EdgeTask::query()->count());
        $this->assertSame(0, EdgeTask::query()->where('edge_id', $ipv4->id)->count());
        $this->assertSame('degraded', OriginHealth::summarize($record->fresh())['roles']['primary']['state']);
    }

    public function test_ipv4_observations_cannot_satisfy_an_ipv6_interval(): void
    {
        $this->worker();
        $first = $this->record();
        $firstOperation = $this->scheduled($first);
        OriginHealth::record($first, 'primary', 'active', ['status' => 'healthy', 'scope' => 'reachable', 'address_family' => 4,
            'fingerprint' => OriginMonitoring::fingerprint($first->origin, $firstOperation->input['groups'], 4)]);
        $second = $this->record();
        $second->forceFill(['origin_probe_primary_family' => 4])->save();
        $operation = $this->scheduled($second);
        $this->assertSame(6, $operation->input['address_family']);
        $this->assertSame('running', $operation->status);
        $this->assertSame(1, EdgeTask::query()->where('payload->operation_id', $operation->id)->count());
        $task = EdgeTask::query()->where('payload->operation_id', $operation->id)->sole();
        $this->assertSame(6, $task->payload['address_family']);
        $this->assertSame(['8.8.8.8', '2001:4860:4860::8888'], $task->payload['addresses'], 'all approved answers remain available to the worker safety check');
        $this->assertSame('active', $task->payload['probe_signal']);
        $this->assertSame(OriginHealth::checksum($second->origin), $task->payload['origin_checksum']);
    }
}
