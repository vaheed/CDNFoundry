<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The one view Grafana's usage panels read on a dedicated usage database, with the columns and name of the view the control
     * database has when usage is colocated. It shows no domain name, owner or correction detail.
     */
    protected $connection = 'usage';

    public function up(): void
    {
        if (DB::connection('usage')->getDriverName() !== 'pgsql') {
            return;
        }
        DB::connection('usage')->statement('CREATE OR REPLACE VIEW grafana_usage_rollups AS SELECT domain_id, interval_start, interval_end, granularity, status, requests, bytes_in, bytes_out, cache_hits, dns_queries FROM usage_rollups');
    }

    public function down(): void
    {
        if (DB::connection('usage')->getDriverName() === 'pgsql') {
            DB::connection('usage')->statement('DROP VIEW IF EXISTS grafana_usage_rollups');
        }
    }
};
