<?php

namespace Tests\Feature;

use App\Enums\DomainLifecycleState;
use App\Filament\Domain\Widgets\Concerns\AnalyticsFilterOptions;
use App\Models\Domain;
use App\Models\User;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** One range rule for rollup reads: a range covers every whole hour that overlaps it, on the API, the panel and Grafana. */
class AnalyticsRangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_range_covers_the_whole_hours_it_overlaps_and_an_aligned_end_stays(): void
    {
        $cases = [
            ['2026-12-01 22:37:10', '2026-12-02 22:20:00', '2026-12-01 22:00:00', '2026-12-02 23:00:00'],
            ['2026-12-01 20:10:00', '2026-12-01 20:50:00', '2026-12-01 20:00:00', '2026-12-01 21:00:00'],
            ['2026-12-01 20:00:00', '2026-12-01 22:00:00', '2026-12-01 20:00:00', '2026-12-01 22:00:00'],
            // A start in a +05:30 display timezone is never on a UTC hour.
            ['2026-12-01 18:30:00', '2026-12-02 18:30:00', '2026-12-01 18:00:00', '2026-12-02 19:00:00'],
        ];
        foreach ($cases as [$from, $to, $expectedFrom, $expectedTo]) {
            $range = AnalyticsStore::coveringHours(CarbonImmutable::parse($from, 'UTC'), CarbonImmutable::parse($to, 'UTC'));
            $this->assertSame([$expectedFrom, $expectedTo], [$range['from']->format('Y-m-d H:i:s'), $range['to']->format('Y-m-d H:i:s')], "{$from} to {$to}");
        }
    }

    public function test_the_api_reads_the_covering_hours_and_reports_them_beside_the_requested_times(): void
    {
        CarbonImmutable::setTestNow('2026-12-03 12:00:00');
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'range.example.test', 'display_name' => 'Range', 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user, ['created_at' => now()]);
        Http::fake([config('services.clickhouse.url').'*' => Http::response('')]);

        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/summary?from=2026-12-01T20:10:00Z&to=2026-12-01T20:50:00Z")->assertOk()
            ->assertJsonPath('meta.from', '2026-12-01T20:10:00+00:00')->assertJsonPath('meta.to', '2026-12-01T20:50:00+00:00')
            ->assertJsonPath('meta.effective_from', '2026-12-01T20:00:00+00:00')->assertJsonPath('meta.effective_to', '2026-12-01T21:00:00+00:00')
            ->assertJsonPath('meta.resolution', 'hour');

        // A window inside one hour used to count nothing; it now reads the hour that holds it.
        Http::assertSent(function ($request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->body(), 'FROM cdnf.edge_hourly')
                && $query['param_from'] === '2026-12-01 20:00:00.000000' && $query['param_to'] === '2026-12-01 21:00:00.000000';
        });
    }

    public function test_the_api_and_the_panel_share_one_longest_range(): void
    {
        CarbonImmutable::setTestNow('2026-12-03 12:00:00');
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'long.example.test', 'display_name' => 'Long', 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user, ['created_at' => now()]);
        Http::fake([config('services.clickhouse.url').'*' => Http::response('')]);

        $this->assertSame(90, AnalyticsFilterOptions::MAX_RANGE_DAYS);
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/summary?from=2026-09-04T12:00:00Z&to=2026-12-03T12:00:00Z")->assertOk();
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/analytics/summary?from=2026-09-03T11:00:00Z&to=2026-12-03T12:00:00Z")->assertUnprocessable();
    }
}
