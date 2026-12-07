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
