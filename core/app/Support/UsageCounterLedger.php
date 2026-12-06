<?php

namespace App\Support;

use App\Models\Edge;
use App\Models\UsageCounterProducer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ingests sequenced five-minute counter reports from one producer (a cell) idempotently.
 *
 * One ledger row exists per producer generation. Sequence k of a generation is always the bucket that starts at
 * `first_bucket_start + (k - 1) * 300`, so a missing sequence is a known missing interval. A duplicate changes nothing, an
 * out-of-order report fills its gap, a new generation closes the previous one and turns its open gaps into lost intervals, and a
 * producer that restarts or overflows reports the affected bucket as lost or partial. The ledger never holds more than 64 open
 * gaps and 64 lost intervals; beyond that the oldest are merged, never dropped silently.
 */
final class UsageCounterLedger
{
    public const MEASURES = ['requests' => 'r', 'bytes_in' => 'bi', 'bytes_out' => 'bo', 'cache_hits' => 'ch', 'cache_bytes' => 'cb', 'origin_requests' => 'or', 'mitigations' => 'm'];

    public const MAXIMUM_GAPS = 64;

    public const MAXIMUM_LOST = 64;

    public const MAXIMUM_DOMAINS = 20000;

    /**
     * @param  array<string, array<string, int>>  $domains  domain id => short measure name => count
     * @param  array<string, int>  $unattributed  counts the producer could not attribute to a domain
     * @return array{status: string, applied: bool}
     */
    public static function ingest(Edge $edge, string $kind, string $name, string $generation, int $sequence, int $bucketStart, bool $lost, bool $partial, array $domains, array $unattributed = []): array
    {
        if ($sequence < 1 || $bucketStart % UsageCounterProducer::BUCKET_SECONDS !== 0 || count($domains) > self::MAXIMUM_DOMAINS) {
            throw new InvalidArgumentException('usage_report_invalid');
        }

        return UsageDatabase::connection()->transaction(function () use ($edge, $kind, $name, $generation, $sequence, $bucketStart, $lost, $partial, $domains, $unattributed): array {
            $producer = UsageCounterProducer::query()->where(['edge_id' => $edge->id, 'kind' => $kind, 'name' => $name, 'generation' => $generation])->lockForUpdate()->first();
            $base = $bucketStart - ($sequence - 1) * UsageCounterProducer::BUCKET_SECONDS;
            if ($producer === null) {
                self::closePreviousGenerations($edge, $kind, $name);
                $producer = UsageCounterProducer::query()->create([
                    'edge_id' => $edge->id, 'kind' => $kind, 'name' => $name, 'generation' => $generation,
                    'first_bucket_start' => CarbonImmutable::createFromTimestampUTC($base), 'open_gaps' => [], 'lost_intervals' => [],
                ]);
                $producer = UsageCounterProducer::query()->whereKey($producer->id)->lockForUpdate()->firstOrFail();
            } elseif (CarbonImmutable::parse($producer->first_bucket_start)->getTimestamp() !== $base) {
                throw new InvalidArgumentException('usage_report_inconsistent');
            }

            $highest = (int) $producer->highest_sequence;
            /** @var list<array{0:int,1:int}> $gaps */
            $gaps = $producer->open_gaps ?? [];
            if ($sequence > $highest) {
                // The first report of a generation may start after sequence 1; what came before it is a gap like any other.
                $from = $highest + 1;
                if ($sequence > $from) {
                    $gaps[] = [$from, $sequence - 1];
                }
                $highest = $sequence;
            } else {
                $index = null;
                foreach ($gaps as $position => [$first, $last]) {
                    if ($sequence >= $first && $sequence <= $last) {
                        $index = $position;
                        break;
                    }
                }
                if ($index === null) {
                    // Already counted, or a sequence given up as lost: nothing changes.
                    return ['status' => 'duplicate', 'applied' => false];
                }
                [$first, $last] = $gaps[$index];
                $replacement = [];
                if ($sequence > $first) {
                    $replacement[] = [$first, $sequence - 1];
                }
                if ($sequence < $last) {
                    $replacement[] = [$sequence + 1, $last];
                }
                array_splice($gaps, $index, 1, $replacement);
            }

            /** @var list<array{0:int,1:int}> $lostIntervals */
            $lostIntervals = $producer->lost_intervals ?? [];
            if ($lost || $partial) {
                $lostIntervals = self::addLost($lostIntervals, $bucketStart, $bucketStart + UsageCounterProducer::BUCKET_SECONDS);
            }
            while (count($gaps) > self::MAXIMUM_GAPS) {
                [$first, $last] = array_shift($gaps);
                $lostIntervals = self::addLost($lostIntervals, $base + ($first - 1) * UsageCounterProducer::BUCKET_SECONDS, $base + $last * UsageCounterProducer::BUCKET_SECONDS);
            }
            usort($gaps, fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $producer->update([
                'highest_sequence' => $highest, 'last_contiguous_sequence' => $gaps === [] ? $highest : $gaps[0][0] - 1,
                'through' => CarbonImmutable::createFromTimestampUTC($base + $highest * UsageCounterProducer::BUCKET_SECONDS),
                'open_gaps' => $gaps, 'lost_intervals' => $lostIntervals, 'last_report_at' => now(),
            ]);
            if (! $lost) {
                self::addCounts($bucketStart, $domains, $unattributed);
            }

            return ['status' => 'accepted', 'applied' => ! $lost];
        });
    }

    /** @param list<array{0:int,1:int}> $intervals @return list<array{0:int,1:int}> */
    private static function addLost(array $intervals, int $start, int $end): array
    {
        $intervals[] = [$start, $end];
        usort($intervals, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($intervals as [$first, $last]) {
            if ($merged !== [] && $first <= $merged[count($merged) - 1][1]) {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $last);
            } else {
                $merged[] = [$first, $last];
            }
        }
        // Past the bound the two oldest intervals become one wider interval: the loss is never forgotten, only coarser.
        while (count($merged) > self::MAXIMUM_LOST) {
            $merged[1] = [$merged[0][0], $merged[1][1]];
            array_shift($merged);
        }

        return $merged;
    }

    private static function closePreviousGenerations(Edge $edge, string $kind, string $name): void
    {
        UsageCounterProducer::query()->where(['edge_id' => $edge->id, 'kind' => $kind, 'name' => $name])->whereNull('closed_at')->lockForUpdate()->get()
            ->each(function (UsageCounterProducer $previous): void {
                $base = CarbonImmutable::parse($previous->first_bucket_start)->getTimestamp();
                /** @var list<array{0:int,1:int}> $lost */
                $lost = $previous->lost_intervals ?? [];
                /** @var list<array{0:int,1:int}> $open */
                $open = $previous->open_gaps ?? [];
                foreach ($open as [$first, $last]) {
                    $lost = self::addLost($lost, $base + ($first - 1) * UsageCounterProducer::BUCKET_SECONDS, $base + $last * UsageCounterProducer::BUCKET_SECONDS);
                }
                $previous->update(['closed_at' => now(), 'open_gaps' => [], 'lost_intervals' => $lost]);
            });
    }

    /** @param array<string, array<string, int>> $domains @param array<string, int> $unattributed */
    private static function addCounts(int $bucketStart, array $domains, array $unattributed): void
    {
        $hour = CarbonImmutable::createFromTimestampUTC(intdiv($bucketStart, 3600) * 3600);
        $ids = array_map('intval', array_keys($domains));
        $known = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::table('domains')->whereIn('id', $chunk)->get(['id', 'name']) as $row) {
                $known[(int) $row->id] = $row->name;
            }
        }
        $owners = [];
        foreach (array_chunk(array_keys($known), 1000) as $chunk) {
            foreach (DB::table('domain_user')->whereIn('domain_id', $chunk)->orderBy('user_id')->get(['domain_id', 'user_id']) as $row) {
                $owners[(int) $row->domain_id][] = (int) $row->user_id;
            }
        }
        // A day or month that already covers this hour is final; late counts for it are not added to a new hourly row.
        $compacted = UsageDatabase::table('usage_rollups')->whereIn('granularity', ['day', 'month'])->where('interval_start', '<=', $hour)->where('interval_end', '>=', $hour->addHour())
            ->whereIn('domain_id', array_keys($known) ?: [0])->pluck('domain_id')->map(fn ($id): int => (int) $id)->all();
        $lostRequests = $lostIn = $lostOut = 0;
        foreach ($domains as $key => $values) {
            $id = (int) $key;
            if (! isset($known[$id]) || in_array($id, $compacted, true)) {
                $lostRequests += (int) ($values['r'] ?? 0);
                $lostIn += (int) ($values['bi'] ?? 0);
                $lostOut += (int) ($values['bo'] ?? 0);

                continue;
            }
            $counted = [];
            foreach (self::MEASURES as $column => $short) {
                $counted[$column] = max(0, (int) ($values[$short] ?? 0));
            }
            if (array_sum($counted) === 0) {
                continue;
            }
            $columns = ['domain_id', 'interval_start', 'interval_end', 'granularity', 'status', 'domain_name', 'owner_user_ids', 'created_at', 'updated_at'];
            $now = now();
            $bindings = [$id, $hour, $hour->addHour(), 'hour', 'provisional', $known[$id], json_encode(array_slice($owners[$id] ?? [], 0, 20)), $now, $now];
            foreach ($counted as $column => $value) {
                $columns[] = 'counted_'.$column;
                $bindings[] = $value;
            }
            $assignments = implode(', ', array_map(fn (string $column): string => "counted_{$column} = usage_rollups.counted_{$column} + excluded.counted_{$column}", array_keys($counted)));
            UsageDatabase::connection()->statement(
                'INSERT INTO usage_rollups ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).') '
                ."ON CONFLICT (domain_id, interval_start, granularity) DO UPDATE SET {$assignments}, updated_at = excluded.updated_at",
                $bindings,
            );
        }
        $lostRequests += (int) ($unattributed['r'] ?? 0);
        $lostIn += (int) ($unattributed['bi'] ?? 0);
        $lostOut += (int) ($unattributed['bo'] ?? 0);
        if ($lostRequests + $lostIn + $lostOut > 0) {
            $now = now();
            UsageDatabase::connection()->statement(
                'INSERT INTO usage_counter_unattributed (interval_start, requests, bytes_in, bytes_out, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?) '
                .'ON CONFLICT (interval_start) DO UPDATE SET requests = usage_counter_unattributed.requests + excluded.requests, bytes_in = usage_counter_unattributed.bytes_in + excluded.bytes_in, bytes_out = usage_counter_unattributed.bytes_out + excluded.bytes_out, updated_at = excluded.updated_at',
                [$hour, $lostRequests, $lostIn, $lostOut, $now, $now],
            );
        }
    }
}
