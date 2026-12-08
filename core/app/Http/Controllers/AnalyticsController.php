<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Support\AnalyticsStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AnalyticsController extends Controller
{
    public function summary(Request $request, Domain $domain, AnalyticsStore $store): JsonResponse
    {
        Gate::authorize('view', $domain);
        $range = $store->range($request);

        return response()->json(['data' => $store->summary($domain, $range), 'meta' => $store->metadata($range)]);
    }

    public function view(Request $request, Domain $domain, string $view, AnalyticsStore $store): JsonResponse
    {
        Gate::authorize('view', $domain);
        $rawAggregate = in_array($view, ['top-urls', 'compression', 'security-paths', 'security-agents'], true);
        $range = $store->range($request, $rawAggregate);
        $data = $view === 'top-urls' ? $store->topUrls($domain, $range) : $store->aggregate($domain, $range, $view);

        return response()->json(['data' => $data, 'meta' => $store->metadata($range)]);
    }

    public function compression(Request $request, Domain $domain, AnalyticsStore $store): JsonResponse
    {
        Gate::authorize('view', $domain);
        $range = $store->range($request, true);

        return response()->json(['data' => $store->aggregate($domain, $range, 'compression'), 'meta' => $store->metadata($range)]);
    }

    public function responseTime(Request $request, Domain $domain, AnalyticsStore $store): JsonResponse
    {
        Gate::authorize('view', $domain);
        // Edges are internal names, so only the administrator API breaks down by edge.
        $input = $request->validate(['by' => ['nullable', 'string', Rule::in(['hostname', 'path', 'country'])], 'order' => ['nullable', 'string', Rule::in(['total', 'origin'])]]);
        $by = $input['by'] ?? null;
        $range = $store->range($request, $by === 'path');

        return response()->json(['data' => $store->responseTimes($domain, $range, $by, $input['order'] ?? 'total'), 'meta' => $store->metadata($range)]);
    }
}
