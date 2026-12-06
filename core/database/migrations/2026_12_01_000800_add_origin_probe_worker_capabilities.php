<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('edges', function (Blueprint $table): void {
            $table->boolean('origin_probe_worker_ready')->default(false);
            $table->boolean('origin_probe_ipv4')->default(false);
            $table->boolean('origin_probe_ipv6')->default(false);
            $table->timestampTz('origin_probe_reported_at')->nullable();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE edges ADD CONSTRAINT edges_origin_probe_worker_state_check CHECK '
                .'((origin_probe_reported_at IS NOT NULL OR NOT origin_probe_worker_ready) '
                .'AND (origin_probe_worker_ready OR (NOT origin_probe_ipv4 AND NOT origin_probe_ipv6)))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE edges DROP CONSTRAINT IF EXISTS edges_origin_probe_worker_state_check');
        }
        Schema::table('edges', function (Blueprint $table): void {
            $table->dropColumn(['origin_probe_worker_ready', 'origin_probe_ipv4', 'origin_probe_ipv6', 'origin_probe_reported_at']);
        });
    }
};
