<?php

namespace App\Console\Commands;

use App\Support\ResticBackupRepository;
use App\Support\UsageDatabase;
use Illuminate\Console\Command;
use Throwable;

/** Restores a dedicated usage database from its own snapshot, on an empty usage database, without touching the control database. */
class RestoreUsageBackup extends Command
{
    protected $signature = 'cdnf:backups:restore-usage {snapshot=latest : A Restic snapshot ID, or latest}';

    protected $description = 'Restore the dedicated usage database from its own backup snapshot';

    public function handle(ResticBackupRepository $repository): int
    {
        if (! config('services.backups.restore_allowed')) {
            $this->error('Set BACKUP_RESTORE_ALLOWED=true only in the one-off maintenance container.');

            return self::FAILURE;
        }
        if (! UsageDatabase::dedicated()) {
            $this->error('USAGE_DB_HOST is not set: usage is part of the control backup.');

            return self::FAILURE;
        }
        $snapshot = (string) $this->argument('snapshot');
        if ($snapshot !== 'latest' && ! preg_match('/^[0-9a-f]{8,64}$/', $snapshot)) {
            $this->error('The snapshot must be a Restic snapshot ID or latest.');

            return self::FAILURE;
        }
        try {
            $this->line(trim($repository->restoreUsage($snapshot)));
            $this->call('cdnf:usage:migrate');
        } catch (Throwable $exception) {
            $this->error('The usage restore failed: '.mb_substr($exception->getMessage(), 0, 400));

            return self::FAILURE;
        }
        $this->info('Usage restored. The control database was not touched.');

        return self::SUCCESS;
    }
}
