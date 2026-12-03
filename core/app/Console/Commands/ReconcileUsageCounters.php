<?php

namespace App\Console\Commands;

use App\Models\UsageCounterProducer;
use App\Support\PlatformSettings;
use App\Support\UsageCounterReconciler;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileUsageCounters extends Command
{
    protected $signature = 'cdnf:usage:reconcile {--hours=48 : How many ended hours to judge}';

    protected $description = 'Compare the counter path with the analytics path for recent ended hours and record the result on each hourly usage row';

    public function handle(PlatformSettings $settings): int
    {
        $hours = max(1, min(168, (int) $this->option('hours')));
        $last = CarbonImmutable::now('UTC')->subMinutes(UsageCounterReconciler::GRACE_MINUTES)->startOfHour()->subHour();
        $judged = $reconciled = $disagreements = $partial = 0;
        for ($index = 0; $index < $hours; $index++) {
            $summary = UsageCounterReconciler::hour($last->subHours($index));
            if ($summary === null) {
                break;
            }
            $judged++;
            $partial += $summary['state'] === 'partial' ? 1 : 0;
            $reconciled += $summary['reconciled'];
            $disagreements += $summary['disagreements'];
        }
        // A ledger row is needed only while an hour it covers can still be judged, which is the hourly retention window. A generation
        // that stopped reporting for that long is a decommissioned cell, and the unattributed totals of those hours go with it.
        $cutoff = now()->subDays($settings->integer('operations', 'usage_hourly_retention_days'));
        $pruned = UsageCounterProducer::query()->where(fn ($query) => $query->where('closed_at', '<', $cutoff)->orWhere('last_report_at', '<', $cutoff))->delete();
        DB::table('usage_counter_unattributed')->where('interval_start', '<', $cutoff)->delete();
        $this->info("Judged {$judged} hours: {$reconciled} reconciled rows, {$disagreements} disagreements, {$partial} partial hours; pruned {$pruned} ledger rows.");

        return self::SUCCESS;
    }
}
