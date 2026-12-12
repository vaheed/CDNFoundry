<?php

namespace App\Support;

use App\Exceptions\AnalyticsUnavailableException;
use App\Models\Domain;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AnalyticsStore
{
    use QueriesLogs;

    /**
     * Upper bound for one domain-set query (a user's portfolio). Every scope is one clause on the domain id, so the bound only
     * keeps the query parameters (ids, names and ownership dates) small enough to send.
     */
    public const MAX_SCOPE_DOMAINS = 5000;

    /** The longest rollup range, for the API and the panel alike. */
    public const AGGREGATE_MAX_DAYS = 90;

    /** A late row: at or behind the cursor, and ingested after the previous run's mark and by this run's. */
    private const LATE_WINDOW = '(occurred_at, event_id) <= ({cursorAt:DateTime64(3)}, {cursorId:UUID}) AND ingested_at > {previousMark:DateTime64(3)} AND ingested_at <= {mark:DateTime64(3)}';

    /** Today's owner of an hourly DNS row stored without a domain id, from the served zone it was counted under. */
    private const LEGACY_ZONE_OWNER = "dictGetOrDefault('cdnf.served_zone_dictionary', 'domain_id', tuple(zone), toUInt64(0))";

    private const RAW_MAX_HOURS = 24;

    private const FAILURE_MEMORY_SECONDS = 10;

    private ?int $widgetDeadline = null;

    /** @var array{status?: int, country?: string, hostname?: string, path?: string} */
    private array $dimensions = [];

    /**
     * Narrows the hourly and raw-event queries that carry these columns. Rollups without a column are not narrowed by it, so
     * the caller says which numbers are unfiltered. The values are bound as typed parameters, never joined into SQL.
     *
     * @param  array<string, mixed>  $dimensions  status, country, hostname and path
     */
    public function withDimensions(array $dimensions): self
    {
        $store = clone $this;
        $store->dimensions = array_filter(array_intersect_key($dimensions, array_flip(['status', 'country', 'hostname', 'path'])), fn (mixed $value): bool => $value !== null && $value !== '');

        return $store;
    }

    /** The extra WHERE terms for one source: the hourly rollup has no path, raw events have all four. */
    private function dimensionSql(string $source): string
    {
        $sql = '';
        foreach (['status' => 'UInt16', 'country' => 'String', 'hostname' => 'String', 'path' => 'String'] as $name => $type) {
            if (isset($this->dimensions[$name]) && ($name !== 'path' || $source === 'raw')) {
                $sql .= " AND {$name} = {dim_{$name}:{$type}}";
            }
        }

        return $sql;
    }

    /** @return array<string, int|string> the parameters dimensionSql() names for this source, and no others */
    private function dimensionParameters(string $source): array
    {
        $parameters = [];
        foreach ($this->dimensions as $name => $value) {
            if ($name !== 'path' || $source === 'raw') {
                $parameters["dim_{$name}"] = $value;
            }
        }

        return $parameters;
    }

    public function withinWidgetBudget(): self
    {
        $store = clone $this;
        $store->widgetDeadline = (int) hrtime(true) + (int) (config('services.clickhouse.timeout') * 1_000_000_000);

        return $store;
    }

    public function range(Request $request, bool $raw = false): array
    {
        try {
            $to = $request->filled('to') ? CarbonImmutable::parse($request->string('to')->toString())->utc() : CarbonImmutable::now('UTC');
            $from = $request->filled('from') ? CarbonImmutable::parse($request->string('from')->toString())->utc() : ($raw ? $to->subHour() : $to->subDay());
        } catch (Throwable) {
            throw ValidationException::withMessages(['from' => 'The time range must use ISO 8601 timestamps.']);
        }
        $maximum = $raw ? self::RAW_MAX_HOURS * 3600 : self::AGGREGATE_MAX_DAYS * 86400;
        if ($from >= $to || abs($to->diffInSeconds($from)) > $maximum || $to->isAfter(CarbonImmutable::now('UTC')->addMinute())) {
            throw ValidationException::withMessages(['from' => $raw ? 'Raw-log ranges must be positive and no longer than 24 hours.' : 'Analytics ranges must be positive and no longer than 90 days.']);
        }

        return $raw ? ['from' => $from, 'to' => $to, 'raw' => $raw] : [...self::coveringHours($from, $to), 'raw' => $raw, 'requested_from' => $from, 'requested_to' => $to];
    }

    /**
     * The one range rule for rollup reads: a range covers every whole hour that overlaps it. The start is rounded down to
     * its hour and the end up to the next one, so the panel, the API and Grafana count the same buckets. Rollup queries
     * read interval_start >= from AND interval_start < to. Raw-event reads keep exact times.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}
     */
    public static function coveringHours(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->utc();
        $to = $to->utc();
        $end = $to->startOfHour();

        return ['from' => $from->startOfHour(), 'to' => $end->equalTo($to) ? $end : $end->addHour()];
    }

    public function summary(Domain|array|null $domain, array $range, bool $includeDiagnostics = false): array
    {
        $scope = $this->edgeScope($domain);
        $parameters = $this->parameters($range, $domain);
        $diagnostics = $includeDiagnostics
            ? ", sumIf(requests, status = 502) AS responses_502, sumIf(requests, cache_status = 'MISS') AS cache_misses, sumIf(requests, cache_status = 'EXPIRED') AS cache_expirations, sumIf(requests, cache_status = 'BYPASS') AS cache_bypasses"
            : '';
        $edge = $this->query("SELECT sum(requests) AS requests, sum(bytes_in) AS bytes_in, sum(bytes_out) AS bytes_out, sumIf(requests, cache_status = 'HIT') AS cache_hits, sum(origin_errors) AS origin_errors, sum(tls_failures) AS tls_failures, sum(security_blocks) AS security_blocks{$diagnostics} FROM cdnf.edge_hourly WHERE {$scope} AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64}".$this->dimensionSql('hourly'), [...$parameters, ...$this->dimensionParameters('hourly')])[0] ?? [];
        $dnsScope = $this->dnsScopeFor($domain, 'interval_start', true);
        $dns = $this->query("SELECT sum(queries) AS dns_queries FROM cdnf.dns_hourly WHERE {$dnsScope} AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64}", $parameters)[0] ?? [];
        $requests = (int) ($edge['requests'] ?? 0);

        return [...$edge, ...$dns, 'cache_ratio' => $requests === 0 ? 0 : round(((int) ($edge['cache_hits'] ?? 0)) / $requests, 6)];
    }

    public function aggregate(Domain|array|null $domain, array $range, string $view): array
    {
        $scope = $this->edgeScope($domain);
        $parameters = $this->parameters($range, $domain);
        [$select, $group, $order, $table] = match ($view) {
            'timeseries', 'traffic' => ['toStartOfHour(interval_start) AS bucket, sum(requests) AS requests, sum(bytes_in) AS bytes_in, sum(bytes_out) AS bytes_out', 'bucket', 'bucket', 'edge_hourly'],
            'status-codes' => ['status, sum(requests) AS requests', 'status', 'sum(requests) DESC, status', 'edge_hourly'],
            'cache' => ['cache_status, sum(requests) AS requests', 'cache_status', 'sum(requests) DESC, cache_status', 'edge_hourly'],
            'countries' => ['country, continent, sum(requests) AS requests, sum(bytes_out) AS bytes_out', 'country, continent', 'sum(requests) DESC, country', 'edge_hourly'],
            'hostnames' => ['hostname, sum(requests) AS requests, sum(bytes_out) AS bytes_out', 'hostname', 'sum(requests) DESC, hostname', 'edge_hourly'],
            'origin' => ['sum(origin_errors) AS errors, sum(origin_latency_sum) AS latency_sum_ms, sum(origin_latency_samples) AS latency_samples, if(latency_samples = 0, 0, latency_sum_ms / latency_samples) AS average_latency_ms', '', 'errors DESC', 'edge_hourly'],
            'edges' => ['edge_id, sum(requests) AS requests, sum(bytes_out) AS bytes_out', 'edge_id', 'sum(requests) DESC, edge_id', 'edge_hourly'],
            'domains' => ["domain_id, sum(requests) AS requests, sum(bytes_in) AS bytes_in, sum(bytes_out) AS bytes_out, sumIf(requests, cache_status = 'HIT') AS cache_hits, sum(origin_errors) AS origin_errors, sum(security_blocks) AS security_blocks", 'domain_id', 'sum(requests) DESC, domain_id', 'edge_hourly'],
            'compression' => ['compression_encoding AS encoding, compression_profile AS profile, compression_fallback AS fallback, count() AS requests, sum(bytes_out) AS delivered_bytes, round(sum(bytes_out * compression_ratio)) AS identity_bytes, greatest(identity_bytes - delivered_bytes, 0) AS bytes_saved, if(identity_bytes = 0, 0, round(bytes_saved / identity_bytes, 6)) AS savings_ratio', 'encoding, profile, fallback', 'bytes_saved DESC, encoding, profile, fallback', 'edge_events'],
            'volume-edges' => ['edge_id, sum(requests) AS requests, sum(bytes_in) AS upload_bytes, sum(bytes_sent) AS download_bytes', 'edge_id', 'download_bytes DESC, edge_id', 'edge_volume_hourly'],
            'volume-cells' => ['cell, edge_id, sum(requests) AS requests, sum(bytes_in) AS upload_bytes, sum(bytes_sent) AS download_bytes', 'cell, edge_id', 'download_bytes DESC, cell, edge_id', 'edge_volume_hourly'],
            'volume-domains' => ['domain_id, sum(requests) AS requests, sum(bytes_in) AS upload_bytes, sum(bytes_sent) AS download_bytes', 'domain_id', 'download_bytes DESC, domain_id', 'edge_volume_hourly'],
            'volume-countries' => ['country, sum(requests) AS requests, sum(bytes_in) AS upload_bytes, sum(bytes_sent) AS download_bytes', 'country', 'download_bytes DESC, country', 'edge_volume_hourly'],
            'security-bands' => ['attack_band, sum(requests) AS requests, sumIf(requests, action != \'allowed\') AS mitigated', 'attack_band', 'attack_band', 'security_hourly'],
            'security-actions' => ['action, sum(requests) AS requests, sumIf(requests, action != \'allowed\') AS mitigated', 'action', 'sum(requests) DESC, action', 'security_hourly'],
            'security-countries' => ['country, sum(requests) AS requests, sumIf(requests, action != \'allowed\') AS mitigated', 'country', 'mitigated DESC, sum(requests) DESC, country', 'security_hourly'],
            'security-asns' => ['asn, sum(requests) AS requests, sumIf(requests, action != \'allowed\') AS mitigated', 'asn', 'mitigated DESC, sum(requests) DESC, asn', 'security_hourly'],
            'security-paths' => ["path, count() AS requests, countIf(security_action = 'block' OR security_rule != '') AS mitigated", 'path', 'mitigated DESC, requests DESC, path', 'edge_events'],
            'security-agents' => ["user_agent, count() AS requests, countIf(security_action = 'block' OR security_rule != '') AS mitigated", 'user_agent', 'mitigated DESC, requests DESC, user_agent', 'edge_events'],
            'dns' => ['qtype, rcode, sum(queries) AS queries', 'qtype, rcode', 'sum(queries) DESC, qtype, rcode', 'dns_hourly'],
            default => throw ValidationException::withMessages(['view' => 'The analytics view is invalid.']),
        };
        if ($view === 'dns') {
            $scope = $this->dnsScopeFor($domain, 'interval_start', true);
        }
        $groupSql = $group === '' ? '' : " GROUP BY {$group}";

        $timeColumn = $table === 'edge_events' ? 'occurred_at' : 'interval_start';
        if ($table === 'edge_events' && str_starts_with($view, 'security-')) {
            $scope .= " AND event_type = 'request'";
        }

        $source = "cdnf.{$table} WHERE {$scope} AND {$timeColumn} >= {from:DateTime64} AND {$timeColumn} < {to:DateTime64}";
        $narrowing = match ($table) {
            'edge_hourly' => $this->dimensionSql('hourly'), 'edge_events' => $this->dimensionSql('raw'), default => '',
        };
        if ($narrowing !== '') {
            $source .= $narrowing;
            $parameters = [...$parameters, ...$this->dimensionParameters($table === 'edge_events' ? 'raw' : 'hourly')];
        }
        $settings = [];
        if ($view === 'security-paths') {
            // Ranked by mitigated requests first, so the candidates are the most mitigated paths and the busiest ones.
            $source = $this->amongBusiest($source, 'path', ["topKIf(1000, 3)(path, security_action = 'block' OR security_rule != '')", 'topK(1000, 3)(path)']);
            $settings = $this->twoReads();
        }

        return $this->query("SELECT {$select} FROM {$source}{$groupSql} ORDER BY {$order} LIMIT 1000", $parameters, $settings);
    }

    /**
     * Return the bounded hourly evidence used by the administrator operations
     * overview. Percentile latency is read by responseTimes().
     *
     * @return array<int, array<string, mixed>>
     */
    public function operationalTrafficSeries(Domain|array|null $domain, array $range, ?string $edgeId = null, string $bucket = 'hour'): array
    {
        [$bucketSql, $limit] = $bucket === 'day' ? ['toStartOfDay(interval_start)', 100] : ['toStartOfHour(interval_start)', 169];
        $scope = $this->edgeScope($domain);
        if ($edgeId !== null) {
            $scope .= ' AND edge_id = {edge_id:String}';
        }

        return $this->query(
            "SELECT {$bucketSql} AS bucket,
                sum(requests) AS requests,
                sum(bytes_in) AS bytes_in,
                sum(bytes_out) AS bytes_out,
                sumIf(requests, upper(cache_status) = 'HIT') AS cache_hits,
                sumIf(requests, upper(cache_status) = 'MISS') AS cache_misses,
                sumIf(requests, upper(cache_status) = 'BYPASS') AS cache_bypass,
                sumIf(requests, upper(cache_status) = 'STALE') AS cache_stale,
                sumIf(bytes_out, upper(cache_status) = 'HIT') AS cache_bytes_out,
                sumIf(requests, status >= 400 AND status < 500) AS requests_4xx,
                sumIf(requests, status >= 500 AND status < 600) AS requests_5xx,
                sum(origin_errors) AS origin_errors,
                sum(origin_latency_sum) AS origin_latency_sum_ms,
                sum(origin_latency_samples) AS origin_latency_samples
            FROM cdnf.edge_hourly
            WHERE {$scope} AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64}{$this->dimensionSql('hourly')}
            GROUP BY bucket ORDER BY bucket LIMIT {$limit}",
            array_filter([...$this->parameters($range, $domain), ...$this->dimensionParameters('hourly'), 'edge_id' => $edgeId], fn ($value): bool => $value !== null),
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function operationalDnsSeries(Domain|array|null $domain, array $range): array
    {
        $scope = $this->dnsScopeFor($domain, 'interval_start', true);

        return $this->query(
            "SELECT toStartOfHour(interval_start) AS bucket,
                sum(queries) AS queries,
                sumIf(queries, upper(rcode) = 'NOERROR') AS successful,
                sumIf(queries, upper(rcode) = 'SERVFAIL') AS servfail,
                sumIf(queries, upper(rcode) = 'NXDOMAIN') AS nxdomain,
                sumIf(queries, upper(rcode) NOT IN ('NOERROR', 'SERVFAIL', 'NXDOMAIN')) AS other
            FROM cdnf.dns_hourly
            WHERE {$scope} AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64}
            GROUP BY bucket ORDER BY bucket LIMIT 169",
            $this->parameters($range, $domain),
        );
    }

    /**
     * Detail tables behind a dashboard drill-down. Hourly aggregates cover the whole range; the raw
     * event tables are bounded to the raw window the caller passes. Every query has a small LIMIT.
     *
     * Pass no raw window when request details no longer exist for the range; those tables then have no rows.
     *
     * @return list<array{key: string, title: string, description: string, columns: array<string, string>, rows: list<array<string, mixed>>}>
     */
    public function investigation(Domain|array|null $domain, array $range, ?array $rawRange, string $view, ?string $statusFamily = null): array
    {
        $scope = $this->edgeScope($domain);
        $aggregate = fn (string $select, string $group, string $order, string $extra = '1'): array => $this->query(
            "SELECT {$select} FROM cdnf.edge_hourly WHERE {$scope} AND ({$extra}) AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} GROUP BY {$group} ORDER BY {$order} LIMIT 15",
            $this->parameters($range, $domain),
        );
        $raw = function (string $select, string $group, string $order, string $extra = '1', string $source = 'edge_events', ?string $sourceScope = null) use ($domain, $rawRange, $scope): array {
            if ($rawRange === null) {
                return [];
            }
            $events = "cdnf.{$source} WHERE ".($sourceScope ?? $scope)." AND ({$extra}) AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64}";
            $paths = str_contains($group, 'path');

            return $this->query(
                "SELECT {$select} FROM ".($paths ? $this->amongBusiest($events, "({$group})", ["topK(100, 10)(({$group}))"]) : $events)." GROUP BY {$group} ORDER BY {$order} LIMIT 15",
                $this->parameters($rawRange, $domain),
                $paths ? $this->twoReads() : [],
            );
        };
        $status = match ($statusFamily) {
            '4xx' => 'status >= 400 AND status < 500',
            '5xx' => 'status >= 500 AND status < 600',
            default => '1',
        };
        $window = 'the whole range';
        $hours = $rawRange === null ? 0 : max(1, (int) ceil($rawRange['from']->diffInHours($rawRange['to'])));
        $rawWindow = match ($hours) {
            0 => 'request details, which are no longer kept for this range',
            1 => 'the last hour of the range',
            default => "the last {$hours} hours of the range",
        };
        // Cache results are few, so their share of the listed rows is their share of the range.
        $shares = static function (array $rows): array {
            $total = max(1, array_sum(array_column($rows, 'requests')));

            return array_map(fn (array $row): array => [...$row, 'share' => round(100 * $row['requests'] / $total, 1)], $rows);
        };

        return match ($view) {
            'traffic' => [
                ['key' => 'hostnames', 'title' => 'Busiest hostnames', 'description' => "Requests and egress by hostname over {$window}.", 'columns' => ['hostname' => 'Hostname', 'requests' => 'Requests', 'bytes_out' => 'Egress bytes'],
                    'rows' => $aggregate('hostname, sum(requests) AS requests, sum(bytes_out) AS bytes_out', 'hostname', 'sum(requests) DESC', "hostname != '' AND {$status}")],
                ['key' => 'status_codes', 'title' => 'Status codes', 'description' => "Responses by HTTP status over {$window}.", 'columns' => ['status' => 'Status', 'requests' => 'Requests'],
                    'rows' => $aggregate('status, sum(requests) AS requests', 'status', 'sum(requests) DESC', $status)],
                ['key' => 'countries', 'title' => 'Countries', 'description' => "Where requests came from over {$window}.", 'columns' => ['country' => 'Country', 'continent' => 'Continent', 'requests' => 'Requests', 'bytes_out' => 'Egress bytes'],
                    'rows' => $aggregate('country, continent, sum(requests) AS requests, sum(bytes_out) AS bytes_out', 'country, continent', 'sum(requests) DESC', $status)],
                ['key' => 'edges', 'title' => 'Edges', 'description' => "Requests served by each edge over {$window}.", 'columns' => ['edge_id' => 'Edge', 'requests' => 'Requests', 'bytes_out' => 'Egress bytes'],
                    'rows' => $aggregate('edge_id, sum(requests) AS requests, sum(bytes_out) AS bytes_out', 'edge_id', 'sum(requests) DESC', $status)],
                ['key' => 'paths', 'title' => 'Most requested paths', 'description' => "Paths by request count in {$rawWindow}.", 'columns' => ['hostname' => 'Hostname', 'path' => 'Path', 'requests' => 'Requests', 'bytes_out' => 'Egress bytes'],
                    'rows' => $raw('hostname, path, count() AS requests, sum(bytes_out) AS bytes_out', 'hostname, path', 'requests DESC', "event_type = 'request' AND {$status}")],
            ],
            'cache' => [
                ['key' => 'outcomes', 'title' => 'Cache outcomes', 'description' => "How requests were answered over {$window}.", 'columns' => ['cache_status' => 'Cache result', 'requests' => 'Requests', 'share' => 'Share', 'bytes_out' => 'Bandwidth'],
                    'rows' => $shares($aggregate('cache_status, sum(requests) AS requests, sum(bytes_out) AS bytes_out', 'cache_status', 'sum(requests) DESC'))],
                ['key' => 'hostnames', 'title' => 'Hostnames with the most misses and bypasses', 'description' => "Hostnames that reached the origin most often over {$window}.", 'columns' => ['hostname' => 'Hostname', 'requests' => 'Uncached requests'],
                    'rows' => $aggregate('hostname, sum(requests) AS requests', 'hostname', 'sum(requests) DESC', "hostname != '' AND upper(cache_status) IN ('MISS', 'BYPASS', 'EXPIRED')")],
                ['key' => 'paths', 'title' => 'Paths that miss or bypass the cache', 'description' => "Candidates for a longer cache time in {$rawWindow}.", 'columns' => ['hostname' => 'Hostname', 'path' => 'Path', 'cache_status' => 'Cache result', 'requests' => 'Requests'],
                    'rows' => $raw('hostname, path, cache_status, count() AS requests', 'hostname, path, cache_status', 'requests DESC', "event_type = 'request' AND upper(cache_status) IN ('MISS', 'BYPASS', 'EXPIRED')")],
            ],
            'origin' => [
                ['key' => 'failures', 'title' => 'Origin failures by hostname', 'description' => "Requests that failed at the origin or returned 5xx in {$rawWindow}.", 'columns' => ['hostname' => 'Hostname', 'failures' => 'Failures', 'origin_error' => 'Most common error'],
                    'rows' => $raw('hostname, count() AS failures, topKIf(1)(origin_error, origin_error != \'\')[1] AS origin_error', 'hostname', 'failures DESC', "event_type = 'request' AND (status >= 500 OR origin_error != '')")],
                ['key' => 'reasons', 'title' => 'Origin error reasons', 'description' => "What the edge recorded when the origin failed, in {$rawWindow}.", 'columns' => ['origin_error' => 'Reason', 'requests' => 'Requests'],
                    'rows' => $raw('origin_error, count() AS requests', 'origin_error', 'requests DESC', "origin_error != ''")],
                ['key' => 'slowest', 'title' => 'Slowest origins', 'description' => "Average origin response time per hostname in {$rawWindow}.", 'columns' => ['hostname' => 'Hostname', 'average_ms' => 'Average (ms)', 'samples' => 'Samples'],
                    'rows' => $raw('hostname, round(avg(origin_latency_ms)) AS average_ms, count() AS samples', 'hostname', 'average_ms DESC', 'origin_latency_ms IS NOT NULL')],
                ['key' => 'failed_paths', 'title' => 'Failed paths', 'description' => "Paths with the most 5xx responses in {$rawWindow}.", 'columns' => ['hostname' => 'Hostname', 'path' => 'Path', 'status' => 'Status', 'requests' => 'Requests'],
                    'rows' => $raw('hostname, path, status, count() AS requests', 'hostname, path, status', 'requests DESC', "event_type = 'request' AND status >= 500")],
            ],
            'dns' => [
                ['key' => 'types', 'title' => 'Query types and responses', 'description' => "DNS answers by type and response code over {$window}.", 'columns' => ['qtype' => 'Type', 'rcode' => 'Response', 'queries' => 'Queries'],
                    'rows' => $this->query('SELECT qtype, rcode, sum(queries) AS queries FROM cdnf.dns_hourly WHERE '.$this->dnsScopeFor($domain, 'interval_start', true).' AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} GROUP BY qtype, rcode ORDER BY sum(queries) DESC LIMIT 15', $this->parameters($range, $domain))],
                ['key' => 'names', 'title' => 'Most queried names', 'description' => "Names queried most in {$rawWindow}.", 'columns' => ['qname' => 'Name', 'qtype' => 'Type', 'queries' => 'Queries'],
                    'rows' => $raw('qname, qtype, count() AS queries', 'qname, qtype', 'queries DESC', '1', 'dns_events', $this->dnsScopeFor($domain, 'occurred_at', false))],
                ['key' => 'failing_names', 'title' => 'Failing names', 'description' => "Names answered with SERVFAIL or REFUSED in {$rawWindow}.", 'columns' => ['qname' => 'Name', 'rcode' => 'Response', 'queries' => 'Queries'],
                    'rows' => $raw('qname, rcode, count() AS queries', 'qname, rcode', 'queries DESC', "upper(rcode) IN ('SERVFAIL', 'REFUSED')", 'dns_events', $this->dnsScopeFor($domain, 'occurred_at', false))],
                ['key' => 'resolvers', 'title' => 'Resolver networks', 'description' => "Countries the queries came from in {$rawWindow}.", 'columns' => ['country' => 'Country', 'queries' => 'Queries'],
                    'rows' => $raw('country, count() AS queries', 'country', 'queries DESC', '1', 'dns_events', $this->dnsScopeFor($domain, 'occurred_at', false))],
            ],
            default => throw ValidationException::withMessages(['view' => 'The analytics view is invalid.']),
        };
    }

    /** Breakdowns of response time and the event columns each one groups by. */
    public const RESPONSE_TIME_DIMENSIONS = ['hostname' => ['hostname'], 'path' => ['hostname', 'path'], 'country' => ['country'], 'edge' => ['edge_id']];

    /** Most groups one response time breakdown returns. */
    public const RESPONSE_TIME_ROWS = 100;

    /**
     * P50, P95, and P99 of total and origin response time with the requests each was measured on. Without a breakdown the
     * answer is one row for the whole scope. Paths are read from raw events, so that range is at most 24 hours; everything
     * else comes from the rollup percentile states.
     *
     * The path breakdown measures only the busiest paths, picked as amongBusiest() describes.
     *
     * A total time is recorded only where the event also carries the protocol: the collector stores 0 for a missing timing,
     * which a sub-millisecond response also has. A missing origin time is null and never enters the origin states.
     *
     * @param  Domain|array<int, Domain>|null  $domain
     * @param  'total'|'origin'  $order  the measure that ranks the groups; groups without a sample of it are left out
     * @return list<array<string, int|string|null>>
     */
    public function responseTimes(Domain|array|null $domain, array $range, ?string $by = null, string $order = 'total', ?string $edgeId = null): array
    {
        $keys = $by === null ? [] : (self::RESPONSE_TIME_DIMENSIONS[$by] ?? throw ValidationException::withMessages(['by' => 'The response time breakdown is invalid.']));
        $order = $order === 'origin' ? 'origin' : 'total';
        $scope = $this->edgeScope($domain);
        $parameters = $this->parameters($range, $domain);
        if ($edgeId !== null) {
            $scope .= ' AND edge_id = {edge_id:String}';
            $parameters['edge_id'] = $edgeId;
        }
        $levels = '(0.5, 0.95, 0.99)';
        $settings = [];
        if ($by === 'path') {
            if ($range['from']->diffInSeconds($range['to']) > self::RAW_MAX_HOURS * 3600) {
                throw ValidationException::withMessages(['from' => 'Path ranges must be no longer than 24 hours.']);
            }
            $measures = "countIf(server_protocol != '') AS total_requests, quantilesTDigestIf{$levels}(request_time_ms, server_protocol != '') AS total_quantiles, "
                ."countIf(origin_latency_ms IS NOT NULL) AS origin_requests, quantilesTDigestIf{$levels}(ifNull(origin_latency_ms, 0), origin_latency_ms IS NOT NULL) AS origin_quantiles";
            $events = "cdnf.edge_events WHERE {$scope} AND event_type != 'tls' AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64}";
            $sampled = $order === 'origin' ? 'origin_latency_ms IS NOT NULL' : "server_protocol != ''";
            $source = $this->amongBusiest($events, '(hostname, path)', ['topKIf('.self::RESPONSE_TIME_ROWS.", 10)((hostname, path), {$sampled})"]);
            $settings = $this->twoReads();
        } else {
            $measures = "sumIf(requests, protocol != '') AS total_requests, quantilesTDigestMergeIf{$levels}(edge_latency_q, protocol != '') AS total_quantiles, "
                ."sum(origin_latency_samples) AS origin_requests, quantilesTDigestMerge{$levels}(origin_latency_q) AS origin_quantiles";
            [$source, $days] = $this->responseTimeRollup($scope, $range, $keys);
            $parameters = [...$parameters, ...$days];
        }
        $columns = implode(', ', $keys);
        $grouping = $by === null ? '' : " GROUP BY {$columns} HAVING {$order}_requests > 0 ORDER BY {$order}_requests DESC, {$columns} LIMIT ".self::RESPONSE_TIME_ROWS;
        $rows = $this->query('SELECT '.($by === null ? '' : "{$columns}, ")."{$measures} FROM {$source}{$grouping}", $parameters, $settings);

        return array_map(function (array $row) use ($keys): array {
            $result = array_intersect_key($row, array_flip($keys));
            foreach (['total', 'origin'] as $measure) {
                $requests = (int) ($row["{$measure}_requests"] ?? 0);
                $result["{$measure}_requests"] = $requests;
                foreach (['p50', 'p95', 'p99'] as $index => $percentile) {
                    $value = $row["{$measure}_quantiles"][$index] ?? null;
                    $result["{$measure}_{$percentile}_ms"] = $requests > 0 && is_numeric($value) ? (int) round((float) $value) : null;
                }
            }

            return $result;
        }, $rows);
    }

    /**
     * The hourly rollup holds the whole range. Past two days the whole UTC days in the middle come from the daily rollup,
     * which has the same states and up to 24 times fewer rows, so both ends keep the hourly boundaries.
     *
     * @param  list<string>  $keys
     * @return array{0: string, 1: array<string, string>}
     */
    private function responseTimeRollup(string $scope, array $range, array $keys): array
    {
        $within = 'interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64}';
        if ($range['from']->diffInSeconds($range['to']) <= 2 * 86400) {
            return ["cdnf.edge_traffic_hourly WHERE {$scope} AND {$within}", []];
        }
        $from = $range['from']->utc();
        $firstDay = $from->equalTo($from->startOfDay()) ? $from : $from->startOfDay()->addDay();
        $columns = implode(', ', [...$keys, 'protocol', 'requests', 'origin_latency_samples', 'edge_latency_q', 'origin_latency_q']);
        $days = 'interval_start >= {first_day:DateTime} AND interval_start < {last_day:DateTime}';

        return [
            "(SELECT {$columns} FROM cdnf.edge_traffic_hourly WHERE {$scope} AND {$within} AND NOT ({$days}) "
                ."UNION ALL SELECT {$columns} FROM cdnf.edge_traffic_daily WHERE {$scope} AND {$days})",
            ['first_day' => $firstDay->format('Y-m-d H:i:s'), 'last_day' => $range['to']->utc()->startOfDay()->format('Y-m-d H:i:s')],
        ];
    }

    public function topUrls(Domain|array $domain, array $range): array
    {
        $events = 'cdnf.edge_events WHERE '.$this->edgeScope($domain).' AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64}'.$this->dimensionSql('raw');

        return $this->query('SELECT path, count() AS requests, sum(bytes_out) AS bytes_out FROM '.$this->amongBusiest($events, 'path', ['topK(100, 10)(path)']).' GROUP BY path ORDER BY requests DESC, path LIMIT 100', [...$this->parameters($range, $domain), ...$this->dimensionParameters('raw')], $this->twoReads());
    }

    /**
     * Grouping every distinct path of a busy day exceeds the query memory limit. Bounded sketches pick the busiest values
     * first and only their rows are grouped, so the counts of what is listed stay exact.
     *
     * @param  list<string>  $sketches
     */
    private function amongBusiest(string $events, string $key, array $sketches): string
    {
        $busiest = count($sketches) === 1 ? $sketches[0] : 'arrayConcat('.implode(', ', $sketches).')';

        return "{$events} AND {$key} IN (SELECT arrayJoin({$busiest}) FROM {$events})";
    }

    /** The sketch pass reads the window a second time, which must not halve the events a window may hold. */
    private function twoReads(): array
    {
        return ['max_rows_to_read' => 2 * (int) config('services.clickhouse.max_rows_to_read')];
    }

    public function logs(Domain|array|null $domain, array $range, string $stream, ?string $cursor, ?string $statusFamily = null, ?LogFilters $filters = null): array
    {
        $decoded = $this->decodeCursor($cursor);
        $filters ??= LogFilters::none();
        $parameters = [...$this->parameters($range, $domain), ...$filters->parameters(), 'cursor_time' => $decoded['occurred_at'] ?? '9999-12-31 23:59:59.999', 'cursor_id' => $decoded['event_id'] ?? 'ffffffff-ffff-ffff-ffff-ffffffffffff'];
        $scope = $this->edgeScope($domain);
        $cursorSql = '(occurred_at, event_id) < ({cursor_time:DateTime64}, {cursor_id:UUID})';
        if ($stream === 'dns') {
            $scope = $this->dnsScopeFor($domain, 'occurred_at', false);
            $rows = $this->query("SELECT occurred_at, event_id, domain_id, zone, qname, qtype, rcode, client_ip, dns_cluster, country, continent, outcome FROM cdnf.dns_events WHERE {$scope} AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64} AND {$cursorSql} AND {$filters->sql()} ORDER BY occurred_at DESC, event_id DESC LIMIT 101", $parameters);
        } else {
            $filter = match ($stream) {
                'errors' => "status >= 500 OR origin_error != '' OR tls_error != ''",
                'security' => "security_action = 'block' OR waf_action IN ('detect', 'block', 'excluded') OR upload_verdict IN ('detected', 'blocked', 'unsupported', 'timed_out', 'failed')",
                'edges' => "event_type IN ('deployment', 'health')",
                'requests' => "event_type = 'request'",
                default => throw ValidationException::withMessages(['stream' => 'The log stream is invalid.']),
            };
            $statusFilter = match ($statusFamily) {
                null => null,
                '4xx' => 'status >= 400 AND status < 500',
                '5xx' => 'status >= 500 AND status < 600',
                default => throw ValidationException::withMessages(['status_family' => 'The HTTP status family is invalid.']),
            };
            if ($statusFilter !== null) {
                $filter = $stream === 'errors' && $statusFamily === '4xx'
                    ? $statusFilter
                    : "({$filter}) AND {$statusFilter}";
            }
            $rows = $this->query("SELECT occurred_at, event_id, domain_id, hostname, method, path, status, bytes_in, bytes_out, cache_status, origin_latency_ms, origin_error, tls_error, security_action, security_reason, edge_id, client_ip, country, continent, event_type, compression_encoding, compression_ratio, compression_profile, compression_fallback, waf_profile, waf_rule_id, waf_score, waf_action, waf_processing_us, waf_body_limit, waf_exclusion_id, waf_engine, upload_verdict, upload_reason, upload_engine FROM cdnf.edge_events WHERE {$scope} AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64} AND {$cursorSql} AND ({$filter}) AND {$filters->sql()} ORDER BY occurred_at DESC, event_id DESC LIMIT 101", $parameters);
        }
        $hasMore = count($rows) > 100;
        $rows = array_slice($rows, 0, 100);
        foreach ($rows as &$row) {
            if (isset($row['client_ip'])) {
                $row['client_ip'] = $this->maskAddress((string) $row['client_ip']);
            }
        }
        $last = end($rows);

        return ['items' => $rows, 'next_cursor' => $hasMore && is_array($last) ? $this->encodeCursor($last) : null];
    }

    /** Mitigated requests one page returns; the list pages through the whole window with a cursor. */
    public const MITIGATIONS_PAGE = 100;

    /**
     * Mitigated requests of one domain, newest first: blocked, challenged, or logged by a rule. Only stored request events can be
     * listed, so the list is bounded by the event retention and by the range (24 hours at most). It pages with a cursor over
     * (occurred_at, event_id), so a page costs the same wherever it sits in the window. Every row carries its decision trace.
     *
     * @param  array{action?: ?string, rule?: ?string, reason?: ?string, score_max?: ?int, path?: ?string, country?: ?string, asn?: ?int, user_agent?: ?string, request_id?: ?string, client_key?: ?string}  $filters
     * @return array{items: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function mitigations(Domain $domain, array $range, array $filters, ?string $cursor = null, int $limit = self::MITIGATIONS_PAGE): array
    {
        $limit = max(1, min(self::MITIGATIONS_PAGE, $limit));
        $decoded = $this->decodeCursor($cursor);
        $parameters = [...$this->parameters($range, $domain), 'limit' => $limit + 1,
            'cursor_time' => $decoded['occurred_at'] ?? '9999-12-31 23:59:59.999', 'cursor_id' => $decoded['event_id'] ?? 'ffffffff-ffff-ffff-ffff-ffffffffffff'];
        $where = ["event_type = 'request'", "(security_action = 'block' OR security_rule != '')", '(occurred_at, event_id) < ({cursor_time:DateTime64}, {cursor_id:UUID})'];
        $equals = ['rule' => ['security_rule', 'String'], 'reason' => ['security_reason', 'String'], 'country' => ['country', 'String'], 'request_id' => ['request_id', 'String'], 'client_key' => ['client_key', 'String']];
        foreach ($equals as $name => [$column, $type]) {
            if (filled($filters[$name] ?? null)) {
                $where[] = "{$column} = {{$name}:{$type}}";
                $parameters[$name] = (string) $filters[$name];
            }
        }
        foreach (['path' => 'path', 'user_agent' => 'user_agent'] as $name => $column) {
            if (filled($filters[$name] ?? null)) {
                $where[] = "positionCaseInsensitiveUTF8({$column}, {{$name}:String}) > 0";
                $parameters[$name] = (string) $filters[$name];
            }
        }
        if (filled($filters['asn'] ?? null)) {
            $where[] = 'asn = {asn:UInt32}';
            $parameters['asn'] = (int) $filters['asn'];
        }
        if (filled($filters['score_max'] ?? null)) {
            $where[] = 'attack_score BETWEEN 1 AND {score_max:UInt8}';
            $parameters['score_max'] = (int) $filters['score_max'];
        }
        $where[] = match ($filters['action'] ?? null) {
            'blocked' => "security_action = 'block'",
            'logged' => "security_action != 'block'",
            default => '1',
        };
        $rows = $this->query('SELECT occurred_at, event_id, hostname, method, path, status, security_action, security_reason, security_rule, shadow_rule, request_rule, waf_rule_ids, waf_score, client_key, snapshot_sequence, attack_score, attack_score_sqli, attack_score_xss, attack_score_rce, country, asn, user_agent, request_id, client_ip FROM cdnf.edge_events WHERE '.$this->edgeScope($domain).' AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64} AND '.implode(' AND ', $where).' ORDER BY occurred_at DESC, event_id DESC LIMIT {limit:UInt32}', $parameters);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        foreach ($rows as &$row) {
            $row['client_ip'] = $this->maskAddress((string) ($row['client_ip'] ?? ''));
            $row['trace'] = DecisionTrace::of($row);
        }
        unset($row);
        $last = end($rows);

        return ['items' => $rows, 'next_cursor' => $hasMore && is_array($last) ? $this->encodeCursor($last) : null];
    }

    /** Most episodes one answer lists, and the most minutes one window can hold (24 hours). */
    public const EPISODES_LISTED = 20;

    /**
     * Blocked requests of a domain by minute, oldest first, for grouping into attack episodes. One row per minute that had any.
     *
     * @return list<array{minute: string, blocked: int}>
     */
    public function blockedMinutes(Domain $domain, array $range): array
    {
        $rows = $this->query("SELECT toString(toStartOfMinute(occurred_at)) AS minute, count() AS blocked FROM cdnf.edge_events WHERE {$this->edgeScope($domain)} AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64} AND event_type = 'request' AND security_action = 'block' GROUP BY minute ORDER BY minute LIMIT 1441", $this->parameters($range, $domain));

        return array_map(fn (array $row): array => ['minute' => (string) $row['minute'], 'blocked' => (int) $row['blocked']], $rows);
    }

    /**
     * The most frequent client keys, paths, or rules among the blocked requests of a window, five at most.
     *
     * @param  'client_key'|'path'|'security_rule'  $dimension
     * @return list<array{value: string, blocked: int}>
     */
    public function topBlocked(Domain $domain, array $range, string $dimension, int $limit = 5): array
    {
        return $this->blockedBreakdown($domain, $range, $dimension, $limit)['rows'];
    }

    /**
     * The same top values as topBlocked, plus how many blocked requests carry no value in that column. A request refused by a
     * rate limit or a challenge never sets a rule, so those requests would otherwise vanish from the breakdown. One query: the
     * empty group sorts first, then the most frequent values, and the extra row of the limit makes room for it.
     *
     * @param  'client_key'|'path'|'security_rule'  $dimension
     * @return array{rows: list<array{value: string, blocked: int}>, unattributed: int}
     */
    public function blockedBreakdown(Domain $domain, array $range, string $dimension, int $limit = 5): array
    {
        abort_unless(in_array($dimension, ['client_key', 'path', 'security_rule'], true), 422);
        $limit = max(1, min(20, $limit));
        $source = "cdnf.edge_events WHERE {$this->edgeScope($domain)} AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64} AND event_type = 'request' AND security_action = 'block'";
        $paths = $dimension === 'path';
        if ($paths) {
            $source = $this->amongBusiest($source, 'path', ['topK(100, 10)(path)']);
        }
        $rows = $this->query("SELECT {$dimension} AS value, count() AS blocked FROM {$source} GROUP BY value ORDER BY value = '' DESC, blocked DESC, value LIMIT {limit:UInt8}", [...$this->parameters($range, $domain), 'limit' => $limit + 1], $paths ? $this->twoReads() : []);
        $unattributed = 0;
        $named = [];
        foreach ($rows as $row) {
            if ((string) $row['value'] === '') {
                $unattributed = (int) $row['blocked'];

                continue;
            }
            $named[] = ['value' => (string) $row['value'], 'blocked' => (int) $row['blocked']];
        }

        return ['rows' => array_slice($named, 0, $limit), 'unattributed' => $unattributed];
    }

    /** Most false-positive candidates one answer lists. */
    public const CANDIDATES_LISTED = 20;

    /**
     * Client keys that were blocked and then solved a challenge. A person who is blocked by a rule and then proves to be a browser is
     * a candidate for a rule that is too broad. The challenge prompt itself is not a block here, because being asked is how the
     * challenge works. A key is one client on one edge, so the same person can appear once for each edge. Each candidate names the
     * rule (or reason) that blocked it most. Read from stored events of one bounded window, never from the request path.
     *
     * @return list<array{client_key: string, blocked: int, solved: int, first_blocked: string, last_solved: string, top_rule: string}>
     */
    public function falsePositiveCandidates(Domain $domain, array $range): array
    {
        $blocked = "(security_action = 'block' AND security_reason NOT IN ('challenge_required', 'challenge_invalid', 'challenge_token_limited'))";
        $solved = "(security_reason = 'challenge_solved')";
        $rows = $this->query("SELECT client_key, countIf({$blocked}) AS blocked_requests, countIf({$solved}) AS solved_challenges, toString(minIf(occurred_at, {$blocked})) AS first_blocked, toString(maxIf(occurred_at, {$solved})) AS last_solved, arrayElement(topKIf(1)(if(security_rule != '', security_rule, security_reason), {$blocked}), 1) AS top_rule FROM cdnf.edge_events WHERE {$this->edgeScope($domain)} AND occurred_at >= {from:DateTime64} AND occurred_at < {to:DateTime64} AND event_type = 'request' AND client_key != '' GROUP BY client_key HAVING blocked_requests > 0 AND solved_challenges > 0 AND maxIf(occurred_at, {$solved}) > minIf(occurred_at, {$blocked}) ORDER BY blocked_requests DESC, client_key LIMIT {limit:UInt8}", [...$this->parameters($range, $domain), 'limit' => self::CANDIDATES_LISTED]);

        return array_map(fn (array $row): array => [
            'client_key' => (string) $row['client_key'], 'blocked' => (int) $row['blocked_requests'], 'solved' => (int) $row['solved_challenges'],
            'first_blocked' => (string) $row['first_blocked'], 'last_solved' => (string) $row['last_solved'], 'top_rule' => (string) $row['top_rule'],
        ], $rows);
    }

    /** @param array<int, string> $domains */
    public function usageInterval(CarbonImmutable $from, CarbonImmutable $to, array $domains): array
    {
        if ($domains === []) {
            return [];
        }
        // The most specific domain must win when zones are nested.
        uasort($domains, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $ids = array_keys($domains);
        $names = array_values($domains);
        $parameters = [
            'from' => $from->format('Y-m-d H:i:s.u'), 'to' => $to->format('Y-m-d H:i:s.u'),
            'domain_ids' => '['.implode(',', $ids).']',
            'domain_names' => '['.implode(',', array_map(fn (string $name): string => "'".str_replace("'", "\\'", $name)."'", $names)).']',
        ];

        // Usage counts allowed client requests, as the cell counters do. edge_usage_hourly holds exactly those from the hour
        // edge_usage_hourly_start names; an interval that starts earlier is read from edge_hourly, which also counts blocked requests.
        $since = '(SELECT min(starts_at) FROM cdnf.edge_usage_hourly_start)';

        return $this->query("SELECT domain_id, sum(requests) AS requests, sum(bytes_in) AS bytes_in, sum(bytes_out) AS bytes_out, sum(cache_hits) AS cache_hits, 0 AS dns_queries FROM cdnf.edge_usage_hourly WHERE domain_id IN {domain_ids:Array(UInt64)} AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} AND toDateTime({from:DateTime64}, 'UTC') >= {$since} GROUP BY domain_id UNION ALL SELECT domain_id, sum(requests) AS requests, sum(bytes_in) AS bytes_in, sum(bytes_out) AS bytes_out, sumIf(requests, cache_status = 'HIT') AS cache_hits, 0 AS dns_queries FROM cdnf.edge_hourly WHERE domain_id IN {domain_ids:Array(UInt64)} AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} AND toDateTime({from:DateTime64}, 'UTC') < {$since} GROUP BY domain_id UNION ALL WITH {domain_names:Array(String)} AS names, {domain_ids:Array(UInt64)} AS ids SELECT arrayElement(ids, arrayFirstIndex(name -> zone = name OR endsWith(zone, concat('.', name)), names)) AS mapped_domain_id, 0, 0, 0, 0, sum(queries) FROM cdnf.dns_hourly WHERE arrayFirstIndex(name -> zone = name OR endsWith(zone, concat('.', name)), names) > 0 AND interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} GROUP BY mapped_domain_id", $parameters);
    }

    /**
     * Bandwidth (bytes sent, headers included), requests, and 95th-percentile bandwidth per domain, from the
     * 5-minute usage rollup. The Usage and billing dashboard runs the same query, so a report and the dashboard
     * agree for the same range.
     *
     * @return list<array{domain_id: int|string, bytes: int|string, p95_bps: float|string, request_count: int|string}>
     */
    public function usageByDomain(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->query('SELECT domain_id, sum(sent) AS bytes, quantile(0.95)(bps) AS p95_bps, sum(reqs) AS request_count FROM '
            .'(SELECT domain_id, interval_start, sum(bytes_sent) AS sent, sum(requests) AS reqs, 8 * sum(bytes_sent) / 300 AS bps FROM cdnf.edge_usage_5m '
            .'WHERE interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} GROUP BY domain_id, interval_start) GROUP BY domain_id ORDER BY bytes DESC LIMIT 10000',
            ['from' => $from->format('Y-m-d H:i:s.u'), 'to' => $to->format('Y-m-d H:i:s.u')]);
    }

    /** @return list<array{region: string, bytes: int|string, request_count: int|string}> */
    public function usageByRegion(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->query('SELECT region, sum(bytes_sent) AS bytes, sum(requests) AS request_count FROM cdnf.edge_usage_5m '
            .'WHERE interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} GROUP BY region ORDER BY bytes DESC LIMIT 1000',
            ['from' => $from->format('Y-m-d H:i:s.u'), 'to' => $to->format('Y-m-d H:i:s.u')]);
    }

    /** @return list<array{hostname: string, errors: int|string}> */
    public function topErrorHostnames(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->query("SELECT hostname, sumIf(requests, status >= 500) AS errors FROM cdnf.edge_traffic_hourly WHERE interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} AND hostname != '' GROUP BY hostname HAVING errors > 0 ORDER BY errors DESC LIMIT 10",
            ['from' => $from->format('Y-m-d H:i:s.u'), 'to' => $to->format('Y-m-d H:i:s.u')]);
    }

    /**
     * Every query runs with prefer_column_name_to_alias, so HAVING and ORDER BY name the sums: the aliases share the column names.
     *
     * @return list<array{domain_id: int|string, requests: int|string, origin_errors: int|string}>
     */
    public function originErrorsByDomain(CarbonImmutable $from, CarbonImmutable $to, int $minimumRequests): array
    {
        return $this->query('SELECT domain_id, sum(requests) AS requests, sum(origin_errors) AS origin_errors FROM cdnf.edge_traffic_1m WHERE interval_start >= {from:DateTime} AND interval_start < {to:DateTime} AND domain_id != 0 GROUP BY domain_id HAVING sum(requests) >= {minimum:UInt64} AND sum(origin_errors) > 0 ORDER BY sum(origin_errors) DESC LIMIT 1000',
            ['from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s'), 'minimum' => $minimumRequests]);
    }

    /**
     * Per domain, the last window of the one-minute rollup beside the stretch before it: requests, 5xx responses and the P95 of
     * response time, counting only requests that have a timing. Domains below the minimum in the window are left out.
     *
     * @return list<array<string, int|string|float|null>>
     */
    public function trafficJumpsByDomain(CarbonImmutable $from, CarbonImmutable $split, CarbonImmutable $to, int $minimumRequests): array
    {
        $rows = $this->query('SELECT domain_id, sumIf(requests, interval_start >= {split:DateTime}) AS window_requests, sumIf(requests, interval_start >= {split:DateTime} AND status >= 500 AND status < 600) AS window_errors_5xx, '
            .'sumIf(requests, interval_start < {split:DateTime}) AS base_requests, sumIf(requests, interval_start < {split:DateTime} AND status >= 500 AND status < 600) AS base_errors_5xx, '
            ."sumIf(requests, interval_start >= {split:DateTime} AND protocol != '') AS window_timed_requests, sumIf(requests, interval_start < {split:DateTime} AND protocol != '') AS base_timed_requests, "
            ."quantilesTDigestMergeIf(0.5, 0.95, 0.99)(edge_latency_q, interval_start >= {split:DateTime} AND protocol != '') AS window_quantiles, "
            ."quantilesTDigestMergeIf(0.5, 0.95, 0.99)(edge_latency_q, interval_start < {split:DateTime} AND protocol != '') AS base_quantiles "
            .'FROM cdnf.edge_traffic_1m WHERE interval_start >= {from:DateTime} AND interval_start < {to:DateTime} AND domain_id != 0 GROUP BY domain_id HAVING window_requests >= {minimum:UInt64} ORDER BY window_requests DESC LIMIT 1000',
            ['from' => $from->format('Y-m-d H:i:s'), 'split' => $split->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s'), 'minimum' => $minimumRequests]);

        return array_map(function (array $row): array {
            foreach (['window' => 'p95_ms', 'base' => 'base_p95_ms'] as $prefix => $key) {
                $value = $row["{$prefix}_quantiles"][1] ?? null;
                $row[$key] = is_numeric($value) && ! is_nan((float) $value) ? (int) round((float) $value) : null;
            }
            unset($row['window_quantiles'], $row['base_quantiles']);

            return $row;
        }, $rows);
    }

    /**
     * The next rows of one domain's dataset after a cursor, oldest first. The caller supplies only allowlisted fields, an
     * allowlisted domain column and an integer domain id. Only rows ingested by `$mark` are read: a row ingested later is left
     * for the late pass of a later run (lateRows), so each row is read by exactly one pass.
     *
     * @param  list<string>  $fields
     * @return list<array<string, mixed>>
     */
    public function rowsAfter(string $table, string $condition, array $fields, string $domainColumn, int $domainId, string $afterAt, string $afterId, CarbonImmutable $mark, int $limit): array
    {
        $columns = implode(', ', $fields);

        return $this->query("SELECT toString(occurred_at) AS occurred_at, toString(event_id) AS event_id, {$columns} FROM {$table} WHERE {$domainColumn} = {domain:UInt64} AND {$condition} "
            .'AND (occurred_at, event_id) > ({afterAt:DateTime64(3)}, {afterId:UUID}) AND occurred_at <= {mark:DateTime64(3)} AND ingested_at <= {mark:DateTime64(3)} '
            .'ORDER BY occurred_at, event_id LIMIT {limit:UInt32}',
            ['domain' => $domainId, 'afterAt' => $afterAt, 'afterId' => $afterId, 'mark' => $mark->format('Y-m-d H:i:s.v'), 'limit' => $limit]);
    }

    /**
     * Rows that reached ClickHouse after the cursor had passed them: at or behind the cursor, no older than `$from`, and
     * ingested after the previous run's mark and by this run's. Paged after (`$afterAt`, `$afterId`).
     *
     * @param  list<string>  $fields
     * @param  array{cursor_at: string, cursor_id: string, from: CarbonImmutable, previous_mark: CarbonImmutable, mark: CarbonImmutable}  $window
     * @return list<array<string, mixed>>
     */
    public function lateRows(string $table, string $condition, array $fields, string $domainColumn, int $domainId, array $window, string $afterAt, string $afterId, int $limit): array
    {
        $columns = implode(', ', $fields);

        return $this->query("SELECT toString(occurred_at) AS occurred_at, toString(event_id) AS event_id, {$columns} FROM {$table} WHERE {$domainColumn} = {domain:UInt64} AND {$condition} "
            .'AND '.self::LATE_WINDOW.' AND occurred_at >= {from:DateTime64(3)} AND (occurred_at, event_id) > ({afterAt:DateTime64(3)}, {afterId:UUID}) '
            .'ORDER BY occurred_at, event_id LIMIT {limit:UInt32}',
            [...$this->lateParameters($domainId, $window), 'afterAt' => $afterAt, 'afterId' => $afterId, 'limit' => $limit]);
    }

    /**
     * How many late rows of this window a run cannot send: those older than the lookback, and those after (`$afterAt`,
     * `$afterId`) when the run stopped at its batch limit.
     *
     * @param  array{cursor_at: string, cursor_id: string, from: CarbonImmutable, previous_mark: CarbonImmutable, mark: CarbonImmutable}  $window
     */
    public function countMissedLateRows(string $table, string $condition, string $domainColumn, int $domainId, array $window, ?string $afterAt, ?string $afterId): int
    {
        $unsent = $afterAt === null ? '0' : '(occurred_at >= {from:DateTime64(3)} AND (occurred_at, event_id) > ({afterAt:DateTime64(3)}, {afterId:UUID}))';
        $rows = $this->query("SELECT count() AS missed FROM {$table} WHERE {$domainColumn} = {domain:UInt64} AND {$condition} AND ".self::LATE_WINDOW
            ." AND (occurred_at < {from:DateTime64(3)} OR {$unsent})",
            [...$this->lateParameters($domainId, $window), ...($afterAt === null ? [] : ['afterAt' => $afterAt, 'afterId' => $afterId])]);

        return (int) ($rows[0]['missed'] ?? 0);
    }

    /** @param  array{cursor_at: string, cursor_id: string, from: CarbonImmutable, previous_mark: CarbonImmutable, mark: CarbonImmutable}  $window */
    private function lateParameters(int $domainId, array $window): array
    {
        return ['domain' => $domainId, 'cursorAt' => $window['cursor_at'], 'cursorId' => $window['cursor_id'], 'from' => $window['from']->format('Y-m-d H:i:s.v'),
            'previousMark' => $window['previous_mark']->format('Y-m-d H:i:s.v'), 'mark' => $window['mark']->format('Y-m-d H:i:s.v')];
    }

    /**
     * The scripts and connections browsers reported for these domains since a time, one row per page and resource.
     *
     * @param  list<int>  $domainIds
     * @return list<array{domain_id: int|string, kind: string, page: string, resource: string, first_seen: string, last_seen: string}>
     */
    public function clientReports(array $domainIds, CarbonImmutable $from): array
    {
        $ids = implode(',', array_map('intval', $domainIds));
        if ($ids === '') {
            return [];
        }

        return $this->query("SELECT domain_id, splitByChar('|', client_report)[1] AS kind, splitByChar('|', client_report)[2] AS page, splitByChar('|', client_report)[3] AS resource, toString(min(occurred_at)) AS first_seen, toString(max(occurred_at)) AS last_seen FROM cdnf.edge_events WHERE domain_id IN ({$ids}) AND client_report != '' AND occurred_at >= {from:DateTime64} GROUP BY domain_id, kind, page, resource HAVING kind != '' AND page != '' AND resource != '' ORDER BY domain_id, first_seen LIMIT 5000",
            ['from' => $from->format('Y-m-d H:i:s.u')]);
    }

    /** @return list<array{hostname: string, blocked: int|string}> */
    public function topAttackedHostnames(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->query("SELECT hostname, sum(security_blocks) AS blocked FROM cdnf.edge_traffic_hourly WHERE interval_start >= {from:DateTime64} AND interval_start < {to:DateTime64} AND hostname != '' GROUP BY hostname HAVING blocked > 0 ORDER BY blocked DESC LIMIT 10",
            ['from' => $from->format('Y-m-d H:i:s.u'), 'to' => $to->format('Y-m-d H:i:s.u')]);
    }

    /**
     * Hourly match counts per rule reference and mode (enforce or shadow) since the given time, from the rollup.
     *
     * @return array<string, array{enforce: int, shadow: int}>
     */
    public function ruleMatches(int $domainId, CarbonImmutable $from): array
    {
        $rows = $this->query('SELECT rule_ref, mode, sum(requests) AS requests FROM cdnf.rule_matches_hourly WHERE domain_id = {domain:UInt64} AND interval_start >= {from:DateTime} GROUP BY rule_ref, mode LIMIT 2000',
            ['domain' => $domainId, 'from' => $from->utc()->startOfHour()->format('Y-m-d H:i:s')]);
        $counts = [];
        foreach ($rows as $row) {
            if (! isset($row['rule_ref'], $row['mode']) || ! in_array($row['mode'], ['enforce', 'shadow'], true)) {
                continue;
            }
            $counts[$row['rule_ref']] ??= ['enforce' => 0, 'shadow' => 0];
            $counts[$row['rule_ref']][$row['mode']] = (int) $row['requests'];
        }

        return $counts;
    }

    /** Counts the stored request events of a domain that satisfy a SQL condition, with the number of events examined. */
    public function countEvents(int $domainId, CarbonImmutable $from, string $condition, array $parameters): array
    {
        $rows = $this->query("SELECT count() AS examined, countIf({$condition}) AS matched FROM cdnf.edge_events WHERE domain_id = {domain:UInt64} AND event_type = 'request' AND occurred_at >= {from:DateTime64}",
            [...$parameters, 'domain' => $domainId, 'from' => $from->utc()->format('Y-m-d H:i:s.u')]);

        return ['examined' => (int) ($rows[0]['examined'] ?? 0), 'matched' => (int) ($rows[0]['matched'] ?? 0)];
    }

    public function metadata(array $range): array
    {
        $delay = app(PlatformSettings::class)->integer('telemetry', 'finalization_delay_minutes');
        $finalizedUntil = CarbonImmutable::now('UTC')->subMinutes($delay);

        return [
            'from' => ($range['requested_from'] ?? $range['from'])->toIso8601String(), 'to' => ($range['requested_to'] ?? $range['to'])->toIso8601String(), 'timezone' => 'UTC',
            // Rollups are read in whole hours (coveringHours); raw logs use the exact times.
            'effective_from' => $range['from']->toIso8601String(), 'effective_to' => $range['to']->toIso8601String(),
            'resolution' => ($range['raw'] ?? false) ? 'exact' : 'hour',
            'units' => ['bandwidth' => 'bytes', 'latency' => 'milliseconds'],
            'finalized_until' => $finalizedUntil->toIso8601String(), 'finalization_delay_minutes' => $delay,
            'partial' => $range['to']->isAfter($finalizedUntil), 'sampling' => 'none',
        ];
    }

    private function query(string $sql, array $parameters, array $settings = []): array
    {
        $configuration = config('services.clickhouse');
        $failureKey = 'analytics:unavailable:'.hash('sha256', json_encode([$configuration['url'], $configuration['database'], $configuration['username']], JSON_THROW_ON_ERROR));
        $unavailable = false;
        try {
            $unavailable = Cache::get($failureKey) === true;
        } catch (Throwable) {
            // Failure memory is optional; a cache outage must not hide a recovered telemetry store.
        }
        if ($unavailable) {
            throw new AnalyticsUnavailableException;
        }
        $timeout = $this->widgetDeadline === null
            ? $configuration['timeout']
            : min($configuration['timeout'], ($this->widgetDeadline - hrtime(true)) / 1_000_000_000);
        if ($timeout < 0.001) {
            throw new AnalyticsUnavailableException;
        }
        $executionLimit = min($configuration['max_execution_time'], (int) ceil($timeout));
        $query = ['database' => $configuration['database'], 'default_format' => 'JSONEachRow', 'max_execution_time' => $executionLimit, 'max_memory_usage' => $configuration['max_memory_usage'], 'max_rows_to_read' => $configuration['max_rows_to_read'], 'max_result_rows' => $configuration['max_result_rows'], 'prefer_column_name_to_alias' => 1, ...$settings];
        foreach ($parameters as $key => $value) {
            $query["param_{$key}"] = $value;
        }
        try {
            $response = Http::withBasicAuth($configuration['username'], $configuration['password'])
                ->connectTimeout(min($configuration['connect_timeout'], $timeout))->timeout($timeout)
                ->withQueryParameters($query)->withBody($sql.' FORMAT JSONEachRow', 'text/plain')
                ->post(rtrim($configuration['url'], '/'));
        } catch (Throwable $exception) {
            if ($exception instanceof ConnectionException && ! $this->widgetQueryTimedOut($exception)) {
                $this->rememberOutage($failureKey);
            }
            throw new AnalyticsUnavailableException(previous: $exception);
        }
        if (! $response->successful()) {
            if (in_array($response->status(), [502, 503, 504], true)) {
                $this->rememberOutage($failureKey);
            } else {
                // A refused query is a defect in the query, not an outage: record the ClickHouse error code so it is found.
                // The message is left out because it repeats the query with its parameter values.
                preg_match('/Code: (\d+)\..*\(([A-Z][A-Z_]+)\) \(version /s', $response->body(), $error);
                Log::warning('ClickHouse refused an analytics query', ['event' => 'analytics_query_refused', 'error_code' => 'clickhouse_'.($error[1] ?? $response->status()).'_'.strtolower($error[2] ?? 'unknown')]);
            }

            throw new AnalyticsUnavailableException;
        }
        $body = trim($response->body());
        try {
            $rows = $body === '' ? [] : collect(explode("\n", $body))->map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR))->all();
        } catch (Throwable $exception) {
            throw new AnalyticsUnavailableException(previous: $exception);
        }
        // ClickHouse can report a failure as the last line of an answer that already started as successful.
        if ($rows !== [] && isset($rows[count($rows) - 1]['exception'])) {
            throw new AnalyticsUnavailableException;
        }

        return $rows;
    }

    private function widgetQueryTimedOut(ConnectionException $exception): bool
    {
        $transfer = $exception->getPrevious();

        return $this->widgetDeadline !== null && ($transfer instanceof NetworkTimeoutException || $transfer instanceof ResponseTimeoutException);
    }

    private function rememberOutage(string $failureKey): void
    {
        try {
            Cache::put($failureKey, true, now()->addSeconds(self::FAILURE_MEMORY_SECONDS));
        } catch (Throwable) {
            // Preserve the query failure when the optional cache is unavailable too.
        }
    }

    /**
     * Edge events carry the domain id. A domain set (a user's domains) is bounded by MAX_SCOPE_DOMAINS.
     *
     * @param  Domain|array<int, Domain>|null  $domain
     */
    private function edgeScope(Domain|array|null $domain): string
    {
        return match (true) {
            $domain === null => '1',
            $domain instanceof Domain => 'domain_id = {domain_id:UInt64}',
            $this->domainSet($domain) === [] => '0',
            default => 'domain_id IN {domain_ids:Array(UInt64)}',
        };
    }

    /**
     * DNS scope for one domain or a domain set, by domain id: one clause whatever the number of domains.
     *
     * The hourly rollup carries the domain the served-zone dictionary gave each query when it was stored, which is the longest
     * served zone, so a nested registered domain keeps its own queries. Rows stored before that dictionary existed have no id;
     * they are matched to today's owner of their served zone, and only from the time that owner's domain row was created. A
     * domain set sends ids and dates only, never names, so even the largest set stays far below the ClickHouse URL limit. Raw DNS events carry the
     * same served domain in served_domain_id; rows stored before that column existed take today's owner, so they too are
     * limited to the time since the owner's domain row was created.
     *
     * @param  Domain|array<int, Domain>|null  $domain
     */
    private function dnsScopeFor(Domain|array|null $domain, string $timeColumn, bool $hourly): string
    {
        if ($domain === null) {
            return '1';
        }
        $single = $domain instanceof Domain;
        if (! $single && $this->domainSet($domain) === []) {
            return '0';
        }
        if ($hourly) {
            return $single
                ? '(domain_id = {domain_id:UInt64} OR (domain_id = 0 AND zone = {domain_name:String} AND interval_start >= toStartOfHour({owned_since:DateTime64})))'
                : '(domain_id IN {domain_ids:Array(UInt64)} OR (domain_id = 0 AND indexOf({domain_ids:Array(UInt64)}, '.self::LEGACY_ZONE_OWNER.') > 0 '
                    .'AND interval_start >= toStartOfHour(toDateTime(arrayElement({owned_since_list:Array(UInt64)}, indexOf({domain_ids:Array(UInt64)}, '.self::LEGACY_ZONE_OWNER.'))))))';
        }

        return $single
            ? "(served_domain_id = {domain_id:UInt64} AND {$timeColumn} >= {owned_since:DateTime64})"
            : "(served_domain_id IN {domain_ids:Array(UInt64)} AND {$timeColumn} >= toDateTime(arrayElement({owned_since_list:Array(UInt64)}, indexOf({domain_ids:Array(UInt64)}, served_domain_id))))";
    }

    /**
     * @param  array<int, Domain>  $domains
     * @return list<Domain>
     */
    private function domainSet(array $domains): array
    {
        $set = array_values(array_filter($domains, fn (mixed $domain): bool => $domain instanceof Domain));
        if (count($set) > self::MAX_SCOPE_DOMAINS) {
            throw ValidationException::withMessages(['domain_id' => 'Select at most '.self::MAX_SCOPE_DOMAINS.' domains.']);
        }

        return $set;
    }

    private function parameters(array $range, Domain|array|null $domain): array
    {
        if (is_array($domain)) {
            return $this->setParameters($range, $this->domainSet($domain));
        }
        $dns = $domain === null ? [] : ['owned_since' => $this->ownedSince($domain)];

        return [...$dns, ...$this->baseParameters($range, $domain)];
    }

    /** @param list<Domain> $domains */
    private function setParameters(array $range, array $domains): array
    {
        $parameters = $this->baseParameters($range, null);
        if ($domains === []) {
            return $parameters;
        }
        $parameters['domain_ids'] = '['.implode(',', array_map(fn (Domain $domain): int => (int) $domain->getKey(), $domains)).']';
        // Unix seconds (domain rows are stored to the second). ClickHouse refuses one URL parameter of about 100 KB; at
        // MAX_SCOPE_DOMAINS each list stays near half of that.
        $parameters['owned_since_list'] = '['.implode(',', array_map(fn (Domain $domain): int => ($domain->created_at ?? now())->getTimestamp(), $domains)).']';

        return $parameters;
    }

    /** When the current owner's domain row was created: DNS rows from before then belong to an earlier owner of the name. */
    private function ownedSince(Domain $domain): string
    {
        return ($domain->created_at ?? now())->clone()->utc()->format('Y-m-d H:i:s.u');
    }

    private function baseParameters(array $range, ?Domain $domain): array
    {
        return array_filter(['from' => $range['from']->format('Y-m-d H:i:s.u'), 'to' => $range['to']->format('Y-m-d H:i:s.u'), 'domain_id' => $domain?->getKey(), 'domain_name' => $domain?->name], fn ($value): bool => $value !== null);
    }

    private function maskAddress(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $bits = app(PlatformSettings::class)->integer('telemetry', 'ipv4_mask_bits');
            $packed = inet_pton($address);
        } elseif (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $bits = app(PlatformSettings::class)->integer('telemetry', 'ipv6_mask_bits');
            $packed = inet_pton($address);
        } else {
            return 'unknown';
        }
        for ($bit = $bits; $bit < strlen($packed) * 8; $bit++) {
            $byte = intdiv($bit, 8);
            $packed[$byte] = chr(ord($packed[$byte]) & ~(1 << (7 - ($bit % 8))));
        }

        return inet_ntop($packed)."/{$bits}";
    }

    private function decodeCursor(?string $cursor): array
    {
        if ($cursor === null || $cursor === '') {
            return [];
        }
        $decoded = json_decode(base64_decode(strtr($cursor, '-_', '+/'), true) ?: '', true);
        if (! is_array($decoded) || ! isset($decoded['occurred_at'], $decoded['event_id'])) {
            throw ValidationException::withMessages(['cursor' => 'The log cursor is invalid.']);
        }

        return $decoded;
    }

    private function encodeCursor(array $row): string
    {
        return rtrim(strtr(base64_encode(json_encode(['occurred_at' => $row['occurred_at'], 'event_id' => $row['event_id']], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
