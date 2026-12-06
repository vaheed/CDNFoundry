<?php

namespace App\Filament\Domain\Widgets;

use App\Filament\Domain\Widgets\Concerns\UsesAnalyticsFilters;
use App\Models\UsageCoverage;
use App\Models\UsageRollup;
use App\Support\PlatformSettings;
use App\Support\UsageDatabase;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;

/** Finalized usage from PostgreSQL rollups, still available when ClickHouse is not. */
class AnalyticsUsage extends Widget
{
    use UsesAnalyticsFilters;

    protected string $view = 'filament.domain.widgets.analytics.usage';

    protected int|string|array $columnSpan = 'full';

    public int $limit = 10;

    public function showMore(): void
    {
        $this->limit = min(100, $this->limit + 20);
    }

    public function showFewer(): void
    {
        $this->limit = 10;
    }

    protected function getViewData(): array
    {
        $domains = $this->analyticsScope()['domains'];
        $range = $this->analyticsRange();
        $now = CarbonImmutable::now('UTC');
        $floor = $now->subDays(app(PlatformSettings::class)->integer('operations', 'usage_hourly_retention_days'))->startOfDay();
        $start = $range['from']->ceilHour();
        $start = $start < $floor ? $floor : $start;
        $end = $range['to']->startOfHour();
        $ids = array_map(fn ($domain): int => (int) $domain->getKey(), $domains);
        $stored = UsageDatabase::attempt(fn (): array => [
            'coverage' => $domains === [] || $start >= $end ? null : UsageCoverage::dashboardSummary($start, $end, $now),
            'counters' => $domains === [] || $start >= $end ? null : UsageRollup::counterSummary($start, $end, $ids),
            'rows' => UsageRollup::query()->with('domain:id,name')->whereIn('domain_id', $ids)
                ->whereIn('status', ['finalized', 'corrected', 'reconciled'])
                ->where('interval_start', '>=', $range['from'])->where('interval_start', '<', $range['to'])
                ->latest('interval_start')->orderBy('domain_id')->limit($this->limit + 1)->get(),
        ]);
        // The usage database can be a separate server. Its failure leaves the rest of the domain page as it is.
        if ($stored === null) {
            return ['unavailable' => true, 'multiple' => false, 'csvDomain' => null, 'coverage' => null, 'counters' => null, 'rows' => [], 'hasMore' => false];
        }
        $rows = $stored['rows'];

        return [
            'unavailable' => false,
            'multiple' => count($domains) > 1,
            'csvDomain' => count($domains) === 1 ? $domains[0] : null,
            'coverage' => $stored['coverage'],
            'counters' => $stored['counters'],
            'rows' => $rows->take($this->limit)->map(fn (UsageRollup $row): array => [
                'domain' => $row->domain_name ?? $row->domain?->name,
                'interval' => $row->interval_start->toIso8601String(),
                'requests' => number_format($row->requests),
                'bytes' => $this->formatBytes($row->bytes_in + $row->bytes_out),
                'dns' => number_format($row->dns_queries),
                'state' => $row->stateBadge(),
            ])->all(),
            'hasMore' => $rows->count() > $this->limit,
        ];
    }
}
