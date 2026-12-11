<?php

namespace Tests\Feature;

use App\Enums\DomainLifecycleState;
use App\Filament\Admin\Pages\Telemetry;
use App\Filament\Domain\Widgets\AnalyticsRecentLogs;
use App\Filament\Domain\Widgets\AnalyticsSummary;
use App\Filament\Domain\Widgets\AnalyticsUsage;
use App\Jobs\BuildUsageRollups;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\PlatformRuleset;
use App\Models\SecurityRule;
use App\Models\UsageRollup;
use App\Models\User;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AnalyticsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_traffic_expands_from_twelve_to_the_full_day(): void
    {
        $page = new Telemetry;

        $this->assertSame(12, $page->trafficLimit);
        $page->showMoreTraffic();
        $this->assertSame(24, $page->trafficLimit);
        $page->showFewerTraffic();
        $this->assertSame(12, $page->trafficLimit);
    }

    public function test_every_drilldown_view_renders_its_own_detail_tables(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->admin()->create();
        Http::fake([config('services.clickhouse.url').'*' => Http::response(json_encode(['hostname' => 'shop.example.test', 'requests' => 7, 'bytes_out' => 2048, 'status' => 502, 'path' => '/cart', 'cache_status' => 'MISS', 'qname' => 'shop.example.test', 'qtype' => 'A', 'queries' => 3]))]);
        $expected = ['traffic' => 'Busiest hostnames', 'cache' => 'Paths that miss or bypass the cache', 'origin' => 'Origin error reasons', 'dns' => 'Most queried names'];

        foreach ($expected as $view => $heading) {
            Livewire::actingAs($admin)->withQueryParams(['view' => $view])->test(Telemetry::class)
                ->assertSee($heading)->assertSee('shop.example.test');
        }
        Livewire::actingAs($admin)->test(Telemetry::class)->assertDontSee('Busiest hostnames');
    }

    public function test_dns_scope_matches_the_served_domain_id_and_legacy_rows_only_since_the_current_owner(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Domain::query()->create(['name' => 'shop.'.$domain->name, 'display_name' => 'Nested', 'revision' => 1, 'nameservers_verified_at' => now()]);
        Http::fake(['*' => Http::response('')]);
        DB::enableQueryLog();

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/dns")->assertOk();

        // The nested domain is told apart by the id ClickHouse stored with each query, so no nested name is looked up.
        $this->assertSame([], array_filter(DB::getQueryLog(), fn (array $query): bool => stripos($query['query'], ' like ') !== false));
        Http::assertSent(function ($request) use ($domain): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->body(), '(domain_id = {domain_id:UInt64} OR (domain_id = 0 AND zone = {domain_name:String} AND interval_start >= toStartOfHour({owned_since:DateTime64})))')
                && ! str_contains($request->body(), 'excluded_zones')
                && ($query['param_domain_id'] ?? '') === (string) $domain->id
                && ($query['param_owned_since'] ?? '') === $domain->created_at->clone()->utc()->format('Y-m-d H:i:s.u');
        });
    }

    public function test_domain_analytics_are_scoped_bounded_and_label_partial_data(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $stranger = User::factory()->create();
        Http::fakeSequence()->push(implode("\n", [
            json_encode(['requests' => 10, 'bytes_in' => 120, 'bytes_out' => 900, 'cache_hits' => 8, 'origin_errors' => 1, 'tls_failures' => 0, 'security_blocks' => 2]),
        ]))->push(json_encode(['dns_queries' => 14]));

        $this->actingAs($stranger)->getJson("/api/domains/{$domain->id}/analytics/summary")->assertNotFound();
        $response = $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/summary")
            ->assertOk()->assertJsonPath('data.requests', 10)->assertJsonPath('data.dns_queries', 14)
            ->assertJsonPath('data.cache_ratio', 0.8)->assertJsonPath('meta.units.bandwidth', 'bytes')
            ->assertJsonPath('meta.partial', true);
        $this->assertNotEmpty($response->json('meta.finalized_until'));
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'domain_id = {domain_id:UInt64}') && str_contains($request->url(), 'param_domain_id='.$domain->id) && str_contains($request->url(), 'max_result_rows=10001'));

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/timeseries?from=2025-01-01T00:00:00Z&to=2026-01-01T00:00:00Z")
            ->assertUnprocessable()->assertJsonValidationErrors('from');
    }

    public function test_raw_logs_mask_ipv4_and_ipv6_and_use_opaque_cursor_pagination(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $rows = [
            ['occurred_at' => '2026-07-20 10:00:00.000', 'event_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'domain_id' => $domain->id, 'hostname' => $domain->name, 'method' => 'GET', 'path' => '/safe', 'status' => 200, 'client_ip' => '192.0.2.123'],
            ['occurred_at' => '2026-07-20 09:59:00.000', 'event_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'domain_id' => $domain->id, 'hostname' => $domain->name, 'method' => 'GET', 'path' => '/v6', 'status' => 200, 'client_ip' => '2001:db8:1234:5678::1'],
        ];
        Http::fake([config('services.clickhouse.url').'*' => Http::response(collect($rows)->map(fn ($row) => json_encode($row))->implode("\n"))]);

        $response = $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/requests")
            ->assertOk()->assertJsonPath('data.0.client_ip', '192.0.2.0/24')
            ->assertJsonPath('data.1.client_ip', '2001:db8:1234::/48')
            ->assertJsonPath('meta.next_cursor', null);
        $this->assertSame('/safe', $response->json('data.0.path'));
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'LIMIT 101') && str_contains($request->body(), 'event_type = \'request\''));
    }

    public function test_compression_analytics_are_domain_scoped_raw_and_bounded(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Http::fake([config('services.clickhouse.url').'*' => Http::response(json_encode([
            'encoding' => 'gzip', 'profile' => 'standard', 'fallback' => 'none',
            'requests' => 2, 'delivered_bytes' => 1000, 'identity_bytes' => 2000,
            'bytes_saved' => 1000, 'savings_ratio' => 0.5,
        ]))]);

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/compression")
            ->assertOk()->assertJsonPath('data.0.encoding', 'gzip')->assertJsonPath('data.0.bytes_saved', 1000);
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'compression_encoding AS encoding')
            && str_contains($request->body(), 'occurred_at >=') && str_contains($request->body(), 'domain_id = {domain_id:UInt64}'));

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/compression?from=2026-07-01T00:00:00Z&to=2026-07-03T00:00:00Z")
            ->assertUnprocessable()->assertJsonValidationErrors('from');
    }

    public function test_clickhouse_failure_is_explicit_and_does_not_touch_serving_state(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $revision = $domain->revision;
        Http::fake([config('services.clickhouse.url').'*' => Http::response('unavailable', 503)]);

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/summary")
            ->assertStatus(503)->assertJsonPath('code', 'analytics_unavailable');
        $this->assertSame($revision, $domain->refresh()->revision);
    }

    public function test_volume_reports_download_and_upload_by_edge_cell_domain_and_country_inside_the_scope(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $admin = User::factory()->admin()->create();
        $row = json_encode(['edge_id' => 'edge-1', 'cell' => 'cell-01', 'domain_id' => 7, 'country' => 'DE', 'requests' => 2, 'upload_bytes' => 150, 'download_bytes' => 1300]);
        Http::fake(['*' => Http::response($row)]);

        foreach (['edges', 'cells', 'countries'] as $dimension) {
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/volume/{$dimension}")->assertOk()
                ->assertJsonPath('data.0.upload_bytes', 150)->assertJsonPath('data.0.download_bytes', 1300);
        }
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'FROM cdnf.edge_volume_hourly') && str_contains($request->body(), 'domain_id = {domain_id:UInt64}') && str_contains($request->body(), 'GROUP BY cell, edge_id'));

        $this->actingAs($user)->getJson('/api/admin/analytics/volume/domains')->assertForbidden();
        foreach (['edges', 'cells', 'domains', 'countries'] as $dimension) {
            $this->actingAs($admin)->getJson("/api/admin/analytics/volume/{$dimension}")->assertOk()->assertJsonPath('data.0.download_bytes', 1300);
        }
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'GROUP BY domain_id') && str_contains($request->body(), 'WHERE 1 AND'));
    }

    public function test_admin_global_scope_is_separate_from_domain_scope(): void
    {
        [$user] = $this->ownedDomain();
        $admin = User::factory()->admin()->create();
        Http::fakeSequence()->push(json_encode(['requests' => 3, 'bytes_in' => 0, 'bytes_out' => 20, 'cache_hits' => 1]))->push(json_encode(['dns_queries' => 5]));

        $this->actingAs($user)->getJson('/api/admin/analytics/summary')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/admin/analytics/summary')->assertOk()->assertJsonPath('data.requests', 3);
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'WHERE 1 AND'));
    }

    public function test_usage_rollup_rebuild_is_idempotent_and_exports_stable_json_and_csv(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $from = CarbonImmutable::parse('2026-07-20T08:00:00Z');
        $to = $from->addHour();
        $body = implode("\n", [json_encode(['domain_id' => $domain->id, 'requests' => 7, 'bytes_in' => 70, 'bytes_out' => 700, 'cache_hits' => 5, 'dns_queries' => 0]), json_encode(['domain_id' => $domain->id, 'requests' => 0, 'bytes_in' => 0, 'bytes_out' => 0, 'cache_hits' => 0, 'dns_queries' => 11])]);
        Http::fake([config('services.clickhouse.url').'*' => Http::response($body)]);
        $job = new BuildUsageRollups($from->toIso8601String(), $to->toIso8601String(), $domain->id);
        $job->handle(app(AnalyticsStore::class));
        $job->handle(app(AnalyticsStore::class));

        $this->assertSame(1, UsageRollup::query()->count());
        $this->assertDatabaseHas('usage_rollups', ['domain_id' => $domain->id, 'requests' => 7, 'bytes_out' => 700, 'cache_hits' => 5, 'dns_queries' => 11, 'status' => 'finalized']);
        $query = '?'.http_build_query(['from' => $from->format('Y-m-d\TH:i:s\Z'), 'to' => $to->format('Y-m-d\TH:i:s\Z')]);
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/usage/export{$query}")
            ->assertOk()->assertJsonPath('meta.contract_version', 1)->assertJsonPath('data.0.dns_queries', 11);
        $csv = $this->actingAs($user)->get("/api/domains/{$domain->id}/usage/export{$query}&format=csv")->assertOk();
        $content = $csv->streamedContent();
        $this->assertStringContainsString('contract_version,domain,interval_start', $content);
        $this->assertStringContainsString(',7,70,700,5,11,finalized', $content);
    }

    public function test_admin_rebuild_is_async_bounded_and_coalesced_by_idempotency_key(): void
    {
        Queue::fake();
        [, $domain] = $this->ownedDomain();
        $admin = User::factory()->admin()->create();
        $headers = ['Idempotency-Key' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'];
        $payload = ['domain_id' => $domain->id, 'from' => '2026-07-20T08:00:00Z', 'to' => '2026-07-20T10:00:00Z'];
        $first = $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/usage/rebuild', $payload)->assertAccepted();
        $this->actingAs($admin)->withHeaders($headers)->postJson('/api/admin/usage/rebuild', $payload)->assertAccepted()
            ->assertJsonPath('data.operation_id', $first->json('data.operation_id'));
        Queue::assertPushed(BuildUsageRollups::class, 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'usage.rebuild_requested', 'actor_id' => $admin->id]);

        // A failed rebuild can be retried with its original range.
        $operation = Operation::query()->findOrFail($first->json('data.operation_id'));
        $operation->update(['status' => 'failed', 'error' => 'ClickHouse unavailable']);
        $this->actingAs($admin)->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/admin/operations/{$operation->id}/retry")->assertAccepted();
        Queue::assertPushed(BuildUsageRollups::class, 2);
        $this->assertSame('pending', $operation->refresh()->status);

        $this->actingAs($admin)->withHeaders(['Idempotency-Key' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb'])->postJson('/api/admin/usage/rebuild', ['from' => '2026-07-20T08:30:00Z', 'to' => '2026-07-20T10:00:00Z'])
            ->assertUnprocessable();
    }

    public function test_filament_surfaces_show_scope_range_units_partial_state_and_outage(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $admin = User::factory()->admin()->create();
        Http::fake([
            config('services.clickhouse.url').'*' => Http::response(''),
            'http://vector:9598/metrics' => Http::response(implode("\n", [
                'vector_buffer_byte_size 42',
                'vector_component_discarded_events_total{component_id="clickhouse_edge"} 2',
                'vector_component_errors_total{component_id="clickhouse_edge"} 2',
            ])),
        ]);

        $this->actingAs($user)->get("/app/analytics?domain={$domain->id}")->assertOk()
            ->assertSee($domain->name)
            ->assertDontSee("/api/domains/{$domain->id}/logs", false);
        $filters = ['pageFilters' => ['range' => '24h', 'domains' => [(string) $domain->id]]];
        Livewire::actingAs($user)->test(AnalyticsSummary::class, $filters)->assertSee($domain->name)->assertSee('Requests')->assertSee('provisional');
        Livewire::actingAs($user)->test(AnalyticsUsage::class, $filters)->assertSee('Finalized usage');
        Livewire::actingAs($user)->test(AnalyticsRecentLogs::class, $filters)->assertSee('Recent events');
        $this->actingAs($admin)->get('/admin/telemetry')->assertOk()
            ->assertSee('Apply filters')->assertSee('All domains')->assertSee('All edges')->assertSee('24 hours')->assertDontSee('15 minutes (hourly source)')
            ->assertSeeHtml('class="cdn-filter-select"')
            ->assertSee('Global traffic')->assertSee('Vector metrics available')->assertSee('Finalized through')
            ->assertSee('Buffered data')->assertSee('42 B')->assertSee('Compression savings')->assertSee('Recent logs')
            ->assertSee('Encoding / profile')->assertSee('Fallback')
            ->assertSee('Edge requests')
            ->assertSee('Discarded events since start')->assertSee('Component errors since start')->assertSee('clickhouse_edge')
            ->assertSee('do not add them together')->assertSee('Global usage CSV')
            ->assertDontSee('/api/admin/logs', false);

    }

    public function test_filament_surfaces_label_telemetry_outage_without_failing(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $admin = User::factory()->admin()->create();
        Http::fake([config('services.clickhouse.url').'*' => Http::response('down', 503), 'http://vector:9598/metrics' => Http::response('', 503)]);

        $this->actingAs($user)->get("/app/analytics?domain={$domain->id}")->assertOk()->assertSee('Analytics unavailable')->assertSee('serving continue normally');
        $this->actingAs($admin)->get('/admin/telemetry')->assertOk()->assertSee('ClickHouse unavailable')->assertSee('Traffic serving is independent');
    }

    public function test_a_failed_admin_telemetry_query_keeps_other_sections_visible(): void
    {
        $admin = User::factory()->admin()->create();
        Http::fake([
            config('services.clickhouse.url').'*' => fn ($request) => str_contains($request->body(), 'AS bytes_saved')
                ? Http::response('query exceeded its memory limit', 500)
                : Http::response(''),
            'http://vector:9598/metrics' => Http::response('', 503),
        ]);

        $this->actingAs($admin)->get('/admin/telemetry')
            ->assertOk()
            ->assertSee('Some analytics unavailable')
            ->assertSee('Compression analytics unavailable')
            ->assertSee('No DNS activity was recorded')
            ->assertSee('Finalized usage');
    }

    private function ownedDomain(): array
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'analytics.example.test', 'display_name' => 'Analytics', 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user, ['created_at' => now()]);

        return [$user, $domain];
    }

    public function test_mitigated_requests_are_domain_scoped_filtered_masked_and_name_their_rule(): void
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'mitigated.example', 'display_name' => 'M', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user->id);
        $own = $domain->securityRules()->create(['name' => 'Block admin probes', 'action' => 'block', 'priority' => 10, 'conditions' => [['field' => 'path', 'operator' => 'starts_with', 'value' => '/admin']], 'fingerprint' => 'a']);
        $ruleset = PlatformRuleset::query()->create(['name' => 'Provider rules', 'applies_to_all' => true]);
        $platform = $ruleset->rules()->create(['action' => 'block', 'priority' => 1, 'conditions' => [['field' => 'path', 'operator' => 'equals', 'value' => '/secret']], 'fingerprint' => 'b']);
        $row = fn (string $rule, string $path) => ['occurred_at' => '2026-11-13 10:00:00.000', 'event_id' => (string) Str::uuid(), 'hostname' => 'mitigated.example', 'method' => 'GET', 'path' => $path, 'status' => 403,
            'security_action' => 'block', 'security_reason' => 'custom_rule_block', 'security_rule' => $rule, 'attack_score' => 7, 'country' => 'DE', 'asn' => 64500, 'user_agent' => 'sqlmap/1.7', 'request_id' => 'abc', 'client_ip' => '203.0.113.77'];
        Http::fake([config('services.clickhouse.url').'*' => Http::response(collect([$row("r{$own->id}", '/admin/x'), $row("p{$platform->id}", '/secret'), $row('waf', '/?q=1'), $row('r999999', '/gone')])->map(fn ($item) => json_encode($item))->implode("\n"))]);

        $response = $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?action=blocked&score_max=20&country=DE&asn=64500&path=/a&user_agent=SQLMAP&rule=r{$own->id}&request_id=abc")->assertOk();
        $items = $response->json('data');
        $this->assertSame(['domain', 'platform', 'managed', 'removed'], array_column(array_column($items, 'rule'), 'type'));
        $this->assertSame('Block admin probes', $items[0]['rule']['label']);
        $this->assertSame('Platform ruleset: Provider rules', $items[1]['rule']['label']);
        $this->assertStringNotContainsString('/secret"', json_encode(array_column($items, 'rule')));
        $this->assertSame('203.0.113.0/24', $items[0]['client_ip']);
        $this->assertSame(7, $response->json('meta.retention_days'));
        $this->assertSame(100, $response->json('meta.page_size'));
        $this->assertNull($response->json('meta.next_cursor'));
        $this->assertSame('domain_rule', $items[0]['trace']['stage']);
        $this->assertSame('managed_waf', $items[2]['trace']['stage']);
        $this->assertContains('reputation_band', $items[0]['trace']['unavailable']);
        $this->assertContains('client_key', $items[0]['trace']['unavailable']);
        Http::assertSent(function ($request): bool {
            $query = $request->data() + [];
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return str_contains($request->body(), 'positionCaseInsensitiveUTF8(user_agent') && ($query['param_asn'] ?? null) === '64500' && ($query['param_score_max'] ?? null) === '20' && ($query['param_limit'] ?? null) === '101' && ($query['param_rule'] ?? null) === 'r'.SecurityRule::query()->value('id');
        });

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?score_max=100")->assertUnprocessable();
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?action=everything")->assertUnprocessable();
        $this->actingAs(User::factory()->create())->getJson("/api/domains/{$domain->id}/security/mitigations")->assertNotFound();
    }

    public function test_mitigations_page_by_cursor_and_trace_names_the_stage_and_signals(): void
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'paged.example', 'display_name' => 'P', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user->id);
        $row = fn (int $second) => ['occurred_at' => sprintf('2026-11-13 10:00:%02d.000', $second), 'event_id' => (string) Str::uuid(), 'hostname' => 'paged.example', 'method' => 'GET', 'path' => '/x', 'status' => 429,
            'security_action' => 'block', 'security_reason' => 'custom_rule_rate_limited', 'security_rule' => 'r1', 'shadow_rule' => 'r2,p3', 'request_rule' => '', 'client_key' => '0a1b2c3d4e5f', 'snapshot_sequence' => 812, 'waf_rule_ids' => '942100,941110', 'waf_score' => 0,
            'attack_score' => 0, 'attack_score_sqli' => 4, 'attack_score_xss' => 0, 'attack_score_rce' => 0, 'country' => 'DE', 'asn' => 1, 'user_agent' => 'x', 'request_id' => 'a', 'client_ip' => '2001:db8:1:2::9'];
        $rows = collect(range(1, 3))->map($row);
        Http::fake([config('services.clickhouse.url').'*' => Http::response($rows->map(fn ($item) => json_encode($item))->implode("\n"))]);

        $response = $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?limit=2")->assertOk();
        $this->assertCount(2, $response->json('data'));
        $cursor = $response->json('meta.next_cursor');
        $this->assertNotNull($cursor);
        $trace = $response->json('data.0.trace');
        $this->assertSame('rate_limit', $trace['stage']);
        $this->assertSame(['r2', 'p3'], $trace['shadow_rules']);
        $this->assertSame([942100, 941110], $trace['managed_rule_ids']);
        $this->assertSame(['sqli' => 4], $trace['scores']);
        $this->assertSame('0a1b2c3d4e5f', $trace['client_key']);
        $this->assertSame(812, $trace['snapshot_sequence']);
        $this->assertSame(['reputation_band', 'bot_components', 'platform_datasets'], $trace['unavailable']);
        $this->assertStringNotContainsString('::9', $response->json('data.0.client_ip'));

        $second = $rows->all()[1];
        $next = rtrim(strtr(base64_encode(json_encode(['occurred_at' => $second['occurred_at'], 'event_id' => $second['event_id']])), '+/', '-_'), '=');
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?limit=2&cursor={$next}")->assertOk();
        Http::assertSent(function ($request) use ($second): bool {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);

            return ($query['param_cursor_id'] ?? null) === $second['event_id'] && ($query['param_limit'] ?? null) === '3' && str_contains($request->body(), '(occurred_at, event_id) < ');
        });
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?client_key=0a1b2c3d4e5f")->assertOk();
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'client_key = {client_key:String}'));
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?client_key=203.0.113.9")->assertUnprocessable();
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?cursor=garbage")->assertUnprocessable();
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/security/mitigations?limit=101")->assertUnprocessable();
    }

    public function test_security_views_count_all_requests_by_band_action_country_network_path_and_agent(): void
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'sec-views.example', 'display_name' => 'S', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user->id);
        Http::fake([config('services.clickhouse.url').'*' => Http::response(json_encode(['attack_band' => 1, 'requests' => 10, 'mitigated' => 4]))]);

        foreach (['bands', 'actions', 'countries', 'asns'] as $view) {
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/security/$view")->assertOk()->assertJsonPath('data.0.mitigated', 4);
        }
        // Paths and user agents come from stored request events, so they are limited to 24 hours like the other raw views.
        foreach (['paths', 'agents'] as $view) {
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/security/$view")->assertOk();
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/security/$view?from=".urlencode(now()->subDays(3)->toIso8601String()))->assertUnprocessable();
        }
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/security/bands?from=".urlencode(now()->subDays(3)->toIso8601String()))->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->body(), 'FROM cdnf.security_hourly') && str_contains($request->body(), "sumIf(requests, action != 'allowed')"));
        Http::assertSent(fn ($request) => str_contains($request->body(), 'FROM cdnf.edge_events') && str_contains($request->body(), "event_type = 'request'"));
        $this->actingAs(User::factory()->create())->getJson("/api/domains/{$domain->id}/analytics/security/bands")->assertNotFound();
    }
}
