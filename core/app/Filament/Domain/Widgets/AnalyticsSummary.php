<?php

namespace App\Filament\Domain\Widgets;

use App\Filament\Domain\Widgets\Concerns\UsesAnalyticsFilters;
use App\Ops\Support\MetricFormatter;
use Filament\Widgets\Widget;
use Throwable;

class AnalyticsSummary extends Widget
{
    use UsesAnalyticsFilters;

    protected string $view = 'filament.domain.widgets.analytics.summary';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected function appliedFilters(): array
    {
        return ['status', 'country', 'hostname'];
    }

    protected function getViewData(): array
    {
        $scope = $this->analyticsScope();
        $range = $this->analyticsRange();
        $store = $this->analyticsStore();
        $count = count($scope['domains']);
        $label = match (true) {
            $count === 1 => $scope['domains'][0]->name,
            $scope['total'] > $count => "The first {$count} of {$scope['total']} domains by name. Choose domains in the filter to see the others.",
            $scope['selected'] => "{$count} selected domains",
            default => "All {$count} domains",
        };
        $base = ['ignored' => $this->ignoredFilterNames(), 'dnsNotFiltered' => $this->analyticsDimensions() !== [], 'label' => $label, 'scope' => $scope, 'range' => $range, 'meta' => $store->metadata($range), 'state' => 'ready', 'items' => []];
        if ($scope['domains'] === []) {
            return [...$base, 'state' => 'empty'];
        }
        try {
            $summary = $store->summary($scope['domains'], $range);
        } catch (Throwable) {
            return [...$base, 'state' => 'unavailable'];
        }
        $requests = (int) ($summary['requests'] ?? 0);
        $comparison = $this->analyticsComparisonRange();
        $previous = null;
        if ($comparison !== null) {
            try {
                $previous = $store->summary($scope['domains'], $comparison);
            } catch (Throwable) {
                $previous = null;
            }
        }
        $change = fn (string $key, ?float $current = null, ?float $before = null): ?string => $comparison === null ? null
            : ($previous === null ? 'Previous period unavailable' : app(MetricFormatter::class)->change($current ?? (float) ($summary[$key] ?? 0), $before ?? (float) ($previous[$key] ?? 0)));

        return [...$base, 'items' => [
            ['label' => 'Requests', 'value' => number_format($requests), 'change' => $change('requests')],
            ['label' => 'Bandwidth', 'value' => $this->formatBytes(((int) ($summary['bytes_in'] ?? 0)) + ((int) ($summary['bytes_out'] ?? 0))),
                'change' => $change('bytes', (float) ($summary['bytes_in'] ?? 0) + (float) ($summary['bytes_out'] ?? 0), (float) ($previous['bytes_in'] ?? 0) + (float) ($previous['bytes_out'] ?? 0))],
            ['label' => 'Cache hit ratio', 'value' => number_format(((float) ($summary['cache_ratio'] ?? 0)) * 100, 1).'%', 'note' => number_format((int) ($summary['cache_hits'] ?? 0)).' from cache', 'change' => $change('cache_ratio')],
            ['label' => 'Origin errors', 'value' => number_format((int) ($summary['origin_errors'] ?? 0)), 'tone' => ((int) ($summary['origin_errors'] ?? 0)) > 0 ? 'warning' : 'neutral', 'change' => $change('origin_errors')],
            ['label' => 'DNS queries', 'value' => number_format((int) ($summary['dns_queries'] ?? 0)), 'note' => $base['dnsNotFiltered'] ? 'Not filtered' : null, 'change' => $change('dns_queries')],
        ]];
    }
}
