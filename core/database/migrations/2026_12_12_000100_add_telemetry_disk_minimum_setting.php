<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Expand step: the free-space minimum of the ClickHouse disk, under which the oldest telemetry is dropped. Existing values are kept. */
    private const DEFAULTS = ['disk_minimum_free_percent' => 15];

    public function up(): void
    {
        $row = DB::table('system_settings')->where('group', 'telemetry')->first();
        if ($row === null) {
            return;
        }
        $values = json_decode((string) $row->values, true, 32, JSON_THROW_ON_ERROR);
        DB::table('system_settings')->where('group', 'telemetry')->update([
            'values' => json_encode([...$values, ...array_diff_key(self::DEFAULTS, $values)], JSON_THROW_ON_ERROR),
            'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $row = DB::table('system_settings')->where('group', 'telemetry')->first();
        if ($row === null) {
            return;
        }
        $values = array_diff_key(json_decode((string) $row->values, true, 32, JSON_THROW_ON_ERROR), self::DEFAULTS);
        DB::table('system_settings')->where('group', 'telemetry')->update([
            'values' => json_encode($values, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
    }
};
