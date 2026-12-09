<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Expand step: thresholds of the server error and response time notifications. Existing values are kept. */
    private const DEFAULTS = [
        'server_error_percent' => 10, 'server_error_min_requests' => 100,
        'response_time_jump_percent' => 100, 'response_time_min_ms' => 500, 'response_time_min_requests' => 100,
    ];

    public function up(): void
    {
        $row = DB::table('system_settings')->where('group', 'notifications')->first();
        if ($row === null) {
            return;
        }
        $values = json_decode((string) $row->values, true, 32, JSON_THROW_ON_ERROR);
        DB::table('system_settings')->where('group', 'notifications')->update([
            'values' => json_encode([...$values, ...array_diff_key(self::DEFAULTS, $values)], JSON_THROW_ON_ERROR),
            'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $row = DB::table('system_settings')->where('group', 'notifications')->first();
        if ($row === null) {
            return;
        }
        $values = array_diff_key(json_decode((string) $row->values, true, 32, JSON_THROW_ON_ERROR), self::DEFAULTS);
        DB::table('system_settings')->where('group', 'notifications')->update([
            'values' => json_encode($values, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
    }
};
