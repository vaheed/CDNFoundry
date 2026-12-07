<?php

namespace App\Ai\Tools;

use App\Ai\AssistantScope;
use App\Exceptions\AnalyticsUnavailableException;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
            $totals = $this->analytics->withinWidgetBudget()->summary($domain, $range);
        } catch (AnalyticsUnavailableException) {
            return '{"availability":"unavailable","reason":"analytics_unavailable"}';
        }
        $metadata = $this->analytics->metadata($range);

        return json_encode([
            'availability' => 'available',
            'domain' => $domain->name,
            'from' => $metadata['from'],
            'to' => $metadata['to'],
            'partial' => $metadata['partial'],
            'finalized_until' => $metadata['finalized_until'],
            'requests' => (int) ($totals['requests'] ?? 0),
            'dns_queries' => (int) ($totals['dns_queries'] ?? 0),
            'cache_hits' => (int) ($totals['cache_hits'] ?? 0),
            'origin_errors' => (int) ($totals['origin_errors'] ?? 0),
            'security_blocks' => (int) ($totals['security_blocks'] ?? 0),
            'bytes_out' => (int) ($totals['bytes_out'] ?? 0),
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
