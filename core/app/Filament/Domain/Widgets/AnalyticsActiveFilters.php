<?php

namespace App\Filament\Domain\Widgets;

use App\Filament\Domain\Widgets\Concerns\AnalyticsFilterOptions;
use App\Filament\Domain\Widgets\Concerns\UsesAnalyticsFilters;
use Filament\Widgets\Widget;

/** The filters a click set, each with a button that removes it. Shown only while one is active. */
class AnalyticsActiveFilters extends Widget
{
    use UsesAnalyticsFilters;

    protected string $view = 'filament.domain.widgets.analytics.active-filters';

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected function getViewData(): array
    {
        $chips = [];
        foreach ($this->analyticsDimensions() as $field => $value) {
            $chips[] = ['field' => $field, 'label' => AnalyticsFilterOptions::DIMENSIONS[$field], 'value' => (string) $value];
        }
        $window = ($this->pageFilters['range'] ?? null) === 'window';

        return ['chips' => $chips, 'window' => $window];
    }
}
