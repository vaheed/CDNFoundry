<?php

namespace App\Ai\Tools;

use App\Ai\AssistantScope;
use App\Support\SystemHealth;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
        return 'Read the most recent published CDNFoundry service health summary and its observation time.';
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
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
