<?php

namespace Tests\Feature;

use App\Http\Controllers\EdgeAgentController;
use App\Models\Edge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OriginProbeWorkerCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    private function edge(): Edge
    {
        $edge = Edge::query()->create(['name' => 'worker-'.Str::uuid(), 'country_code' => 'IR', 'continent_code' => 'AS', 'enabled' => true, 'registered_at' => now(), 'active_sequence' => 0]);
        $edge->cells()->create(['slot' => 1, 'status' => 'unassigned']);

        return $edge;
    }

    private function heartbeat(Edge $edge, array $extra = []): void
    {
        $request = Request::create('/edge/v1/heartbeat', 'POST', [
            'agent_version' => 'qualification', 'listener_ready' => false, 'active_sequence' => 0,
            'cells' => [['name' => 'cell-01', 'status' => 'stopped', 'capacity' => ['active_connections' => 0]]],
            'noisy_domains' => [], ...$extra,
        ]);
        $request->attributes->set('edge', $edge);
        $this->assertSame(200, app(EdgeAgentController::class)->heartbeat($request)->getStatusCode());
    }

    public function test_each_worker_family_report_is_persisted_with_its_own_freshness(): void
    {
        $this->freezeTime();
        foreach ([[true, false], [false, true], [true, true], [false, false]] as [$ipv4, $ipv6]) {
            $edge = $this->edge();
            $this->heartbeat($edge, ['origin_probe_worker' => ['ready' => true, 'ipv4' => $ipv4, 'ipv6' => $ipv6]]);
            $edge->refresh();
            $this->assertTrue($edge->origin_probe_worker_ready);
            $this->assertSame($ipv4, $edge->origin_probe_ipv4);
            $this->assertSame($ipv6, $edge->origin_probe_ipv6);
            $this->assertSame(now()->timestamp, $edge->origin_probe_reported_at->timestamp);
        }
    }

    public function test_an_unavailable_worker_cannot_keep_claiming_egress_families(): void
    {
        $edge = $this->edge();
        $this->heartbeat($edge, ['origin_probe_worker' => ['ready' => true, 'ipv4' => true, 'ipv6' => true]]);
        $this->heartbeat($edge, ['origin_probe_worker' => ['ready' => false, 'ipv4' => true, 'ipv6' => true]]);
        $edge->refresh();
        $this->assertFalse($edge->origin_probe_worker_ready);
        $this->assertFalse($edge->origin_probe_ipv4);
        $this->assertFalse($edge->origin_probe_ipv6);
    }

    public function test_a_heartbeat_without_worker_evidence_does_not_refresh_an_old_report(): void
    {
        $this->freezeTime();
        $edge = $this->edge();
        $this->heartbeat($edge);
        $this->assertNull($edge->fresh()->origin_probe_reported_at);
        $this->heartbeat($edge, ['origin_probe_worker' => ['ready' => true, 'ipv4' => true, 'ipv6' => false]]);
        $reported = $edge->fresh()->origin_probe_reported_at;
        $this->travel(10)->minutes();
        $this->heartbeat($edge);
        $edge->refresh();
        $this->assertTrue($edge->origin_probe_reported_at->equalTo($reported));
        $this->assertTrue($edge->last_heartbeat_at->greaterThan($reported));
    }

    public function test_partial_malformed_or_unbounded_worker_reports_are_refused_before_persistence(): void
    {
        foreach ([['ready' => true], ['ready' => true, 'ipv4' => true, 'ipv6' => []],
            ['ready' => true, 'ipv4' => true, 'ipv6' => false, 'extra' => ['anything']], 'ipv6'] as $report) {
            $edge = $this->edge();
            try {
                $this->heartbeat($edge, ['origin_probe_worker' => $report]);
                $this->fail('Invalid worker report was accepted');
            } catch (ValidationException $error) {
                $this->assertNotEmpty($error->errors());
                $this->assertNull($edge->fresh()->origin_probe_reported_at);
            }
        }
    }

    public function test_an_unenrolled_client_cannot_publish_worker_capabilities(): void
    {
        $this->postJson('/edge/v1/heartbeat', ['origin_probe_worker' => ['ready' => true, 'ipv4' => true, 'ipv6' => true]])->assertUnauthorized();
    }
}
