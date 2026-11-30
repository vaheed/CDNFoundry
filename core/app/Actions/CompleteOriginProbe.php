<?php

namespace App\Actions;

use App\Models\EdgeTask;
use App\Models\Operation;
use App\Support\OriginHealth;
use App\Support\OriginProbeOutcome;

final class CompleteOriginProbe
{
    /** The caller holds the operation and task locks and has recorded a terminal task result. */
    public static function apply(EdgeTask $task): void
    {
        $record = $task->currentOriginRecord(lock: true);
        $operation = Operation::query()->find($task->payload['operation_id'] ?? null);
        if ($record !== null && ($operation?->input['scheduled'] ?? false) === true) {
            OriginProbeOutcome::taskAnswered($task, $operation, $record);
        } elseif ($record !== null && ! in_array($task->result['failure_reason'] ?? null, ['worker_unavailable', 'worker_busy', 'task_expired', 'task_replayed'], true)) {
            OriginHealth::record($record, $task->payload['origin_role'] ?? 'primary', 'manual', [
                'status' => $task->result['status'], 'observer' => $task->edge_id, 'at' => $task->result['reported_at'],
                'latency_ms' => $task->result['latency_ms'] ?? null, 'http_status' => $task->result['http_status'] ?? null,
                'failure_reason' => $task->result['failure_reason'] ?? null, 'resolved_address' => $task->result['resolved_address'] ?? null,
                'tls_result' => $task->result['tls_result'] ?? null,
                'address_family' => $task->payload['address_family'] ?? null,
            ]);
        }
        if ($operation !== null && in_array($operation->status, ['pending', 'running'], true)) {
            $tasks = EdgeTask::query()->where('type', 'origin_test')->where('payload->operation_id', $operation->id)->get();
            $completed = $tasks->whereIn('status', ['succeeded', 'failed']);
            $terminal = $tasks->isNotEmpty() && $completed->count() === $tasks->count();
            $operation->update([
                'status' => $terminal ? ($tasks->contains('status', 'failed') ? 'failed' : 'succeeded') : 'running',
                'result' => ['tasks' => $tasks->count(), 'completed' => $completed->count(), 'edges' => $completed->map(fn (EdgeTask $task) => $task->result)->values()->all()],
                'error' => $terminal && $tasks->contains('status', 'failed') ? 'One or more edge origin tests failed.' : null,
                'finished_at' => $terminal ? now() : null,
            ]);
        }
    }
}
