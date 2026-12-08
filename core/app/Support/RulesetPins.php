<?php

namespace App\Support;

use App\Models\EdgeCell;
use App\Models\UpdateRequest;

/** The rule engine and rule set commits every cell image is pinned to; the same file is checked against the image build in tests/contract. */
final class RulesetPins
{
    public const MATCHING = 'pinned';

    public const DIFFERENT = 'different';

    public const UNREPORTED = 'unreported';

    /** @return array{crs: string, modsecurity: string} */
    public static function pinned(): array
    {
        static $pins = null;

        return $pins ??= json_decode((string) file_get_contents(resource_path('contracts/runtime-pins.json')), true, 4, JSON_THROW_ON_ERROR);
    }

    /**
     * What cells should run now: the release's pins, unless Fleet has since deployed an edge image with other commits on
     * this same release. A platform upgrade or a rollback returns to the pins.
     *
     * @return array{crs: string, modsecurity: string}
     */
    public static function expected(): array
    {
        return once(function (): array {
            $update = UpdateRequest::query()->where('component', 'managed_waf')->where('status', 'succeeded')->whereNotNull('ruleset')
                ->latest('updated_at')->first(['release', 'ruleset']);

            return $update !== null && ltrim((string) $update->release, 'v') === ltrim((string) config('release.version'), 'v')
                ? $update->ruleset : self::pinned();
        });
    }

    /** Whether the commits a cell reported equal the pinned ones. A cell that reports none is unreported, never matching. */
    public static function state(mixed $reported): string
    {
        if (! is_array($reported) || ! is_string($reported['crs'] ?? null) || ! is_string($reported['modsecurity'] ?? null)) {
            return self::UNREPORTED;
        }
        $pins = self::expected();

        return hash_equals($pins['crs'], $reported['crs']) && hash_equals($pins['modsecurity'], $reported['modsecurity']) ? self::MATCHING : self::DIFFERENT;
    }

    public const NO_CELLS = 'none';

    /**
     * The worst state among the running cells of a pool: different beats unreported beats pinned. A pool with no running cell has none.
     *
     * @param  iterable<EdgeCell>  $cells
     * @return array{state: string, counts: array<string, int>}
     */
    public static function summary(iterable $cells): array
    {
        $counts = [self::MATCHING => 0, self::DIFFERENT => 0, self::UNREPORTED => 0];
        foreach ($cells as $cell) {
            if ($cell->status === 'stopped') {
                continue;
            }
            $counts[self::state(data_get($cell->capacity, 'ruleset_versions'))]++;
        }
        $state = match (true) {
            array_sum($counts) === 0 => self::NO_CELLS,
            $counts[self::DIFFERENT] > 0 => self::DIFFERENT,
            $counts[self::UNREPORTED] > 0 => self::UNREPORTED,
            default => self::MATCHING,
        };

        return ['state' => $state, 'counts' => $counts];
    }
}
