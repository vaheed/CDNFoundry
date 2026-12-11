<?php

namespace App\Filament\Domain\Widgets\Concerns;

use App\Models\Domain;
use App\Support\AnalyticsStore;
use Illuminate\Database\Eloquent\Builder;

/** Range choices, retention bounds, and the domain scope of the domain-user Analytics page. */
final class AnalyticsFilterOptions
{
    public const RANGES = ['24h' => 'Last 24 hours', '7d' => 'Last 7 days', '30d' => 'Last 30 days', 'custom' => 'Custom dates'];

    /** Shown only while a chart click holds the range, so it cannot be chosen from an empty list. */
    public const WINDOW_LABEL = 'Selected period';

    /** Filters a click on a row or a chart point can set, with the label shown on their chip. */
    public const DIMENSIONS = ['status' => 'Status', 'country' => 'Country', 'hostname' => 'Hostname', 'path' => 'Path'];

    /** Hourly aggregates are kept for 400 days; raw events for 7. */
    public const HOURLY_RETENTION_DAYS = 399;

    public const RAW_RETENTION_DAYS = 7;

    public const MAX_RANGE_DAYS = AnalyticsStore::AGGREGATE_MAX_DAYS;

    /**
     * The status, country, hostname and path filters, each checked and normalized. A value that is not valid is left out, so
     * a hand-edited address never reaches a query.
     *
     * @param  array<string, mixed>  $filters
     * @return array{status?: int, country?: string, hostname?: string, path?: string}
     */
    public static function dimensions(array $filters): array
    {
        $dimensions = [];
        $status = filter_var($filters['status'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 100, 'max_range' => 599]]);
        if ($status !== false) {
            $dimensions['status'] = $status;
        }
        if (is_string($filters['country'] ?? null) && preg_match('/^[A-Za-z]{2}$/', $filters['country'])) {
            $dimensions['country'] = strtoupper($filters['country']);
        }
        if (is_string($filters['hostname'] ?? null) && preg_match('/^[A-Za-z0-9.-]{1,253}$/', $filters['hostname'])) {
            $dimensions['hostname'] = strtolower($filters['hostname']);
        }
        if (is_string($filters['path'] ?? null) && str_starts_with($filters['path'], '/') && strlen($filters['path']) <= 512 && ! preg_match('/[\x00-\x1f\x7f]/', $filters['path'])) {
            $dimensions['path'] = $filters['path'];
        }

        return $dimensions;
    }

    /** @return Builder<Domain> */
    public static function assignedDomains(): Builder
    {
        return Domain::query()->whereHas('users', fn (Builder $users): Builder => $users->whereKey(auth()->id()));
    }
}
