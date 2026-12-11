<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AdminDashboard;
use App\Filament\Admin\Resources\Operations\OperationResource;
use App\Filament\Admin\Widgets\DnsHealthWidget;
use App\Filament\Admin\Widgets\EdgeHealthTable;
use App\Filament\Admin\Widgets\OpsKpiOverview;
use App\Filament\Admin\Widgets\PlatformInventoryWidget;
use App\Filament\Admin\Widgets\ServiceStatusBanner;
use App\Filament\Admin\Widgets\TrafficOverviewChart;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\Operation;
use App\Models\User;
use App\Ops\Data\OpsDashboardContext;
use App\Ops\Services\OpsDashboardService;
use App\Ops\Support\MetricFormatter;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Filament\Support\Enums\Width;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class OpsDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_context_normalizes_complete_hourly_ranges_and_authorizes_filters(): void
    {
        CarbonImmutable::setTestNow('2026-08-01T12:34:56Z');
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'ops.example.test', 'display_name' => 'Ops']);
        $edge = Edge::query()->create(['name' => 'ops-edge', 'country_code' => 'IR', 'continent_code' => 'AS']);

        $context = OpsDashboardContext::fromFilters([
            'range' => '24h', 'compare' => 'false', 'domain_id' => (string) $domain->id, 'edge_id' => $edge->id,
        ], $admin);

        $this->assertTrue($context->isValid());
        // The range closes at the end of the current hour so the hour in progress is charted.
        $this->assertSame('2026-07-31T13:00:00+00:00', $context->from->toIso8601String());
        $this->assertSame('2026-08-01T13:00:00+00:00', $context->to->toIso8601String());
        $this->assertFalse($context->compare);
        $this->assertSame($domain->id, $context->domainId);
        $this->assertSame($edge->id, $context->edgeId);

        $invalid = OpsDashboardContext::fromFilters(['range' => 'forever', 'domain_id' => 999999, 'edge_id' => 'not-a-uuid'], $admin);
        $this->assertFalse($invalid->isValid());
        $this->assertSame('24h', $invalid->range);
        $this->assertNull($invalid->domainId);
        $this->assertNull($invalid->edgeId);
        $this->assertCount(3, $invalid->errors);
    }

    public function test_platform_timezone_preserves_utc_buckets_and_formats_dst_offsets(): void
    {
        CarbonImmutable::setTestNow('2026-08-01T12:34:56Z');
        $admin = User::factory()->admin()->create();
        $utc = OpsDashboardContext::fromFilters([], $admin);
        $settings = app(PlatformSettings::class);
        $settings->update('display', ['timezone' => 'Asia/Tehran'], $admin);
        $context = OpsDashboardContext::fromFilters([], $admin);
        $this->assertTrue($utc->from->equalTo($context->from));
        $this->assertTrue($utc->to->equalTo($context->to));
        Http::fake([config('services.clickhouse.url').'*' => Http::response('')]);
        $widget = Livewire::actingAs($admin)->test(TrafficOverviewChart::class)->instance();
        $this->assertSame('2026-08-01 15:30:00', $widget->dashboardTimestamp('2026-08-01 12:00:00'));
        $this->assertSame('Unavailable', $widget->dashboardTimestamp(null));
        $settings->update('display', ['timezone' => 'America/New_York'], $admin);
        $this->assertSame('Nov 1 01:30', $widget->dashboardTimestamp('2026-11-01 05:30:00', 'M j H:i'));
        $this->assertSame('Nov 1 01:30', $widget->dashboardTimestamp('2026-11-01 06:30:00', 'M j H:i'));
    }

    public function test_metric_comparisons_and_formatting_do_not_invent_a_zero_baseline(): void
    {
        $formatter = app(MetricFormatter::class);

        $this->assertSame('No comparable baseline', $formatter->change(5, 0));
        $this->assertSame('No comparable baseline', $formatter->change(null, 3));
        $this->assertSame('-50.0% vs previous period', $formatter->change(5, 10));
        $this->assertSame('+25.0% vs previous period', $formatter->change(5, 4));
        $this->assertSame('1.0 KiB', app(MetricFormatter::class)->bytes(1024));
        $this->assertSame('12.5%', app(MetricFormatter::class)->percent(0.125));
        $this->assertSame('Unavailable', app(MetricFormatter::class)->milliseconds(null));
    }

    public function test_traffic_snapshot_is_bounded_cached_and_uses_real_aggregate_fields(): void
    {
        CarbonImmutable::setTestNow('2026-08-01T12:34:56Z');
        Cache::flush();
        $admin = User::factory()->admin()->create();
        $responses = [
            json_encode([
                'bucket' => '2026-08-01 11:00:00', 'requests' => 100, 'bytes_in' => 10, 'bytes_out' => 2048,
                'cache_hits' => 80, 'cache_misses' => 15, 'cache_bypass' => 5, 'cache_stale' => 0,
                'cache_bytes_out' => 1600, 'requests_4xx' => 4, 'requests_5xx' => 1, 'origin_errors' => 2,
                'origin_latency_sum_ms' => 500, 'origin_latency_samples' => 10,
            ], JSON_THROW_ON_ERROR),
        ];
        Http::fake([config('services.clickhouse.url').'*' => Http::response(implode("\n", $responses))]);
        $context = OpsDashboardContext::fromFilters(['range' => '1h', 'compare' => true], $admin);

        $first = app(OpsDashboardService::class)->traffic($context);
        $second = app(OpsDashboardService::class)->traffic($context);

        $this->assertTrue($first['available']);
        $this->assertSame(100.0, $first['summary']['requests']);
        $this->assertSame(0.8, $first['summary']['cache_ratio']);
        $this->assertSame(50.0, $first['summary']['origin_average_latency_ms']);
        $this->assertSame($first, $second);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'FROM cdnf.edge_hourly')
            && str_contains($request->body(), 'LIMIT 169')
            && str_contains($request->body(), 'origin_latency_samples'));
    }

    public function test_a_cache_fill_held_by_another_worker_is_waited_for_and_never_blanks_the_overview(): void
    {
        // Time is not frozen here: waiting for a lock ends by the clock.
        CarbonImmutable::setTestNow();
        Cache::flush();
        $admin = User::factory()->admin()->create();
        Http::fake([config('services.clickhouse.url').'*' => Http::response(json_encode(['bucket' => '2026-08-01 11:00:00', 'requests' => 7], JSON_THROW_ON_ERROR))]);
        $context = OpsDashboardContext::fromFilters(['range' => '1h', 'compare' => true], $admin);
        $key = "ops-dashboard:v1:traffic:{$context->cacheKey()}";

        // Another worker holds the fill lock and never finishes: this one waits its few seconds, then fills the entry itself.
        $this->assertTrue(Cache::lock("{$key}:fill", 60)->get());
        $result = app(OpsDashboardService::class)->traffic($context);

        $this->assertTrue($result['available']);
        $this->assertSame(7.0, $result['summary']['requests']);
        $sent = Http::recorded()->count();
        // A worker that arrives after the entry was filled sends nothing, lock or no lock.
        $this->assertSame($result, app(OpsDashboardService::class)->traffic($context));
        Http::assertSentCount($sent);
    }

    public function test_invalid_shared_url_never_falls_back_to_unlabelled_global_metrics(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin?filters[range]=invalid&filters[domain_id]=999999')
            ->assertOk()
            ->assertSee('Service condition is unknown')
            ->assertSee('Invalid investigation filter');
    }

    public function test_platform_inventory_counts_what_the_control_database_holds(): void
    {
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'inventory.example.test', 'display_name' => 'Inventory', 'lifecycle_state' => 'active', 'waf_profile' => 'balanced']);
        Edge::query()->create(['name' => 'inventory-edge', 'country_code' => 'DE', 'continent_code' => 'EU']);

        Livewire::actingAs($admin)->test(PlatformInventoryWidget::class)
            ->assertSee('Proxied hostnames')
            ->assertSee('WAF protected domains')
            ->assertSee(config('release.version'))
            ->assertSeeHtml('data-testid="platform-inventory"');
        $this->assertSame(1, Domain::query()->where('waf_profile', '<>', 'off')->count());
        $this->assertNotNull($domain->id);
    }

    public function test_dashboard_is_full_width_native_filament_and_widgets_poll_independently(): void
    {
        $admin = User::factory()->admin()->create();
        Http::fake();

        $page = new AdminDashboard;
        $this->assertSame(Width::Full, $page->getMaxContentWidth());
        $this->assertCount(12, $page->getWidgets());
        $this->assertSame(['default' => 1, 'xl' => 12], $page->getColumns());
        $this->assertSame('full', $page->getFiltersForm()->getComponents()[0]->getColumnSpan('default'));
        $range = $page->getFiltersForm()->getComponents()[0]->getChildSchema()->getComponents()[0];
        $this->assertSame('24h', $range->getDefaultState());
        $this->assertArrayNotHasKey('15m', $range->getOptions());
        $telemetryView = file_get_contents(resource_path('views/filament/admin/pages/telemetry.blade.php'));
        $this->assertIsString($telemetryView);
        $this->assertLessThan(strpos($telemetryView, '@livewire(\\App\\Filament\\Admin\\Widgets\\TrafficOverviewChart'), strpos($telemetryView, 'class="cdn-stat-grid"'));

        Livewire::actingAs($admin)->test(ServiceStatusBanner::class, ['pageFilters' => ['range' => '1h', 'compare' => true]])
            ->assertSee('Polling active')
            ->assertSeeHtml('wire:poll.10s');

        parse_str((string) parse_url(OperationResource::failedUrl(), PHP_URL_QUERY), $operationQuery);
        $this->assertNotEmpty(data_get($operationQuery, 'filters.unresolved.isActive'));

        Operation::query()->create(['type' => 'dns.zone_reconcile', 'status' => 'failed', 'input' => [], 'error' => 'visible failed operation']);
        Operation::query()->create(['type' => 'dns.zone_reconcile', 'status' => 'succeeded', 'input' => [], 'error' => 'hidden successful operation']);
        $this->actingAs($admin)->get(OperationResource::failedUrl())->assertOk()
            ->assertSee('visible failed operation')
            ->assertDontSee('hidden successful operation');
    }

    public function test_chart_distinguishes_no_data_from_query_failure(): void
    {
        $admin = User::factory()->admin()->create();
        $filters = ['range' => '1h', 'compare' => false];

        Cache::flush();
        Http::fakeSequence()
            ->push('', 200)
            ->push('down', 503);
        Livewire::actingAs($admin)->test(TrafficOverviewChart::class, ['pageFilters' => $filters])
            ->assertSee('No matching data')
            ->assertSeeHtml('wire:poll.15s');

        Cache::flush();
        Livewire::actingAs($admin)->test(TrafficOverviewChart::class, ['pageFilters' => $filters])
            ->assertSee('Data unavailable')
            ->assertSee('Traffic aggregates could not be queried');
    }

    public function test_chart_marks_stale_data_without_a_drilldown_link(): void
    {
        CarbonImmutable::setTestNow('2026-08-01T12:34:56Z');
        Cache::flush();
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'stale-ops.example.test', 'display_name' => 'Stale']);
        Http::fake([config('services.clickhouse.url').'*' => Http::response(json_encode([
            'bucket' => '2026-08-01 00:00:00', 'requests' => 1, 'bytes_out' => 100,
        ], JSON_THROW_ON_ERROR))]);

        Livewire::actingAs($admin)->test(TrafficOverviewChart::class, ['pageFilters' => [
            'range' => '24h', 'compare' => false, 'domain_id' => $domain->id,
        ]])
            ->assertDontSee('Data is stale')
            ->assertDontSee('Open detailed analytics');

        $this->actingAs($admin)->get('/admin/telemetry')->assertOk()
            ->assertSeeInOrder(['Telemetry status', 'Data is stale', 'Traffic and egress'])
            ->assertSeeHtml('cdn-widget-state--compact');

        $columns = Livewire::actingAs($admin)->test(EdgeHealthTable::class, ['pageFilters' => ['range' => '24h', 'compare' => false]])
            ->instance()->getTable()->getColumns();
        $this->assertArrayNotHasKey('pools', $columns);
    }

    public function test_domain_analytics_covers_only_assigned_domains_and_ignores_foreign_selection(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $assigned = Domain::query()->create(['name' => 'assigned-ops.example.test', 'display_name' => 'Assigned']);
        $private = Domain::query()->create(['name' => 'private-ops.example.test', 'display_name' => 'Private']);
        $assigned->users()->attach($user);
        $private->users()->attach($other);
        Http::fake();

        $this->actingAs($user)->get('/app/analytics')->assertOk()
            ->assertSee('All domains')
            ->assertDontSee($private->name);

        $this->actingAs($user)->get('/app/analytics?domain='.$private->id)->assertOk()
            ->assertDontSee($private->name);
        Http::assertNotSent(fn ($request): bool => str_contains($request->body(), $private->name)
            || str_contains($request->body(), 'domain_id = '.$private->id)
            || str_contains($request->body(), 'domain_id IN ('.$private->id.')'));
    }

    public function test_telemetry_drilldown_validates_and_applies_status_family_to_raw_logs(): void
    {
        $admin = User::factory()->admin()->create();
        Http::fake([config('services.clickhouse.url').'*' => Http::response('')]);

        $this->actingAs($admin)->get('/admin/telemetry?view=origin&status_family=5xx')
            ->assertOk()
            ->assertSee('Analytics focus')
            ->assertSee('HTTP status')
            ->assertSee('All statuses')
            ->assertSee('Origin focus')
            ->assertSee('HTTP 5xx log focus');
        Http::assertSent(fn ($request): bool => str_contains($request->body(), "event_type = 'request'")
            && str_contains($request->body(), 'status >= 500 AND status < 600'));

        $this->actingAs($admin)->get('/admin/telemetry?status_family=2xx')
            ->assertOk()
            ->assertSee('The requested HTTP status family is invalid.');

        $this->actingAs($admin)->get('/admin/telemetry?range=7d')
            ->assertOk()
            ->assertSee('Recent logs')
            ->assertSee('latest 24 hours');
    }

    public function test_edge_health_remains_visible_without_completed_traffic_buckets(): void
    {
        $admin = User::factory()->admin()->create();
        Edge::query()->create(['name' => 'fresh-edge', 'country_code' => 'IR', 'continent_code' => 'AS', 'enabled' => true, 'last_heartbeat_at' => now()]);
        Http::fake([config('services.clickhouse.url').'*' => Http::response('')]);

        Livewire::actingAs($admin)->test(OpsKpiOverview::class)
            ->assertSee('No matching aggregate data')
            ->assertSee('Healthy PoPs')
            ->assertSee('Fresh heartbeats');

        Livewire::actingAs($admin)->test(ServiceStatusBanner::class)
            ->assertSee('checked')
            ->assertSee('Polling active');
    }

    public function test_dns_health_keeps_cluster_diagnostics_visible_without_aggregate_rows(): void
    {
        $admin = User::factory()->admin()->create();
        Http::fake([config('services.clickhouse.url').'*' => Http::response('')]);

        Livewire::actingAs($admin)->test(DnsHealthWidget::class, ['pageFilters' => ['range' => '24h', 'compare' => false]])
            ->assertSee('No DNS traffic in this range')
            ->assertSee('Healthy clusters')
            ->assertDontSee('DNS clusters')
            ->assertSeeHtml('cdn-widget-state--compact');
    }

    public function test_recovered_verification_is_history_instead_of_an_active_health_failure(): void
    {
        $this->travelTo(now()->startOfHour()->addMinutes(30));
        Http::fake(['*' => Http::response('')]);
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'recovered.example.test', 'display_name' => 'Recovered']);
        $failure = Operation::query()->create([
            'type' => 'domain.nameservers_verify', 'status' => 'failed',
            'input' => ['domain_id' => $domain->id],
            'created_at' => now()->subHours(3), 'finished_at' => now()->subHours(3)->addMinute(),
        ]);
        $context = OpsDashboardContext::fromFilters(['range' => '1h'], $admin);
        $before = app(OpsDashboardService::class)->system($context);
        $this->assertTrue($before['available']);
        $this->assertSame(1, $before['affected_domains']);
        $this->assertSame('degraded', $before['components']['operations']['status']);

        Operation::query()->create([
            'type' => $failure->type, 'status' => 'succeeded', 'input' => $failure->input,
            'created_at' => now()->subMinutes(2), 'finished_at' => now()->subMinute(),
        ]);
        Cache::flush();
        $after = app(OpsDashboardService::class)->system($context);
        $this->assertSame('healthy', $after['components']['operations']['status']);
        $this->assertSame(0, $after['affected_domains']);
        $this->assertNull($after['started_at']);
        $this->assertSame('failed', $failure->fresh()->status);
        // Recovery must not hide an independently missing verified backup.
        $this->assertSame('degraded', $after['components']['backups']['status']);
        $this->assertSame('degraded', $after['state']);
    }

    public function test_verification_recovery_requires_later_success_for_the_same_domain(): void
    {
        [$first, $second] = collect(['first.test', 'second.test'])->map(fn (string $name): Domain => Domain::query()->create(['name' => $name, 'display_name' => $name, 'lifecycle_state' => 'active', 'revision' => 1]))->all();
        $failure = Operation::query()->create([
            'type' => 'domain.nameservers_verify', 'status' => 'failed', 'input' => ['domain_id' => $first->id],
            'created_at' => now()->subHours(2), 'finished_at' => now()->subHour(),
        ]);
        $recovery = Operation::query()->create([
            'type' => $failure->type, 'status' => 'succeeded', 'input' => ['domain_id' => $second->id],
            'created_at' => now()->subMinutes(2), 'finished_at' => now()->subMinute(),
        ]);
        $this->assertSame(1, Operation::query()->unresolvedFailures()->count());
        $recovery->update(['input' => $failure->input, 'status' => 'running']);
        $this->assertSame(1, Operation::query()->unresolvedFailures()->count());
        $recovery->update(['status' => 'succeeded', 'finished_at' => now()->subHours(3)]);
        $this->assertSame(1, Operation::query()->unresolvedFailures()->count());
        $recovery->update(['finished_at' => now()->subMinute()]);
        $this->assertSame(0, Operation::query()->unresolvedFailures()->count());
        $newFailure = Operation::query()->create([
            'type' => $failure->type, 'status' => 'failed', 'input' => $failure->input,
            'created_at' => now(), 'finished_at' => now(),
        ]);
        $this->assertSame([$newFailure->id], Operation::query()->unresolvedFailures()->pluck('id')->all());
        $failure->update(['type' => 'dns.zone_import']);
        $this->assertSame(2, Operation::query()->unresolvedFailures()->count());
        $failure->update(['type' => 'domain.nameservers_verify', 'input' => []]);
        $this->assertSame(2, Operation::query()->unresolvedFailures()->count());
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }
}
