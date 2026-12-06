<?php

use App\Jobs\ReconcileAllEdgeDomains;
use App\Models\Operation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $row = DB::table('system_settings')->where('group', 'public_headers')->first();
        if ($row === null) {
            return;
        }
        $values = json_decode((string) $row->values, true, 32, JSON_THROW_ON_ERROR);
        $values['enabled'] = ($values['enabled'] ?? true) && ! ($values['diagnostics_force_off'] ?? false);
        $values['show_pop_location'] = false;
        unset($values['diagnostics_force_off'], $values['pop_label']);
        DB::table('system_settings')->where('group', 'public_headers')->update([
            'values' => json_encode($values, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
        if (DB::table('dns_records')->where('mode', 'proxied')->exists()) {
            $operation = Operation::query()->create([
                'type' => 'edges.global_reconcile', 'status' => 'pending',
                'input' => ['reason' => 'public_header_controls_migrated'],
            ]);
            ReconcileAllEdgeDomains::dispatch($operation->id)->afterCommit();
        }
    }

    public function down(): void
    {
        $row = DB::table('system_settings')->where('group', 'public_headers')->first();
        if ($row === null) {
            return;
        }
        $values = json_decode((string) $row->values, true, 32, JSON_THROW_ON_ERROR);
        $values['diagnostics_force_off'] = ! $values['enabled'];
        $values['pop_label'] = '';
        unset($values['show_pop_location']);
        DB::table('system_settings')->where('group', 'public_headers')->update([
            'values' => json_encode($values, JSON_THROW_ON_ERROR), 'revision' => $row->revision + 1, 'updated_at' => now(),
        ]);
        if (DB::table('dns_records')->where('mode', 'proxied')->exists()) {
            $operation = Operation::query()->create([
                'type' => 'edges.global_reconcile', 'status' => 'pending',
                'input' => ['reason' => 'public_header_controls_rolled_back'],
            ]);
            ReconcileAllEdgeDomains::dispatch($operation->id)->afterCommit();
        }
    }
};
