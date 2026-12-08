<?php

namespace Tests\Feature;

use App\Actions\CompletePoolReconciliations;
use App\Jobs\ReconcileAllEdgeDomains;
use App\Jobs\ReconcileEdgeDomain;
use App\Models\Domain;
use App\Models\DomainEdgePlacement;
use App\Models\EdgePool;
use App\Models\Operation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PoolPolicyReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_domains_the_pool_can_reach_are_reconciled_on_the_bulk_lane(): void
    {
        Queue::fake();
        [$shared, $reserved] = $this->pools();
        $here = $this->domain('here.example', $reserved);
        $elsewhere = $this->domain('elsewhere.example', $shared);
        $unplaced = $this->domain('unplaced.example', null);
        $operation = $this->policyOperation($reserved);

        (new ReconcileAllEdgeDomains($operation->id))->handle();

        Queue::assertPushedOn('bulk_maintenance', ReconcileEdgeDomain::class);
        Queue::assertPushed(ReconcileEdgeDomain::class, 1);
        Queue::assertPushed(ReconcileEdgeDomain::class, fn (ReconcileEdgeDomain $job): bool => $job->domainId === $here->id && $job->bulk);
        $this->assertSame(2, $here->refresh()->revision);
        $this->assertSame(1, $elsewhere->refresh()->revision);
        $this->assertSame(1, $unplaced->refresh()->revision);
        // A queued bulk job never absorbs the customer's own dispatch.
        $this->assertNotSame((new ReconcileEdgeDomain($here->id))->uniqueId(), (new ReconcileEdgeDomain($here->id, true))->uniqueId());
        $this->assertSame('edge', (new ReconcileEdgeDomain($here->id))->queue);
    }

    public function test_the_operation_succeeds_only_after_edges_acknowledge(): void
    {
        Queue::fake();
        [, $reserved] = $this->pools();
        $domain = $this->domain('here.example', $reserved);
        $operation = $this->policyOperation($reserved);
        (new ReconcileAllEdgeDomains($operation->id))->handle();

        CompletePoolReconciliations::execute();
        $this->assertSame('running', $operation->refresh()->status);

        $domain->refresh()->forceFill(['active_edge_revision' => $domain->revision])->save();
        CompletePoolReconciliations::execute();
        $this->assertSame('succeeded', $operation->refresh()->status);
        $this->assertSame(0, $operation->result['domains_waiting']);
    }

    public function test_missing_acknowledgements_fail_the_operation_and_a_retry_sends_the_domains_again(): void
    {
        Queue::fake();
        [, $reserved] = $this->pools();
        $domain = $this->domain('here.example', $reserved);
        $operation = $this->policyOperation($reserved);
        (new ReconcileAllEdgeDomains($operation->id))->handle();

        $this->travel(31)->minutes();
        CompletePoolReconciliations::execute();
        $this->assertSame('failed', $operation->refresh()->status);
        $this->assertSame(1, $operation->result['domains_waiting']);

        $operation->update(['status' => 'pending', 'error' => null, 'finished_at' => null]);
        (new ReconcileAllEdgeDomains($operation->id))->handle();
        $this->assertSame(1, $operation->refresh()->result['domains_dispatched']);
        $this->assertSame('running', $operation->status);
        $this->assertSame(3, $domain->refresh()->revision);
    }

    /** @return array{EdgePool, EdgePool} */
    private function pools(): array
    {
        $shared = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $shared->update(['enabled' => true]);

        return [$shared, EdgePool::query()->create(['name' => 'reserved-a', 'kind' => 'reserved', 'enabled' => true])];
    }

    private function domain(string $name, ?EdgePool $pool, string $waf = 'off'): Domain
    {
        $domain = Domain::query()->create(['name' => $name, 'display_name' => $name, 'revision' => 1, 'waf_profile' => $waf]);
        $domain->dnsRecords()->create(['type' => 'A', 'name' => $name, 'content' => '8.8.8.8', 'content_hash' => hash('sha256', $name), 'ttl' => 300, 'mode' => 'proxied']);
        if ($pool !== null) {
            DomainEdgePlacement::query()->create(['domain_id' => $domain->id, 'active_pool_id' => $pool->id, 'desired_revision' => 1, 'state' => 'active']);
        }

        return $domain;
    }

    private function policyOperation(EdgePool $pool): Operation
    {
        return Operation::query()->create(['type' => 'edge.global_reconcile', 'status' => 'pending', 'input' => ['pool_id' => $pool->id, 'reason' => 'pool_policy_changed']]);
    }
}
