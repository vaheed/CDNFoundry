<?php

namespace Tests\Feature;

use App\Enums\DomainLifecycleState;
use App\Filament\Domain\Widgets\AnalyticsDiagnosis;
use App\Models\Domain;
use App\Models\User;
use App\Support\EdgeLogRow;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Guards the scope, bounds, and shape of the cache and origin tables a domain user reads. The numbers themselves are
 * qualified on a real ClickHouse by tests/e2e/analytics_diagnosis.py.
 */
class AnalyticsDiagnosisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.clickhouse.url' => 'http://clickhouse.test']);
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function focuses(): array
    {
        return ['cache' => ['cache', ['outcomes', 'hostnames', 'paths']], 'origin' => ['origin', ['failures', 'reasons', 'slowest', 'failed_paths']]];
    }

    #[DataProvider('focuses')]
    public function test_every_query_of_a_focus_is_scoped_to_the_domain(string $focus, array $tables): void
    {
        [$user, $domain] = $this->ownedDomain('mine.example.test');
        Http::fake(['clickhouse.test*' => Http::response('')]);

        $response = $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/diagnosis?focus={$focus}")->assertOk();

        $this->assertSame($tables, array_column($response->json('data'), 'key'));
        $this->assertCount(count($tables), Http::recorded());
        foreach (Http::recorded() as [$request]) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            // The path rankings read the window twice, and both reads carry the scope.
            $this->assertSame(substr_count($request->body(), 'FROM cdnf.'), substr_count($request->body(), 'domain_id = {domain_id:UInt64}'), $request->body());
            $this->assertSame($domain->id, (int) $query['param_domain_id']);
            $this->assertStringContainsString('LIMIT 15', $request->body());
        }
    }

    public function test_raw_tables_read_at_most_the_last_24_hours_of_a_long_range(): void
    {
        $this->travelTo('2026-12-09 12:00:00');
        [$user, $domain] = $this->ownedDomain('mine.example.test');
        Http::fake(['clickhouse.test*' => Http::response('')]);

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/diagnosis?focus=cache&from=2026-12-02T12:00:00Z&to=2026-12-09T12:00:00Z")
            ->assertOk()->assertJsonPath('meta.events_from', '2026-12-08T12:00:00+00:00');

        foreach (Http::recorded() as [$request]) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $raw = str_contains($request->body(), 'cdnf.edge_events');
            $this->assertStringStartsWith($raw ? '2026-12-08 12:00:00' : '2026-12-02 12:00:00', $query['param_from'], $request->body());
        }
    }

    public function test_the_api_refuses_other_domains_and_other_focuses(): void
    {
        [$user, $domain] = $this->ownedDomain('mine.example.test');
        [, $other] = $this->ownedDomain('theirs.example.test');
        Http::fake(['clickhouse.test*' => Http::response('')]);

        $this->actingAs($user)->getJson("/api/domains/{$other->id}/analytics/diagnosis?focus=cache")->assertNotFound();
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/diagnosis?focus=traffic")->assertUnprocessable();
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/diagnosis")->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_the_card_never_queries_a_domain_the_user_is_not_assigned_to(): void
    {
        [$user, $domain] = $this->ownedDomain('mine.example.test');
        [, $other] = $this->ownedDomain('theirs.example.test');
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Http::fake(['clickhouse.test*' => Http::response('')]);

        // A forged filter naming the other domain leaves nothing in scope.
        Livewire::withoutLazyLoading()->actingAs($user)->test(AnalyticsDiagnosis::class, ['pageFilters' => ['range' => '24h', 'domains' => [(string) $other->id]]])
            ->assertSee('Nothing was recorded for these domains');
        Http::assertNothingSent();

        Livewire::withoutLazyLoading()->actingAs($user)->test(AnalyticsDiagnosis::class, ['pageFilters' => ['range' => '24h']])->call('selectTab', 'origin');
        Http::assertSent(function (Request $request) use ($domain): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['param_domain_ids'] === "[{$domain->id}]" && str_contains($request->body(), 'domain_id IN {domain_ids:Array(UInt64)}');
        });
        foreach (Http::recorded() as [$request]) {
            $this->assertStringContainsString('domain_id IN {domain_ids:Array(UInt64)}', $request->body());
            $this->assertStringNotContainsString('edge_id', $request->body());
        }
    }

    public function test_the_card_shows_words_for_stored_codes_and_survives_an_outage(): void
    {
        [$user] = $this->ownedDomain('mine.example.test');
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Http::fakeSequence('clickhouse.test*')
            ->push(json_encode(['cache_status' => 'MISS', 'requests' => '3', 'bytes_out' => '2048'])."\n".json_encode(['cache_status' => '', 'requests' => '1', 'bytes_out' => '0']))
            ->push('')->push('')
            ->whenEmpty(Http::response('', 500));

        Livewire::withoutLazyLoading()->actingAs($user)->test(AnalyticsDiagnosis::class, ['pageFilters' => ['range' => '24h']])
            ->assertSee('Miss')->assertSee('75.0%')->assertSee('Not looked up')->assertSee('2.0 KiB')
            ->call('selectTab', 'origin')->assertSee('These details could not be loaded.')->assertDontSee('Slowest origins');
    }

    public function test_origin_attempts_read_as_words(): void
    {
        $this->assertSame('504 Gateway timeout', EdgeLogRow::originError('504'));
        $this->assertSame('502 Bad gateway, then 200', EdgeLogRow::originError('502, 200'));
        $this->assertSame('Connect timeout', EdgeLogRow::originError('connect_timeout'));
    }

    /** @return array{0: User, 1: Domain} */
    private function ownedDomain(string $name): array
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => $name, 'display_name' => $name, 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user, ['created_at' => now()]);

        return [$user, $domain];
    }
}
