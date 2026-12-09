<?php

namespace App\Http\Controllers;

use App\Http\Resources\OperationResource;
use App\Jobs\ApplyPlatformDnsSettings;
use App\Jobs\BuildUsageRollups;
use App\Jobs\CreateControlBackup;
use App\Jobs\DeleteControlBackup;
use App\Jobs\DispatchOriginTest;
use App\Jobs\ImportDnsZone;
use App\Jobs\PreflightBackupRestore;
use App\Jobs\ReconcileAllDnsZones;
use App\Jobs\ReconcileAllEdgeDomains;
use App\Jobs\ReconcileAllPurges;
use App\Jobs\ReconcileAllTls;
use App\Jobs\ReconcileDnsZone;
use App\Jobs\ReconcileEdgeDomain;
use App\Jobs\ReconcilePlatformRulesets;
use App\Jobs\TestDnsCluster;
use App\Jobs\VerifyDomainNameservers;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Operation;
use App\Support\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

class OperationController extends Controller
{
    public function show(Request $request, Operation $operation): JsonResource
    {
        // The account that asked for a channel test or a log export may read its result.
        if (in_array($operation->type, ['notification.test', 'logs.export'], true) && ($operation->input['user_id'] ?? null) === $request->user()->getKey()) {
            return OperationResource::make($operation);
        }
        if (! $request->user()->isAdmin() || $request->user()->tokenDomainIds() !== null) {
            // Any member of the operation's domain may read it, including a coalesced
            // operation another member started. Global operations are administrator-only.
            $domain = $operation->domain_id === null ? null : Domain::query()->find($operation->domain_id);
            abort_unless($domain !== null && Gate::forUser($request->user())->allows('view', $domain), 403);
        }

        return OperationResource::make($operation);
    }

    public function index(): AnonymousResourceCollection
    {
        return OperationResource::collection(Operation::query()->latest()->cursorPaginate(50));
    }

    public function acknowledge(Request $request, Operation $operation): JsonResponse
    {
        abort_unless($operation->status === 'failed', 409, 'Only failed operations can be acknowledged.');
        if ($operation->acknowledged_at === null) {
            $operation->update(['acknowledged_at' => now(), 'acknowledged_by' => $request->user()->getKey()]);
            AuditLog::record($request->user(), 'operation.failure_acknowledged', $operation, [], $request->ip());
        }

        return response()->json(['data' => OperationResource::make($operation->refresh())->resolve()]);
    }

    public function retry(Request $request, Operation $operation): JsonResponse
    {
        abort_unless($operation->status === 'failed', 409, 'Only failed operations can be retried.');
        abort_unless(in_array($operation->type, ['platform_dns_identity.update', 'system_settings.update', 'domain.nameservers_verify', 'dns.zone_reconcile', 'dns.zone_import', 'dns.cluster_test', 'dns.global_reconcile', 'edge.global_reconcile', 'edges.global_reconcile', 'tls.global_reconcile', 'purges.global_reconcile', 'usage.global_reconcile', 'usage.rebuild', 'backup.create', 'backup.restore', 'backup.delete', 'edge.domain_reconcile', 'edge.platform_ruleset_reconcile', 'edge.origin_test'], true), 422, 'Unsupported operation type.');
        abort_if($operation->targetsRemovedDomain(), 409, 'The domain of this operation was deleted.');
        $operation->update(['status' => 'pending', 'error' => null, 'finished_at' => null, 'acknowledged_at' => null, 'acknowledged_by' => null]);
        AuditLog::record($request->user(), 'operation.retry_requested', $operation, [], $request->ip());
        match ($operation->type) {
            'platform_dns_identity.update' => ApplyPlatformDnsSettings::dispatch($operation->getKey()),
            'system_settings.update' => PlatformSettings::dispatchOperation($operation),
            'domain.nameservers_verify' => VerifyDomainNameservers::dispatch((int) $operation->input['domain_id']),
            'dns.zone_reconcile' => ReconcileDnsZone::dispatch((int) $operation->input['domain_id']),
            'dns.zone_import' => ImportDnsZone::dispatch($operation->getKey()),
            'dns.cluster_test' => TestDnsCluster::dispatch($operation->getKey()),
            'dns.global_reconcile' => ReconcileAllDnsZones::dispatch($operation->getKey()),
            'edge.global_reconcile' => ReconcileAllEdgeDomains::dispatch($operation->getKey()),
            'edges.global_reconcile' => ReconcileAllEdgeDomains::dispatch($operation->getKey()),
            'tls.global_reconcile' => ReconcileAllTls::dispatch($operation->getKey()),
            'purges.global_reconcile' => ReconcileAllPurges::dispatch($operation->getKey()),
            'usage.rebuild' => BuildUsageRollups::dispatch($operation->input['from'], $operation->input['to'], $operation->input['domain_id'] ?? null, $operation->getKey()),
            'usage.global_reconcile' => BuildUsageRollups::dispatch($operation->input['from'], $operation->input['to'], null, $operation->getKey()),
            'backup.create' => CreateControlBackup::dispatch($operation->input['backup_id'], $operation->getKey()),
            'backup.restore' => PreflightBackupRestore::dispatch($operation->input['backup_id'], $operation->getKey()),
            'backup.delete' => DeleteControlBackup::dispatch($operation->input['backup_id'], $operation->getKey()),
            'edge.domain_reconcile' => ReconcileEdgeDomain::dispatch((int) $operation->input['domain_id']),
            'edge.platform_ruleset_reconcile' => ReconcilePlatformRulesets::dispatch($operation->getKey()),
            'edge.origin_test' => DispatchOriginTest::dispatch($operation->getKey()),
        };

        return response()->json(['data' => OperationResource::make($operation->refresh())->resolve()], 202);
    }
}
