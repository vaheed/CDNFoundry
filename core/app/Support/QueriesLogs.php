<?php

namespace App\Support;

use App\Models\Domain;

/**
 * The Request logs page queries of AnalyticsStore: one page of stored request events with every field the viewer may see,
 * and the outcomes of the same filtered events over time. Both are bounded by the caller's range (24 hours at most).
 */
trait QueriesLogs
{
    public const LOG_PAGE = 50;

    /** Every stored request field a domain user may see, in the order of the detail view. */
    private const LOG_COLUMNS = [
        'occurred_at', 'event_id', 'event_type', 'domain_id',
        'request_id', 'hostname', 'method', 'path', 'query_hash', 'scheme', 'server_protocol', 'ssl_protocol', 'ssl_cipher', 'referrer', 'bytes_in', 'request_rule',
        'client_ip', 'ip_version', 'country', 'continent', 'asn', 'user_agent', 'client_key', 'client_report',
        'status', 'bytes_out', 'bytes_sent', 'request_time_ms', 'compression_encoding', 'compression_ratio', 'compression_profile', 'compression_fallback',
        'cache_status',
        'origin_latency_ms', 'upstream_connect_ms', 'upstream_header_ms', 'origin_error', 'origin_role', 'origin_transition',
        'security_action', 'security_reason', 'security_rule', 'shadow_rule', 'security_class', 'attack_score', 'attack_score_sqli', 'attack_score_xss', 'attack_score_rce',
        'waf_profile', 'waf_action', 'waf_rule_id', 'waf_rule_ids', 'waf_score', 'waf_processing_us', 'waf_body_limit', 'waf_exclusion_id', 'waf_engine',
        'upload_verdict', 'upload_reason', 'upload_engine', 'tls_error', 'snapshot_sequence',
    ];

    /** Platform names that only administrators may read; they are never selected for anyone else. */
    private const INTERNAL_LOG_COLUMNS = ['edge_id', 'cell', 'pop', 'region'];

    /**
     * @param  Domain|array<int, Domain>|null  $domain
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function logEvents(Domain|array|null $domain, array $range, LogFilters $filters, ?string $cursor, bool $internal, int $limit = self::LOG_PAGE): array
    {
        $decoded = $this->decodeCursor($cursor);
        $parameters = [...$this->parameters($range, $domain), ...$filters->parameters(), 'limit' => $limit + 1,
            'cursor_time' => $decoded['occurred_at'] ?? '9999-12-31 23:59:59.999', 'cursor_id' => $decoded['event_id'] ?? 'ffffffff-ffff-ffff-ffff-ffffffffffff'];
        $columns = implode(', ', $internal ? [...self::LOG_COLUMNS, ...self::INTERNAL_LOG_COLUMNS] : self::LOG_COLUMNS);
        // The plain time bound lets the (domain_id, occurred_at) key skip everything after the cursor; the tuple alone does not.
        $rows = $this->query("SELECT {$columns} FROM cdnf.edge_events WHERE {$this->logWhere($domain, $filters)} AND occurred_at <= {cursor_time:DateTime64} AND (occurred_at, event_id) < ({cursor_time:DateTime64}, {cursor_id:UUID}) ORDER BY occurred_at DESC, event_id DESC LIMIT {limit:UInt32}", $parameters);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        foreach ($rows as &$row) {
            $row['client_ip'] = $this->maskAddress((string) ($row['client_ip'] ?? ''));
        }
        unset($row);
        $last = end($rows);

        return ['items' => $rows, 'next_cursor' => $hasMore && is_array($last) ? $this->encodeCursor($last) : null];
    }

    /**
     * The domains with matching requests in a window, in id order, so an export of every domain can read one domain's rows at
     * a time along the table's key. Requests without a domain have id 0.
     *
     * @return list<int>
     */
    public function logDomainIds(array $range, LogFilters $filters, int $limit): array
    {
        $rows = $this->query("SELECT DISTINCT domain_id FROM cdnf.edge_events WHERE {$this->logWhere(null, $filters)} ORDER BY domain_id LIMIT {limit:UInt32}",
            [...$this->parameters($range, null), ...$filters->parameters(), 'limit' => $limit]);

        return array_map(fn (array $row): int => (int) $row['domain_id'], $rows);
    }

    /**
     * Matching requests per time step and outcome, oldest first. Steps with no request have no row.
     *
     * @param  Domain|array<int, Domain>|null  $domain
     * @return list<array{bucket: int, cache: int, origin: int, blocked: int, edge: int}>
     */
    public function logOutcomes(Domain|array|null $domain, array $range, LogFilters $filters, int $step): array
    {
        $counts = implode(', ', array_map(fn (string $outcome): string => 'countIf('.LogFilters::outcomeSql($outcome).") AS {$outcome}_requests", array_keys(LogFilters::OUTCOMES)));
        $rows = $this->query("SELECT intDiv(toUnixTimestamp(occurred_at), {step:UInt32}) * {step:UInt32} AS bucket, {$counts} FROM cdnf.edge_events WHERE {$this->logWhere($domain, $filters)} GROUP BY bucket ORDER BY bucket LIMIT 1000", [...$this->parameters($range, $domain), ...$filters->parameters(), 'step' => max(1, $step)]);

        return array_map(fn (array $row): array => [
            'bucket' => (int) $row['bucket'], 'cache' => (int) $row['cache_requests'], 'origin' => (int) $row['origin_requests'],
            'blocked' => (int) $row['blocked_requests'], 'edge' => (int) $row['edge_requests'],
        ], $rows);
    }

    /** @param  Domain|array<int, Domain>|null  $domain */
    private function logWhere(Domain|array|null $domain, LogFilters $filters): string
    {
        return "{$this->edgeScope($domain)} AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64} AND event_type = 'request' AND {$filters->sql()}";
    }
}
