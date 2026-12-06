<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The usage and reporting tables on a dedicated usage database, created in their current shape. They hold no foreign key: the
     * domains and edges they refer to live on the control database, and a row keeps the domain name and owners it had when it was written.
     * Run with `php artisan migrate --database=usage --path=database/migrations/usage --force`. A colocated install never runs this folder.
     */
    protected $connection = 'usage';

    public function up(): void
    {
        $schema = Schema::connection('usage');
        $schema->create('usage_rollups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('domain_id');
            $table->timestampTz('interval_start');
            $table->timestampTz('interval_end');
            $table->string('granularity', 16)->default('hour');
            foreach (['requests', 'bytes_in', 'bytes_out', 'cache_hits', 'dns_queries'] as $measure) {
                $table->unsignedBigInteger($measure)->default(0);
            }
            $table->string('status', 16)->default('finalized');
            $table->timestampTz('source_finalized_at')->nullable();
            $table->timestampsTz();
            $table->string('domain_name', 253)->nullable();
            $table->jsonb('owner_user_ids')->nullable();
            $table->jsonb('corrections')->nullable();
            foreach (['requests', 'bytes_in', 'bytes_out', 'cache_hits', 'cache_bytes', 'origin_requests', 'mitigations'] as $measure) {
                $table->unsignedBigInteger('counted_'.$measure)->default(0);
            }
            $table->string('counter_state', 12)->nullable();
            $table->jsonb('reconciliation')->nullable();
            $table->unique(['domain_id', 'interval_start', 'granularity'], 'usage_rollups_interval_unique');
            $table->index(['interval_start', 'domain_id']);
            $table->index(['status', 'interval_end'], 'usage_rollups_health_idx');
        });
        $schema->create('usage_coverage', function (Blueprint $table): void {
            $table->id();
            $table->timestampTz('interval_start')->unique();
            $table->timestampTz('interval_end');
            $table->string('status', 16);
            $table->string('reason', 64)->nullable();
            $table->unsignedInteger('domains_with_traffic')->default(0);
            $table->timestampTz('built_at');
        });
        $schema->create('usage_counter_producers', function (Blueprint $table): void {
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
        $schema->create('usage_counter_unattributed', function (Blueprint $table): void {
            $table->id();
            $table->timestampTz('interval_start')->unique();
            $table->unsignedBigInteger('requests')->default(0);
            $table->unsignedBigInteger('bytes_in')->default(0);
            $table->unsignedBigInteger('bytes_out')->default(0);
            $table->timestampsTz();
        });
        if ($schema->getConnection()->getDriverName() === 'pgsql') {
            $db = $schema->getConnection();
            $db->statement("ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_granularity_check CHECK (granularity IN ('hour', 'day', 'month'))");
            $db->statement('ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_interval_check CHECK (interval_end > interval_start)');
            $db->statement("ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_status_check CHECK (status IN ('provisional', 'finalized', 'reconciled', 'corrected', 'incomplete'))");
            $db->statement("ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_owner_user_ids_check CHECK (owner_user_ids IS NULL OR jsonb_typeof(owner_user_ids) = 'array')");
            $db->statement("ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_corrections_check CHECK (corrections IS NULL OR jsonb_typeof(corrections) = 'array')");
            $db->statement("ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_counter_state_check CHECK (counter_state IS NULL OR counter_state IN ('complete', 'partial', 'absent'))");
            $db->statement("ALTER TABLE usage_rollups ADD CONSTRAINT usage_rollups_reconciliation_check CHECK (reconciliation IS NULL OR jsonb_typeof(reconciliation) = 'object')");
            $db->statement("ALTER TABLE usage_coverage ADD CONSTRAINT usage_coverage_status_check CHECK (status IN ('finalized', 'incomplete'))");
            $db->statement('ALTER TABLE usage_coverage ADD CONSTRAINT usage_coverage_interval_check CHECK (interval_end > interval_start)');
            $db->statement("ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_kind_check CHECK (kind IN ('cell', 'dns'))");
            $db->statement("ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_gaps_check CHECK (jsonb_typeof(open_gaps) = 'array' AND jsonb_array_length(open_gaps) <= 64)");
            $db->statement("ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_lost_check CHECK (jsonb_typeof(lost_intervals) = 'array' AND jsonb_array_length(lost_intervals) <= 64)");
            $db->statement('ALTER TABLE usage_counter_producers ADD CONSTRAINT usage_counter_producers_order_check CHECK (last_contiguous_sequence <= highest_sequence)');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The usage store is never dropped by a migration.');
    }
};
