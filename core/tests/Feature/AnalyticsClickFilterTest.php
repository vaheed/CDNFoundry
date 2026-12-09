<?php

namespace Tests\Feature;

use App\Filament\Domain\Pages\Analytics;
use App\Filament\Domain\Widgets\AnalyticsActiveFilters;
use App\Filament\Domain\Widgets\AnalyticsBreakdowns;
use App\Filament\Domain\Widgets\AnalyticsSummary;
use App\Filament\Domain\Widgets\AnalyticsUsage;
use App\Models\Domain;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class AnalyticsClickFilterTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, Domain, Domain} */
    private function userWithDomains(): array
    {
        $user = User::factory()->create();
        $mine = Domain::query()->create(['name' => 'mine.example.test', 'display_name' => 'Mine', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $mine->users()->attach($user, ['created_at' => now()]);
        $other = Domain::query()->create(['name' => 'other.example.test', 'display_name' => 'Other', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);

        return [$user, $mine, $other];
    }

    public function test_choosing_a_value_sets_a_filter_and_removing_it_clears_it(): void
    {
        [$user] = $this->userWithDomains();
        Filament::setCurrentPanel('app');

        Livewire::actingAs($user)->test(Analytics::class)
            ->dispatch('analytics-filter', field: 'status', value: '404')
            ->assertSet('filters.status', '404')
            ->dispatch('analytics-filter', field: 'country', value: 'de')
            ->assertSet('filters.country', 'DE')
            ->dispatch('analytics-filter-remove', field: 'status')
            ->assertSet('filters.status', null)
            ->dispatch('analytics-filters-clear')
            ->assertSet('filters.country', null);
    }

    public function test_a_value_that_is_not_valid_never_becomes_a_filter(): void
    {
        [$user] = $this->userWithDomains();
        Filament::setCurrentPanel('app');

        Livewire::actingAs($user)->test(Analytics::class)
            ->dispatch('analytics-filter', field: 'status', value: '99999')
            ->dispatch('analytics-filter', field: 'hostname', value: "a.test' OR 1=1")
            ->dispatch('analytics-filter', field: 'path', value: 'no-leading-slash')
            ->assertSet('filters.status', null)->assertSet('filters.hostname', null)->assertSet('filters.path', null);
    }

    public function test_choosing_a_chart_point_narrows_the_range_to_that_hour_or_day(): void
    {
        [$user] = $this->userWithDomains();
        Filament::setCurrentPanel('app');

        Livewire::actingAs($user)->test(Analytics::class)
            ->dispatch('analytics-window', start: '2026-12-08T13:00:00+00:00', bucket: 'hour')
            ->assertSet('filters.range', 'window')
            ->assertSet('filters.window_from', '2026-12-08T13:00:00+00:00')
            ->assertSet('filters.window_to', '2026-12-08T14:00:00+00:00')
            ->dispatch('analytics-window', start: '2026-12-01T09:30:00+00:00', bucket: 'day')
            ->assertSet('filters.window_from', '2026-12-01T00:00:00+00:00')
            ->assertSet('filters.window_to', '2026-12-02T00:00:00+00:00')
            ->dispatch('analytics-window-clear')
            ->assertSet('filters.range', '24h');
    }

    public function test_active_filters_are_listed_with_a_way_to_remove_each(): void
    {
        [$user, $mine] = $this->userWithDomains();

        Livewire::actingAs($user)->test(AnalyticsActiveFilters::class, ['pageFilters' => ['domains' => [(string) $mine->id], 'status' => '502', 'country' => 'nl']])
            ->assertSeeHtml('data-testid="analytics-filter-chip-status"')->assertSeeHtml('data-testid="analytics-filter-chip-country"')
            ->assertSee('Clear all')->assertDontSeeHtml('analytics-filter-chip-path');
    }

    public function test_the_filters_narrow_the_queries_as_bound_parameters_and_stay_inside_the_users_domains(): void
    {
        [$user, $mine, $other] = $this->userWithDomains();
        $seen = [];
        Http::fake([config('services.clickhouse.url').'*' => function ($request) use (&$seen) {
            $seen[] = urldecode((string) $request->url()).' '.$request->body();

            return Http::response(json_encode(['requests' => 5, 'bytes_in' => 0, 'bytes_out' => 0, 'cache_hits' => 0, 'origin_errors' => 0, 'dns_queries' => 1]));
        }]);

        $filters = ['status' => '404', 'country' => 'de', 'hostname' => "x.test' OR 1=1", 'path' => '/secret'];
        Livewire::actingAs($user)->test(AnalyticsSummary::class, ['pageFilters' => ['range' => '24h', 'domains' => [(string) $other->id], ...$filters]]);
        $this->assertSame([], $seen, 'a domain the user is not assigned to is never queried, with or without filters');

        Livewire::actingAs($user)->test(AnalyticsSummary::class, ['pageFilters' => ['range' => '24h', 'domains' => [(string) $mine->id], ...$filters]])
            ->assertSee('Not narrowed by the path filter')->assertSee('Not filtered');

        $edge = collect($seen)->first(fn (string $query): bool => str_contains($query, 'edge_hourly'));
        $this->assertStringContainsString('status = {dim_status:UInt16}', $edge);
        $this->assertStringContainsString('param_dim_status=404', $edge);
        $this->assertStringContainsString('param_dim_country=DE', $edge);
        $this->assertStringNotContainsString('OR 1=1', $edge, 'a hostname with SQL characters is dropped, not sent');
        $this->assertStringNotContainsString('dim_path', $edge, 'the hourly rollup has no path');
        $this->assertStringNotContainsString('/secret', $edge);
    }

    public function test_a_component_that_cannot_apply_a_filter_says_so(): void
    {
        [$user, $mine] = $this->userWithDomains();
        Http::fake([config('services.clickhouse.url').'*' => Http::response('')]);
        $filters = ['pageFilters' => ['range' => '24h', 'domains' => [(string) $mine->id], 'status' => '404']];

        Livewire::actingAs($user)->test(AnalyticsUsage::class, $filters)->assertSee('Not narrowed by the status filter');
        Livewire::actingAs($user)->test(AnalyticsBreakdowns::class, $filters)->assertDontSee('Not narrowed')
            ->call('selectTab', 'dns')->assertSee('Not narrowed by the status filter');
    }
}
