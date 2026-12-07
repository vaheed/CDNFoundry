<?php

namespace App\Ai;

use App\Models\AssistantSetting;
use App\Models\Operation;

final class AssistantBudget
{
    public const CONNECTION_TEST = 'assistant_connection_test';

    public const REPLY = 'assistant_reply';

    public const TEST_TOKENS = 1024;

    public const REPLY_TOKENS = 12288;

    /** @return array{requests: int, tokens_reserved: int, failures: int} */
    public static function usageToday(): array
    {
        $operations = Operation::query()->where('created_at', '>=', now('UTC')->startOfDay())
            ->whereIn('type', [self::CONNECTION_TEST, self::REPLY])
            ->selectRaw('type, status, count(*) as total')->groupBy('type', 'status')->get();
        $counts = $operations->groupBy('type');
        $tests = (int) ($counts->get(self::CONNECTION_TEST)?->sum('total') ?? 0);
        $replies = (int) ($counts->get(self::REPLY)?->sum('total') ?? 0);

        return [
            'requests' => $tests + $replies,
            'tokens_reserved' => $tests * self::TEST_TOKENS + $replies * self::REPLY_TOKENS,
            'failures' => (int) $operations->where('status', 'failed')->sum('total'),
        ];
    }

    /** The caller holds the singleton settings lock until it writes the receipt. */
    public static function allows(AssistantSetting $setting, int $actorId, int $requestedTokens): bool
    {
        $day = Operation::query()->where('created_at', '>=', now('UTC')->startOfDay());
        $tests = (clone $day)->whereRaw("type = 'assistant_connection_test'");
        $replies = (clone $day)->whereRaw("type = 'assistant_reply'");
        $testCount = (clone $tests)->count();
        $replyCount = (clone $replies)->count();

        return $testCount + $replyCount < $setting->daily_requests
            && $testCount * self::TEST_TOKENS + $replyCount * self::REPLY_TOKENS + $requestedTokens <= $setting->daily_tokens
            && $tests->where('actor_id', $actorId)->count() + $replies->where('actor_id', $actorId)->count() < $setting->daily_user_requests;
    }
}
