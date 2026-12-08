<?php

namespace App\Ai;

final class AssistantQuestionIntent
{
    /** @return array{goal: 'first_check'|'diagnose'|'compare'|'status', focus: list<string>, domain_traffic: bool, domain_diagnostic: bool, certificate_expiry: bool, platform_traffic: bool} */
    public static function from(string $question): array
    {
        $text = mb_strtolower(AssistantContentGuard::lookupQuery($question));
        $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $goal = match (true) {
            array_intersect($words, ['first', 'priority', 'prioritize', 'start', 'next', 'اول', 'ابتدا', 'اولویت']) !== [] => 'first_check',
            array_intersect($words, ['previous', 'earlier', 'compare', 'changed', 'trend', 'قبلی', 'تغییر']) !== [] => 'compare',
            array_intersect($words, ['why', 'cause', 'reason', 'diagnose', 'چرا', 'علت']) !== [] => 'diagnose',
            default => 'status',
        };

        $aliases = [
            'origin' => ['origin', 'origins', 'upstream', 'backend'],
            'dns' => ['dns', 'nameserver', 'nameservers', 'dnssec'],
            'edge' => ['edge', 'edges', 'pop', 'cell', 'cells', 'capacity', 'pool'],
            'tls' => ['tls', 'cert', 'certs', 'certificate', 'certificates', 'https', 'acme'],
            'cache' => ['cache', 'caching', 'purge'],
            'security' => ['security', 'waf', 'firewall'],
            'telemetry' => ['telemetry', 'clickhouse', 'analytics'],
            'control' => ['control', 'queue', 'queues', 'horizon', 'scheduler', 'worker', 'workers'],
        ];
        $focus = array_keys(array_filter($aliases, static fn (array $terms): bool => array_intersect($words, $terms) !== []));

        $traffic = array_intersect($words, ['traffic', 'requests', 'analytics', 'bandwidth', '5xx', '502', '503', '504']) !== [];
        $expiry = in_array('tls', $focus, true) && array_intersect($words, [
            'remain', 'remaining', 'reamin', 'remian', 'left', 'expire', 'expires', 'expired', 'expiry', 'expiration',
            'مانده', 'باقی', 'انقضا', 'اعتبار',
        ]) !== [];
        $platformTraffic = $traffic || array_intersect($words, ['error', 'errors', '4xx', 'latency', 'slow', 'telemetry', 'cache', 'ترافیک']) !== [];
        $diagnostic = $traffic || $expiry || array_intersect($words, ['problem', 'problems', 'issue', 'issues', 'status', 'health', 'outage', 'degraded', 'failing']) !== [];

        return ['goal' => $goal, 'focus' => $focus, 'domain_traffic' => $traffic, 'domain_diagnostic' => $diagnostic, 'certificate_expiry' => $expiry, 'platform_traffic' => $platformTraffic];
    }
}
