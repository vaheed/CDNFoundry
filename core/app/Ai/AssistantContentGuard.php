<?php

namespace App\Ai;

use App\Enums\AssistantTopic;

final class AssistantContentGuard
{
    private const CONTROL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    private const SECRET_MARKERS = '#(?:-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----|\bbearer\s+[A-Za-z0-9._~+/-]{16,}|\bsk-[A-Za-z0-9_-]{16,}|\b(?:api[_ -]?key|password|access[_ -]?token)\s*[:=]\s*["\x27]?[A-Za-z0-9._~+/-]{12,})#i';

    public static function allowsQuestion(AssistantTopic $topic, string $question): bool
    {
        if ($question === '' || strlen($question) > 960 || ! mb_check_encoding($question, 'UTF-8')
            || preg_match(self::CONTROL_CHARACTERS, $question) !== 0 || preg_match(self::SECRET_MARKERS, $question) !== 0) {
            return false;
        }

        $subjects = match ($topic) {
            AssistantTopic::Documentation => 'cdnfoundry|cdn|dns|dnssec|ns|nameserver|nameservers|domain|domains|tls|acme|certificate|certificates|proxy|origin|origins|cache|caching|purge|compression|waf|firewall|rate limit|analytics|telemetry|notifications|log push|edge|edges|backup|fleet|assistant',
            AssistantTopic::Domain => 'cdnfoundry|domain|domains|dns|nameserver|nameservers|tls|certificate|certificates|proxy|origin|origins|cache|waf|firewall|verification',
            AssistantTopic::Traffic => 'cdnfoundry|domain|traffic|analytics|telemetry|requests|usage|bandwidth|cache|dns|errors|status codes|5xx|502|503|504',
            AssistantTopic::Platform => 'cdnfoundry|platform|health|incident|dns|edge|edges|capacity|pool|pools|worker|workers|queue|queues|backup|fleet|clickhouse|telemetry|outage',
        };

        return preg_match('~(?<![\p{L}\p{N}])(?:'.$subjects.')(?![\p{L}\p{N}])~iu', $question) === 1;
    }

    public static function allowsAnswer(string $answer): bool
    {
        return $answer !== '' && strlen($answer) <= 4096 && mb_check_encoding($answer, 'UTF-8')
            && preg_match(self::CONTROL_CHARACTERS, $answer) === 0
            && preg_match(self::SECRET_MARKERS, $answer) === 0
            && preg_match('~<!--|<\s*/?\s*(?:script|iframe|object|embed|svg|style|a|form)\b|\]\s*\(\s*(?:javascript|data|vbscript):~i', $answer) === 0;
    }
}
