<?php

namespace App\Console\Commands;

use App\Models\Operation;
use App\Support\PlatformSettings;
use Illuminate\Console\Command;

class PruneOperations extends Command
{
    protected $signature = 'cdnf:operations:prune {--batch=5000}';

    protected $description = 'Close operations that never finished, then delete one bounded batch of finished operations beyond their retention';

    /** An operation still pending or running after this many days is closed as failed with the code operation_stale. */
    public const STALE_AFTER_DAYS = 3;

    /** A failed operation is deleted this many days after it finished, acknowledged or not. */
    public const FAILED_RETENTION_DAYS = 14;

    public function handle(PlatformSettings $settings): int
    {
        $batch = max(1, min(10000, (int) $this->option('batch')));
        $closed = $this->closeStale($batch);
        $failed = Operation::query()->where('status', 'failed')->whereNotNull('finished_at')
            ->where('finished_at', '<', now()->subDays(self::FAILED_RETENTION_DAYS))
            ->orderBy('finished_at')->limit($batch)->pluck('id');
        $ids = Operation::query()->whereNotNull('finished_at')
            ->where('finished_at', '<', now()->subDays($settings->integer('operations', 'operation_retention_days')))
            ->where(fn ($query) => $query->where('status', '!=', 'failed')->orWhereNotNull('acknowledged_at'))
            ->orderBy('finished_at')->limit($batch)->pluck('id');
        $ids = $ids->merge($failed)->unique()->take($batch);
        $deleted = $ids->isEmpty() ? 0 : Operation::query()->whereIn('id', $ids)->delete();
        $this->info("Closed {$closed} stale operations. Deleted {$deleted} finished operations.");

        return self::SUCCESS;
    }

    /** One bounded batch of operations that never finished. They stay visible as failures until the failed retention passes. */
    private function closeStale(int $batch): int
    {
        $ids = Operation::query()->whereIn('status', ['pending', 'running'])->whereNull('finished_at')
            ->where('created_at', '<', now()->subDays(self::STALE_AFTER_DAYS))
            ->orderBy('created_at')->limit($batch)->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }
        $message = 'The operation did not finish in '.self::STALE_AFTER_DAYS.' days and was closed.';
        // The Operations list shows the error column; an error the job already recorded says more, so it stays.
        Operation::query()->whereIn('id', $ids)->whereNull('error')->update(['error' => $message]);

        return Operation::query()->whereIn('id', $ids)->update([
            'status' => 'failed', 'finished_at' => now(), 'result' => json_encode(['code' => 'operation_stale', 'message' => $message]),
        ]);
    }
}
