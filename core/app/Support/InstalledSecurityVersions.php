<?php

namespace App\Support;

use App\Models\Edge;
use App\Models\EdgeCell;
use App\Models\UpstreamRelease;

/** What the fleet reports it is actually running, next to what this release pins. */
final class InstalledSecurityVersions
{
    /**
     * Each upstream project's newest release next to what the fleet is expected or reported to run. `current` is null when that cannot be told.
     *
     * @param  array<string, mixed>  $installed  the summary()
     * @return list<array{name: string, label: string, version: string, reference: ?string, source_url: string, released_at: string, checked_at: string, current: ?bool}>
     */
    public static function upstream(array $installed): array
    {
        $expected = RulesetPins::expected();
        $scanners = $installed['upload_scanner']['versions'];

        return UpstreamRelease::query()->orderBy('name')->get()->map(fn (UpstreamRelease $release): array => [
            'name' => $release->name, 'label' => UpstreamRelease::NAMES[$release->name], 'version' => $release->version, 'reference' => $release->reference,
            'source_url' => $release->source_url, 'released_at' => $release->released_at->toIso8601String(), 'checked_at' => $release->checked_at->toIso8601String(),
            'current' => match (true) {
                $release->name !== 'clamav' => $release->reference === null ? null : hash_equals($expected[$release->name], $release->reference),
                $scanners === [] => null,
                default => collect($scanners)->every(fn (mixed $engine): bool => version_compare(self::engineNumber($engine), $release->version, '>=')),
            },
        ])->all();
    }

    /**
     * What an update image has to satisfy. The panel cannot prove it: Fleet tries the image on each host before replacing a container.
     *
     * @param  array<string, mixed>  $installed  the summary()
     * @return array{managed_waf: array{platform: string, tunable_rules: int}, upload_scanner: array{minimum_engine: ?string}}
     */
    public static function compatibility(array $installed): array
    {
        $engines = collect($installed['upload_scanner']['versions'])->map(fn (mixed $engine): string => self::engineNumber($engine))
            ->sort(fn (string $a, string $b): int => version_compare($a, $b));

        return [
            'managed_waf' => ['platform' => (string) $installed['platform'], 'tunable_rules' => count(ManagedWafTuning::catalog()['rules'])],
            'upload_scanner' => ['minimum_engine' => $engines->last()],
        ];
    }

    private static function engineNumber(mixed $engine): string
    {
        return (string) preg_replace('/^[^0-9]*([0-9.]+).*$/s', '$1', (string) $engine);
    }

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
