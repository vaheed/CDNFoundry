<?php

namespace App\Jobs;

use App\Models\LogPushDestination;
use App\Support\LogPush\LogDatasets;
use App\Support\LogPush\LogPushSender;
use App\Support\LogPush\LogRowReader;
use App\Support\Notifications\EventPublisher;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One bounded push for one destination: reads the domain's own rows after its cursor, sends them as plain NDJSON, and moves the
 * cursor only after the destination accepted the batch. A failure keeps the cursor and backs off. Idle destinations write nothing.
 *
 * Each run has a mark, its start less the ingest margin. The main pass reads rows after the cursor that ClickHouse held by the
 * mark. The late pass reads rows at or behind the cursor that arrived between the previous run's mark and this one, as far back
 * as the lookback; older ones, and any left when the run reaches its batch limit, are counted as missed. Every row therefore
 * falls in exactly one pass of one run.
 */
class PushDomainLogs implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const ZERO_ID = '00000000-0000-0000-0000-000000000000';

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(public string $destinationId)
    {
        $this->onQueue('log-push');
    }

    public function uniqueId(): string
    {
        return $this->destinationId;
    }

    public function handle(LogRowReader $store, LogPushSender $sender, PlatformSettings $settings): void
    {
        $destination = LogPushDestination::query()->with('domain')->find($this->destinationId);
        if ($destination === null || $destination->domain === null || ! self::mayPush($destination, $settings)) {
            return;
        }
        $now = CarbonImmutable::now('UTC');
        $mark = $now->subSeconds($settings->integer('log_push', 'ingest_margin_seconds'));
        $lookback = $settings->integer('log_push', 'late_lookback_minutes');
        $batchRows = $settings->integer('log_push', 'batch_rows');
        $batches = $settings->integer('log_push', 'max_batches_per_run');
        $floor = $now->subDays($settings->integer('telemetry', 'raw_retention_days'));
        $cursors = $destination->cursors ?: [];
        $startedAt = $destination->created_at ?? $now;
        try {
            foreach ($destination->datasets as $dataset) {
                $cursor = $cursors[$dataset] ?? ['at' => $startedAt->format('Y-m-d H:i:s.v'), 'id' => self::ZERO_ID];
                if (CarbonImmutable::parse($cursor['at'], 'UTC')->lt($floor)) {
                    // The destination fell behind the retention window: skip ahead and record the gap.
                    $cursor = ['at' => $floor->format('Y-m-d H:i:s.v'), 'id' => self::ZERO_ID];
                    $cursors[$dataset] = $cursor;
                    $destination->forceFill(['cursors' => $cursors, 'last_gap_at' => $now])->save();
                }
                if (isset($cursor['mark'])) {
                    $this->pushLate($destination, $store, $sender, $dataset, $cursor, CarbonImmutable::parse($cursor['mark'], 'UTC'), $mark, $lookback, $batchRows, $batches, $now);
                }
                // The late window up to this mark is done, so the next run starts after it whatever the main pass does.
                $cursor['mark'] = $mark->format('Y-m-d H:i:s.v');
                $cursors[$dataset] = $cursor;
                $destination->forceFill(['cursors' => $cursors])->save();
                for ($batch = 0; $batch < $batches; $batch++) {
                    $rows = $store->after($dataset, $destination->domain_id, $cursor['at'], $cursor['id'], $mark, $batchRows);
                    if ($rows === []) {
                        break;
                    }
                    $sent = $this->deliver($destination, $sender, $dataset, $rows);
                    $last = $rows[count($rows) - 1];
                    $cursor = ['at' => $last['occurred_at'], 'id' => $last['event_id'], 'mark' => $cursor['mark']];
                    $cursors[$dataset] = $cursor;
                    $destination->forceFill([
                        'cursors' => $cursors, 'last_delivery_at' => $now, 'lag_seconds' => max(0, $now->diffInSeconds(CarbonImmutable::parse($last['occurred_at'], 'UTC'))),
                        'rows_pushed' => $destination->rows_pushed + count($rows), 'bytes_pushed' => $destination->bytes_pushed + $sent,
                        'consecutive_failures' => 0, 'last_error' => null, 'next_run_at' => null,
                    ])->save();
                    if (count($rows) < $batchRows) {
                        break;
                    }
                }
            }
        } catch (Throwable $exception) {
            $this->recordFailure($destination, $exception, $settings, $now);
        }
    }

    /**
     * Sends the rows that arrived after the cursor had passed them, up to the batch limit, and counts the ones it cannot send.
     *
     * @param  array{at: string, id: string, mark?: string}  $cursor
     */
    private function pushLate(LogPushDestination $destination, LogRowReader $store, LogPushSender $sender, string $dataset, array $cursor, CarbonImmutable $previousMark, CarbonImmutable $mark, int $lookback, int $batchRows, int $batches, CarbonImmutable $now): void
    {
        if (! $previousMark->lt($mark)) {
            return;
        }
        $window = ['cursor_at' => $cursor['at'], 'cursor_id' => $cursor['id'], 'from' => CarbonImmutable::parse($cursor['at'], 'UTC')->subMinutes($lookback),
            'previous_mark' => $previousMark, 'mark' => $mark];
        $position = [$window['from']->subMillisecond()->format('Y-m-d H:i:s.v'), self::ZERO_ID];
        $stoppedAt = null;
        for ($batch = 0; $batch < $batches; $batch++) {
            $rows = $store->late($dataset, $destination->domain_id, $window, $position[0], $position[1], $batchRows);
            if ($rows === []) {
                break;
            }
            $sent = $this->deliver($destination, $sender, $dataset, $rows);
            $last = $rows[count($rows) - 1];
            $position = [$last['occurred_at'], $last['event_id']];
            $destination->forceFill([
                'last_delivery_at' => $now, 'rows_pushed' => $destination->rows_pushed + count($rows), 'bytes_pushed' => $destination->bytes_pushed + $sent,
                'consecutive_failures' => 0, 'last_error' => null,
            ])->save();
            if (count($rows) < $batchRows) {
                break;
            }
            $stoppedAt = $batch === $batches - 1 ? $position : null;
        }
        $missed = $store->missedLate($dataset, $destination->domain_id, $window, $stoppedAt[0] ?? null, $stoppedAt[1] ?? null);
        if ($missed > 0) {
            $destination->forceFill(['missed_rows' => $destination->missed_rows + $missed, 'last_gap_at' => $now])->save();
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function deliver(LogPushDestination $destination, LogPushSender $sender, string $dataset, array $rows): int
    {
        return $sender->send($destination, $dataset, $this->encode($rows, $dataset, $destination->truncate_client_ip), (string) $rows[0]['event_id']);
    }

    /** A destination pushes only while the administrator switch is on and it is active. */
    public static function mayPush(LogPushDestination $destination, PlatformSettings $settings): bool
    {
        return $destination->status === 'active' && $settings->get('log_push', 'domain_user_log_push') === true;
    }

    /** @param list<array<string, mixed>> $rows */
    private function encode(array $rows, string $dataset, bool $truncate): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $out = ['dataset' => $dataset, 'event_id' => $row['event_id'], 'occurred_at' => $row['occurred_at']];
            foreach (LogDatasets::fields($dataset) as $field) {
                $value = $row[$field] ?? null;
                $out[$field] = $truncate && $field === 'client_ip' ? LogDatasets::truncateAddress((string) $value) : $value;
            }
            $lines[] = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return implode("\n", $lines)."\n";
    }

    private function recordFailure(LogPushDestination $destination, Throwable $exception, PlatformSettings $settings, CarbonImmutable $now): void
    {
        $failures = $destination->consecutive_failures + 1;
        $destination->forceFill([
            'consecutive_failures' => $failures, 'failures_total' => $destination->failures_total + 1, 'last_error' => mb_substr($exception->getMessage(), 0, 500),
            // Backoff doubles from one minute up to thirty, and the cursor stays where the last accepted batch left it.
            'next_run_at' => $now->addSeconds(min(1800, 60 * (2 ** min($failures - 1, 5)))),
        ])->save();
        if ($failures === $settings->integer('log_push', 'failure_notify_after')) {
            EventPublisher::publish('log_push.failing', $destination->domain, "Log push is failing for {$destination->domain->name}", "{$destination->name}: ".mb_substr($exception->getMessage(), 0, 200));
        }
    }
}
