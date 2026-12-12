<?php

namespace App\Support;

use App\Models\Edge;
use App\Models\UsageCounterProducer;
use App\Models\UsageCoverage;
use App\Models\UsageRollup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Compares the two usage paths for one ended hour and records what each can prove.
 *
 * The counter path (cells to PostgreSQL) is complete for an hour only when every cell chain that could have served it is accounted
 * for in all twelve five-minute buckets: no open gap, no lost or partial interval, and no silent edge. The analytics path (cells to
 * Vector to ClickHouse) is what the rows already hold. A complete counter path that agrees with the analytics values within the
 * tolerance makes the row `reconciled`; a disagreement is recorded with the measured ratio and never resolved silently. A complete
 * counter path with no analytics values (telemetry was lost) supplies the values and says so, so a ClickHouse outage is not a gap.
 * Missing data is never zero and never estimated: an hour the counters cannot prove stays `partial`.
 */
final class UsageCounterReconciler
{
    /** The candidate tolerance of the roadmap (1 percent). It is not ratified, so it is a constant and not a setting. */
    public const TOLERANCE = 0.01;

    /** Minutes after an hour ends before it is judged: a cell closes its last bucket, the agent pulls, and the heartbeat delivers. */
    public const GRACE_MINUTES = 20;

    /**
     * Minutes after an hour ends by which the analytics build has normally run. `cdnf:usage:finalize` builds an hour at twenty
     * past the hour after next, so until then an unbuilt hour is waiting for analytics, not missing it: judging it earlier filled
     * the row from the counters, and the analytics build then recorded its own first values as a late-telemetry correction.
     */
    public const ANALYTICS_BUILD_MINUTES = 120;

    private const COMPARED = ['requests' => 'requests', 'bytes_in' => 'bytes_in', 'bytes_out' => 'bytes_out', 'cache_hits' => 'cache_hits'];

    /**
     * The summary's state is `awaiting_analytics` for an hour the analytics build has not reached yet, which is left untouched.
     *
     * @return array{state: string, rows: int, reconciled: int, disagreements: int, supplied: int}|null null when no counter ever reported
     */
    public static function hour(CarbonImmutable $hour): ?array
    {
        $start = $hour->getTimestamp();
        $end = $start + 3600;
        if (! UsageCounterProducer::query()->where('kind', 'cell')->exists()) {
            return null;
        }
        $coverage = UsageCoverage::query()->where('interval_start', $hour)->value('status');
        if ($coverage === null && now()->lt($hour->addHour()->addMinutes(self::ANALYTICS_BUILD_MINUTES))) {
            return ['state' => 'awaiting_analytics', 'rows' => 0, 'reconciled' => 0, 'disagreements' => 0, 'supplied' => 0];
        }
        $state = self::complete($start, $end) ? 'complete' : 'partial';
        $summary = ['state' => $state, 'rows' => 0, 'reconciled' => 0, 'disagreements' => 0, 'supplied' => 0];
        // Incomplete coverage, or no build long after the hour should have been built, means the analytics path has nothing.
        $analyticsMissing = $coverage !== 'finalized';

        UsageRollup::query()->where('granularity', 'hour')->where('interval_start', $hour)->orderBy('id')->chunkById(500, function (Collection $rows) use ($state, $analyticsMissing, &$summary): void {
            foreach ($rows as $row) {
                $summary['rows']++;
                $values = ['counter_state' => $state];
                $reconciliation = $row->reconciliation;
                if ($state === 'complete') {
                    $hasAnalytics = $row->source_finalized_at !== null && ! $analyticsMissing;
                    if (! $hasAnalytics) {
                        // The analytics path has nothing for this hour; the counters are complete, so they supply the values.
                        $values = [...$values, 'requests' => $row->counted_requests, 'bytes_in' => $row->counted_bytes_in, 'bytes_out' => $row->counted_bytes_out,
                            'cache_hits' => $row->counted_cache_hits, 'status' => 'finalized', 'source_finalized_at' => now()];
                        $reconciliation = ['state' => 'counted', 'source' => 'counters', 'analytics' => 'unavailable', 'checked_at' => now()->toIso8601String()];
                        $summary['supplied']++;
                    } else {
                        $differences = [];
                        foreach (self::COMPARED as $analytics => $counted) {
                            $a = (int) $row->{$analytics};
                            $b = (int) $row->{'counted_'.$counted};
                            $ratio = abs($a - $b) / max($b, $a, 1);
                            if ($ratio > self::TOLERANCE) {
                                $differences[$analytics] = ['analytics' => $a, 'counted' => $b, 'ratio' => round($ratio, 4)];
                            }
                        }
                        if ($differences === []) {
                            $reconciliation = ['state' => 'agreed', 'tolerance' => self::TOLERANCE, 'checked_at' => now()->toIso8601String()];
                            if ($row->status === 'finalized') {
                                $values['status'] = 'reconciled';
                            }
                            $summary['reconciled']++;
                        } else {
                            $reconciliation = ['state' => 'disagreed', 'tolerance' => self::TOLERANCE, 'differences' => $differences, 'checked_at' => now()->toIso8601String()];
                            $summary['disagreements']++;
                        }
                    }
                } else {
                    $reconciliation = ['state' => 'partial', 'checked_at' => now()->toIso8601String()];
                }
                $row->update([...$values, 'reconciliation' => $reconciliation]);
            }
        });

        return $summary;
    }

    /** Every edge that could have served the hour has all twelve buckets of every cell it reported accounted for. */
    private static function complete(int $start, int $end): bool
    {
        $producers = UsageCounterProducer::query()->where('kind', 'cell')->where('first_bucket_start', '<', CarbonImmutable::createFromTimestampUTC($end))
            ->where('through', '>', CarbonImmutable::createFromTimestampUTC($start))->get();
        // An edge that was alive during the hour and has no producer overlapping it is silent: it may have served traffic nobody counted.
        $alive = Edge::query()->where('enabled', true)->where('registered_at', '<', CarbonImmutable::createFromTimestampUTC($start))
            ->where('last_heartbeat_at', '>=', CarbonImmutable::createFromTimestampUTC($start))->pluck('id')->all();
        $reporting = $producers->pluck('edge_id')->unique()->all();
        if (array_diff($alive, $reporting) !== [] || $producers->isEmpty()) {
            return false;
        }
        foreach ($producers->groupBy(fn (UsageCounterProducer $producer): string => $producer->edge_id.'|'.$producer->name) as $chain) {
            for ($bucket = $start; $bucket < $end; $bucket += UsageCounterProducer::BUCKET_SECONDS) {
                if (! $chain->contains(fn (UsageCounterProducer $producer): bool => self::accounted($producer, $bucket))) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function accounted(UsageCounterProducer $producer, int $bucketStart): bool
    {
        $base = CarbonImmutable::parse($producer->first_bucket_start)->getTimestamp();
        $sequence = intdiv($bucketStart - $base, UsageCounterProducer::BUCKET_SECONDS) + 1;
        if ($bucketStart < $base || $sequence < 1 || $sequence > (int) $producer->highest_sequence) {
            return false;
        }
        /** @var list<array{0:int,1:int}> $gaps */
        $gaps = $producer->open_gaps ?? [];
        foreach ($gaps as [$first, $last]) {
            if ($sequence >= $first && $sequence <= $last) {
                return false;
            }
        }
        /** @var list<array{0:int,1:int}> $lost */
        $lost = $producer->lost_intervals ?? [];
        foreach ($lost as [$first, $last]) {
            if ($bucketStart < $last && $bucketStart + UsageCounterProducer::BUCKET_SECONDS > $first) {
                return false;
            }
        }

        return true;
    }
}
