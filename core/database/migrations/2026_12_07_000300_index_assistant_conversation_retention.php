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
            WHERE indexrelid = to_regclass('assistant_conversations_retention_index') AND NOT indisvalid")) {
            $this->down();
        }

        DB::statement("CREATE INDEX {$concurrently}IF NOT EXISTS assistant_conversations_retention_index
            ON assistant_conversations (updated_at, id)");
    }

    public function down(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY ' : '';
        DB::statement("DROP INDEX {$concurrently}IF EXISTS assistant_conversations_retention_index");
    }
};
