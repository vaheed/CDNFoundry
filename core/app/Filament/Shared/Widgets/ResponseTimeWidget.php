<?php

namespace App\Filament\Shared\Widgets;

use App\Models\Domain;
use App\Support\AnalyticsStore;
use App\Support\GeoVocabulary;
use Filament\Widgets\Widget;
use Throwable;

/**
 * Total and origin response time with one breakdown at a time. Both panels use this card; each subclass decides which
 * domains, edge, and ranges the signed-in user may read and which breakdowns are offered.
 */
abstract class ResponseTimeWidget extends Widget
{
    public const MEASURES = ['total' => 'Total time', 'origin' => 'Origin time'];

    private const PAGE = 10;

    protected string $view = 'filament.shared.widgets.response-time';

    protected int|string|array $columnSpan = 'full';

    public string $tab = 'hostname';

    public string $measure = 'total';

    public int $limit = self::PAGE;

    /** @return array<string, string> */
    protected function dimensions(): array
    {
        return ['hostname' => 'Hostnames', 'path' => 'Paths', 'country' => 'Countries'];
    }

    /**
     * What this card may read, or null when there is nothing in scope. `raw` is the window for paths, null when request
     * details no longer exist for the range.
     *
     * @return array{domain: Domain|array<int, Domain>|null, edge: ?string, range: array<string, mixed>, raw: ?array<string, mixed>, filtered: ?string}|null
     */
    abstract protected function responseTimeScope(): ?array;

    /** @param list<array<string, mixed>> $rows */
    protected function rowLabels(string $dimension, array $rows): array
    {
        return array_map(fn (array $row): string => match ($dimension) {
            'country' => GeoVocabulary::countryName($row['country'] ?? null),
            'path' => (string) $row['path'],
            default => (string) ($row[$dimension] ?: 'Unknown'),
        }, $rows);
    }

    public function selectTab(string $tab): void
    {
        abort_unless(array_key_exists($tab, $this->dimensions()), 404);
        $this->tab = $tab;
        $this->limit = self::PAGE;
    }

    public function updatedMeasure(): void
    {
        $this->limit = self::PAGE;
    }

    public function showMore(): void
    {
        $this->limit = min(AnalyticsStore::RESPONSE_TIME_ROWS, $this->limit + 20);
    }

    public function showFewer(): void
    {
        $this->limit = self::PAGE;
    }

    protected function getViewData(): array
    {
        $dimensions = $this->dimensions();
        $tab = array_key_exists($this->tab, $dimensions) ? $this->tab : 'hostname';
        $measure = array_key_exists($this->measure, self::MEASURES) ? $this->measure : 'total';
        $data = [
            'tabs' => $dimensions, 'active' => $tab, 'measures' => self::MEASURES, 'shown' => $measure, 'filtered' => null,
            'state' => 'no_data', 'overall' => [], 'breakdownState' => 'no_data', 'rows' => [], 'hasMore' => false, 'note' => null,
        ];
        $scope = $this->responseTimeScope();
        if ($scope === null) {
            return $data;
        }
        $data['filtered'] = $scope['filtered'];
        $store = app(AnalyticsStore::class)->withinWidgetBudget();
        try {
            $overall = $store->responseTimes($scope['domain'], $scope['range'], edgeId: $scope['edge'])[0] ?? null;
        } catch (Throwable) {
            return [...$data, 'state' => 'unavailable'];
        }
        if ($overall === null || ($overall['total_requests'] === 0 && $overall['origin_requests'] === 0)) {
            return $data;
        }
        $data['state'] = 'ready';
        foreach (self::MEASURES as $key => $label) {
            $data['overall'][] = ['label' => $label, ...$this->timings($overall, $key)];
        }

        $range = $tab === 'path' ? $scope['raw'] : $scope['range'];
        if ($tab === 'path') {
            $data['note'] = $range === null
                ? 'Request details are kept for 7 days, so this range has no paths.'
                : 'Paths cover the last '.max(1, (int) ceil($range['from']->diffInHours($range['to']))).' hours of the range.';
        }
        if ($range === null) {
            return $data;
        }
        try {
            $rows = $store->responseTimes($scope['domain'], $range, $tab, $measure, $scope['edge']);
        } catch (Throwable) {
            return [...$data, 'breakdownState' => 'unavailable'];
        }
        if ($rows === []) {
            return $data;
        }
        $page = array_slice($rows, 0, $this->limit);

        return [
            ...$data,
            'breakdownState' => 'ready',
            'rows' => array_map(fn (array $row, string $label): array => [
                'label' => $label, 'hostname' => $tab === 'path' ? (string) $row['hostname'] : null, ...$this->timings($row, $measure),
            ], $page, $this->rowLabels($tab, $page)),
            'hasMore' => count($rows) > $this->limit,
        ];
    }

    /** @return array{requests: string, p50: string, p95: string, p99: string} */
    private function timings(array $row, string $measure): array
    {
        $format = fn (?int $value): string => $value === null ? 'No data' : number_format($value);

        return [
            'requests' => number_format((int) $row["{$measure}_requests"]),
            'p50' => $format($row["{$measure}_p50_ms"]), 'p95' => $format($row["{$measure}_p95_ms"]), 'p99' => $format($row["{$measure}_p99_ms"]),
        ];
    }
}
