<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Both are additive with safe defaults, so the previous release keeps working during a rolling upgrade.
        Schema::table('domains', function (Blueprint $table): void {
            $table->jsonb('safe_upload')->nullable();
        });
        Schema::table('edge_pools', function (Blueprint $table): void {
            $table->boolean('upload_scan_capable')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('domains', fn (Blueprint $table) => $table->dropColumn('safe_upload'));
        Schema::table('edge_pools', fn (Blueprint $table) => $table->dropColumn('upload_scan_capable'));
    }
};
