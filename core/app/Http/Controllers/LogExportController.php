<?php

namespace App\Http\Controllers;

use App\Jobs\ExportRequestLogs;
use App\Models\Domain;
use App\Models\Operation;
use App\Support\AnalyticsStore;
use App\Support\LogFilters;
use App\Support\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Asks for request logs as a file and hands the file to the account that asked. */
class LogExportController extends Controller
{
    public function store(Request $request, Domain $domain, AnalyticsStore $store): JsonResponse
    {
        Gate::authorize('view', $domain);
        PlatformSettings::requireRequestLogs();

        return $this->accept($request, $store, [$domain->id], $domain->id, $request->user()->isAdmin());
    }

    public function storeForAdmin(Request $request, AnalyticsStore $store): JsonResponse
    {
        PlatformSettings::requireRequestLogs();
        $domainId = $request->validate(['domain_id' => ['sometimes', 'integer', 'exists:domains,id']])['domain_id'] ?? null;

        return $this->accept($request, $store, $domainId === null ? null : [$domainId], $domainId, true);
    }

    public function download(Request $request, Operation $operation): StreamedResponse
    {
        PlatformSettings::requireRequestLogs();
        abort_unless($operation->type === ExportRequestLogs::TYPE && ($operation->input['user_id'] ?? null) === $request->user()->getKey(), 404);
        abort_unless($operation->status === 'succeeded', 409, 'The export is not ready.');
        $disk = Storage::disk('local');
        abort_unless(($operation->result['available'] ?? false) === true && $disk->exists(ExportRequestLogs::path($operation)), 410, 'The export has expired. Request a new one.');
        $format = $operation->input['format'];

        return $disk->download(ExportRequestLogs::path($operation), "request-logs-{$operation->created_at->utc()->format('Ymd-His')}.{$format}", [
            'Content-Type' => ExportRequestLogs::FORMATS[$format], 'X-Content-SHA256' => $operation->result['sha256'], 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @param  list<int>|null  $domainIds */
    private function accept(Request $request, AnalyticsStore $store, ?array $domainIds, ?int $singleDomainId, bool $internal): JsonResponse
    {
        $format = $request->validate(['format' => ['sometimes', 'in:'.implode(',', array_keys(ExportRequestLogs::FORMATS))]])['format'] ?? 'csv';
        $filters = LogFilters::parse($request->input('filters'), 'requests', $internal);
        $window = $store->range($request, true);
        $operation = ExportRequestLogs::request($request->user(), $domainIds, $singleDomainId, $window, $filters, $format, $internal, $request->ip());

        return response()->json(['data' => ['operation_id' => $operation->id, 'status' => $operation->status]], 202);
    }
}
