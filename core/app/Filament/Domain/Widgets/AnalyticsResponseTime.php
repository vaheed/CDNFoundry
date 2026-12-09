<?php

namespace App\Filament\Domain\Widgets;

use App\Filament\Domain\Widgets\Concerns\UsesAnalyticsFilters;
use App\Filament\Shared\Widgets\ResponseTimeWidget;

class AnalyticsResponseTime extends ResponseTimeWidget
{
    use UsesAnalyticsFilters;

    protected function responseTimeScope(): ?array
    {
        $domains = $this->analyticsScope()['domains'];

        return $domains === [] ? null : [
            'domain' => $domains, 'edge' => null, 'range' => $this->analyticsRange(), 'raw' => $this->analyticsRawRange(), 'filtered' => null,
        ];
    }
}
