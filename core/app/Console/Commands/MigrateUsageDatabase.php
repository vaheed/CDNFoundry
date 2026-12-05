<?php

namespace App\Console\Commands;

use App\Support\UsageDatabase;
use Illuminate\Console\Command;

/** Creates and upgrades the usage tables on a dedicated usage database. With no dedicated database it does nothing. */
class MigrateUsageDatabase extends Command
{
    protected $signature = 'cdnf:usage:migrate';

    protected $description = 'Migrate the dedicated usage database, when one is configured';

    public function handle(): int
    {
        if (! UsageDatabase::dedicated()) {
            $this->info('Usage is stored on the control database; nothing to migrate here.');

            return self::SUCCESS;
        }

        return $this->call('migrate', ['--database' => UsageDatabase::name(), '--path' => 'database/migrations/usage', '--force' => true]);
    }
}
