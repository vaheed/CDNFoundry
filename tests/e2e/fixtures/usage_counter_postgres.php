<?php

/**
 * Scenario for tests/e2e/usage_counter_ledger_postgres.py, run inside the core image against a disposable PostgreSQL.
 * Modes: seed, ingest <shuffle-seed>, verify. Prints one JSON object.
 */

use App\Models\Domain;
use App\Models\Edge;
use App\Models\UsageCounterProducer;
use App\Models\UsageRollup;
use App\Support\UsageCounterLedger;
use App\Support\UsageCounterReconciler;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

const BASE = 1784534400; // 2026-07-20T08:00:00Z
$mode = $argv[1] ?? '';
$edge = Edge::query()->where('name', 'ledger-edge')->first();

if ($mode === 'seed') {
    $edge = Edge::query()->create(['name' => 'ledger-edge', 'country_code' => 'DE', 'continent_code' => 'EU', 'enabled' => true, 'registered_at' => now(), 'active_sequence' => 0]);
    foreach (['a.example', 'b.example'] as $name) {
        Domain::query()->create(['name' => $name, 'display_name' => $name, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now(), 'revision' => 1]);
    }
    // The analytics path built the hour from ClickHouse: the totals the counters below must agree with.
    $hour = CarbonImmutable::createFromTimestampUTC(BASE);
    foreach (Domain::query()->orderBy('id')->get() as $index => $domain) {
        UsageRollup::query()->create(['domain_id' => $domain->id, 'interval_start' => $hour, 'interval_end' => $hour->addHour(), 'granularity' => 'hour', 'requests' => 1200 * ($index + 1),
            'bytes_in' => 12000 * ($index + 1), 'bytes_out' => 120000 * ($index + 1), 'cache_hits' => 600 * ($index + 1), 'status' => 'finalized', 'source_finalized_at' => now(), 'domain_name' => $domain->name]);
    }
    echo json_encode(['edge' => $edge->id]);

    return;
}

$domains = Domain::query()->orderBy('id')->pluck('id')->all();
if ($mode === 'ingest') {
    mt_srand((int) ($argv[2] ?? 1));
    // Twelve buckets, each reported twice, in a different random order by every process: duplicates and reordering at once.
    $sequences = array_merge(range(1, 12), range(1, 12));
    shuffle($sequences);
    $results = [];
    foreach ($sequences as $sequence) {
        $counts = [];
        foreach ($domains as $index => $id) {
            $counts[(string) $id] = ['r' => 100 * ($index + 1), 'bi' => 1000 * ($index + 1), 'bo' => 10000 * ($index + 1), 'ch' => 50 * ($index + 1)];
        }
        for ($try = 0; $try < 5; $try++) {
            try {
                $results[] = UsageCounterLedger::ingest($edge, 'cell', 'cell-01', 'generation-0001', $sequence, BASE + ($sequence - 1) * 300, false, false, $counts)['status'];
                break;
            } catch (Illuminate\Database\QueryException $exception) {
                // A deadlock or serialization failure is retried by the agent on its next send; the test retries the same report.
                if ($try === 4) {
                    throw $exception;
                }
                usleep(50000);
            }
        }
    }
    echo json_encode(['accepted' => count(array_keys($results, 'accepted')), 'duplicate' => count(array_keys($results, 'duplicate'))]);

    return;
}

// verify
$producer = UsageCounterProducer::query()->where('edge_id', $edge->id)->sole();
$summary = UsageCounterReconciler::hour(CarbonImmutable::createFromTimestampUTC(BASE));
$rows = UsageRollup::query()->where('granularity', 'hour')->orderBy('domain_id')->get();
$constraint = null;
try {
    DB::table('usage_counter_producers')->where('id', $producer->id)->update(['open_gaps' => json_encode(array_fill(0, 65, [1, 1]))]);
} catch (Illuminate\Database\QueryException $exception) {
    $constraint = str_contains($exception->getMessage(), 'usage_counter_producers_gaps_check');
}
// The unattributed lost-on-compaction path and the metrics query run on PostgreSQL too.
$disagreeing = UsageRollup::query()->where('granularity', 'hour')->where('reconciliation->state', 'disagreed')->count();
$agreed = UsageRollup::query()->where('granularity', 'hour')->where('reconciliation->state', 'agreed')->count();
echo json_encode([
    'producer' => ['highest' => $producer->highest_sequence, 'contiguous' => $producer->last_contiguous_sequence, 'gaps' => $producer->open_gaps, 'lost' => $producer->lost_intervals],
    'summary' => $summary,
    'rows' => $rows->map(fn (UsageRollup $row): array => ['status' => $row->status, 'counter_state' => $row->counter_state, 'requests' => $row->requests, 'counted_requests' => $row->counted_requests,
        'counted_bytes_out' => $row->counted_bytes_out, 'counted_cache_hits' => $row->counted_cache_hits, 'reconciliation' => $row->reconciliation['state'] ?? null])->all(),
    'gaps_constraint_enforced' => $constraint, 'disagreeing' => $disagreeing, 'agreed' => $agreed,
]);
