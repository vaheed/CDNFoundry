<?php

namespace App\Jobs;

use App\Enums\DomainLifecycleState;
use App\Models\DnsRecord;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\EdgeTask;
use App\Models\Operation;
use App\Support\ArtifactSigner;
use App\Support\OriginHealth;
use App\Support\OriginMonitoring;
use App\Support\OriginProbePlanner;
use App\Support\PlatformSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class DispatchOriginTest implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $operationId)
    {
        $this->onQueue('edge');
    }

    public function handle(): void
    {
        DB::transaction(function (): void {
            $this->dispatchTasks(Operation::query()->lockForUpdate()->findOrFail($this->operationId));
        }, 3);
    }

    private function dispatchTasks(Operation $operation): void
    {
        if (! in_array($operation->status, ['pending', 'running'], true)) {
            return;
        }
        if (($operation->input['scheduled'] ?? false) === true && ! OriginMonitoring::enabled()) {
            $operation->update(['status' => 'failed', 'error' => 'Active origin monitoring is off.', 'finished_at' => now()]);

            return;
        }
        $domain = Domain::query()->lockForUpdate()->find($operation->input['domain_id'] ?? null);
        $actor = $operation->actor;
        $authorized = $actor !== null
            ? (! $actor->isDisabled() && $domain !== null && Gate::forUser($actor)->allows('update', $domain))
            : ($operation->input['scheduled'] ?? false) === true;
        if (! $authorized || $domain === null || $domain->lifecycle_state !== DomainLifecycleState::Active
            || $domain->nameservers_verified_at === null || $domain->disabled_at !== null) {
            $operation->update(['status' => 'failed', 'error' => 'Origin test authorization or active domain state changed; request a new test.', 'finished_at' => now()]);

            return;
        }
        $record = DnsRecord::query()->where('domain_id', $domain->id)->lockForUpdate()->find($operation->input['record_id']);
        $role = $operation->input['origin_role'] ?? 'primary';
        $origin = $role === 'backup' ? ($record?->origin['backup'] ?? null) : $record?->origin;
        $checksum = $operation->input['origin_checksum'] ?? null;
        if ($record === null || $record->mode !== 'proxied' || ! is_array($origin) || ! is_string($checksum)
            || ! hash_equals($checksum, hash('sha256', ArtifactSigner::encode($origin)))) {
            $operation->update(['status' => 'failed', 'error' => 'The origin changed or this test predates configuration binding; request a new test.', 'finished_at' => now()]);

            return;
        }
        $tasks = EdgeTask::query()->where('type', 'origin_test')->where('payload->operation_id', $operation->id)->get();
        // A committed dispatch fixes its recipients. Retries cannot expand
        // this operation as edge availability changes.
        if ($tasks->isEmpty()) {
            $selected = collect($operation->input['edge_ids'] ?? []);
            $placement = Edge::query()->whereIn('id', Domain::query()->findOrFail($record->domain_id)->placementEdgeIds())->orderBy('id')->get();
            $usable = $placement->filter(fn (Edge $edge): bool => $edge->enabled && ! $edge->drained && $edge->identity_revoked_at === null && $edge->registered_at !== null
                && $edge->last_heartbeat_at !== null && $edge->last_heartbeat_at >= now()->subSeconds(app(PlatformSettings::class)->integer('edge_runtime', 'heartbeat_fresh_seconds')));
            $reportedAfter = now()->subSeconds(app(PlatformSettings::class)->integer('edge_runtime', 'heartbeat_fresh_seconds'));
            $scheduled = ($operation->input['scheduled'] ?? false) === true;
            $cursor = $role === 'backup' ? 'origin_probe_backup_family' : 'origin_probe_primary_family';
            $addresses = $operation->input['addresses'] ?? [];
            $family = OriginProbePlanner::nextFamily($addresses, $scheduled ? $record->getAttribute($cursor) : null);
            if (! $scheduled) {
                $manualCandidates = $selected->isEmpty() ? $usable : $usable->whereIn('id', $selected->all());
                $family = collect(OriginProbePlanner::families($addresses))->first(
                    fn (int $candidate): bool => $manualCandidates->contains(fn (Edge $edge): bool => OriginProbePlanner::supports($edge, $candidate, $reportedAfter))) ?? $family;
            }
            if ($family === null) {
                $operation->update(['status' => 'failed', 'error' => 'No approved origin address family is available; request a fresh test.', 'finished_at' => now()]);

                return;
            }
            if ($scheduled) {
                // The row lock advances one durable cursor per origin role, including intervals with no compatible worker.
                // A committed task fixes its family; the tasks-is-empty guard prevents retries advancing it twice.
                $record->forceFill([$cursor => $family])->save();
            }
            $operation->input = [...$operation->input, 'address_family' => $family];
            $usable = $usable->filter(fn (Edge $edge): bool => OriginProbePlanner::supports($edge, $family, $reportedAfter));
            if ($selected->isNotEmpty()) {
                // The person who asked chose the edges, from the domain's placement only.
                $edges = $usable->whereIn('id', $selected->all())->sortBy('id')->take(20)->values();
            } else {
                // The control plane schedules; it never probes the fleet. A scheduled check uses one representative from each of a few
                // reachability groups, and a manual test uses the single best-ranked one, so the count does not grow with the edges.
                $maximum = ($operation->input['scheduled'] ?? false) === true ? app(PlatformSettings::class)->integer('origin_monitoring', 'max_representatives') : 1;
                $destination = strtolower($origin['host']).':'.((int) ($origin['port'] ?? 0));
                // A worker that has used its probe-time budget for the minute is skipped, so another worker of its group takes the probe.
                $capable = $usable->filter(fn (Edge $edge): bool => OriginMonitoring::workerHasCapacity($edge->id));
                $plan = OriginProbePlanner::plan($placement, $capable, $destination, $maximum, $family, $reportedAfter);
                $edges = collect($plan['representatives']);
                $operation->input = [...$operation->input, 'groups' => $plan['groups']];
                if (($operation->input['scheduled'] ?? false) === true) {
                    // Probes that test the same thing from the same groups are one probe: copy the newest result to this record.
                    $fingerprint = OriginMonitoring::fingerprint($origin, $plan['groups'], $family);
                    $shared = OriginMonitoring::sharedSignal($fingerprint, (int) $record->id, $role);
                    if ($shared !== null) {
                        OriginHealth::record($record, $role, 'active', [...$shared, 'observer' => null, 'shared' => true, 'fingerprint' => $fingerprint]);
                        $operation->update(['status' => 'succeeded', 'started_at' => now(), 'finished_at' => now(), 'input' => $operation->input,
                            'result' => ['tasks' => 0, 'completed' => 0, 'edges' => [], 'shared' => true]]);

                        return;
                    }
                }
            }
            if ($edges->isNotEmpty()) {
                // The budgets are charged before a task exists: a destination receives at most a fixed number of probes a minute.
                $destination = OriginMonitoring::destination($origin);
                $allowed = OriginMonitoring::allowance($destination, (int) $record->domain_id, $edges->count());
                if ($allowed === 0) {
                    $operation->update(['status' => 'failed', 'error' => 'The probe budget of this origin or domain is used up for now; the check runs again on a later pass.', 'finished_at' => now()]);

                    return;
                }
                $edges = $edges->take($allowed)->values();
            }
            if ($edges->isEmpty()) {
                if ($scheduled) {
                    OriginHealth::record($record, $role, 'active', ['status' => 'unhealthy', 'scope' => 'worker', 'failure_reason' => 'no_compatible_worker',
                        'address_family' => $family, 'not_monitored' => implode(',', array_column($operation->input['groups'] ?? [], 'group')),
                        'regions' => array_map(fn (array $group): array => ['group' => $group['group'], 'state' => 'unknown', 'address_family' => $family], $operation->input['groups'] ?? [])]);
                }
                $operation->update(['status' => 'failed', 'input' => $operation->input, 'error' => 'No selected worker has fresh compatible egress and available capacity.', 'finished_at' => now()]);

                return;
            }
            foreach ($edges as $edge) {
                EdgeTask::query()->create(['id' => (string) Str::uuid(), 'edge_id' => $edge->id, 'type' => 'origin_test', 'status' => 'pending', 'payload' => [
                    'operation_id' => $operation->id, 'domain_id' => $record->domain_id, 'record_id' => $record->id, 'destination' => OriginMonitoring::destination($origin), 'probe_expires_at' => OriginMonitoring::taskExpiry(($operation->input['scheduled'] ?? false) === true),
                    'origin_role' => $role, 'origin' => $origin, 'addresses' => $operation->input['addresses'],
                    'origin_checksum' => OriginHealth::checksum($origin), 'probe_signal' => $scheduled ? 'active' : 'manual',
                    'address_family' => $family, 'probe_group' => OriginProbePlanner::group($edge),
                    'private_allowlist' => app(PlatformSettings::class)->get('origin_safety', 'private_origin_allowlist'),
                    'blocked_networks' => app(PlatformSettings::class)->get('origin_safety', 'blocked_origin_networks'),
                ]]);
            }
        }
        $tasks = EdgeTask::query()->where('type', 'origin_test')->where('payload->operation_id', $operation->id)->get();
        $completed = $tasks->whereIn('status', ['succeeded', 'failed']);
        $terminal = $tasks->isNotEmpty() && $completed->count() === $tasks->count();
        $operation->update([
            'status' => $terminal ? ($tasks->contains('status', 'failed') ? 'failed' : 'succeeded') : 'running',
            'started_at' => $operation->started_at ?? now(),
            'result' => ['tasks' => $tasks->count(), 'completed' => $completed->count(), 'edges' => $completed->map(fn (EdgeTask $task) => $task->result)->values()->all()],
            'finished_at' => $terminal ? now() : null,
        ]);
    }
}
