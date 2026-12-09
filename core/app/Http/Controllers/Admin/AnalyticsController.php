<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AnalyticsStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AnalyticsController extends Controller
{
    public function summary(Request $request, AnalyticsStore $store): JsonResponse
    {
        $range = $store->range($request);

        return response()->json(['data' => $store->summary(null, $range), 'meta' => $store->metadata($range)]);
    }

    public function view(Request $request, string $view, AnalyticsStore $store): JsonResponse
    {
        $range = $store->range($request, $view === 'compression');

        return response()->json(['data' => $store->aggregate(null, $range, $view), 'meta' => $store->metadata($range)]);
    }

    public function compression(Request $request, AnalyticsStore $store): JsonResponse
    {
        $range = $store->range($request, true);

        return response()->json(['data' => $store->aggregate(null, $range, 'compression'), 'meta' => $store->metadata($range)]);
    }

    public function responseTime(Request $request, AnalyticsStore $store): JsonResponse
    {
        $input = $request->validate(['by' => ['nullable', 'string', Rule::in(array_keys(AnalyticsStore::RESPONSE_TIME_DIMENSIONS))], 'order' => ['nullable', 'string', Rule::in(['total', 'origin'])]]);
        $by = $input['by'] ?? null;
        $range = $store->range($request, $by === 'path');

        return response()->json(['data' => $store->responseTimes(null, $range, $by, $input['order'] ?? 'total'), 'meta' => $store->metadata($range)]);
    }
}
