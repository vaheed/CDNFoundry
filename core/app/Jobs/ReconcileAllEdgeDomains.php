<?php

namespace App\Jobs;

use App\Models\Domain;
use App\Models\EdgePool;
use App\Models\Operation;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ReconcileAllEdgeDomains implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 600;

    public function __construct(public string $operationId)
    {
        $this->onQueue('bulk_maintenance');
    }

    public function uniqueId(): string
    {
        return $this->operationId;
    }

    public function handle(): void
    {
        $operation = Operation::query()->findOrFail($this->operationId);
        if (! in_array($operation->status, ['pending', 'running'], true)) {
            return;
        }
        // A retried operation that was already waiting for edges starts again from the first domain.
        $restart = $operation->status === 'pending' && ($operation->result['awaiting_acknowledgements'] ?? false);
        if (! $restart && ($operation->result['awaiting_acknowledgements'] ?? false)) {
            return;
        }
        $cursor = $restart ? 0 : (int) ($operation->result['cursor'] ?? 0);
        $dispatched = $restart ? 0 : (int) ($operation->result['domains_dispatched'] ?? 0);
        $policyChange = ($operation->input['reason'] ?? null) === 'pool_policy_changed';
        $pool = isset($operation->input['pool_id']) ? EdgePool::query()->find($operation->input['pool_id']) : null;
        $domains = $pool?->affectedDomains() ?? Domain::query()
            ->whereHas('dnsRecords', fn ($query) => $query->where('mode', 'proxied'))
            ->when($operation->input['edge_id'] ?? null, fn ($query, $edgeId) => $query->whereHas('edgeCells', fn ($cells) => $cells->where('edge_id', $edgeId)));
        $ids = $domains->where('id', '>', $cursor)->orderBy('id')->limit(500)->pluck('id');
        $operation->update(['status' => 'running', 'started_at' => $operation->started_at ?? now(), 'attempts' => $operation->attempts + 1]);
        // A new pool policy is new desired state for each domain; its revision is what edges acknowledge.
        if ($policyChange && $pool !== null) {
            Domain::query()->whereKey($ids)->increment('revision');
        }
        foreach ($ids as $domainId) {
            ReconcileEdgeDomain::dispatch((int) $domainId, true);
        }
        $dispatched += $ids->count();
        $cursor = (int) ($ids->last() ?? $cursor);
        if ($ids->count() === 500) {
            $operation->update(['result' => ['cursor' => $cursor, 'domains_dispatched' => $dispatched]]);
            self::dispatch($operation->id)->delay(now()->addSecond());

            return;
        }
        // CompletePoolReconciliations finishes a policy change once edges have acknowledged it.
        $waits = $policyChange && $pool !== null && $dispatched > 0;
        $operation->update([
            'status' => $waits ? 'running' : 'succeeded',
            'result' => ['cursor' => $cursor, 'domains_dispatched' => $dispatched]
                + ($waits ? ['awaiting_acknowledgements' => true, 'dispatched_at' => now()->toIso8601String()] : []),
            'error' => null, 'finished_at' => $waits ? null : now(),
        ]);
    }

    public function failed(Throwable $exception): void
    {
        Operation::query()->whereKey($this->operationId)->update([
            'status' => 'failed', 'error' => mb_substr($exception->getMessage(), 0, 4000), 'finished_at' => now(),
        ]);
    }
}
