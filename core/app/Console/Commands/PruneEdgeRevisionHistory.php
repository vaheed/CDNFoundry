<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Models\DomainEdgePlacement;
use App\Models\EdgeArtifact;
use App\Models\EdgeRevision;
use App\Support\ControlPlaneMetrics;
use App\Support\PlatformSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PruneEdgeRevisionHistory extends Command
{
    protected $signature = 'cdnf:edge:prune-revisions {--limit=100000 : Maximum revisions to delete in one run} {--seconds=600 : Time budget of one run}';

    protected $description = 'Prune expired derived edge revisions while preserving current state and recent rollback points';

    /** Domains are visited in id order and the position is kept between runs, so every domain is reached in turn. */
    private const CURSOR = 'edge_revisions:prune_cursor';

    private const DOMAINS_PER_PAGE = 500;

    public function handle(PlatformSettings $settings): int
    {
        $limit = max(1, min(1000000, (int) $this->option('limit')));
        $deadline = microtime(true) + max(1, min(3600, (int) $this->option('seconds')));
        $cutoff = now()->subDays($settings->integer('revision_history', 'retention_days'));
        $minimum = $settings->integer('revision_history', 'minimum_revisions_per_domain');
        $cursor = (int) Cache::get(self::CURSOR, 0);
        if ($cursor === 0) {
            ControlPlaneMetrics::startSweepPass('revision_prune');
        }
        $revisionCount = 0;
        $artifactCount = 0;

        while ($revisionCount < $limit && microtime(true) < $deadline) {
            // Distinct domains that still hold an expired revision, after the last one visited. Protected revisions
            // stay old forever, so a scan that always started at the lowest ids would never reach the later domains.
            $domainIds = EdgeRevision::query()->where('created_at', '<', $cutoff)->where('domain_id', '>', $cursor)
                ->distinct()->orderBy('domain_id')->limit(self::DOMAINS_PER_PAGE)->pluck('domain_id');
            if ($domainIds->isEmpty()) {
                $cursor = 0;
                ControlPlaneMetrics::completeSweepPass('revision_prune');
                break;
            }
            foreach ($domainIds as $domainId) {
                if ($revisionCount >= $limit || microtime(true) >= $deadline) {
                    break 2;
                }
                [$deletedRevisions, $deletedArtifacts] = $this->pruneDomain((int) $domainId, $cutoff, $minimum, $limit - $revisionCount);
                $revisionCount += $deletedRevisions;
                $artifactCount += $deletedArtifacts;
                $cursor = (int) $domainId;
            }
        }
        Cache::forever(self::CURSOR, $cursor);

        $this->info("Pruned {$revisionCount} edge revision(s) and {$artifactCount} derived artifact(s).");

        return self::SUCCESS;
    }

    /** @return array{0: int, 1: int} */
    private function pruneDomain(int $domainId, mixed $cutoff, int $minimum, int $remaining): array
    {
        $domain = Domain::withTrashed()->find($domainId);
        $protected = EdgeRevision::query()->where('domain_id', $domainId)->latest('revision')
            ->limit($minimum)->pluck('revision');
        $protected->push($domain?->revision, $domain?->active_edge_revision);
        $protected->push(DomainEdgePlacement::query()->where('domain_id', $domainId)->value('desired_revision'));
        $protected = $protected->filter(fn (mixed $revision): bool => $revision !== null)->map(fn (mixed $revision): int => (int) $revision)->unique();
        $revisions = EdgeRevision::query()->where('domain_id', $domainId)->where('created_at', '<', $cutoff)
            ->whereNotIn('revision', $protected)->oldest('revision')->limit($remaining)->pluck('revision');
        if ($revisions->isEmpty()) {
            return [0, 0];
        }

        return DB::transaction(function () use ($domainId, $revisions): array {
            $artifacts = EdgeArtifact::query()->where('domain_id', $domainId)->whereIn('revision', $revisions)->delete();
            $history = EdgeRevision::query()->where('domain_id', $domainId)->whereIn('revision', $revisions)->delete();

            return [$history, $artifacts];
        });
    }
}
