<?php

namespace App\Console\Commands;

use App\Support\UsageCounterReconciler;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ReconcileUsageCounters extends Command
{
    protected $signature = 'cdnf:usage:reconcile {--hours=48 : How many ended hours to judge}';

    protected $description = 'Compare the counter path with the analytics path for recent ended hours and record the result on each hourly usage row';

    public function handle(): int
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
        $this->info("Judged {$judged} hours: {$reconciled} reconciled rows, {$disagreements} disagreements, {$partial} partial hours.");

        return self::SUCCESS;
    }
}
