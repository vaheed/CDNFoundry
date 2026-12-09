<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Support\AnalyticsStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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

    /** The cache and origin tables of the Analytics page. Path and error tables read raw events of the range's last 24 hours. */
    public function diagnosis(Request $request, Domain $domain, AnalyticsStore $store): JsonResponse
    {
        Gate::authorize('view', $domain);
        $focus = $request->validate(['focus' => ['required', 'string', Rule::in(['cache', 'origin'])]])['focus'];
        $range = $store->range($request);
        $events = ['from' => $range['from']->max($range['to']->subDay()), 'to' => $range['to'], 'raw' => true];
        $tables = array_map(fn (array $table): array => Arr::only($table, ['key', 'title', 'rows']), $store->investigation($domain, $range, $events, $focus));

        return response()->json(['data' => $tables, 'meta' => [...$store->metadata($range), 'events_from' => $events['from']->toIso8601String()]]);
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
