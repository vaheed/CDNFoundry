<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY ' : '';
        if ($concurrently !== '' && DB::selectOne("SELECT 1 FROM pg_index
            WHERE indexrelid = to_regclass('operations_assistant_connection_budget_index') AND NOT indisvalid")) {
            $this->down();
        }

        DB::statement("CREATE INDEX {$concurrently}IF NOT EXISTS operations_assistant_connection_budget_index
            ON operations (created_at, actor_id) WHERE type = 'assistant_connection_test'");
    }

    public function down(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY ' : '';
        DB::statement("DROP INDEX {$concurrently}IF EXISTS operations_assistant_connection_budget_index");
    }
};
