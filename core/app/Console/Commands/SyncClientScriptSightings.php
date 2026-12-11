<?php

namespace App\Console\Commands;

use App\Models\ClientScriptSighting;
use App\Models\Domain;
use App\Support\AnalyticsStore;
use App\Support\ClientSecurityData;
use App\Support\Notifications\EventPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SyncClientScriptSightings extends Command
{
    protected $signature = 'cdnf:client-security:sync-scripts';

    protected $description = 'Record the scripts and connections browsers reported since the last run (at most 30 minutes back), and send one notification per domain when a new one appears after its baseline window';

    /** Where the previous run started. Losing it only makes the next run read the full 30 minutes again. */
    private const HIGH_WATER_MARK = 'client-security:sync-scripts:started-at';

    /** Each run reads back this far before the previous run's start, so a report stored a little late is still seen. */
    private const OVERLAP_MINUTES = 2;

    private const LOOKBACK_MINUTES = 30;

    public function handle(AnalyticsStore $store): int
    {
        $started = CarbonImmutable::now('UTC');
        $from = $started->subMinutes(self::LOOKBACK_MINUTES);
        $previous = Cache::get(self::HIGH_WATER_MARK);
        if (is_int($previous)) {
            $from = $from->max(CarbonImmutable::createFromTimestamp($previous, 'UTC')->subMinutes(self::OVERLAP_MINUTES));
        }
        Domain::query()->whereNotNull('client_security')->where('lifecycle_state', 'active')->orderBy('id')->chunkById(100, function ($domains) use ($store, $from): void {
            $byId = $domains->keyBy('id');
            $reports = collect($store->clientReports($byId->keys()->all(), $from))->groupBy('domain_id');
            foreach ($reports as $domainId => $rows) {
                $this->record($byId[(int) $domainId], $rows->all());
            }
        });
        // Only a run that finished moves the mark; a failed one leaves the next run to read the same window again.
        Cache::forever(self::HIGH_WATER_MARK, $started->getTimestamp());

        return self::SUCCESS;
    }

    /** @param list<array<string, mixed>> $rows */
    private function record(Domain $domain, array $rows): void
    {
        $settings = $domain->client_security;
        $baselineEnds = CarbonImmutable::parse($settings['enabled_at'])->addMinutes((int) $settings['baseline_minutes']);
        $count = $domain->clientScriptSightings()->count();
        $known = [];
        foreach (ClientScriptSighting::query()->where('domain_id', $domain->id)->whereIn('resource', array_values(array_unique(array_column($rows, 'resource'))))->get() as $sighting) {
            $known[$sighting->kind."\0".$sighting->page_path."\0".$sighting->resource] = $sighting;
        }
        $new = [];
        foreach ($rows as $row) {
            $key = ['domain_id' => $domain->id, 'kind' => $row['kind'], 'page_path' => $row['page'], 'resource' => $row['resource']];
            $seen = CarbonImmutable::parse($row['first_seen'], 'UTC');
            $last = CarbonImmutable::parse($row['last_seen'], 'UTC');
            $existing = $known[$row['kind']."\0".$row['page']."\0".$row['resource']] ?? null;
            if ($existing !== null) {
                if ($last->isAfter($existing->last_seen_at)) {
                    $existing->update(['last_seen_at' => $last]);
                }

                continue;
            }
            if ($count >= ClientSecurityData::MAXIMUM_SIGHTINGS) {
                continue;
            }
            $baseline = $seen->isBefore($baselineEnds);
            $sighting = ClientScriptSighting::query()->create($key + [
                'first_seen_at' => $seen, 'last_seen_at' => $last,
                'approved_at' => $baseline ? now() : null, 'source' => $baseline ? 'baseline' : 'reported',
            ]);
            $count++;
            if (! $baseline) {
                $new[] = $sighting;
            }
        }
        if ($new === []) {
            return;
        }
        $first = $new[0];
        EventPublisher::publish('client_script.new', $domain, "New script or connection on {$domain->name}", count($new) === 1
            ? "A browser reported {$first->resource} ({$first->kind}) on {$first->page_path}. Approve it in the domain page if it is expected."
            : count($new).' new scripts or connections were reported, the first being '.$first->resource.' on '.$first->page_path.'. Approve them in the domain page if they are expected.');
    }
}
