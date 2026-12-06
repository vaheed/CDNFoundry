<?php

namespace App\Models\Concerns;

use App\Support\UsageDatabase;

/** A model whose table lives on the usage connection, which is the control connection until a dedicated usage database is configured. */
trait StoredInUsageDatabase
{
    public function getConnectionName(): ?string
    {
        return UsageDatabase::name() ?? parent::getConnectionName();
    }
}
