<?php

namespace Tests\Feature;

use App\Enums\DomainLifecycleState;
use App\Filament\Admin\Pages\Telemetry;
use App\Filament\Domain\Widgets\AnalyticsUsage;
use App\Models\Domain;
use App\Models\UsageRollup;
use App\Models\User;
use App\Support\SystemHealth;
use App\Support\UsageDatabase;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * With the usage tables on their own database, its outage is reporting-only: panels show a bounded state, the API a stable code,
 * and health and metrics say so, while control-plane data keeps working.
 */
class UsageDatabaseOutageTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        UsageDatabase::forgetFailure();
        parent::tearDown();
    }

    private function dedicated(string $database = ':memory:'): void
    {
        config(['database.connections.usage' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => false], 'database.usage_connection' => 'usage']);
        DB::purge('usage');
        UsageDatabase::forgetFailure();
    }

    private function migratedStore(): void
    {
        $this->dedicated();
        Artisan::call('migrate', ['--database' => 'usage', '--path' => 'database/migrations/usage', '--force' => true]);
    }

    private function domain(string $name): Domain
    {
        return Domain::query()->create(['name' => $name, 'display_name' => $name, 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
    }

    private function row(Domain $domain): void
    {
        $start = CarbonImmutable::now('UTC')->startOfHour()->subHours(2);
        UsageRollup::query()->create(['domain_id' => $domain->id, 'interval_start' => $start, 'interval_end' => $start->addHour(), 'granularity' => 'hour', 'requests' => 42, 'bytes_in' => 1, 'bytes_out' => 2, 'status' => 'finalized', 'source_finalized_at' => $start->addHour(), 'domain_name' => $domain->name]);
    }

    public function test_the_domain_page_shows_control_state_and_usage_when_both_answer(): void
    {
        $this->migratedStore();
        $user = User::factory()->create();
        $domain = $this->domain('both.example');
        $domain->users()->attach($user, ['created_at' => now()]);
        $this->row($domain);
        Http::fake();

        Livewire::actingAs($user)->test(AnalyticsUsage::class, ['pageFilters' => ['range' => '24h', 'domains' => [(string) $domain->id]]])
            ->assertSee('42')->assertDontSee('Usage is unavailable');
    }

    public function test_the_domain_page_shows_a_bounded_unavailable_state_when_the_usage_database_is_down(): void
    {
        $this->dedicated('/nonexistent-usage-directory/usage.sqlite');
        $user = User::factory()->create();
        $domain = $this->domain('down.example');
        $domain->users()->attach($user, ['created_at' => now()]);
        Http::fake();

        $this->assertFalse(UsageDatabase::reachable());
        Livewire::actingAs($user)->test(AnalyticsUsage::class, ['pageFilters' => ['range' => '24h', 'domains' => [(string) $domain->id]]])
            ->assertSee('Usage is unavailable')->assertSeeHtml('data-testid="analytics-usage-unavailable"');
        $this->assertSame('down.example', Domain::query()->find($domain->id)->name, 'control-plane fields still read');
    }

    public function test_the_administrator_page_names_the_missing_usage_and_still_renders(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->dedicated('/nonexistent-usage-directory/usage.sqlite');
        $admin = User::factory()->admin()->create();
        Http::fake();

        Livewire::actingAs($admin)->test(Telemetry::class)->assertSee('Usage is unavailable')->assertSee('Finalized usage');
    }

    public function test_the_api_answers_with_a_stable_code_and_other_endpoints_keep_working(): void
    {
        $this->dedicated('/nonexistent-usage-directory/usage.sqlite');
        $admin = User::factory()->admin()->create();
        $domain = $this->domain('api.example');

        $this->actingAs($admin)->getJson("/api/domains/{$domain->id}/usage")->assertStatus(503)->assertJsonPath('code', 'usage_unavailable');
        $this->actingAs($admin)->getJson('/api/admin/usage')->assertStatus(503)->assertJsonPath('code', 'usage_unavailable');
        $this->actingAs($admin)->getJson("/api/domains/{$domain->id}")->assertOk();
    }

    public function test_health_and_metrics_report_the_outage_without_failing(): void
    {
        $this->dedicated('/nonexistent-usage-directory/usage.sqlite');
        config(['services.metrics.token' => 'metrics-test-token']);

        $body = $this->withToken('metrics-test-token')->get('/metrics')->assertOk()->getContent();
        $this->assertStringContainsString('cdnfoundry_usage_database_up 0', $body);
        $this->assertStringNotContainsString('cdnfoundry_usage_coverage_age_seconds', $body);
        $usage = app(SystemHealth::class)->components()['usage'];
        $this->assertSame('degraded', $usage['state'] ?? $usage['status'] ?? null);
    }
}
