<?php

namespace App\Support;

use App\Models\Domain;
use App\Models\DomainEdgeCell;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SecurityConfig
{
    public const MANUAL_PROFILE = 'manual';

    /** Each limit's label with its unit, and one line on what it bounds. */
    public const LIMIT_LABELS = [
        'requests_per_second' => ['Requests per second', 'Steady requests one client may send each second before it is slowed or refused.'],
        'request_burst' => ['Request burst', 'Extra requests one client may send at once above the steady rate.'],
        'connections_per_client' => ['Connections per client', 'Open connections allowed from one client address at the same time.'],
        'connections_per_domain' => ['Connections per domain', 'Open connections to this domain at the same time, across all clients, on one cell.'],
        'tls_handshakes_per_second' => ['TLS handshakes per second', 'New TLS sessions one client may start each second.'],
        'maximum_request_body_size' => ['Request body size (bytes)', 'Largest request body accepted. Larger uploads are refused with 413.'],
        'maximum_header_size' => ['Header size (bytes)', 'Largest total size of the request headers.'],
        'client_header_timeout' => ['Header timeout (seconds)', 'How long a client may take to send its headers.'],
        'client_body_timeout' => ['Body timeout (seconds)', 'Longest pause allowed between two parts of a request body.'],
        'keepalive_timeout' => ['Keep-alive timeout (seconds)', 'How long an idle connection stays open for the next request.'],
        'maximum_requests_per_connection' => ['Requests per connection', 'Requests served on one connection before it is closed.'],
        'maximum_request_duration' => ['Request duration (seconds)', 'Longest time a client may take to send a request, including its body. A request that is not complete by then is refused with 408.'],
        'origin_max_connections' => ['Origin connections', 'Open connections from one cell to your origin at the same time.'],
        'origin_connect_timeout' => ['Origin connect timeout (seconds)', 'How long to wait for the origin to accept a connection.'],
        'origin_read_timeout' => ['Origin read timeout (seconds)', 'Longest wait for the origin to send the next part of a response.'],
        'origin_send_timeout' => ['Origin send timeout (seconds)', 'Longest wait for the origin to accept the next part of a request.'],
        'origin_retry_limit' => ['Origin retries', 'How many times a failed origin request is tried again. 0 never retries.'],
        'origin_failure_threshold' => ['Origin failures before pause', 'Failed origin requests in a row before the cell stops sending for a while.'],
        'origin_recovery_timeout' => ['Origin pause (seconds)', 'How long the cell waits after those failures before trying the origin again.'],
        'maximum_cache_key_length' => ['Cache key length (bytes)', 'Longest cache key. Requests with a longer one are not cached.'],
        'cache_admissions_per_second' => ['Cache admissions per second', 'New objects the cache stores for this domain each second.'],
    ];

    /**
     * Escalation needs evidence from more than a few clients. A domain moves to a stricter automatic state only when the
     * escalating events of the window came from at least this many distinct clients, as the cells report them; one noisy
     * client is contained on the cell instead (see docs/guides/security.md#security-state).
     */
    public const DISTRIBUTED_CLIENTS_MINIMUM = 10;

    /**
     * Reasons that show a domain's own protections working or traffic that never reached the domain. They stay visible as
     * security events but never push the domain toward a stricter automatic state. The list lives in the contract file the
     * cell runtime is tested against, so the cell and the control plane cannot disagree about which reasons escalate.
     *
     * @return list<string>
     */
    public static function nonEscalatingReasons(): array
    {
        static $reasons = null;

        return $reasons ??= json_decode((string) file_get_contents(resource_path('contracts/security-event-reasons.json')), true, 8, JSON_THROW_ON_ERROR)['non_escalating'];
    }

    /** Automatic escalation looks at the rate over a short window, never at a lifetime counter. */
    public const RATE_WINDOW_MINUTES = 5;

    public const SUSPECT_EVENTS_PER_WINDOW = 50;

    public const RESTRICT_EVENTS_PER_WINDOW = 100;

    /** A domain moves back one step after this many minutes without an escalating event. */
    public const QUIET_MINUTES = 10;

    /** The reason codes an edge cell may report; the same file is checked against the Lua runtime in tests/contract. */
    public static function reasonCodes(): array
    {
        static $codes = null;

        return $codes ??= json_decode((string) file_get_contents(resource_path('contracts/security-event-reasons.json')), true, 8, JSON_THROW_ON_ERROR)['reasons'];
    }

    public static function defaults(string $profile = 'standard'): array
    {
        $profile = array_key_exists($profile, self::profileOptions()) ? $profile : 'standard';

        return [
            'profile' => $profile,
            'quarantine_policy' => 'manual',
            'allowed_methods' => config('security.allowed_methods'),
            'trusted_proxy_cidrs' => [],
            'limits' => self::ceilingLimits($profile),
        ];
    }

    public static function profileOptions(): array
    {
        return [
            'standard' => 'Normal traffic: recommended limits',
            'protected' => 'Elevated risk: tighter rate and connection limits',
            'quarantine' => 'Isolation: strictest rate and connection limits',
            self::MANUAL_PROFILE => 'Advanced: custom limits',
        ];
    }

    public static function profileDescription(string $profile): string
    {
        return match ($profile) {
            'protected' => 'Tighter rate and connection limits for traffic under elevated risk. This is not WAF attack inspection.',
            'quarantine' => 'The strictest limits for isolated high-risk traffic. This is not WAF attack inspection.',
            self::MANUAL_PROFILE => 'Advanced: edit one custom set of limits up to the platform safety ceilings.',
            default => 'Recommended rate and connection limits for normal traffic. This is separate from WAF.',
        };
    }

    public static function ceilingLimits(string $profile): array
    {
        if ($profile === self::MANUAL_PROFILE) {
            return collect(config('security.profiles'))
                ->reduce(function (array $ceilings, array $limits): array {
                    foreach ($limits as $field => $value) {
                        $ceilings[$field] = max($ceilings[$field] ?? $value, $value);
                    }

                    return $ceilings;
                }, []);
        }

        $limits = config("security.profiles.$profile");

        return is_array($limits) ? $limits : config('security.profiles.standard');
    }

    public static function validateSettings(array $input): array
    {
        $profiles = array_keys(self::profileOptions());
        $profile = (string) ($input['profile'] ?? 'standard');
        if (! in_array($profile, $profiles, true)) {
            throw ValidationException::withMessages(['profile' => 'The selected security profile is invalid.']);
        }
        $ceilings = self::ceilingLimits($profile);
        $integerRules = [];
        foreach ($ceilings as $field => $maximum) {
            $minimum = in_array($field, ['origin_retry_limit'], true) ? 0 : 1;
            $integerRules["limits.$field"] = ['required', 'integer', "between:$minimum,$maximum"];
            if ($profile !== self::MANUAL_PROFILE) {
                $integerRules["limits.$field"][] = Rule::in([$maximum]);
            }
        }
        $data = Validator::make($input, [
            'profile' => ['required', Rule::in($profiles)],
            'quarantine_policy' => ['required', Rule::in(['manual', 'automatic', 'automatic_with_admin_notification'])],
            'allowed_methods' => ['required', 'array', 'min:1', 'max:7'],
            'allowed_methods.*' => ['required', 'string', 'distinct', Rule::in(config('security.allowed_methods'))],
            'trusted_proxy_cidrs' => ['present', 'array', 'max:'.config('security.trusted_proxy_cidrs_maximum')],
            'trusted_proxy_cidrs.*' => ['required', 'string', 'max:64'],
            'limits' => ['required', 'array', 'size:'.count($ceilings)],
            ...$integerRules,
        ])->validate();
        $data['allowed_methods'] = array_values(array_unique(array_map('strtoupper', $data['allowed_methods'])));
        $data['trusted_proxy_cidrs'] = array_map(fn (string $cidr): string => self::validateCidr($cidr), $data['trusted_proxy_cidrs']);
        $data['limits'] = array_map('intval', $data['limits']);

        return $data;
    }

    public static function compile(Domain $domain): array
    {
        $configured = is_array($domain->security_settings) ? $domain->security_settings : self::defaults();
        $enforcedProfile = match ($domain->security_state) {
            'quarantined' => 'quarantine',
            'restricted', 'suspected' => 'protected',
            default => $configured['profile'],
        };
        $enforced = self::ceilingLimits($enforcedProfile);
        $limits = [];
        foreach ($enforced as $name => $maximum) {
            $limits[$name] = min((int) ($configured['limits'][$name] ?? $maximum), (int) $maximum);
        }

        return [
            'profile' => $configured['profile'], 'effective_profile' => $enforcedProfile,
            'state' => $domain->security_state, 'quarantine_policy' => $configured['quarantine_policy'],
            'allowed_methods' => array_values($configured['allowed_methods']),
            'trusted_proxy_cidrs' => array_values($configured['trusted_proxy_cidrs']),
            'configured_limits' => $configured['limits'],
            'limits' => $limits,
            'credential_check' => CredentialCheckData::forEdge($domain->credential_check),
            'sensitive_data' => SensitiveDataCheckData::forEdge($domain->sensitive_data_check),
            'ai_protection' => AiProtectionData::forEdge($domain->ai_protection),
            'api_schema' => ApiSchemaData::forEdge($domain->api_schema),
            'jwt_validation' => JwtValidationData::forEdge($domain->jwt_validation),
            'client_security' => ClientSecurityData::forEdge($domain->client_security),
            'ip_lists' => IpListData::compileUsed($domain),
            // How many cells serve the domain, so a rule in shared scope can hold each cell to its share of the threshold.
            'cells_serving' => max(1, $domain->exists ? DomainEdgeCell::query()->where('domain_id', $domain->id)->where(fn ($cells) => $cells->whereNotNull('active_cell_id')->orWhereNotNull('target_cell_id'))->count() : 1),
            'platform_rules' => PlatformRulesets::forDomain($domain),
            'rules' => self::withUnixExpiry($domain->securityRules()->where('enabled', true)->orderBy('priority')->orderBy('id')
                ->get(['id', 'name', 'preset', 'conditions', 'rate_limit', 'action', 'priority', 'mode', 'expires_at'])
                ->toArray()),
        ];
    }

    /** Rules as the cell reads them: the expiry is a Unix time, so the cell compares it with its own clock without parsing dates. */
    public static function withUnixExpiry(array $rules): array
    {
        return array_map(fn (array $rule): array => [...$rule, 'expires_at' => isset($rule['expires_at']) ? CarbonImmutable::parse($rule['expires_at'])->getTimestamp() : null], $rules);
    }

    /**
     * The operational overlay a cell applies on top of the signed snapshot for one domain. It carries the automatic state
     * and, while the state tightens limits, the limits that apply. A cell takes the stricter of snapshot and overlay.
     */
    public static function overlay(Domain $domain): array
    {
        $state = (string) $domain->automatic_security_state;
        $limits = null;
        if (in_array($state, ['suspected', 'restricted'], true)) {
            $configured = is_array($domain->security_settings) ? $domain->security_settings : self::defaults();
            $limits = [];
            foreach (self::ceilingLimits('protected') as $name => $maximum) {
                $limits[$name] = min((int) ($configured['limits'][$name] ?? $maximum), (int) $maximum);
            }
        }

        return ['state' => $state, 'limits' => $limits, 'incident' => IncidentProfile::payload($domain)];
    }

    private static function validateCidr(string $value): string
    {
        if (! preg_match('/^(.+)\/(\d{1,3})$/', trim($value), $matches)) {
            throw ValidationException::withMessages(['value' => 'The value must be a valid IPv4 or IPv6 CIDR.']);
        }
        $packed = @inet_pton(trim($matches[1]));
        $address = $packed === false ? false : inet_ntop($packed);
        $maximum = str_contains($matches[1], ':') ? 128 : 32;
        $prefix = (int) $matches[2];
        if ($address === false || $prefix < 0 || $prefix > $maximum) {
            throw ValidationException::withMessages(['value' => 'The value must be a valid IPv4 or IPv6 CIDR.']);
        }

        return "$address/$prefix";
    }
}
