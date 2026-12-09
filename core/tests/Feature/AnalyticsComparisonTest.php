<?php

namespace Tests\Feature;

use App\Filament\Domain\Widgets\AnalyticsSummary;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class AnalyticsComparisonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_domain_summary_shows_the_change_from_the_previous_period_and_can_turn_it_off(): void
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'compare.example.test', 'display_name' => 'Compare', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user, ['created_at' => now()]);
        $edgeCalls = 0;
        Http::fake([config('services.clickhouse.url').'*' => function ($request) use (&$edgeCalls) {
            if (str_contains(urldecode((string) $request->url().$request->body()), 'dns_hourly')) {
                return Http::response(json_encode(['dns_queries' => 10]));
            }
            $edgeCalls++;

            return Http::response(json_encode(['requests' => $edgeCalls === 1 ? 1500 : 1000, 'bytes_in' => 0, 'bytes_out' => 0, 'cache_hits' => 0, 'origin_errors' => $edgeCalls === 1 ? 3 : 0]));
        }]);
        $filters = fn (bool $compare): array => ['pageFilters' => ['range' => '24h', 'compare' => $compare, 'domains' => [(string) $domain->id]]];

        Livewire::actingAs($user)->test(AnalyticsSummary::class, $filters(true))
            ->assertSee('+50.0% vs previous period')->assertSee('No comparable baseline');
        $edgeCalls = -10;
        Livewire::actingAs($user)->test(AnalyticsSummary::class, $filters(false))->assertDontSee('vs previous period');
    }
}
