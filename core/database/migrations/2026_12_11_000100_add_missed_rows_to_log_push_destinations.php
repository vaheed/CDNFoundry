<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Rows that reached ClickHouse too late for any run to send them; counted, never silent. */
    public function up(): void
    {
        Schema::table('log_push_destinations', function (Blueprint $table): void {
            $table->unsignedBigInteger('missed_rows')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('log_push_destinations', function (Blueprint $table): void {
            $table->dropColumn('missed_rows');
        });
    }
};
