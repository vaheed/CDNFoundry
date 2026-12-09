<?php

namespace App\Http\Controllers;

use App\Jobs\ReconcileEdgeDomain;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\EdgePool;
use App\Models\Operation;
use App\Support\SafeUploadData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SafeUploadController extends Controller
{
    public function show(Domain $domain): JsonResponse
    {
        Gate::authorize('view', $domain);

        return response()->json(['data' => SafeUploadData::forDomain($domain)]);
    }

    public function update(Request $request, Domain $domain): JsonResponse
    {
        Gate::authorize('update', $domain);
        $settings = SafeUploadData::validate($request->all());
        if ($settings['mode'] !== 'off' && ! EdgePool::canHost($domain, 'upload_scan_capable')) {
            return response()->json([
                'message' => 'No enabled pool with upload scanning can host this domain. An administrator must enable it on a shared pool first.',
                'code' => 'upload_scan_pool_unavailable', 'details' => (object) [],
            ], 409);
        }
        DB::transaction(function () use ($request, $domain, $settings): void {
            $locked = Domain::query()->lockForUpdate()->findOrFail($domain->id);
            Gate::authorize('update', $locked);
            $locked->update(['safe_upload' => $settings, 'revision' => $locked->revision + 1]);
            AuditLog::record($request->user(), 'safe_upload.updated', $locked, ['mode' => $settings['mode'], 'revision' => $locked->revision], $request->ip());
        });
        $operation = Operation::coalesceDomain('edge.domain_reconcile', $domain->id, $request->user()->id);
        ReconcileEdgeDomain::dispatch($domain->id)->afterCommit();

        return response()->json(['data' => [...SafeUploadData::forDomain($domain->refresh()), 'operation_id' => $operation->id, 'status' => $operation->status]], 202);
    }
}
