<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Expand step: the Log Push ingest margin and late row lookback. Existing values are kept. */
    private const DEFAULTS = ['ingest_margin_seconds' => 30, 'late_lookback_minutes' => 15];

    public function up(): void
    {
        $row = DB::table('system_settings')->where('group', 'log_push')->first();
        if ($row === null) {
            return;
        }
        $values = json_decode((string) $row->values, true, 32, JSON_THROW_ON_ERROR);
        DB::table('system_settings')->where('group', 'log_push')->update([
            'values' => json_encode([...$values, ...array_diff_key(self::DEFAULTS, $values)], JSON_THROW_ON_ERROR),
            'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $row = DB::table('system_settings')->where('group', 'log_push')->first();
        if ($row === null) {
            return;
        }
        $values = array_diff_key(json_decode((string) $row->values, true, 32, JSON_THROW_ON_ERROR), self::DEFAULTS);
        DB::table('system_settings')->where('group', 'log_push')->update([
            'values' => json_encode($values, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
    }
};
