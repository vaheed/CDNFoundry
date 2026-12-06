<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\Operation;
use App\Ops\Services\OpsDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** People see a domain by its hostname everywhere; the numeric key stays internal. */
class DomainNameInsteadOfNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_name_is_found_for_live_and_removed_domains_and_never_for_nothing(): void
    {
        $domain = $this->domain('shown.example');
        $this->assertSame('shown.example', Domain::nameFor($domain->id));
        $this->assertSame('shown.example', Domain::nameFor((string) $domain->id));
        $domain->delete();
        $this->assertSame('shown.example', Domain::nameFor($domain->id));
        $this->assertNull(Domain::nameFor(null));
        $this->assertNull(Domain::nameFor('not-a-number'));
    }

    public function test_the_operation_list_names_the_domain_without_its_number(): void
    {
        $domain = $this->domain('ops.example');
        $operation = Operation::query()->create(['type' => 'dns.zone_reconcile', 'status' => 'succeeded', 'input' => ['domain_id' => $domain->id]]);
        $target = new \ReflectionMethod(OpsDashboardService::class, 'operationTarget');
        $label = $target->invoke(app(OpsDashboardService::class), $operation);
        $this->assertSame('ops.example', $label);
        $this->assertStringNotContainsString('#', $label);
    }

    private function domain(string $name): Domain
    {
        return Domain::query()->create(['name' => $name, 'display_name' => $name, 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
    }
}
