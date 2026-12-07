<?php

namespace App\Ai\Tools;

use App\Ai\AssistantScope;
use App\Exceptions\AnalyticsUnavailableException;
use App\Models\UsageRollup;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

final readonly class InspectAssistantDomainTraffic implements Tool
{
    public function __construct(private AssistantScope $scope, private AnalyticsStore $analytics) {}

    public function description(): string
    {
        return 'Read aggregate request, DNS, cache, origin error, and security counts for the selected domain over the last 24 complete UTC hours.';
    }

    public function handle(Request $request): string
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages(['arguments' => 'This tool uses the selected domain and a fixed 24-hour period.']);
        }

        $domain = $this->scope->domain();
        if ($domain === null) {
            return '{"availability":"unavailable"}';
        }

        $to = CarbonImmutable::now('UTC')->startOfHour();
        $range = ['from' => $to->subDay(), 'to' => $to, 'raw' => false];
        try {
            $totals = $this->analytics->withinWidgetBudget()->summary($domain, $range, includeDiagnostics: true);
        } catch (AnalyticsUnavailableException) {
            return $this->accountingSummary($domain->id, $range['from'], $to);
        }
        $metadata = $this->analytics->metadata($range);

        return json_encode([
            'availability' => 'available',
            'source' => 'analytics',
            'domain' => $domain->name,
            'from' => $metadata['from'],
            'to' => $metadata['to'],
            'partial' => $metadata['partial'],
            'finalized_until' => $metadata['finalized_until'],
            'requests' => (int) ($totals['requests'] ?? 0),
            'dns_queries' => (int) ($totals['dns_queries'] ?? 0),
            'cache_hits' => (int) ($totals['cache_hits'] ?? 0),
            'origin_errors' => (int) ($totals['origin_errors'] ?? 0),
            'responses_502' => (int) ($totals['responses_502'] ?? 0),
            'cache_misses' => (int) ($totals['cache_misses'] ?? 0),
            'cache_expirations' => (int) ($totals['cache_expirations'] ?? 0),
            'cache_bypasses' => (int) ($totals['cache_bypasses'] ?? 0),
            'security_blocks' => (int) ($totals['security_blocks'] ?? 0),
            'bytes_out' => (int) ($totals['bytes_out'] ?? 0),
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    private function accountingSummary(int $domainId, CarbonImmutable $from, CarbonImmutable $to): string
    {
        try {
            $hours = UsageRollup::query()->where('domain_id', $domainId)->where('granularity', 'hour')
                ->where('interval_start', '>=', $from)->where('interval_end', '<=', $to)
                ->whereIn('status', ['finalized', 'corrected', 'reconciled'])
                ->orderBy('interval_start')->limit(24)->get(['requests', 'cache_hits', 'bytes_out', 'source_finalized_at']);
        } catch (QueryException) {
            return '{"availability":"unavailable","reason":"analytics_unavailable"}';
        }

        if ($hours->isEmpty()) {
            return '{"availability":"unavailable","reason":"analytics_unavailable"}';
        }

        return json_encode([
            'availability' => 'available',
            'source' => 'accounting',
            'reason' => 'analytics_unavailable',
            'partial' => true,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'accounting_hours' => $hours->count(),
            'last_accounting_finalization' => $hours->max('source_finalized_at')?->toIso8601String(),
            'requests' => (int) $hours->sum('requests'),
            'cache_hits' => (int) $hours->sum('cache_hits'),
            'bytes_out' => (int) $hours->sum('bytes_out'),
        ], JSON_THROW_ON_ERROR);
    }
}
