<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('update_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('component', 32);
            $table->string('status', 16)->default('requested');
            $table->string('note', 500)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            // What Fleet reports once it acts: the release it deployed, the digest of the signed manifest and the outcome.
            $table->string('release', 100)->nullable();
            $table->char('manifest_sha256', 64)->nullable();
            $table->string('detail', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
        // One unfinished request per component, however many administrators press the button.
        DB::statement("CREATE UNIQUE INDEX update_requests_open ON update_requests (component) WHERE status IN ('requested', 'deploying', 'failed')");
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE update_requests ADD CONSTRAINT update_requests_component CHECK (component IN ('managed_waf', 'upload_scanner', 'platform'))");
            DB::statement("ALTER TABLE update_requests ADD CONSTRAINT update_requests_status CHECK (status IN ('requested', 'deploying', 'succeeded', 'failed', 'rejected', 'cancelled', 'rolled_back'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('update_requests');
    }
};
