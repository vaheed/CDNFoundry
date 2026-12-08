<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Shared\Widgets\ResponseTimeWidget;
use App\Models\Domain;
use App\Models\Edge;
use App\Ops\Data\OpsDashboardContext;
use Carbon\CarbonImmutable;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Str;

/** The Telemetry page card: every domain or one, optionally one edge, and a breakdown by edge. */
class ResponseTime extends ResponseTimeWidget
{
    use InteractsWithPageFilters;

    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() === true;
    }

    protected function dimensions(): array
    {
        return [...parent::dimensions(), 'edge' => 'Edges'];
    }

    protected function responseTimeScope(): ?array
    {
        $context = OpsDashboardContext::fromFilters($this->pageFilters, auth()->user());
        if (! $context->isValid()) {
            return null;
        }
        $now = CarbonImmutable::now('UTC');
        $hours = min(24, max(1, (int) ceil(OpsDashboardContext::RANGES[$context->range] / 3600)));
        $edge = $context->edgeId === null ? null : Edge::query()->find($context->edgeId);

        return [
            'domain' => $context->domainId === null ? null : Domain::query()->find($context->domainId),
            'edge' => $context->edgeId,
            'range' => $context->rangeValue(),
            'raw' => ['from' => $now->subHours($hours), 'to' => $now, 'raw' => true],
            'filtered' => $edge === null ? null : "Only requests served by {$edge->name}.",
        ];
    }

    protected function rowLabels(string $dimension, array $rows): array
    {
        if ($dimension !== 'edge') {
            return parent::rowLabels($dimension, $rows);
        }
        $ids = array_filter(array_column($rows, 'edge_id'), fn (mixed $id): bool => Str::isUuid($id));
        $names = Edge::query()->whereKey($ids)->pluck('name', 'id');

        return array_map(fn (array $row): string => (string) ($names[$row['edge_id']] ?? ($row['edge_id'] ?: 'Unknown')), $rows);
    }
}
