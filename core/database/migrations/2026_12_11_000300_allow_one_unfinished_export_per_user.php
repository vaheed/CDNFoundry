<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    /**
     * One unfinished request log export per user, held by the database instead of a check and a separate insert. Older
     * duplicates left by that race are failed first, so the index can be built.
     */
    public function up(): void
    {
        $pgsql = DB::getDriverName() === 'pgsql';
        $user = $pgsql ? "(input->>'user_id')" : "json_extract(input, '$.user_id')";
        $duplicates = DB::table('operations')->where('type', 'logs.export')->whereIn('status', ['pending', 'running'])
            ->orderByDesc('created_at')->get(['id', 'input'])
            ->groupBy(fn (object $operation): string => (string) (json_decode((string) $operation->input, true)['user_id'] ?? ''))
            ->flatMap(fn ($operations) => $operations->slice(1)->pluck('id'));
        DB::table('operations')->whereIn('id', $duplicates->all())->update([
            'status' => 'failed', 'finished_at' => now(), 'updated_at' => now(), 'error' => 'export_failed: The export could not be written.',
        ]);
        if ($pgsql && DB::selectOne("SELECT 1 FROM pg_index WHERE indexrelid = to_regclass('operations_one_unfinished_export') AND NOT indisvalid")) {
            $this->down();
        }
        $concurrently = $pgsql ? 'CONCURRENTLY ' : '';
        DB::statement("CREATE UNIQUE INDEX {$concurrently}IF NOT EXISTS operations_one_unfinished_export
            ON operations ({$user}) WHERE type = 'logs.export' AND status IN ('pending', 'running')");
    }

    public function down(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY ' : '';
        DB::statement("DROP INDEX {$concurrently}IF EXISTS operations_one_unfinished_export");
    }
};
