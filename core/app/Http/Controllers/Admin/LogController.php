<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\AnalyticsStore;
use App\Support\LogFilters;
use App\Support\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LogController extends Controller
{
    public function index(Request $request, string $stream, AnalyticsStore $store): JsonResponse
    {
        if ($stream === 'requests') {
            PlatformSettings::requireRequestLogs();
        }
        $filters = LogFilters::parse($request->query('filters'), $stream, true);
        $range = $store->range($request, true);
        $result = $store->logs(null, $range, $stream, $request->query('cursor'), filters: $filters);

        return response()->json(['data' => $result['items'], 'meta' => [...$store->metadata($range), 'filters' => $filters->toArray(), 'next_cursor' => $result['next_cursor']]]);
    }
}
