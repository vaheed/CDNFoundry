<?php

namespace App\Support;

use App\Models\Domain;
use App\Models\EdgePool;
use App\Models\RequestRule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Predicts what the cells would do with one request: the cache key inputs, the matching cache rule and every check that
 * decides whether a response is stored. It follows docker/openresty/runtime.lua (`matching_cache_rule`, `request_cache_key`,
 * `prepare_cache_response`) and the key rules of {@see CacheKey}. It reads stored settings only and never contacts an edge or
 * an origin, so the answer is a prediction: admission counts, purge generations and what the origin really sends are runtime facts.
 */
final class CacheDecisionExplanation
{
    public const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /** Request fields a rule condition can be decided from. Others leave the rule undecided. */
    private const KNOWN_FIELDS = ['hostname', 'path', 'method', 'query_present', 'file_extension', 'cookie_present', 'user_agent', 'country'];

    private const RULE_LIMIT = 50;

    /**
     * @param  array{cookie_names?: list<string>, authorization?: bool, range?: bool, user_agent?: string, country?: string}  $request
     * @param  array{status?: int, cache_control?: string, set_cookie?: bool, vary?: string, content_length?: int, expires_in_seconds?: int}|null  $response
     * @return array<string, mixed>
     */
    public static function explain(Domain $domain, string $method, string $url, array $request = [], ?array $response = null): array
    {
        $method = strtoupper($method);
        $settings = CachePolicy::normalize($domain->cache_settings);
        try {
            $key = CacheKey::fromUrl($domain, $url, (string) $settings['query_policy'], (array) $settings['query_parameters']);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['url' => 'The URL must be absolute, use HTTP or HTTPS on the default port, belong to this domain and have no credentials or fragment.']);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['url' => 'The URL has no valid cache key.']);
        }
        [$scheme, $host, $target] = explode('|', $key, 3);
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $facts = [
            'hostname' => $host, 'path' => $path === '' ? '/' : $path, 'method' => $method, 'query_present' => $query !== '',
            'file_extension' => strtolower(pathinfo($path, PATHINFO_EXTENSION)),
            'cookies' => array_map('strval', $request['cookie_names'] ?? []),
            'user_agent' => $request['user_agent'] ?? null, 'country' => isset($request['country']) ? strtoupper($request['country']) : null,
        ];
        $steps = [];
        $step = function (string $check, string $result, string $detail) use (&$steps): void {
            $steps[] = ['check' => $check, 'result' => $result, 'detail' => $detail];
        };

        $enabled = $settings['enabled'] === true;
        $step('Caching is on for the domain', $enabled ? 'pass' : 'fail', $enabled ? 'Cache settings are enabled.' : 'Caching is turned off in the cache settings, so every request goes to the origin.');
        $isRead = in_array($method, ['GET', 'HEAD'], true);
        $step('Method', $isRead ? 'pass' : 'fail', $isRead ? "{$method} requests can be cached." : "Only GET and HEAD requests are cached; {$method} always goes to the origin.");

        [$rule, $undecided] = self::matchingRule($domain, $facts);
        $ttl = max(0, min(31536000, (int) $settings['edge_ttl_seconds']));
        $browser = max(0, min(31536000, (int) $settings['browser_ttl_seconds']));
        $respect = $settings['respect_origin_headers'] !== false;
        $ruleEdge = null;
        $action = $rule === null ? [] : $rule->action;
        if ($rule === null) {
            $step('Cache rule', 'info', $undecided === [] ? 'No cache rule matches, so the domain cache settings apply.' : 'No cache rule is certain to match. The domain cache settings are used here.');
        } elseif (($action['mode'] ?? null) === 'bypass') {
            $ttl = 0;
            $step('Cache rule', 'fail', 'Rule '.self::label($rule).' bypasses the cache for this request.');
        } else {
            if (isset($action['edge_ttl_seconds'])) {
                $ruleEdge = max(0, min(31536000, (int) $action['edge_ttl_seconds']));
                $ttl = $ruleEdge;
            }
            if (isset($action['browser_ttl_seconds'])) {
                $browser = max(0, min(31536000, (int) $action['browser_ttl_seconds']));
            }
            if (array_key_exists('respect_origin', $action)) {
                $respect = (bool) $action['respect_origin'];
            }
            $step('Cache rule', 'pass', 'Rule '.self::label($rule).' applies: '.RequestRuleData::describeAction('cache', $action).'.');
        }
        foreach ($undecided as $unsure) {
            $step('Cache rule', 'unknown', 'Rule '.self::label($unsure).' depends on request details this prediction was not given, such as the client address, a header or the country. If it matches, it takes precedence over the settings used here.');
        }

        $step('Edge TTL', $ttl > 0 ? 'pass' : 'fail', $ttl > 0 ? "Responses are kept for {$ttl} seconds unless the origin or a status TTL says otherwise." : 'The edge TTL is 0 seconds, so nothing is stored.');
        $headerBlocked = ($request['authorization'] ?? false) || ($request['range'] ?? false);
        $step('Authorization and Range', $headerBlocked ? 'fail' : 'pass', $headerBlocked ? 'A request with an Authorization or Range header bypasses the cache.' : 'The request has neither header.');
        $cookie = self::cookieBypass($facts['cookies'], (array) $settings['ignore_cookie_names']);
        $step('Cookies', $cookie === null ? 'pass' : 'fail', $cookie ?? 'The request has no cookie that makes it personal.');
        $development = $domain->cache_development_mode_until?->isFuture() === true;
        $step('Development mode', $development ? 'fail' : 'pass', $development ? 'Development mode is on until '.$domain->cache_development_mode_until->toIso8601String().', so the cache is bypassed.' : 'Development mode is off.');
        $query === '' || $step('Query string', 'info', self::queryDetail($query, (string) $settings['query_policy'], (array) $settings['query_parameters']));

        $requestBlocked = ! $enabled || ! $isRead || $ttl <= 0 || $headerBlocked || $cookie !== null || $development;
        $step('Admission', 'info', 'A response is stored only after the same key was requested '.(int) $settings['admission_requests'].' time(s) within 60 seconds, and a resource keeps at most '.(int) $settings['maximum_variants_per_resource'].' variants. The first request is therefore a miss.');

        $stored = null;
        $edgeTtl = $ttl;
        if ($requestBlocked) {
            $stored = false;
            $summary = 'This request would bypass the cache.';
        } elseif ($response === null) {
            $summary = 'This request can be cached. Whether the response is stored depends on what the origin sends; add the origin response to check that.';
        } else {
            [$stored, $edgeTtl, $responseSteps] = self::responseDecision($settings, $response, $ruleEdge, $respect, self::maximumObjectBytes($domain, $settings));
            array_push($steps, ...$responseSteps);
            $summary = $stored ? "This response would be stored for {$edgeTtl} seconds once the key has been requested {$settings['admission_requests']} time(s)." : 'This response would not be stored.';
        }
        if ($undecided !== []) {
            $summary .= ' Part of the answer depends on a cache rule this prediction could not decide.';
        }

        return [
            'prediction' => true,
            'outcome' => $stored === null ? 'cacheable' : ($stored ? 'stored' : 'not_stored'),
            'summary' => $summary,
            'key' => [
                'scheme' => $scheme, 'host' => $host, 'target' => $target, 'canonical' => $key,
                'cache_epoch' => (int) $domain->cache_epoch, 'query_policy' => $settings['query_policy'], 'query_parameters' => array_values((array) $settings['query_parameters']),
                'note' => 'The cell appends the cache epoch, the URL purge generation and a hash of the cache policy to this key. The epoch is shown; the purge generation is runtime state.',
            ],
            'rule' => $rule === null ? null : ['id' => $rule->id, 'name' => $rule->name, 'mode' => $action['mode'] ?? null, 'summary' => RequestRuleData::describeAction('cache', $action)],
            'edge_ttl_seconds' => $requestBlocked ? 0 : $edgeTtl, 'browser_ttl_seconds' => $browser,
            'steps' => $steps,
        ];
    }

    /**
     * The first enabled cache rule whose conditions all hold, and the earlier rules that could not be decided.
     *
     * @return array{0: ?RequestRule, 1: list<RequestRule>}
     */
    private static function matchingRule(Domain $domain, array $facts): array
    {
        $undecided = [];
        $rules = $domain->requestRules()->where('type', 'cache')->where('enabled', true)->orderBy('priority')->orderBy('id')->limit(self::RULE_LIMIT)->get();
        foreach ($rules as $rule) {
            $outcome = true;
            foreach ((array) $rule->conditions as $condition) {
                $result = self::condition((array) $condition, $facts);
                if ($result === false) {
                    $outcome = false;
                    break;
                }
                $outcome = $result === null ? null : $outcome;
            }
            if ($outcome === true) {
                return [$rule, $undecided];
            }
            if ($outcome === null) {
                $undecided[] = $rule;
            }
        }

        return [null, $undecided];
    }

    /** True or false when the request facts decide the condition, null when they do not. */
    private static function condition(array $condition, array $facts): ?bool
    {
        $field = (string) ($condition['field'] ?? '');
        $operator = (string) ($condition['operator'] ?? 'equals');
        $expected = $condition['value'] ?? null;
        if (! in_array($field, self::KNOWN_FIELDS, true)) {
            return null;
        }
        if ($field === 'cookie_present') {
            return in_array((string) ($condition['name'] ?? ''), $facts['cookies'], true) === ($expected === true);
        }
        if ($field === 'query_present') {
            return $facts['query_present'] === ($expected === true);
        }
        $actual = $facts[$field] ?? null;
        if ($actual === null) {
            return $field === 'user_agent' || $field === 'country' ? null : ($operator === 'not_equals' || $operator === 'not_in_list');
        }
        $fold = in_array($field, ['hostname', 'user_agent', 'file_extension'], true);
        $actual = $fold ? strtolower((string) $actual) : (string) $actual;
        $compare = function (mixed $value) use ($operator, $actual, $fold): bool {
            $value = $fold ? strtolower((string) $value) : (string) $value;

            return match ($operator) {
                'starts_with' => str_starts_with($actual, $value),
                'ends_with' => str_ends_with($actual, $value),
                'contains' => str_contains($actual, $value),
                default => $actual === $value,
            };
        };
        if (in_array($operator, ['in_list', 'not_in_list'], true)) {
            $listed = is_array($expected) && collect(array_slice($expected, 0, 100))->contains(fn (mixed $value): bool => $compare($value));

            return $operator === 'not_in_list' ? ! $listed : $listed;
        }
        $matched = $compare($expected);

        return $operator === 'not_equals' ? ! $matched : $matched;
    }

    private static function label(RequestRule $rule): string
    {
        return filled($rule->name) ? '"'.$rule->name.'"' : '#'.$rule->id;
    }

    /** A cookie not on the ignore list makes the request personal; null means nothing blocks it. */
    private static function cookieBypass(array $names, array $ignored): ?string
    {
        foreach ($names as $name) {
            $listed = collect($ignored)->contains(fn (string $entry): bool => str_ends_with($entry, '*') ? str_starts_with($name, substr($entry, 0, -1)) : $entry === $name);
            if (! $listed) {
                return "The request carries the cookie {$name}, which is not on the list of cookies to ignore, so it is treated as personal and bypasses the cache.";
            }
        }

        return null;
    }

    private static function queryDetail(string $query, string $policy, array $parameters): string
    {
        $names = collect(explode('&', $query))->filter()->map(fn (string $pair): string => urldecode(explode('=', $pair, 2)[0]))->unique()->values();
        $isIncluded = fn (string $name): bool => match ($policy) {
            'ignore_all' => false, 'include_selected' => in_array($name, $parameters, true), 'ignore_selected' => ! in_array($name, $parameters, true), default => true,
        };
        $included = $names->filter($isIncluded)->values();
        $ignored = $names->reject($isIncluded)->values();

        return 'Policy '.str_replace('_', ' ', $policy).'. Part of the key: '.($included->isEmpty() ? 'no query parameters' : $included->implode(', ')).'. Left out: '.($ignored->isEmpty() ? 'none' : $ignored->implode(', ')).'.';
    }

    private static function maximumObjectBytes(Domain $domain, array $settings): int
    {
        $pool = EdgePool::query()->whereKey($domain->edgePlacement()->value('active_pool_id'))->first();
        $profile = CachePolicy::profile($pool === null ? 'standard' : $pool->cache_profile)['maximum_object_bytes'];

        return max(1048576, min(1073741824, (int) $settings['maximum_object_bytes'], $profile));
    }

    /** @return array{0: bool, 1: int, 2: list<array<string, string>>} */
    private static function responseDecision(array $settings, array $response, ?int $ruleEdge, bool $respect, int $maximum): array
    {
        $steps = [];
        $status = (int) ($response['status'] ?? 200);
        $directives = collect(explode(',', strtolower((string) ($response['cache_control'] ?? ''))))->map(fn (string $part): string => trim($part))->filter()
            ->mapWithKeys(function (string $part): array {
                [$name, $value] = array_pad(explode('=', $part, 2), 2, null);

                return [trim($name) => $value === null ? true : trim($value, ' "')];
            });
        $statusTtl = $settings['status_ttl_seconds'][(string) $status] ?? null;
        $reasons = [];
        if ($statusTtl === null || (int) $statusTtl <= 0) {
            $reasons[] = "Status {$status} is not stored: its TTL is ".($statusTtl === null ? 'not set' : '0').' in the status TTL settings.';
        }
        if ($response['set_cookie'] ?? false) {
            $reasons[] = 'The response sets a cookie.';
        }
        foreach (['private', 'no-store', 'no-cache'] as $directive) {
            if ($directives->has($directive)) {
                $reasons[] = "The origin sends Cache-Control: {$directive}.";
            }
        }
        $vary = strtolower(trim((string) ($response['vary'] ?? '')));
        if ($vary !== '') {
            $tokens = array_values(array_filter(preg_split('/[\s,]+/', $vary) ?: []));
            if (strlen($vary) > 256 || count($tokens) > 4 || in_array('*', $tokens, true) || ($tokens !== [] && $tokens !== ['accept-encoding'])) {
                $reasons[] = 'The Vary header ('.$vary.') makes responses differ per request. Only Vary: Accept-Encoding is cached.';
            }
        }
        if (isset($response['content_length']) && (int) $response['content_length'] > $maximum) {
            $reasons[] = 'The response is larger than the '.number_format($maximum).' byte limit for one object.';
        }
        if ($reasons !== []) {
            foreach ($reasons as $reason) {
                $steps[] = ['check' => 'Response', 'result' => 'fail', 'detail' => $reason];
            }

            return [false, 0, $steps];
        }
        $steps[] = ['check' => 'Response', 'result' => 'pass', 'detail' => "Status {$status} has a TTL of {$statusTtl} seconds and the response carries no header that stops storing."];
        $edgeTtl = max(0, min(31536000, (int) $statusTtl));
        if ($ruleEdge !== null) {
            $edgeTtl = $ruleEdge;
            $steps[] = ['check' => 'Lifetime', 'result' => 'info', 'detail' => "The cache rule sets an edge TTL of {$edgeTtl} seconds, which replaces the origin's lifetime."];
        } elseif ($respect) {
            $origin = $directives->get('s-maxage', $directives->get('max-age'));
            $origin = is_numeric($origin) ? (int) $origin : (isset($response['expires_in_seconds']) ? max(0, (int) $response['expires_in_seconds']) : null);
            if ($origin !== null) {
                $edgeTtl = max(0, min(31536000, $origin));
                $steps[] = ['check' => 'Lifetime', 'result' => 'info', 'detail' => "The origin's headers allow {$edgeTtl} seconds and the domain respects origin headers."];
            } else {
                $steps[] = ['check' => 'Lifetime', 'result' => 'info', 'detail' => "The origin gives no lifetime, so the status TTL of {$edgeTtl} seconds applies."];
            }
        } else {
            $steps[] = ['check' => 'Lifetime', 'result' => 'info', 'detail' => "Origin cache headers are ignored, so the status TTL of {$edgeTtl} seconds applies."];
        }
        if ($edgeTtl <= 0) {
            $steps[] = ['check' => 'Lifetime', 'result' => 'fail', 'detail' => 'The resulting lifetime is 0 seconds, so the response is not stored.'];

            return [false, 0, $steps];
        }

        return [true, $edgeTtl, $steps];
    }
}
