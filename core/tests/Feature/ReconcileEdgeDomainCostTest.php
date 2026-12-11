<?php

namespace Tests\Feature;

use App\Jobs\ReconcileEdgeDomain;
use App\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** One reconcile loads each relation of its domain once. */
class ReconcileEdgeDomainCostTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_reconcile_reads_the_records_and_certificates_of_its_domain_once(): void
    {
        Queue::fake();
        $domain = Domain::query()->create(['name' => 'cost.example.test', 'display_name' => 'Cost', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $domain->dnsRecords()->create(['name' => 'www.cost.example.test', 'type' => 'A', 'content' => '8.8.8.8', 'content_hash' => hash('sha256', '8.8.8.8'), 'mode' => 'proxied', 'ttl' => 60,
            'origin' => ['host' => '8.8.8.8', 'port' => 80, 'scheme' => 'http', 'host_header' => 'www.cost.example.test', 'sni' => null, 'verify_tls' => false, 'connect_timeout_ms' => 1000, 'response_timeout_ms' => 5000, 'retry_count' => 0, 'websocket' => false, 'health_check' => null]]);
        DB::flushQueryLog();
        DB::enableQueryLog();

        (new ReconcileEdgeDomain($domain->id))->handle();

        $queries = array_column(DB::getQueryLog(), 'query');
        foreach (['from "dns_records"', 'from "tls_certificates"'] as $table) {
            $this->assertCount(1, array_filter($queries, fn (string $query): bool => str_contains($query, $table)), "{$table} was read more than once");
        }
        // 33 queries on this domain without an edge when this test was written; the bound leaves room, not a regression.
        $this->assertLessThanOrEqual(36, count($queries), implode("\n", $queries));
    }
}
