<?php

namespace App\Support;

use App\Models\Edge;
use App\Models\EdgeCell;

/** What the fleet reports it is actually running, next to what this release pins. */
final class InstalledSecurityVersions
{
    /** @return array<string, mixed> */
    public static function summary(): array
    {
        $cells = RulesetPins::summary(EdgeCell::query()->whereNotNull('edge_pool_id')->orderBy('id')->limit(5000)->get(['status', 'capacity']));
        $scanners = Edge::query()->where('enabled', true)->whereHas('cells.pool', fn ($pool) => $pool->where('upload_scan_capable', true))
            ->orderBy('id')->limit(1000)->get();

        return [
            'platform' => (string) config('release.version'),
            'managed_waf' => [
                'ruleset' => ManagedWafTuning::catalog()['ruleset'],
                'cells' => ['pinned' => $cells['counts'][RulesetPins::MATCHING], 'different' => $cells['counts'][RulesetPins::DIFFERENT], 'unreported' => $cells['counts'][RulesetPins::UNREPORTED]],
            ],
            'upload_scanner' => [
                'edges' => $scanners->count(),
                'ready' => $scanners->filter(fn (Edge $edge): bool => $edge->uploadScannerLabel() === 'Ready')->count(),
                'versions' => $scanners->map(fn (Edge $edge): mixed => $edge->capacity['upload_scanner']['engine'] ?? null)->filter()->unique()->sort()->values()->all(),
                'oldest_signatures_at' => $scanners->map(fn (Edge $edge) => $edge->uploadScannerSignaturesAt())->filter()->sort()->first()?->toIso8601String(),
            ],
        ];
    }
}
