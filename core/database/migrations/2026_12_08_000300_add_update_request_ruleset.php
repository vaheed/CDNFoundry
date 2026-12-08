<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The rule engine and rule set commits of an edge image deployed on its own, so cells running it are not read as drift.
        Schema::table('update_requests', function (Blueprint $table): void {
            $table->json('ruleset')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('update_requests', function (Blueprint $table): void {
            $table->dropColumn('ruleset');
        });
    }
};
