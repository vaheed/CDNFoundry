<?php

namespace Tests\Feature;

use App\Http\Controllers\EdgeUsageReportController;
use App\Jobs\BuildUsageRollups;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\UsageCounterProducer;
use App\Models\UsageRollup;
use App\Models\User;
use App\Support\AnalyticsStore;
use App\Support\UsageCounterLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/** Sequenced counter reports: idempotent, gap aware, and never a silent zero. */
class UsageCounterLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 1784534400; // 2026-07-20T08:00:00Z, a multiple of 300

    private function edge(): Edge
    {
        return Edge::query()->create(['name' => 'counter-'.Str::uuid(), 'country_code' => 'DE', 'continent_code' => 'EU', 'enabled' => true, 'registered_at' => now(), 'active_sequence' => 0]);
    }

    private function domain(string $name): Domain
    {
        return Domain::query()->create(['name' => $name, 'display_name' => $name, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now(), 'revision' => 1]);
    }

    private function report(Edge $edge, int $sequence, array $domains, string $generation = 'generation-0001', bool $lost = false, bool $partial = false): array
    {
        return UsageCounterLedger::ingest($edge, 'cell', 'cell-01', $generation, $sequence, self::BASE + ($sequence - 1) * 300, $lost, $partial, $domains);
    }

    private function producer(Edge $edge, string $generation = 'generation-0001'): UsageCounterProducer
    {
        return UsageCounterProducer::query()->where(['edge_id' => $edge->id, 'generation' => $generation])->firstOrFail();
    }

    public function test_a_report_adds_counts_to_a_provisional_hour_with_the_owners_of_that_time(): void
    {
        $edge = $this->edge();
        $domain = $this->domain('counted.example');
        $owner = User::factory()->create();
        $domain->users()->attach($owner->id);

        $this->report($edge, 1, [(string) $domain->id => ['r' => 10, 'bi' => 100, 'bo' => 5000, 'ch' => 4, 'cb' => 2000, 'or' => 6, 'm' => 1]]);
        $this->report($edge, 2, [(string) $domain->id => ['r' => 5, 'bo' => 1000]]);

        $row = UsageRollup::query()->where('domain_id', $domain->id)->sole();
        $this->assertSame('provisional', $row->status);
        $this->assertSame([15, 100, 6000, 4, 2000, 6, 1], [$row->counted_requests, $row->counted_bytes_in, $row->counted_bytes_out, $row->counted_cache_hits, $row->counted_cache_bytes, $row->counted_origin_requests, $row->counted_mitigations]);
        $this->assertSame([0, 0], [$row->requests, $row->bytes_out], 'the analytics path is untouched');
        $this->assertSame([$owner->id], $row->owner_user_ids);
        $this->assertSame('counted.example', $row->domain_name);
    }

    public function test_a_duplicate_report_changes_nothing_and_a_reordered_one_fills_its_gap(): void
    {
        $edge = $this->edge();
        $domain = $this->domain('order.example');
        $key = (string) $domain->id;

        $this->report($edge, 1, [$key => ['r' => 1]]);
        $this->assertSame('duplicate', $this->report($edge, 1, [$key => ['r' => 1]])['status']);
        $this->report($edge, 3, [$key => ['r' => 100]]);
        $producer = $this->producer($edge);
        $this->assertSame([[2, 2]], $producer->open_gaps);
        $this->assertSame([1, 3], [$producer->last_contiguous_sequence, $producer->highest_sequence]);

        $this->report($edge, 2, [$key => ['r' => 10]]);
        $this->assertSame('duplicate', $this->report($edge, 2, [$key => ['r' => 10]])['status']);

        $producer->refresh();
        $this->assertSame([], $producer->open_gaps);
        $this->assertSame([3, 3], [$producer->last_contiguous_sequence, $producer->highest_sequence]);
        $this->assertSame(111, UsageRollup::query()->where('domain_id', $domain->id)->sole()->counted_requests);
    }

    public function test_the_first_report_of_a_generation_may_start_late_and_its_earlier_buckets_are_a_gap(): void
    {
        $edge = $this->edge();
        $this->report($edge, 4, []);

        $producer = $this->producer($edge);
        $this->assertSame([[1, 3]], $producer->open_gaps);
        $this->assertSame(0, $producer->last_contiguous_sequence);
        $this->assertSame(self::BASE, $producer->first_bucket_start->getTimestamp());
    }

    public function test_a_new_generation_closes_the_previous_one_and_its_open_gaps_become_lost_intervals(): void
    {
        $edge = $this->edge();
        $this->report($edge, 1, []);
        $this->report($edge, 4, []);

        UsageCounterLedger::ingest($edge, 'cell', 'cell-01', 'generation-0002', 1, self::BASE + 3600, false, false, []);

        $old = $this->producer($edge);
        $this->assertNotNull($old->closed_at);
        $this->assertSame([], $old->open_gaps);
        $this->assertSame([[self::BASE + 300, self::BASE + 900]], $old->lost_intervals);
        $this->assertNull($this->producer($edge, 'generation-0002')->closed_at);
    }

    public function test_a_lost_marker_fills_its_sequence_without_counts_and_records_the_interval(): void
    {
        $edge = $this->edge();
        $domain = $this->domain('lost.example');
        $key = (string) $domain->id;
        $this->report($edge, 1, [$key => ['r' => 7]]);
        $this->report($edge, 3, [$key => ['r' => 9]]);

        $this->report($edge, 2, [$key => ['r' => 999]], lost: true);
        $this->report($edge, 4, [$key => ['r' => 1]], partial: true);

        $producer = $this->producer($edge);
        $this->assertSame([], $producer->open_gaps);
        $this->assertSame([[self::BASE + 300, self::BASE + 600], [self::BASE + 900, self::BASE + 1200]], $producer->lost_intervals);
        $this->assertSame(17, UsageRollup::query()->where('domain_id', $domain->id)->sole()->counted_requests, 'a lost marker adds nothing and a partial bucket still counts');
    }

    public function test_the_ledger_never_holds_more_than_its_bounds_and_gives_up_the_oldest_gap_as_lost(): void
    {
        $edge = $this->edge();
        $this->report($edge, 1, []);
        for ($sequence = 3; $sequence <= 2 * UsageCounterLedger::MAXIMUM_GAPS + 5; $sequence += 2) {
            $this->report($edge, $sequence, []);
        }

        $producer = $this->producer($edge);
        $this->assertCount(UsageCounterLedger::MAXIMUM_GAPS, $producer->open_gaps);
        $this->assertSame([[self::BASE + 300, self::BASE + 600]], array_slice($producer->lost_intervals, 0, 1));
        $this->assertSame('duplicate', $this->report($edge, 2, [])['status'], 'a sequence given up as lost is never filled later');
    }

    public function test_a_report_that_does_not_match_its_generation_is_refused(): void
    {
        $edge = $this->edge();
        $this->report($edge, 1, []);

        $this->expectException(InvalidArgumentException::class);
        UsageCounterLedger::ingest($edge, 'cell', 'cell-01', 'generation-0001', 2, self::BASE + 900, false, false, []);
    }

    public function test_counts_for_an_unknown_domain_are_kept_as_unattributed_not_dropped(): void
    {
        $edge = $this->edge();

        UsageCounterLedger::ingest($edge, 'cell', 'cell-01', 'generation-0001', 1, self::BASE, false, false, ['999999' => ['r' => 3, 'bo' => 30]], ['r' => 2]);

        $this->assertSame(0, UsageRollup::query()->count());
        $this->assertDatabaseHas('usage_counter_unattributed', ['requests' => 5, 'bytes_out' => 30]);
    }

    public function test_the_analytics_build_after_a_counter_created_hour_is_a_first_build_not_a_correction(): void
    {
        $edge = $this->edge();
        $domain = $this->domain('first.example');
        $this->report($edge, 1, [(string) $domain->id => ['r' => 10]]);
        Http::fake([config('services.clickhouse.url').'*' => fn () => Http::response(json_encode(['domain_id' => $domain->id, 'requests' => 10, 'bytes_in' => 1, 'bytes_out' => 2, 'cache_hits' => 0, 'dns_queries' => 0]))]);

        $start = CarbonImmutable::createFromTimestampUTC(self::BASE);
        (new BuildUsageRollups($start->toIso8601String(), $start->addHour()->toIso8601String()))->handle(app(AnalyticsStore::class));

        $row = UsageRollup::query()->where('domain_id', $domain->id)->sole();
        $this->assertSame('finalized', $row->status);
        $this->assertNull($row->corrections);
        $this->assertSame([10, 10], [$row->requests, $row->counted_requests]);
    }

    public function test_the_endpoint_answers_every_report_so_the_agent_can_drop_it_from_its_journal(): void
    {
        $edge = $this->edge();
        $domain = $this->domain('endpoint.example');
        $good = ['cell' => 'cell-01', 'generation' => 'generation-0001', 'sequence' => 1, 'bucket_start' => self::BASE, 'domains' => [(string) $domain->id => ['r' => 4]]];
        $request = Request::create('/edge/v1/usage/reports', 'POST', ['reports' => [
            $good, $good,
            [...$good, 'sequence' => 2, 'bucket_start' => self::BASE + 300, 'domains' => [(string) $domain->id => ['r' => -1]]],
            [...$good, 'sequence' => 3, 'bucket_start' => self::BASE + 7],
            ['cell' => 'cell-99'],
        ]]);
        $request->attributes->set('edge', $edge);

        $results = app(EdgeUsageReportController::class)->store($request)->getData(true)['data']['results'];

        $this->assertSame(['accepted', 'duplicate', 'rejected', 'rejected', 'rejected'], array_column($results, 'result'));
        $this->assertSame(4, UsageRollup::query()->where('domain_id', $domain->id)->sole()->counted_requests);
    }
}
