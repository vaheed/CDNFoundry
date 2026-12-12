<?php

namespace App\Console\Commands;

use App\Support\PlatformSettings;
use App\Support\TelemetryDiskBudget;
use Illuminate\Console\Command;
use RuntimeException;

class EnforceTelemetryDiskBudget extends Command
{
    protected $signature = 'cdnf:telemetry:enforce-disk-budget';

    protected $description = 'Drop the oldest telemetry partitions when free space on the ClickHouse disk falls under the platform minimum';

    public function handle(TelemetryDiskBudget $budget, PlatformSettings $settings): int
    {
        try {
            $result = $budget->enforce($settings->integer('telemetry', 'disk_minimum_free_percent'));
        } catch (RuntimeException $exception) {
            // The next run tries again; a ClickHouse outage is reported by its own health check and alerts.
            $this->warn('Telemetry disk budget not checked: '.$exception->getMessage());

            return self::SUCCESS;
        }
        $free = round($result['free_ratio'] * 100, 1);
        $bytes = array_sum(array_column($result['dropped'], 'bytes'));
        $this->info("Free space {$free}% (minimum {$settings->integer('telemetry', 'disk_minimum_free_percent')}%); dropped ".count($result['dropped'])." partition(s) holding {$bytes} bytes.");
        foreach ($result['dropped'] as $dropped) {
            $this->line("dropped {$dropped['table']} partition {$dropped['partition']} ({$dropped['bytes']} bytes)");
        }
        if ($result['exhausted']) {
            $this->warn('Nothing older than the kept floor is left to drop; free space stays under the minimum.');
        }

        return self::SUCCESS;
    }
}
