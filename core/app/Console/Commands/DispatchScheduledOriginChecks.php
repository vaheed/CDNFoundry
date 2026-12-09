<?php

namespace App\Console\Commands;

use App\Jobs\DispatchOriginTest;
use App\Models\DnsRecord;
use App\Models\Operation;
use App\Support\ArtifactSigner;
use App\Support\ControlPlaneMetrics;
use App\Support\OriginData;
use App\Support\OriginHealth;
use App\Support\OriginMonitoring;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class DispatchScheduledOriginChecks extends Command
{
    protected $signature = 'cdnf:edge:dispatch-origin-checks {--limit=100}';

    protected $description = 'Dispatch a bounded, jittered batch of explicitly enabled origin checks';

    private const CURSOR = 'origin_checks:scan_cursor';

    /** Records read per run; a run dispatches at most --limit of them. */
    private const SCAN = 2000;

    public function handle(): int
    {
        if (! OriginMonitoring::enabled()) {
            $this->info('Active origin monitoring is off; nothing was scheduled.');

            return self::SUCCESS;
        }
        $limit = max(1, min(500, (int) $this->option('limit')));
        $dispatched = 0;
        $perDomain = [];
        // The scan resumes after the last record it read, so every checked record is reached in turn. A scan that
        // always began at the lowest id never looked past the first records once those were not due.
        $cursor = (int) Cache::get(self::CURSOR, 0);
        if ($cursor === 0) {
            ControlPlaneMetrics::startSweepPass('origin_checks');
        }
        $records = DnsRecord::query()->where('mode', 'proxied')->where('origin->health_check->enabled', true)
            ->whereHas('domain', fn ($query) => $query->where('lifecycle_state', 'active')->whereNotNull('nameservers_verified_at')->whereNull('disabled_at'))
            ->where('id', '>', $cursor)->orderBy('id')->limit(self::SCAN)->get();
        $resumeAfter = null;
        foreach ($records as $record) {
            if ($dispatched >= $limit) {
                // The next run starts with this record.
                $resumeAfter = $record->id - 1;
                break;
            }
            $this->dispatchIfDue($record, $perDomain, $dispatched);
        }
        if ($resumeAfter !== null) {
            Cache::forever(self::CURSOR, $resumeAfter);
        } elseif ($records->count() < self::SCAN) {
            Cache::forever(self::CURSOR, 0);
            ControlPlaneMetrics::completeSweepPass('origin_checks');
        } else {
            Cache::forever(self::CURSOR, $records->last()->id);
        }
        $this->info("Dispatched $dispatched scheduled origin check(s).");

        return self::SUCCESS;
    }

    /** @param  array<int, int>  $perDomain */
    private function dispatchIfDue(DnsRecord $record, array &$perDomain, int &$dispatched): void
    {
        if (($perDomain[$record->domain_id] ?? 0) >= 5 || ! $this->due($record)) {
            return;
        }
        try {
            $addresses = OriginData::resolveAndValidate($record->origin['host']);
        } catch (\Throwable) {
            return;
        }
        $operation = Operation::query()->create(['type' => 'edge.origin_test', 'status' => 'pending', 'input' => [
            'domain_id' => $record->domain_id, 'record_id' => $record->id, 'addresses' => $addresses, 'edge_ids' => [], 'scheduled' => true,
            'origin_checksum' => hash('sha256', ArtifactSigner::encode($record->origin)),
        ]]);
        DispatchOriginTest::dispatch($operation->id);
        $perDomain[$record->domain_id] = ($perDomain[$record->domain_id] ?? 0) + 1;
        $dispatched++;
    }

    private function due(DnsRecord $record): bool
    {
        $requested = (int) ($record->origin['health_check']['interval_seconds'] ?? 0);
        if ($requested < 30) {
            return false;
        }
        $interval = OriginMonitoring::interval($requested);
        $jitter = abs(crc32((string) $record->id)) % max(1, min(300, intdiv($interval, 10)));
        // Only an active result for the current configuration postpones the next check; an edit makes it due at once.
        $active = $record->origin_signals['primary']['active'] ?? null;
        $current = is_array($active) && hash_equals(OriginHealth::checksum($record->origin), (string) ($active['checksum'] ?? ''));
        if (is_array($active) && $current) {
            // A failing origin waits longer between checks, up to five times its interval.
            $interval = OriginMonitoring::stretched($interval, (int) ($active['failure_streak'] ?? 0));
            $last = (int) strtotime((string) $active['at']);
        } else {
            $last = is_array($active) ? 0 : $record->created_at->getTimestamp();
        }

        return time() >= $last + $interval + $jitter;
    }
}
