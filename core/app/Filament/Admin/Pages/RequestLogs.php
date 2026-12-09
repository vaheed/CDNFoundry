<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Shared\Pages\RequestLogsPage;
use App\Models\Domain;
use Illuminate\Database\Eloquent\Builder;

/** Request logs of every domain, with edge and cell names. */
class RequestLogs extends RequestLogsPage
{
    protected function internal(): bool
    {
        return true;
    }

    protected function domainQuery(): Builder
    {
        return Domain::query();
    }

    protected function logScope(): Domain|array|null
    {
        return blank($this->domain) ? null : (Domain::query()->find((int) $this->domain) ?? []);
    }
}
