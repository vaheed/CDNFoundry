<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_settings', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(1);
            $table->string('provider', 24)->default('openai');
            $table->string('model', 128)->nullable();
            $table->string('endpoint_fingerprint', 64)->nullable();
            $table->text('credential')->nullable();
            $table->boolean('enabled')->default(false);
            $table->boolean('admin_enabled')->default(false);
            $table->boolean('domain_enabled')->default(false);
            $table->boolean('external_sharing')->default(false);
            $table->unsignedSmallInteger('timeout_seconds')->default(15);
            $table->unsignedInteger('daily_requests')->default(100);
            $table->unsignedInteger('daily_user_requests')->default(10);
            $table->unsignedInteger('daily_tokens')->default(100000);
            $table->foreignUuid('last_test_operation_id')->nullable()->constrained('operations')->nullOnDelete();
            $table->timestampsTz();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE assistant_settings ADD CONSTRAINT assistant_settings_valid CHECK (
                id = 1 AND revision >= 1 AND provider IN ('openai', 'private')
                AND timeout_seconds BETWEEN 3 AND 30
                AND daily_requests BETWEEN 1 AND 10000
                AND daily_user_requests BETWEEN 1 AND daily_requests
                AND daily_tokens BETWEEN 1024 AND 10000000
                AND (NOT enabled OR (model IS NOT NULL AND (provider = 'private' OR (credential IS NOT NULL AND external_sharing))))
            )");
        }

        DB::table('assistant_settings')->insert(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_settings');
    }
};
