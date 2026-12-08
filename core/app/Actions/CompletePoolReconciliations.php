<?php

namespace App\Actions;

use App\Models\EdgePool;
use App\Models\Operation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class CompletePoolReconciliations
{
    private const ACKNOWLEDGEMENT_MINUTES = 30;

    /** A pool policy change succeeds when edges serve every affected domain's current revision. */
    public static function execute(): void
    {
        Operation::query()->where('type', 'edge.global_reconcile')->where('status', 'running')
            ->where('input->reason', 'pool_policy_changed')->orderBy('created_at')->limit(32)->get()
            ->each(function (Operation $operation): void {
                if (! ($operation->result['awaiting_acknowledgements'] ?? false)) {
                    return;
                }
                $pool = EdgePool::query()->find($operation->input['pool_id'] ?? null);
                $waiting = $pool?->affectedDomains()->where(fn (Builder $domain) => $domain
                    ->whereNull('active_edge_revision')->orWhereColumn('active_edge_revision', '<', 'revision')
                    ->orWhereDoesntHave('edgePlacement', fn (Builder $placement) => $placement->whereIn('state', ['active', 'draining'])))
                    ->count() ?? 0;
                $expired = Carbon::parse($operation->result['dispatched_at'])->addMinutes(self::ACKNOWLEDGEMENT_MINUTES)->isPast();
                if ($waiting > 0 && ! $expired) {
                    return;
                }
                $operation->update([
                    'status' => $waiting === 0 ? 'succeeded' : 'failed',
                    'result' => [...$operation->result, 'awaiting_acknowledgements' => $waiting > 0, 'domains_waiting' => $waiting],
                    'error' => $waiting === 0 ? null : "Edges have not acknowledged {$waiting} domain(s). They keep their previous configuration; check edge and cell health, then retry.",
                    'finished_at' => now(),
                ]);
            });
    }
}
