<?php

namespace App\Console\Commands;

use App\Actions\CompleteOriginProbe;
use App\Models\EdgeTask;
use App\Models\Operation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireOriginProbeLeases extends Command
{
    protected $signature = 'cdnf:edge:expire-origin-probes {--limit=100}';

    protected $description = 'Expire a bounded batch of unanswered origin probe leases as worker failures';

    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $expired = 0;
        EdgeTask::query()->where('type', 'origin_test')->where('status', 'pending')
            ->whereNotNull('available_at')->where('available_at', '<=', now())
            ->orderBy('available_at')->orderBy('id')->limit($limit)->get()
            ->each(function (EdgeTask $candidate) use (&$expired): void {
                $changed = DB::transaction(function () use ($candidate): bool {
                    Operation::query()->lockForUpdate()->find($candidate->payload['operation_id'] ?? null);
                    $task = EdgeTask::query()->lockForUpdate()->find($candidate->id);
                    if ($task === null || $task->status !== 'pending' || $task->available_at === null || $task->available_at->isFuture()) {
                        return false;
                    }
                    $task->update(['status' => 'failed', 'finished_at' => now(), 'available_at' => null,
                        'attempts' => $task->attempts + 1, 'last_error' => 'worker_unavailable',
                        'result' => ['status' => 'unhealthy', 'failure_reason' => 'worker_unavailable',
                            'edge_id' => $task->edge_id, 'origin_role' => $task->payload['origin_role'] ?? 'primary',
                            'reported_at' => now()->toIso8601String()],
                    ]);
                    CompleteOriginProbe::apply($task);

                    return true;
                }, 3);
                $expired += (int) $changed;
            });
        $this->info("Expired $expired origin probe lease(s).");

        return self::SUCCESS;
    }
}
