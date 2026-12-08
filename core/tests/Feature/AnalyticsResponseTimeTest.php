<?php

namespace Tests\Feature;

use App\Enums\DomainLifecycleState;
use App\Filament\Admin\Widgets\ResponseTime;
use App\Filament\Domain\Widgets\AnalyticsResponseTime;
use App\Models\Domain;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Guards the SQL, scope, bounds, and shape of the response time numbers. The percentiles themselves are qualified on a real
 * ClickHouse by tests/e2e/response_time_queries.py.
 */
class AnalyticsResponseTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.clickhouse.url' => 'http://clickhouse.test']);
    }

    public function test_a_short_range_reads_the_hourly_rollup_and_leaves_out_rows_without_timing(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['clickhouse.test*' => Http::response(json_encode([
            'total_requests' => '40', 'total_quantiles' => [12.4, 180.6, 900], 'origin_requests' => '0', 'origin_quantiles' => [null, null, null],
        ]))]);

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/response-time")->assertOk()
            ->assertJsonPath('data', [[
                'total_requests' => 40, 'total_p50_ms' => 12, 'total_p95_ms' => 181, 'total_p99_ms' => 900,
                'origin_requests' => 0, 'origin_p50_ms' => null, 'origin_p95_ms' => null, 'origin_p99_ms' => null,
            ]])
            ->assertJsonPath('meta.units.latency', 'milliseconds');

        Http::assertSent(function (Request $request) use ($domain): bool {
            $sql = $request->body();
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($sql, 'FROM cdnf.edge_traffic_hourly WHERE domain_id = {domain_id:UInt64}')
                && str_contains($sql, "sumIf(requests, protocol != '') AS total_requests")
                && str_contains($sql, "(edge_latency_q, protocol != '')")
                && str_contains($sql, 'sum(origin_latency_samples) AS origin_requests')
                && ! str_contains($sql, 'edge_traffic_daily')
                && ! str_contains($sql, 'GROUP BY')
                && (int) $query['param_domain_id'] === $domain->id;
        });
    }

    public function test_a_long_range_reads_whole_days_from_the_daily_rollup_and_both_ends_from_the_hourly_one(): void
    {
        $this->travelTo('2026-12-08 15:30:00');
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['clickhouse.test*' => Http::response('')]);

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/response-time?by=country&from=2026-11-08T15:30:00Z&to=2026-12-08T15:30:00Z")->assertOk();

        Http::assertSent(function (Request $request): bool {
            $sql = $request->body();
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($sql, 'FROM cdnf.edge_traffic_hourly WHERE domain_id = {domain_id:UInt64} AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} AND NOT (interval_start >= {first_day:DateTime}')
                && str_contains($sql, 'UNION ALL SELECT country, protocol')
                && str_contains($sql, 'FROM cdnf.edge_traffic_daily WHERE domain_id = {domain_id:UInt64} AND interval_start >= {first_day:DateTime} AND interval_start < {last_day:DateTime}')
                && str_contains($sql, 'GROUP BY country HAVING total_requests > 0 ORDER BY total_requests DESC, country LIMIT 100')
                && $query['param_first_day'] === '2026-11-09 00:00:00'
                && $query['param_last_day'] === '2026-12-08 00:00:00';
        });
    }

    public function test_paths_come_from_raw_events_of_at_most_24_hours(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['clickhouse.test*' => Http::response(json_encode([
            'hostname' => 'www.timing.example.test', 'path' => '/checkout', 'total_requests' => 3, 'total_quantiles' => [5, 6, 7],
            'origin_requests' => 2, 'origin_quantiles' => [4, 5, 5],
        ]))]);
        $url = "/api/domains/{$domain->id}/analytics/response-time?by=path";

        $this->actingAs($user)->getJson($url.'&order=origin')->assertOk()
            ->assertJsonPath('data.0.path', '/checkout')->assertJsonPath('data.0.origin_p95_ms', 5);
        $this->actingAs($user)->getJson($url.'&from='.now()->subHours(25)->toIso8601ZuluString().'&to='.now()->toIso8601ZuluString())->assertUnprocessable();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->body(), 'FROM cdnf.edge_events WHERE domain_id = {domain_id:UInt64}')
            && str_contains($request->body(), '(hostname, path) IN (SELECT arrayJoin(topKIf(100, 10)((hostname, path), origin_latency_ms IS NOT NULL)) FROM cdnf.edge_events WHERE domain_id = {domain_id:UInt64}')
            && str_contains($request->url(), 'max_rows_to_read=20000000')
            && str_contains($request->body(), "event_type != 'tls'")
            && str_contains($request->body(), "countIf(server_protocol != '') AS total_requests")
            && str_contains($request->body(), '(ifNull(origin_latency_ms, 0), origin_latency_ms IS NOT NULL)')
            && str_contains($request->body(), 'GROUP BY hostname, path HAVING origin_requests > 0 ORDER BY origin_requests DESC, hostname, path'));
    }

    public function test_a_domain_user_reads_only_assigned_domains_and_never_edges(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['clickhouse.test*' => Http::response('')]);

        $this->actingAs(User::factory()->create())->getJson("/api/domains/{$domain->id}/analytics/response-time")->assertNotFound();
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/response-time?by=edge")->assertUnprocessable();
        $this->actingAs($user)->getJson('/api/admin/analytics/response-time')->assertForbidden();

        Http::assertNothingSent();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function administratorBreakdowns(): array
    {
        return ['hostname' => ['hostname', 'GROUP BY hostname '], 'country' => ['country', 'GROUP BY country '], 'edge' => ['edge', 'GROUP BY edge_id '], 'path' => ['path', 'GROUP BY hostname, path ']];
    }

    #[DataProvider('administratorBreakdowns')]
    public function test_the_administrator_api_offers_every_breakdown(string $by, string $grouping): void
    {
        Http::fake(['clickhouse.test*' => Http::response('')]);

        $this->actingAs(User::factory()->admin()->create())->getJson("/api/admin/analytics/response-time?by={$by}")->assertOk()->assertJsonPath('data', []);

        Http::assertSent(fn (Request $request): bool => str_contains($request->body(), $grouping) && ! str_contains($request->body(), 'domain_id'));
    }

    public function test_an_unreachable_store_answers_with_a_stable_error(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['clickhouse.test*' => Http::response('', 503)]);

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/response-time")
            ->assertStatus(503)->assertJsonPath('code', 'analytics_unavailable');
    }

    public function test_the_domain_card_shows_both_measures_for_assigned_domains_only(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $other = Domain::query()->create(['name' => 'other.example.test', 'display_name' => 'Other', 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Http::fake(['clickhouse.test*' => Http::response(json_encode([
            'hostname' => 'www.timing.example.test', 'total_requests' => 1200, 'total_quantiles' => [10, 20, 30],
            'origin_requests' => 0, 'origin_quantiles' => [null, null, null],
        ]))]);

        Livewire::withoutLazyLoading()->actingAs($user)
            ->test(AnalyticsResponseTime::class, ['pageFilters' => ['range' => '24h', 'domains' => [(string) $domain->id, (string) $other->id]]])
            ->assertSee('Total time includes sending the response to the client.')
            ->assertSee('Requests measured')->assertSee('1,200')->assertSee('No data')->assertSee('www.timing.example.test')
            ->assertDontSee('Edges')
            ->call('selectTab', 'edge')->assertStatus(404);

        Http::assertSent(function (Request $request) use ($domain): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['param_domain_ids'] === "[{$domain->id}]";
        });
    }

    public function test_the_administrator_card_breaks_down_by_edge(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::fake(['clickhouse.test*' => Http::response(json_encode([
            'hostname' => 'www.example.test', 'edge_id' => 'edge-not-registered', 'total_requests' => 9, 'total_quantiles' => [1, 2, 3], 'origin_requests' => 4, 'origin_quantiles' => [1, 2, 3],
        ]))]);

        Livewire::withoutLazyLoading()->actingAs(User::factory()->admin()->create())
            ->test(ResponseTime::class, ['pageFilters' => ['range' => '24h']])
            ->call('selectTab', 'edge')->assertSee('edge-not-registered');
    }

    public function test_the_card_reports_an_outage_instead_of_zeros(): void
    {
        [$user] = $this->ownedDomain();
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Http::fake(['clickhouse.test*' => Http::response('', 500)]);

        Livewire::withoutLazyLoading()->actingAs($user)->test(AnalyticsResponseTime::class, ['pageFilters' => ['range' => '24h']])
            ->assertSee('Response times could not be loaded.')->assertDontSee('Requests measured');
    }

    /** @return array{0: User, 1: Domain} */
    private function ownedDomain(): array
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'timing.example.test', 'display_name' => 'Timing', 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user, ['created_at' => now()]);

        return [$user, $domain];
    }
}
