<?php

namespace App\Console\Commands;

use App\Jobs\ExportRequestLogs;
use App\Models\Operation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneLogExports extends Command
{
    protected $signature = 'cdnf:log-exports:prune';

    protected $description = 'Delete request log export files past their retention and files left by an export that did not finish';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $deleted = 0;
        Operation::query()->where('type', ExportRequestLogs::TYPE)->where('status', 'succeeded')
            ->where('finished_at', '<', now()->subHours(ExportRequestLogs::RETENTION_HOURS))->where('result->available', true)
            ->each(function (Operation $operation) use ($disk, &$deleted): void {
                $disk->delete(ExportRequestLogs::path($operation));
                $operation->update(['result' => [...$operation->result, 'available' => false]]);
                $deleted++;
            });
        // A partial file older than the retention belongs to a worker that died mid-export.
        foreach ($disk->files('log-exports') as $file) {
            if (str_ends_with($file, '.part') && $disk->lastModified($file) < now()->subHours(ExportRequestLogs::RETENTION_HOURS)->getTimestamp()) {
                $disk->delete($file);
                $deleted++;
            }
        }
        $this->info("Deleted {$deleted} export files.");

        return self::SUCCESS;
    }
}
