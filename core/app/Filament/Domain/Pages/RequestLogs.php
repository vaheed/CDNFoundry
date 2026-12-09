<?php

namespace App\Filament\Domain\Pages;

use App\Filament\Domain\Widgets\Concerns\AnalyticsFilterOptions;
use App\Filament\Shared\Pages\RequestLogsPage;
use App\Models\Domain;
use App\Support\AnalyticsStore;
use Illuminate\Database\Eloquent\Builder;

/** Request logs of the domains assigned to the signed-in user, without platform names. */
class RequestLogs extends RequestLogsPage
{
    protected function internal(): bool
    {
        return false;
    }

    protected function domainQuery(): Builder
    {
        return AnalyticsFilterOptions::assignedDomains();
    }

    protected function logScope(): Domain|array|null
    {
        if (blank($this->domain)) {
            return $this->domainQuery()->orderBy('name')->limit(AnalyticsStore::MAX_SCOPE_DOMAINS)->get()->all();
        }

        return $this->domainQuery()->whereKey((int) $this->domain)->first() ?? [];
    }
}
