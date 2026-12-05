<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Usage tables may live on a dedicated database, which cannot reference the control database's edges. The ledger rows of a
     * deleted edge are removed by `cdnf:usage:reconcile` instead of by a foreign key, on every install, so both layouts behave alike.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE usage_counter_producers DROP CONSTRAINT IF EXISTS usage_counter_producers_edge_foreign');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Contract step: the usage ledger keeps no foreign key to edges.');
    }
};
