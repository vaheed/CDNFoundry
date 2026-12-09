<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AdminDashboard;
use App\Models\DnsCluster;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\GrafanaExploreUrl;
use App\Support\SystemHealth;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\TestCase;

class FilamentPanelAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_compiled_view_directory_exists_and_is_writable(): void
    {
        $compiledViewPath = config('view.compiled');

        $this->assertDirectoryExists($compiledViewPath);
        $this->assertDirectoryIsWritable($compiledViewPath);
        if (function_exists('posix_geteuid')) {
            $this->assertSame((string) posix_geteuid(), basename($compiledViewPath));
        }
    }

    public function test_guests_are_sent_to_the_correct_panel_login(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/app')->assertRedirect('/app/login');
    }

    public function test_each_user_type_can_access_only_its_panel(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        foreach ([1, 2] as $index) {
            DnsCluster::query()->create([
                'name' => "dashboard-dns-{$index}",
                'location' => "test-{$index}",
                'enabled' => $index === 1,
                'api_url' => "http://dashboard-dns-{$index}.test",
                'api_key' => "dashboard-secret-{$index}",
                'nameservers' => ["ns1.dashboard-{$index}.test", "ns2.dashboard-{$index}.test"],
                'last_health_status' => 'healthy',
            ]);
        }

        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertSee('Overview')
            ->assertSee('Needs attention')->assertSee('Service is degraded')
            ->assertDontSee('Investigation context');
        $this->actingAs($admin)->get('/app')->assertRedirect('/admin');
        $this->actingAs($user)->get('/app')->assertOk()->assertSee('Start serving a domain')->assertDontSee('Your domains');
        $this->actingAs($user)->get('/admin')->assertForbidden();
    }

    public function test_dashboard_queue_lanes_include_ready_reserved_delayed_and_total_work(): void
    {
        $redis = Mockery::mock();
        $lanes = count(SystemHealth::QUEUES);
        $redis->shouldReceive('llen')->times($lanes)->andReturnUsing(
            fn (string $key): int => $key === 'queues:interactive' ? 2 : 0,
        );
        $redis->shouldReceive('zcard')->times($lanes * 2)->andReturnUsing(
            fn (string $key): int => $key === 'queues:interactive:reserved' || $key === 'queues:interactive:delayed' ? 1 : 0,
        );
        $redis->shouldReceive('lindex')->once()->with('queues:interactive', 0)->andReturn(json_encode([
            'pushedAt' => now()->subSeconds(20)->timestamp,
        ], JSON_THROW_ON_ERROR));
        Redis::shouldReceive('connection')->times($lanes)->andReturn($redis);

        $lanes = (new AdminDashboard)->getQueueStateProperty();
        $interactive = collect($lanes)->firstWhere('key', 'interactive');

        $this->assertSame([
            'depth' => 4,
            'ready' => 2,
            'reserved' => 1,
            'delayed' => 1,
            'oldest' => 'Oldest 20s',
            'tone' => 'warning',
        ], collect($interactive)->only(['depth', 'ready', 'reserved', 'delayed', 'oldest', 'tone'])->all());
    }

    public function test_a_lane_holding_only_delayed_or_reserved_jobs_reports_no_waiting_age(): void
    {
        $redis = Mockery::mock();
        $lanes = count(SystemHealth::QUEUES);
        $redis->shouldReceive('llen')->times($lanes)->andReturn(0);
        $redis->shouldReceive('zcard')->times($lanes * 2)->andReturnUsing(
            fn (string $key): int => $key === 'queues:dns:delayed' ? 3 : 0,
        );
        $redis->shouldNotReceive('lindex');
        Redis::shouldReceive('connection')->times($lanes)->andReturn($redis);

        $dns = app(SystemHealth::class)->queues()['dns'];

        $this->assertSame(3, $dns['depth']);
        $this->assertSame(0, $dns['oldest_job_age_seconds']);
        $this->assertSame('healthy', $dns['status']);
    }

    public function test_both_panels_register_the_compiled_shared_theme(): void
    {
        $theme = 'resources/css/filament/shared/theme.css';

        $this->assertSame($theme, Filament::getPanel('admin')->getViteTheme());
        $this->assertSame($theme, Filament::getPanel('app')->getViteTheme());
        $this->assertFileExists(public_path('build/manifest.json'));
        $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey($theme, $manifest);
    }

    public function test_control_plane_pages_use_the_documentation_favicon(): void
    {
        $favicon = asset('favicon.svg');

        $this->assertSame($favicon, Filament::getPanel('admin')->getFavicon());
        $this->assertSame($favicon, Filament::getPanel('app')->getFavicon());
        $this->assertFileEquals(base_path('../docs/public/favicon.svg'), public_path('favicon.svg'));
        $this->get('/')->assertOk()->assertSee('href="'.$favicon.'"', false);
    }

    public function test_administrator_can_open_edge_gateway_status_and_domain_user_cannot(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $edge = Edge::query()->create([
            'name' => 'gateway-ui-edge',
            'country_code' => 'IR',
            'continent_code' => 'AS',
            'registered_at' => now(),
            'last_heartbeat_at' => now(),
            'runtime_versions_reported_at' => now(),
            'runtime_versions' => [
                'gateway' => 'registry.example/gateway@sha256:'.str_repeat('a', 64),
                'agent' => 'registry.example/agent@sha256:'.str_repeat('b', 64),
                'normal_cell' => 'registry.example/runtime@sha256:'.str_repeat('c', 64),
                'waf_cell' => 'registry.example/runtime@sha256:'.str_repeat('d', 64),
            ],
            'active_sequence' => 42,
            'capacity' => [
                'listener_ready' => true,
                'gateway' => [
                    'ready' => true,
                    'active_revision' => 42,
                    'listeners' => 2,
                    'routes' => 20,
                    'connections_active' => 1,
                    'errors' => 0,
                    'candidate_rejections' => 0,
                ],
            ],
        ]);

        $this->actingAs($admin)->get("/admin/edges/{$edge->id}")
            ->assertOk()
            ->assertSee('Gateway map revision')
            ->assertSee('Gateway listeners')
            ->assertSee('Gateway routes')
            ->assertSee('Gateway rejected candidates')
            ->assertSee('Current runtime versions')
            ->assertSee('registry.example/gateway@sha256:'.str_repeat('a', 64))
            ->assertSee('No rollout pending');
        $this->actingAs($admin)->get('/admin/edges')
            ->assertOk()
            ->assertSee('Version report')
            ->assertSee('Version drift')
            ->assertSee('Aligned');
        $this->actingAs($user)->get("/admin/edges/{$edge->id}")->assertForbidden();
    }

    public function test_disabled_users_cannot_access_either_panel(): void
    {
        $disabledAdmin = User::factory()->admin()->disabled()->create();
        $disabledUser = User::factory()->disabled()->create();

        $this->actingAs($disabledAdmin)->get('/admin')->assertForbidden();
        $this->actingAs($disabledUser)->get('/app')->assertForbidden();
    }

    public function test_live_logs_navigation_opens_configured_explore_for_administrators(): void
    {
        $admin = User::factory()->admin()->create();
        config()->set('services.grafana.explore_url', 'https://grafana.example.test/explore?left=loki');
        $url = app(GrafanaExploreUrl::class)->operationalLogs(config('services.grafana.explore_url'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $panes = json_decode($query['panes'], true, flags: JSON_THROW_ON_ERROR);
        $pane = $panes['cdnfoundry'];

        $this->assertSame('1', $query['schemaVersion']);
        $this->assertArrayNotHasKey('left', $query);
        $this->assertSame('loki', $pane['datasource']);
        $this->assertSame('{environment=~"production|development"} | json', $pane['queries'][0]['expr']);
        $this->assertSame(['from' => 'now-1h', 'to' => 'now'], $pane['range']);

        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertSee('Live operational logs')
            ->assertSee('href="'.e($url).'"', false)
            ->assertSee('target="_blank"', false);
    }

    public function test_visible_dns_forms_use_grouped_sections_and_correct_acronym_labels(): void
    {
        $admin = User::factory()->admin()->create();
        $cluster = DnsCluster::query()->create([
            'name' => 'label-test',
            'location' => 'local',
            'enabled' => false,
            'api_url' => 'http://pdns-auth:8081',
            'api_key' => 'test-api-key',
            'server_id' => 'localhost',
            'nameservers' => ['ns1.example.test', 'ns2.example.test'],
            'capacity_zones' => 100,
        ]);

        $this->actingAs($admin)->get('/admin/system-dns-identity')->assertOk()
            ->assertSee('Public DNS identity')
            ->assertSee('Authoritative nameservers')
            ->assertSee('SOA and TTL policy')
            ->assertSee('SOA primary')
            ->assertSee('IPv4');
        $this->actingAs($admin)->get("/admin/dns-clusters/{$cluster->id}/edit")->assertOk()
            ->assertSee('Cluster connection')
            ->assertSee('API URL')
            ->assertSee('Server ID')
            ->assertSee('Zone capacity');
    }

    public function test_live_logs_navigation_is_absent_from_the_domain_panel(): void
    {
        $user = User::factory()->create();
        config()->set('services.grafana.explore_url', 'https://grafana.example.test/explore?left=loki');

        $this->actingAs($user)->get('/app')->assertOk()->assertDontSee('Live operational logs');
    }

    public function test_platform_setting_overrides_the_optional_grafana_environment_default(): void
    {
        $admin = User::factory()->admin()->create();
        config()->set('services.grafana.explore_url', 'https://environment-grafana.example.test/explore');
        $setting = SystemSetting::query()->findOrFail('observability');
        $setting->update(['values' => ['grafana_explore_url' => 'https://admin-grafana.example.test/explore']]);

        $url = app(GrafanaExploreUrl::class)->configuredOperationalLogs();
        $this->assertStringStartsWith('https://admin-grafana.example.test/explore?', $url);
        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertSee('href="'.e($url).'"', false)
            ->assertDontSee('environment-grafana.example.test');

        $this->actingAs($admin)->get('/admin/platform-settings')->assertOk()
            ->assertSee('Observability links')
            ->assertSee('Grafana Explore URL')
            ->assertSee('https://admin-grafana.example.test/explore');
    }

    public function test_live_logs_navigation_is_hidden_when_unconfigured(): void
    {
        $admin = User::factory()->admin()->create();

        config()->set('services.grafana.explore_url', null);
        $this->actingAs($admin)->get('/admin')->assertOk()->assertDontSee('Live operational logs');
    }

    public function test_administrator_operational_pages_render_and_domain_users_cannot_open_them(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();

        foreach (['/admin/users', '/admin/domains', '/admin/dns-clusters', '/admin/edges', '/admin/edge-pools', '/admin/operations', '/admin/audit-logs', '/admin/system-dns-identity', '/admin/platform-settings', '/admin/telemetry', '/admin/tokens', '/admin/profile'] as $path) {
            $this->actingAs($admin)->get($path)->assertOk();
            $this->actingAs($user)->get($path)->assertForbidden();
        }

        $this->actingAs($user)->get('/app/tokens')->assertOk();
        $this->actingAs($user)->get('/app/profile')->assertOk();
    }

    public function test_domain_resource_is_scoped_to_assignments_in_the_user_panel(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'example.test', 'display_name' => 'example.test', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user);

        $this->actingAs($user)->get('/app/domains')->assertOk();
        $this->actingAs($user)->get("/app/domains/{$domain->id}")->assertOk();
        $this->actingAs($other)->get("/app/domains/{$domain->id}")->assertNotFound();
    }

    public function test_domain_dashboard_lists_only_assigned_recent_domains(): void
    {
        $user = User::factory()->create();
        $assigned = Domain::query()->create(['name' => 'assigned-dashboard.example.test', 'display_name' => 'Assigned dashboard domain', 'nameservers_verified_at' => now()]);
        $unassigned = Domain::query()->create(['name' => 'private-dashboard.example.test', 'display_name' => 'Private dashboard domain', 'nameservers_verified_at' => now()]);
        $assigned->users()->attach($user);

        $this->actingAs($user)
            ->get('/app')
            ->assertOk()
            ->assertSee($assigned->display_name)
            ->assertDontSee($unassigned->display_name);
    }

    public function test_domain_dashboard_shows_traffic_what_needs_attention_and_each_domain(): void
    {
        $user = User::factory()->create();
        $pending = Domain::query()->create(['name' => 'pending-dashboard.example.test', 'display_name' => 'Pending dashboard domain', 'waf_profile' => 'balanced']);
        $attacked = Domain::query()->create(['name' => 'attacked-dashboard.example.test', 'display_name' => 'Attacked dashboard domain', 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $attacked->forceFill(['incident_started_at' => now(), 'incident_expires_at' => now()->addHour()])->save();
        $pending->users()->attach($user);
        $attacked->users()->attach($user);
        Http::fake([config('services.clickhouse.url').'*' => Http::response('', 500)]);

        $this->actingAs($user)->get('/app')->assertOk()
            ->assertSee('Your domains')->assertSee('Pending dashboard domain')->assertSee('Recommended')
            ->assertSee('Traffic figures are unavailable')
            ->assertSee('Needs attention')->assertSee('Nameservers are not verified')->assertSee('Under attack mode is on')
            ->assertSeeInOrder(['Under attack mode is on', 'Nameservers are not verified']);
    }

    public function test_domain_view_relation_managers_are_mutable_in_both_panels(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'mutable.example.test', 'display_name' => 'mutable.example.test', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user);

        $this->assertFalse(Filament::getPanel('admin')->hasReadOnlyRelationManagersOnResourceViewPagesByDefault());
        $this->assertFalse(Filament::getPanel('app')->hasReadOnlyRelationManagersOnResourceViewPagesByDefault());
        $this->actingAs($admin)->get("/admin/domains/{$domain->id}")->assertOk();
        $this->actingAs($user)->get("/app/domains/{$domain->id}")->assertOk();
    }

    public function test_domain_view_renders_structured_proxy_settings_without_treating_each_value_as_an_entry(): void
    {
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create([
            'name' => 'proxy-settings.example.test',
            'display_name' => 'Proxy settings example',
            'nameservers_verified_at' => now(),
            'proxy_settings' => [
                'enabled' => true,
                'redirect_https' => false,
                'http_versions' => ['1.1', '2'],
                'retry_count' => 0,
                'maintenance' => null,
            ],
        ]);

        $this->actingAs($admin)
            ->get("/admin/domains/{$domain->id}")
            ->assertOk()
            ->assertSee('HTTP/1.1 + HTTP/2')
            ->assertSee('HTTPS redirect off');
    }

    public function test_horizon_is_available_only_to_active_administrators(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $disabledAdmin = User::factory()->admin()->disabled()->create();

        $this->actingAs($admin)->get('/horizon')->assertOk();
        $this->actingAs($user)->get('/horizon')->assertForbidden();
        $this->actingAs($disabledAdmin)->get('/horizon')->assertForbidden();
    }

    public function test_the_horizon_dashboard_runs_under_the_content_security_policy(): void
    {
        $response = $this->actingAs(User::factory()->admin()->create())->get('/horizon')->assertOk();

        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/script-src [^;]*'nonce-([^']+)'/", $policy, $match), $policy);
        $html = $response->getContent();
        // Horizon writes its whole script inline. Without the nonce the policy blocks it and the page stays blank.
        $this->assertStringContainsString('<script type="module" nonce="'.$match[1].'">', $html);
        $this->assertStringContainsString('<style data-scheme="light" nonce="'.$match[1].'">', $html);
    }
}
