<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var bool */
    public $withinTransaction = false;

    public function up(): void
    {
        foreach (['origin_probe_primary_family', 'origin_probe_backup_family'] as $column) {
            if (! Schema::hasColumn('dns_records', $column)) {
                Schema::table('dns_records', function (Blueprint $table) use ($column): void {
                    $table->unsignedSmallInteger($column)->nullable();
                });
            }
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='dns_records'::regclass AND conname='dns_records_origin_probe_family_check') THEN
        ALTER TABLE dns_records ADD CONSTRAINT dns_records_origin_probe_family_check CHECK
            ((origin_probe_primary_family IS NULL OR origin_probe_primary_family IN (4,6))
             AND (origin_probe_backup_family IS NULL OR origin_probe_backup_family IN (4,6))) NOT VALID;
    END IF;
END $$;
SQL);
            // Validate after the short schema changes have committed, so the validation scan does not retain their write lock.
            DB::statement('ALTER TABLE dns_records VALIDATE CONSTRAINT dns_records_origin_probe_family_check');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE dns_records DROP CONSTRAINT IF EXISTS dns_records_origin_probe_family_check');
        }
        foreach (['origin_probe_primary_family', 'origin_probe_backup_family'] as $column) {
            if (Schema::hasColumn('dns_records', $column)) {
                Schema::table('dns_records', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
