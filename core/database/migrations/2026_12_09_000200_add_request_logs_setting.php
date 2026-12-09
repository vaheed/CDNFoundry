<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Expand step: one switch for the Request logs page, API and exports. It starts on, as the feature always was. */
    public function up(): void
    {
        DB::table('system_settings')->insertOrIgnore([
            'group' => 'request_logs', 'revision' => 1, 'created_at' => now(), 'updated_at' => now(),
            'values' => json_encode(['enabled' => true], JSON_THROW_ON_ERROR),
        ]);
    }

    public function down(): void
    {
        DB::table('system_settings')->where('group', 'request_logs')->delete();
    }
};
