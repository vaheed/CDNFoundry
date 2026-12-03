<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Expand step for counter-backed usage. A producer (one cell) reports closed five-minute buckets with a sequence number per
     * generation. The ledger keeps one row per producer generation, not one per interval or domain: the last contiguous sequence,
     * the highest one, the open gaps and the explicitly lost intervals. The counted totals are added to separate columns of the
     * hourly row, so the analytics path and the counter path can be compared and neither overwrites the other.
     */
    public function up(): void
    {
        Schema::create('usage_counter_producers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('edge_id');
            $table->string('kind', 8);
            $table->string('name', 64);
            $table->string('generation', 64);
            $table->unsignedBigInteger('last_contiguous_sequence')->default(0);
            $table->unsignedBigInteger('highest_sequence')->default(0);
            $table->timestampTz('first_bucket_start')->nullable();
            $table->timestampTz('through')->nullable();
            $table->jsonb('open_gaps')->default('[]');
            $table->jsonb('lost_intervals')->default('[]');
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('last_report_at')->nullable();
            $table->timestampsTz();
            $table->unique(['edge_id', 'kind', 'name', 'generation']);
            $table->index('last_report_at');
        });
        Schema::create('usage_counter_unattributed', function (Blueprint $table): void {
            $table->id();
            $table->timestampTz('interval_start')->unique();
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('bytes_in')->default(0);
            $table->unsignedBigInteger('bytes_out')->default(0);
            $table->timestampsTz();
        });
        Schema::table('usage_rollups', function (Blueprint $table): void {
            foreach (['requests', 'bytes_in', 'bytes_out', 'cache_hits', 'cache_bytes', 'origin_requests', 'mitigations'] as $measure) {
                $table->unsignedBigInteger('counted_'.$measure)->default(0);
            }
            $table->string('counter_state', 12)->nullable();
            $table->jsonb('reconciliation')->nullable();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_kind_check CHECK (kind IN ('cell', 'dns'))");
            DB::statement("ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_gaps_check CHECK (jsonb_typeof(open_gaps) = 'array' AND jsonb_array_length(open_gaps) <= 64)");
            DB::statement("ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_lost_check CHECK (jsonb_typeof(lost_intervals) = 'array' AND jsonb_array_length(lost_intervals) <= 64)");
            DB::statement('ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_order_check CHECK (last_contiguous_sequence <= highest_sequence)');
            DB::statement('ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_edge_foreign FOREIGN KEY (edge_id) REFERENCES edges (id) ON DELETE CASCADE');
            DB::statement("ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_counter_state_check CHECK (counter_state IS NULL OR counter_state IN ('complete', 'partial', 'absent'))");
            DB::statement("ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_reconciliation_check CHECK (reconciliation IS NULL OR jsonb_typeof(reconciliation) = 'object')");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Expand-only migration: the usage counter ledger stays until a contract release.');
    }
};
