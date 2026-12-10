<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * One render of the Analytics page of a user with many domains. Every widget needs the same scope and range, so they are
 * resolved once per request and shared; two charts of the same series share one ClickHouse query.
 */
class AnalyticsPageCostTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_render_resolves_the_scope_once_and_never_sends_the_same_clickhouse_query_twice(): void
    {
        $user = User::factory()->create();
        $rows = [];
        foreach (range(1, 1000) as $index) {
            $rows[] = ['name' => "cost-{$index}.example.test", 'display_name' => "Cost {$index}", 'revision' => 1, 'lifecycle_state' => 'active',
                'nameservers_verified_at' => now(), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            Domain::query()->insert($chunk);
        }
        $user->domains()->attach(Domain::query()->pluck('id')->all(), ['created_at' => now()]);
        $queries = [];
        Http::fake([config('services.clickhouse.url').'*' => function ($request) use (&$queries) {
            $queries[] = urldecode((string) $request->url().'|'.$request->body());

            return Http::response('');
        }]);
        Livewire::withoutLazyLoading();
        $this->actingAs($user)->get('/app/analytics')->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $queries = [];
        $this->actingAs($user)->get('/app/analytics')->assertOk();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $sql = array_map(fn (array $query): string => $query['query'], $log);
        // Before the shared scope one render ran 39 PostgreSQL queries, eleven of them nested-domain LIKE scans.
        $this->assertLessThanOrEqual(12, count($sql), implode("\n", $sql));
        $this->assertSame([], array_keys(array_filter(array_count_values($sql), fn (int $count): bool => $count > 1)), 'a PostgreSQL query ran twice in one render');
        $this->assertSame([], array_values(array_filter($sql, fn (string $query): bool => stripos($query, ' like ') !== false)), 'the DNS scope must not look up nested domains by name');
        $this->assertNotSame([], $queries);
        $this->assertSame(count($queries), count(array_unique($queries)), 'a ClickHouse query was sent twice in one render');
    }
}
