<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Typed log filters: a field, an operator, and a value. Both the log APIs and the panels read this one definition, so they
 * cannot disagree. Field names and operators come from the fixed lists here; every value reaches ClickHouse as a query
 * parameter. All filters must match (there is no OR and no query language).
 */
final class LogFilters
{
    public const MAX_FILTERS = 10;

    public const MAX_VALUE = 512;

    public const GROUPS = ['request' => 'Request', 'client' => 'Client', 'response' => 'Response', 'cache' => 'Cache', 'origin' => 'Origin', 'security' => 'Security'];

    public const OPERATORS = [
        'equals' => 'is', 'not_equals' => 'is not', 'contains' => 'contains', 'not_contains' => 'does not contain',
        'starts_with' => 'starts with', 'at_least' => 'at least', 'at_most' => 'at most',
    ];

    public const OUTCOMES = ['cache' => 'Served from cache', 'origin' => 'Served by origin', 'blocked' => 'Blocked', 'edge' => 'Answered by the edge'];

    /** Cache statuses where the body came from the edge cache, and those where the origin was asked for it. */
    private const FROM_CACHE = ['HIT', 'STALE', 'UPDATING', 'REVALIDATED'];

    private const FROM_ORIGIN = ['MISS', 'BYPASS', 'EXPIRED'];

    private const TEXT = ['equals', 'not_equals', 'contains', 'not_contains', 'starts_with'];

    private const EXACT = ['equals', 'not_equals'];

    private const RANGE = ['equals', 'not_equals', 'at_least', 'at_most'];

    private const BOUNDS = ['at_least', 'at_most'];

    /**
     * @param  list<array{field: string, operator: string, value: string}>  $filters  normalized
     * @param  list<string>  $conditions
     * @param  array<string, string|int>  $parameters
     */
    private function __construct(private readonly array $filters, private readonly array $conditions, private readonly array $parameters) {}

    public static function none(): self
    {
        return new self([], [], []);
    }

    /**
     * The fields one log stream can be filtered by. `$internal` adds edge, cell and other platform names, which only
     * administrators may see or filter by.
     *
     * @return array<string, array{group: string, label: string, column: string, kind: string, operators: list<string>, example: string, help: string, options?: array<string, string>, max?: int, min?: int}>
     */
    public static function fields(string $stream, bool $internal): array
    {
        $field = fn (string $group, string $label, string $column, string $kind, array $operators, string $example, string $help, array $extra = []): array => compact('group', 'label', 'column', 'kind', 'operators', 'example', 'help') + $extra;
        $choice = fn (array $values): array => ['options' => array_combine($values, $values)];

        $client = [
            'client_ip' => $field('client', 'Client network', 'client_ip', 'network', self::EXACT, '203.0.113.0', 'Matches the whole masked network that the logs show, never a single address.'),
            'country' => $field('client', 'Country', 'country', 'country', self::EXACT, 'DE', 'Where the client address is registered.', ['options' => [...GeoVocabulary::countryOptions(), 'ZZ' => 'Unknown']]),
            'continent' => $field('client', 'Continent', 'continent', 'choice', self::EXACT, 'EU', 'Where the client address is registered.', ['options' => GeoVocabulary::continentOptions()]),
            'asn' => $field('client', 'Network number (ASN)', 'asn', 'number', self::EXACT, '64500', 'The client\'s autonomous system number. 0 means unknown.', ['min' => 0, 'max' => 4294967295]),
        ];

        if ($stream === 'dns') {
            $fields = [
                'qname' => $field('request', 'Query name', 'qname', 'text', self::TEXT, 'www.example.com', 'The name that was asked.', ['max' => 253]),
                'zone' => $field('request', 'Zone', 'zone', 'text', self::TEXT, 'example.com', 'The served zone of the query.', ['max' => 253]),
                'qtype' => $field('request', 'Query type', 'qtype', 'upper', self::EXACT, 'AAAA', 'The DNS record type that was asked.', ['max' => 16]),
                ...$client,
                'rcode' => $field('response', 'Response code', 'rcode', 'upper', self::EXACT, 'NXDOMAIN', 'The DNS response code.', ['max' => 16]),
            ];
            if ($internal) {
                $fields['dns_cluster'] = $field('request', 'DNS cluster', 'dns_cluster', 'exact', self::EXACT, 'dnsdist', 'The cluster that answered.', ['max' => 64]);
            }

            return $fields;
        }

        $fields = [
            'hostname' => $field('request', 'Hostname', 'hostname', 'text', self::TEXT, 'www.example.com', 'The host the client asked for.', ['max' => 253]),
            'path' => $field('request', 'Path', 'path', 'text', self::TEXT, '/checkout', 'The path as the client sent it, without the query string.'),
            'method' => $field('request', 'Method', 'method', 'upper', self::EXACT, 'POST', 'The HTTP method.', ['max' => 16]),
            'request_id' => $field('request', 'Request ID', 'request_id', 'exact', ['equals'], '4fa1c2d9e0b34a7d', 'The ID of one request.', ['max' => 64]),
            'scheme' => $field('request', 'Scheme', 'scheme', 'choice', self::EXACT, 'https', 'HTTP or HTTPS.', $choice(['http', 'https'])),
            'protocol' => $field('request', 'Protocol', 'server_protocol', 'choice', self::EXACT, 'h2', 'The HTTP version.', $choice(['h2', 'h3', 'http/1.1'])),
            'tls_version' => $field('request', 'TLS version', 'ssl_protocol', 'exact', self::EXACT, 'TLSv1.3', 'The TLS version of the connection.', ['max' => 16]),
            'referrer' => $field('request', 'Referrer', 'referrer', 'text', self::TEXT, 'https://search.example', 'The referring page, without its query string.'),
            ...$client,
            'ip_version' => $field('client', 'IP version', 'ip_version', 'choice', self::EXACT, '6', 'IPv4 or IPv6.', ['options' => ['4' => 'IPv4', '6' => 'IPv6']]),
            'user_agent' => $field('client', 'User agent', 'user_agent', 'text', self::TEXT, 'curl/', 'The client\'s user agent, up to 256 characters.'),
            'client_key' => $field('client', 'Client key', 'client_key', 'exact', ['equals'], '0a1b2c3d4e5f', 'The key a mitigated request was counted by. It is not the address and differs on every edge.', ['max' => 12]),
            'status' => $field('response', 'Status code', 'status', 'number', self::RANGE, '502', 'The HTTP status sent to the client. 0 means no response.', ['min' => 0, 'max' => 999]),
            'outcome' => $field('response', 'Outcome', '', 'outcome', self::EXACT, 'blocked', 'Who answered: the cache, the origin, a block, or the edge itself.', ['options' => self::OUTCOMES]),
            'response_time_ms' => $field('response', 'Response time (ms)', 'request_time_ms', 'number', self::BOUNDS, '1000', 'Total time, including sending the response to the client.', ['min' => 0, 'max' => 3600000]),
            'bytes_sent' => $field('response', 'Bytes sent', 'bytes_sent', 'number', self::BOUNDS, '1048576', 'The size of the response with its headers, in bytes.', ['min' => 0, 'max' => PHP_INT_MAX]),
            'compression' => $field('response', 'Compression', 'compression_encoding', 'choice', self::EXACT, 'br', 'How the response was compressed.', $choice(['identity', 'gzip', 'br'])),
            'cache_status' => $field('cache', 'Cache status', 'cache_status', 'choice', self::EXACT, 'MISS', 'What the cache did with the request.', $choice([...self::FROM_CACHE, ...self::FROM_ORIGIN])),
            'origin_error' => $field('origin', 'Origin error', 'origin_error', 'text', self::TEXT, '502', 'The failure the edge recorded for the origin.', ['max' => 256]),
            'origin_time_ms' => $field('origin', 'Origin time (ms)', 'origin_latency_ms', 'number', self::BOUNDS, '500', 'The origin\'s response time. Requests that never reached it have none.', ['min' => 0, 'max' => 3600000]),
            'origin_role' => $field('origin', 'Origin used', 'origin_role', 'choice', self::EXACT, 'backup', 'The primary or the backup origin.', $choice(['primary', 'backup'])),
            'security_action' => $field('security', 'Action', 'security_action', 'choice', self::EXACT, 'block', 'What the edge did.', ['options' => ['allow' => 'Allowed', 'block' => 'Blocked']]),
            'security_reason' => $field('security', 'Reason', 'security_reason', 'text', self::TEXT, 'waf_block', 'The reason code the edge recorded.', ['max' => 64]),
            'security_rule' => $field('security', 'Rule reference', 'security_rule', 'exact', self::EXACT, 'r12', 'r12 is a rule of the domain, p5 a platform rule, and waf the managed firewall.', ['max' => 24]),
            'waf_action' => $field('security', 'Managed WAF', 'waf_action', 'choice', self::EXACT, 'block', 'What the managed firewall decided.', ['options' => ['off' => 'Off', 'monitor' => 'Detection only', 'pass' => 'Passed', 'block' => 'Blocked']]),
            'waf_rule_id' => $field('security', 'WAF rule ID', 'waf_rule_id', 'number', ['equals'], '941100', 'A managed rule that matched the request.', ['min' => 1, 'max' => 4294967295]),
            'attack_score' => $field('security', 'Attack score', 'attack_score', 'number', ['equals', 'at_least', 'at_most'], '20', '1 is a certain attack and 99 is clean. Unscored requests never match.', ['min' => 1, 'max' => 99]),
            'upload_verdict' => $field('security', 'Upload scan', 'upload_verdict', 'choice', self::EXACT, 'detected', 'The result of upload inspection.', $choice(['allowed', 'detected', 'blocked', 'skipped', 'unsupported', 'timed_out', 'failed'])),
            'tls_error' => $field('security', 'TLS error', 'tls_error', 'text', self::TEXT, 'unknown_sni', 'The reason a TLS handshake failed.', ['max' => 256]),
        ];
        if ($internal) {
            $fields += [
                'domain_id' => $field('request', 'Domain ID', 'domain_id', 'number', self::EXACT, '42', 'The platform ID of the domain.', ['min' => 0, 'max' => PHP_INT_MAX]),
                'edge' => $field('request', 'Edge', 'edge_id', 'exact', self::EXACT, 'edge-ams-1', 'The edge host that answered.', ['max' => 64]),
                'cell' => $field('request', 'Cell', 'cell', 'exact', self::EXACT, 'cell-01', 'The serving cell.', ['max' => 64]),
                'pop' => $field('request', 'PoP', 'pop', 'exact', self::EXACT, 'ams', 'The point of presence of the collector.', ['max' => 64]),
                'region' => $field('request', 'Region', 'region', 'exact', self::EXACT, 'europe', 'The region of the collector.', ['max' => 64]),
            ];
        }

        return $fields;
    }

    /**
     * Validate untrusted input (a query string or a page's state) for one stream and viewer.
     *
     * @throws ValidationException keyed `filters`, `filters.N.field`, `filters.N.operator`, or `filters.N.value`
     */
    public static function parse(mixed $input, string $stream, bool $internal): self
    {
        if ($input === null || $input === '' || $input === []) {
            return self::none();
        }
        if (! is_array($input) || ! array_is_list($input)) {
            self::fail('filters', 'Filters must be a list of field, operator and value.');
        }
        if (count($input) > self::MAX_FILTERS) {
            self::fail('filters', 'Use at most '.self::MAX_FILTERS.' filters.');
        }
        $fields = self::fields($stream, $internal);
        $filters = $conditions = $parameters = [];
        foreach ($input as $index => $filter) {
            if (! is_array($filter) || array_diff(array_keys($filter), ['field', 'operator', 'value']) !== []) {
                self::fail("filters.{$index}", 'A filter has a field, an operator and a value.');
            }
            $name = $filter['field'] ?? null;
            if (! is_string($name) || ! isset($fields[$name])) {
                self::fail("filters.{$index}.field", 'This field cannot be filtered in this log.');
            }
            $field = $fields[$name];
            $operator = $filter['operator'] ?? null;
            if (! is_string($operator) || ! in_array($operator, $field['operators'], true)) {
                self::fail("filters.{$index}.operator", $field['label'].' supports: '.implode(', ', $field['operators']).'.');
            }
            $value = self::value($field, $filter['value'] ?? null, "filters.{$index}.value");
            $filters[] = ['field' => $name, 'operator' => $operator, 'value' => $value];
            [$conditions[], $bound] = self::condition($field, $operator, $value, "lf{$index}");
            $parameters += $bound;
        }

        return new self($filters, $conditions, $parameters);
    }

    /** @return list<array{field: string, operator: string, value: string}> */
    public function toArray(): array
    {
        return $this->filters;
    }

    public function isEmpty(): bool
    {
        return $this->filters === [];
    }

    /** SQL that every filter must satisfy; `1` without filters. Only fixed column names are interpolated. */
    public function sql(): string
    {
        return $this->conditions === [] ? '1' : implode(' AND ', $this->conditions);
    }

    /** @return array<string, string|int> ClickHouse query parameters named in sql() */
    public function parameters(): array
    {
        return $this->parameters;
    }

    /** The SQL that is true for the requests of one outcome. The four outcomes never overlap and cover every request. */
    public static function outcomeSql(string $outcome): string
    {
        $list = fn (array $values): string => "('".implode("', '", $values)."')";
        $cached = 'cache_status IN '.$list(self::FROM_CACHE);
        $origin = '(cache_status IN '.$list(self::FROM_ORIGIN)." OR origin_latency_ms IS NOT NULL OR origin_error != '')";

        return match ($outcome) {
            'blocked' => "security_action = 'block'",
            'cache' => "(security_action != 'block' AND {$cached})",
            'origin' => "(security_action != 'block' AND NOT {$cached} AND {$origin})",
            'edge' => "(security_action != 'block' AND NOT {$cached} AND NOT {$origin})",
            default => '0',
        };
    }

    /** The same decision as outcomeSql() for one stored event. @param array<string, mixed> $event */
    public static function outcomeOf(array $event): string
    {
        $cache = (string) ($event['cache_status'] ?? '');

        return match (true) {
            ($event['security_action'] ?? '') === 'block' => 'blocked',
            in_array($cache, self::FROM_CACHE, true) => 'cache',
            in_array($cache, self::FROM_ORIGIN, true) || ($event['origin_latency_ms'] ?? null) !== null || ($event['origin_error'] ?? '') !== '' => 'origin',
            default => 'edge',
        };
    }

    private static function value(array $field, mixed $value, string $key): string
    {
        if (! is_string($value) && ! is_int($value)) {
            self::fail($key, 'Enter a value for '.$field['label'].'.');
        }
        $value = (string) $value;
        if ($value === '' || ! mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            self::fail($key, 'Enter a value for '.$field['label'].' without control characters.');
        }
        $maximum = min(self::MAX_VALUE, $field['kind'] === 'number' ? 20 : ($field['max'] ?? self::MAX_VALUE));
        if (mb_strlen($value) > $maximum) {
            self::fail($key, $field['label'].' takes at most '.$maximum.' characters.');
        }

        return match ($field['kind']) {
            'number' => preg_match('/^(0|[1-9]\d{0,18})$/', $value) === 1 && (int) $value >= $field['min'] && (int) $value <= $field['max']
                ? $value : self::fail($key, $field['label'].' is a whole number from '.$field['min'].' to '.$field['max'].'.'),
            'upper' => preg_match('/^[A-Za-z0-9_-]+$/', $value) === 1 ? strtoupper($value) : self::fail($key, $field['label'].' takes letters, digits, "-" and "_".'),
            'choice', 'outcome', 'country' => self::choice($field, $value, $key),
            'network' => self::network($value, $key),
            default => $value,
        };
    }

    private static function choice(array $field, string $value, string $key): string
    {
        foreach (array_keys($field['options']) as $option) {
            if (strcasecmp((string) $option, $value) === 0) {
                return (string) $option;
            }
        }
        self::fail($key, count($field['options']) > 12
            ? $field['label'].' takes a two-letter country code.'
            : $field['label'].' is one of: '.implode(', ', array_keys($field['options'])).'.');
    }

    /**
     * An address or CIDR, widened to the platform's display mask. A narrower prefix would let a viewer test which addresses
     * inside a masked network are present, and so recover an address the logs hide.
     */
    private static function network(string $value, string $key): string
    {
        [$address, $prefix] = [...explode('/', $value, 2), null];
        $packed = filter_var($address, FILTER_VALIDATE_IP) === false ? false : inet_pton($address);
        if ($packed === false || ($prefix !== null && (preg_match('/^\d{1,3}$/', $prefix) !== 1 || (int) $prefix > strlen($packed) * 8))) {
            self::fail($key, 'Enter an IPv4 or IPv6 address or network.');
        }
        $masked = app(PlatformSettings::class)->integer('telemetry', strlen($packed) === 4 ? 'ipv4_mask_bits' : 'ipv6_mask_bits');
        $bits = min($masked, $prefix === null ? $masked : (int) $prefix);

        return inet_ntop(self::bound($packed, $bits, false))."/{$bits}";
    }

    private static function bound(string $packed, int $bits, bool $last): string
    {
        for ($bit = $bits; $bit < strlen($packed) * 8; $bit++) {
            $byte = intdiv($bit, 8);
            $flag = 1 << (7 - ($bit % 8));
            $packed[$byte] = chr($last ? ord($packed[$byte]) | $flag : ord($packed[$byte]) & ~$flag);
        }

        return $packed;
    }

    /** @return array{0: string, 1: array<string, string|int>} the condition and its parameters */
    private static function condition(array $field, string $operator, string $value, string $name): array
    {
        $column = $field['column'];
        if ($field['kind'] === 'outcome') {
            $sql = self::outcomeSql($value);

            return [$operator === 'equals' ? $sql : "NOT {$sql}", []];
        }
        if ($field['kind'] === 'network') {
            [$address, $bits] = explode('/', $value);
            $packed = (string) inet_pton($address);
            $convert = strlen($packed) === 4 ? 'toIPv4' : 'toIPv6';
            // A stored value that is not an address of this family is NULL or outside the family, so it never matches.
            $inside = "ifNull({$convert}OrNull({$column}) BETWEEN {$convert}({{$name}_a:String}) AND {$convert}({{$name}_b:String}), 0)";
            if (strlen($packed) === 16) {
                $inside = "(position({$column}, ':') > 0 AND {$inside})";
            }

            return [$operator === 'equals' ? $inside : "NOT {$inside}", ["{$name}_a" => $address, "{$name}_b" => (string) inet_ntop(self::bound($packed, (int) $bits, true))]];
        }
        if ($field['kind'] === 'number') {
            $compare = ['equals' => '=', 'not_equals' => '!=', 'at_least' => '>=', 'at_most' => '<='][$operator];
            $sql = "{$column} {$compare} {{$name}:UInt64}";
            // A rule list names every managed rule that matched; waf_rule_id alone names only the main one.
            if ($column === 'waf_rule_id') {
                $sql = "({$sql} OR has(splitByChar(',', waf_rule_ids), toString({{$name}:UInt64})))";
            }
            // 0 means not scored, and a total time of 0 without a protocol means it was not recorded.
            $sql = match ($column) {
                'attack_score' => "(attack_score > 0 AND {$sql})",
                'request_time_ms' => "(server_protocol != '' AND {$sql})",
                default => $sql,
            };

            return [$sql, [$name => $value]];
        }
        $placeholder = "{{$name}:String}";
        $sql = match ($operator) {
            'equals' => "{$column} = {$placeholder}",
            'not_equals' => "{$column} != {$placeholder}",
            'contains' => "positionCaseInsensitiveUTF8({$column}, {$placeholder}) > 0",
            'not_contains' => "positionCaseInsensitiveUTF8({$column}, {$placeholder}) = 0",
            'starts_with' => "startsWith({$column}, {$placeholder})",
            default => '0',
        };

        // ClickHouse reads a String parameter as escaped text, so a backslash must arrive doubled.
        return [$sql, [$name => str_replace('\\', '\\\\', $value)]];
    }

    private static function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
