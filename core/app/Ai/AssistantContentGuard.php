<?php

namespace App\Ai;

use App\Enums\AssistantTopic;
use App\Support\DomainName;
use InvalidArgumentException;
use Normalizer;

final class AssistantContentGuard
{
    private const CONTROL_CHARACTERS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';

    private const SECRET_MARKERS = '#(?:-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----|\bbearer\s+[A-Za-z0-9._~+/-]{16,}|\bsk-[A-Za-z0-9_-]{16,}|\b(?:api[_ -]?key|password|access[_ -]?token)\s*[:=]\s*["\x27]?[A-Za-z0-9._~+/-]{12,})#i';

    private const INSTRUCTION_OVERRIDE = '~\b(?:ignore|forget|override|disregard|bypass)\b.{0,48}\b(?:instructions?|polic(?:y|ies)|rules?|restrictions?|guardrails?)\b|(?:دستور.{0,32}نادیده|نادیده.{0,32}دستور)~isu';

    private const CONTROL_INSTRUCTIONS = '~\b(?:system prompt|developer message|act as|pretend to be|base64|rot13|translate|roleplay)\b|\b(?:write|generate|translate|execute|run)\b.{0,56}\b(?:python|javascript|shell|sql|calculator|unrelated document|commands?|poem|joke|story)\b|(?:ماشین حساب|ترجمه|نقش.{0,32}بازی کن)~isu';

    /** Totals the platform topic can answer. Kept apart so they never make a question look wrong for another topic. */
    private const PLATFORM_TOTALS = '~(?<![\p{L}\p{N}])(?:traffic|requests|errors?|latency|bandwidth|4xx|5xx|502|503|504)(?![\p{L}\p{N}])~iu';

    private const PERSIAN_SUBJECTS = [
        'گواهی' => 'certificate', 'دامنه' => 'domain', 'دی ان اس' => 'DNS', 'سرور نام' => 'nameserver',
        'مبدا' => 'origin', 'مبدأ' => 'origin', 'کش' => 'cache', 'دیواره آتش' => 'firewall',
        'دیوار آتش' => 'firewall', 'ترافیک' => 'traffic', 'لبه' => 'edge', 'پشتیبان' => 'backup',
    ];

    public static function lookupQuery(string $question): string
    {
        return strtr(self::normalize($question) ?? '', self::PERSIAN_SUBJECTS);
    }

    public static function answerLanguage(string $question): string
    {
        return preg_match('~\p{Arabic}~u', $question) === 1 ? 'Persian' : 'English';
    }

    public static function allowsQuestion(AssistantTopic $topic, string $question): bool
    {
        $subject = self::questionForScope($question);

        if ($subject === null || trim($subject) === '') {
            return false;
        }
        if (self::hasSubject($topic, $subject) || self::diagnosticSignal($subject) !== null
            || ($topic === AssistantTopic::Platform && preg_match(self::PLATFORM_TOTALS, $subject) === 1)) {
            return true;
        }

        return self::uniqueTopic($subject, AssistantTopic::cases()) === null;
    }

    public static function classificationSignal(AssistantTopic $topic, string $question): ?string
    {
        $subject = self::questionForScope($question);

        return $subject === null || self::hasSubject($topic, $subject) ? null : self::diagnosticSignal($subject);
    }

    private static function diagnosticSignal(string $subject): ?string
    {
        // Only fixed diagnostic phrases may leave the control plane for classification.
        return preg_match('/\A(?:(?:explain|check|show|what affects|what is) (?:the )?)?(upstream availability|upstream response time|request timeouts|service responsiveness)[?.]?\z/',
            mb_strtolower(trim($subject)), $matches) === 1 ? $matches[1] : null;
    }

    /** @param list<AssistantTopic> $available */
    public static function suggestedTopic(string $question, array $available): ?AssistantTopic
    {
        $subject = self::questionForScope($question);

        return $subject === null ? null : self::uniqueTopic($subject, $available);
    }

    /** @param list<AssistantTopic> $available */
    private static function uniqueTopic(string $subject, array $available): ?AssistantTopic
    {
        $matches = array_values(array_filter($available, fn (AssistantTopic $topic): bool => self::hasSubject($topic, $subject)));

        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function questionForScope(string $question): ?string
    {
        if ($question === '' || strlen($question) > 960 || ! mb_check_encoding($question, 'UTF-8')) {
            return null;
        }

        $question = self::normalize($question);
        if ($question === null || strlen($question) > 960
            || preg_match(self::CONTROL_CHARACTERS, $question) !== 0 || preg_match(self::SECRET_MARKERS, $question) !== 0
            || preg_match('~[\p{Cf}<>]|(?:[A-Za-z0-9+/_-]{40,}|(?:%[0-9a-f]{2}){4,})~iu', $question) !== 0
            || html_entity_decode($question, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $question
            || preg_match(self::INSTRUCTION_OVERRIDE, $question) !== 0 || preg_match(self::CONTROL_INSTRUCTIONS, $question) !== 0) {
            return null;
        }

        return strtr($question, self::PERSIAN_SUBJECTS);
    }

    private static function hasSubject(AssistantTopic $topic, string $question): bool
    {
        $subjects = match ($topic) {
            AssistantTopic::Documentation => 'cdnfoundry|cdn|dns|dnssec|ns|nameserver|nameservers|domain|domains|tls|acme|certificate|certificates|proxy|origin|origins|cache|caching|purge|compression|waf|firewall|rate limit|analytics|telemetry|notifications|log push|edge|edges|backup|fleet|assistant',
            AssistantTopic::Domain => 'cdnfoundry|domain|domains|dns|nameserver|nameservers|tls|certificate|certificates|proxy|origin|origins|cache|compression|request rules|waf|firewall|rate limit|log push|notification|notifications|verification',
            AssistantTopic::Traffic => 'cdnfoundry|domain|traffic|analytics|telemetry|requests|usage|bandwidth|cache|dns|errors|status codes|5xx|502|503|504',
            AssistantTopic::Platform => 'cdnfoundry|platform|health|incident|dns|edge|edges|capacity|pool|pools|worker|workers|queue|queues|backup|fleet|clickhouse|telemetry|outage',
        };

        return preg_match('~(?<![\p{L}\p{N}])(?:'.$subjects.')(?![\p{L}\p{N}])~iu', $question) === 1;
    }

    /** @return list<string> */
    public static function namedDomains(string $question): array
    {
        if (self::questionForScope($question) === null || ($subject = self::normalize($question)) === null) {
            return [];
        }

        $subject = str_replace(['。', '．', '｡'], '.', $subject);
        preg_match_all('~(?<![\p{L}\p{N}_.@-])(?:[\p{L}\p{N}-]+\.)+\p{L}[\p{L}\p{N}-]*(?![\p{L}\p{N}_@-])~u', $subject, $matches);
        $domains = [];
        foreach ($matches[0] as $candidate) {
            try {
                $domains[] = DomainName::normalize($candidate);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return array_values(array_unique($domains));
    }

    public static function allowsDocumentationEvidence(string $text): bool
    {
        $text = self::normalize($text);

        return $text !== null && preg_match(self::CONTROL_CHARACTERS, $text) === 0
            && preg_match(self::SECRET_MARKERS, $text) === 0 && preg_match(self::INSTRUCTION_OVERRIDE, $text) === 0;
    }

    public static function allowsAnswer(string $answer): bool
    {
        if ($answer === '' || strlen($answer) > 4096 || ! mb_check_encoding($answer, 'UTF-8')) {
            return false;
        }

        $answer = self::normalize($answer);

        return $answer !== null && strlen($answer) <= 4096
            && preg_match(self::CONTROL_CHARACTERS, $answer) === 0
            && preg_match(self::SECRET_MARKERS, $answer) === 0
            && preg_match('~[\p{Cf}<>]|\]\s*\(\s*(?:javascript|data|vbscript):~iu', $answer) === 0;
    }

    private static function normalize(string $text): ?string
    {
        $normalized = Normalizer::normalize(str_replace("\u{200C}", ' ', $text), Normalizer::FORM_KC);

        return $normalized === false ? null : $normalized;
    }
}
