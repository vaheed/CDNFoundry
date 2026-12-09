<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Support\AnalyticsStore;
use App\Support\LogFilters;
use App\Support\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class DomainLogController extends Controller
{
    public function index(Request $request, Domain $domain, string $stream, AnalyticsStore $store): JsonResponse
    {
        Gate::authorize('view', $domain);
        if ($stream === 'requests') {
            PlatformSettings::requireRequestLogs();
        }
        $internal = $request->user()->isAdmin();
        $filters = LogFilters::parse($request->query('filters'), $stream, $internal);
        $range = $store->range($request, true);
        $result = $store->logs($domain, $range, $stream, $request->query('cursor'), filters: $filters);
        // Edge and DNS cluster names are platform internals that domain users never see.
        $items = $internal ? $result['items'] : array_map(fn (array $row): array => Arr::except($row, ['edge_id', 'dns_cluster']), $result['items']);

        return response()->json(['data' => $items, 'meta' => [...$store->metadata($range), 'filters' => $filters->toArray(), 'next_cursor' => $result['next_cursor']]]);
    }
}
