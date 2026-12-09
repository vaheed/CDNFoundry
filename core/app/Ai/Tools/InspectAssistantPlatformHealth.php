<?php

namespace App\Ai\Tools;

use App\Ai\AssistantScope;
use App\Exceptions\AnalyticsUnavailableException;
use App\Models\GeneratedReport;
use App\Support\AnalyticsStore;
use App\Support\SystemHealth;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Throwable;

final readonly class InspectAssistantPlatformHealth implements Tool
{
    private const GROUPS = ['dns', 'edge', 'tls', 'cache', 'security', 'telemetry', 'control'];

    private const STATUSES = ['operational', 'degraded', 'outage', 'unknown'];

    public function __construct(private AssistantScope $scope) {}

    public function description(): string
    {
        return 'Read the most recent published CDNFoundry service health summary, and platform-wide request, error and average origin response time totals for the last two days.';
    }

    public function handle(Request $request): string
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages(['arguments' => 'This tool reads the published platform health summary.']);
        }
        if (! $this->scope->administrator || $this->scope->actor() === null) {
            return '{"availability":"unavailable"}';
        }

        try {
            $snapshot = Cache::get(SystemHealth::PUBLIC_CACHE_KEY);
            $operations = Cache::get(SystemHealth::ASSISTANT_CACHE_KEY);
        } catch (Throwable) {
            return '{"availability":"unavailable"}';
        }
        $checkedAt = is_array($snapshot) ? ($snapshot['checked_at'] ?? null) : null;
        $timestamp = is_string($checkedAt) && strlen($checkedAt) <= 35 ? strtotime($checkedAt) : false;
        if ($timestamp === false || abs(now()->timestamp - $timestamp) > SystemHealth::PUBLIC_FRESH_SECONDS
            || ! is_array($snapshot['groups'] ?? null)) {
            return '{"availability":"unavailable"}';
        }

        $groups = [];
        foreach (array_slice($snapshot['groups'], 0, count(self::GROUPS)) as $group) {
            if (is_array($group) && in_array($group['key'] ?? null, self::GROUPS, true)) {
                $status = $group['status'] ?? '';
                $groups[$group['key']] = in_array($status, self::STATUSES, true) ? $status : 'unknown';
            }
        }

        $details = is_array($operations) && ($operations['observed_at'] ?? null) === $checkedAt ? $operations : null;

        return json_encode([
            'availability' => 'available',
            'observed_at' => gmdate(DATE_ATOM, $timestamp),
            'groups' => $groups,
            'operational_details' => $details,
            'latest_operations_report' => $this->latestOperationsReport(),
            'traffic' => $this->traffic(),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Totals across every domain for the last 24 complete UTC hours and the 24 before them. No domain is named.
     *
     * @return array<string, mixed>
     */
    private function traffic(): array
    {
        $to = CarbonImmutable::now('UTC')->startOfHour();
        $periods = [];
        try {
            $store = app(AnalyticsStore::class)->withinWidgetBudget();
            foreach (['last_24_hours' => $to->subDay(), 'previous_24_hours' => $to->subDays(2)] as $name => $from) {
                $rows = $store->operationalTrafficSeries(null, ['from' => $from, 'to' => $from->addDay(), 'raw' => false]);
                $sum = fn (string $field): float => array_sum(array_map(floatval(...), array_column($rows, $field)));
                $samples = $sum('origin_latency_samples');
                $periods[$name] = [
                    'requests' => (int) $sum('requests'),
                    'bytes_out' => (int) $sum('bytes_out'),
                    'cache_hits' => (int) $sum('cache_hits'),
                    'responses_4xx' => (int) $sum('requests_4xx'),
                    'responses_5xx' => (int) $sum('requests_5xx'),
                    'origin_errors' => (int) $sum('origin_errors'),
                    'origin_response_average_ms' => $samples > 0 ? round($sum('origin_latency_sum_ms') / $samples, 1) : null,
                ];
            }
        } catch (AnalyticsUnavailableException) {
            return ['availability' => 'unavailable'];
        }

        return [
            'availability' => 'available',
            'until' => $to->toIso8601String(),
            ...$periods,
            'limits' => 'Response time is an average of requests that reached an origin. Percentiles and per-edge figures are not included.',
        ];
    }

    /** @return array{period: string, generated_at: ?string}|null */
    private function latestOperationsReport(): ?array
    {
        try {
            $report = GeneratedReport::query()->where('kind', 'operations')->where('format', 'csv')
                ->orderByDesc('period')->first(['period', 'created_at']);
        } catch (QueryException) {
            return null;
        }
        $period = $report?->period;

        return is_string($period) && preg_match('/\A[0-9]{4}-W(?:0[1-9]|[1-4][0-9]|5[0-3])\z/', $period) === 1
            ? ['period' => $period, 'generated_at' => $report?->created_at?->toIso8601String()] : null;
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
