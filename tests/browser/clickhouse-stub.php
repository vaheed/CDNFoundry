<?php

// A stand-in for ClickHouse for the browser suite only. It answers the mitigated-requests query with fixed, awkward rows
// (long values, IPv6, an unknown rule) and honors the country, score, and request id filters. Every other query is
// refused with a query error so browsers can show partial analytics without poisoning the shared outage cache.

// Documentation captures (CDNF_BROWSER_ANALYTICS_DATA=true) show analytics screens with data: every query gets the rich
// deterministic rows of clickhouse-fixture.php instead of the refusals the suite uses to test partial analytics.
if (getenv('CDNF_BROWSER_ANALYTICS_DATA') === 'true') {
    require __DIR__.'/clickhouse-fixture.php';

    return;
}

$sql = (string) file_get_contents('php://input');
if (getenv('CDNF_BROWSER_ASSISTANT_LIVE') === 'true' && isset($_GET['param_domain_id'])) {
    if (str_contains($sql, 'AS responses_502')) {
        echo json_encode(['requests' => 80, 'responses_502' => 12, 'cache_hits' => 30, 'cache_misses' => 50])."\n";

        return;
    }
    if (str_contains($sql, 'sum(queries) AS dns_queries')) {
        echo json_encode(['dns_queries' => 25])."\n";

        return;
    }
}

// Request logs: outcomes over the window and sixty awkward events (long path, punycode, IPv6, no response, a block). The
// status filter is honored, and a path filter of "outage-drill" answers like a failing store.
if (str_contains($sql, 'AS cache_requests') || str_contains($sql, 'waf_engine, upload_verdict, upload_reason, upload_engine, tls_error, snapshot_sequence')) {
    if (in_array('outage-drill', $_GET, true)) {
        http_response_code(500);
        echo 'Code: 241. DB::Exception';

        return;
    }
    $utc = fn (string $value): int => (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
    $minimum = str_contains($sql, 'status >= {lf0:UInt64}') ? (int) $_GET['param_lf0'] : 0;
    if (str_contains($sql, 'AS cache_requests')) {
        $step = (int) $_GET['param_step'];
        $first = intdiv($utc($_GET['param_from']), $step) * $step;
        foreach (range(0, 29) as $index) {
            if ($index % 11 === 7) {
                continue;
            }
            echo json_encode(['bucket' => $first + $index * $step, 'cache_requests' => $minimum > 0 ? 0 : 40 + ($index * 13) % 55,
                'origin_requests' => 8 + ($index * 7) % 23, 'blocked_requests' => $index > 17 && $index < 22 ? 60 : $index % 5, 'edge_requests' => $index % 3])."\n";
        }

        return;
    }
    $end = $utc($_GET['param_to']);
    $base = ['event_type' => 'request', 'domain_id' => 1, 'hostname' => 'alpha-browser.example', 'method' => 'GET', 'path' => '/', 'status' => 200, 'scheme' => 'https',
        'server_protocol' => 'h2', 'ssl_protocol' => 'TLSv1.3', 'ssl_cipher' => 'TLS_AES_256_GCM_SHA384', 'bytes_in' => 612, 'bytes_out' => 18230, 'bytes_sent' => 18790, 'request_time_ms' => 12,
        'client_ip' => '203.0.113.77', 'ip_version' => '4', 'country' => 'DE', 'continent' => 'EU', 'asn' => 64500, 'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
        'cache_status' => 'HIT', 'origin_latency_ms' => null, 'security_action' => 'allow', 'waf_profile' => 'balanced', 'waf_action' => 'pass', 'waf_rule_id' => 0, 'compression_encoding' => 'br', 'compression_ratio' => 3.4,
        'edge_id' => 'edge-without-a-registration', 'cell' => 'cell-01', 'pop' => 'ams', 'region' => 'europe'];
    $kinds = [
        ['path' => '/downloads/releases/2026/an-exceptionally-long-file-name-that-keeps-going-past-the-column-width.tar.zst', 'cache_status' => 'MISS', 'origin_latency_ms' => 231, 'request_time_ms' => 4120],
        ['method' => 'POST', 'path' => '/checkout', 'status' => 502, 'cache_status' => 'BYPASS', 'origin_error' => '502', 'origin_latency_ms' => 3001, 'client_ip' => '2001:db8:abcd:12::77', 'ip_version' => '6', 'country' => 'US', 'request_time_ms' => 3010],
        ['path' => '/wp-login.php', 'status' => 403, 'cache_status' => '', 'security_action' => 'block', 'security_reason' => 'custom_rule_block', 'security_rule' => 'r1', 'country' => 'FR', 'client_ip' => '198.51.100.9', 'asn' => 0, 'user_agent' => 'sqlmap/1.7.2#stable (https://sqlmap.org)'],
        ['hostname' => 'a-very-long-subdomain-label-for-layout-checks.xn--bcher-kva.alpha-browser.example', 'path' => '/assets/app.css', 'status' => 200, 'country' => 'ZZ'],
        ['path' => '/stream', 'status' => 0, 'cache_status' => '', 'origin_error' => 'timeout', 'server_protocol' => '', 'request_time_ms' => 0],
        ['path' => '/old-page', 'status' => 301, 'cache_status' => '', 'request_rule' => 'redirect:3'],
    ];
    $rows = [];
    foreach (range(0, 59) as $index) {
        $rows[] = [...$base, ...$kinds[$index % 6], 'occurred_at' => gmdate('Y-m-d H:i:s.000', $end - 5 - $index * 20),
            'event_id' => sprintf('00000000-0000-4000-8000-%012d', $index + 1), 'request_id' => sprintf('4fa1c2d9e0b34a7d%04d', $index + 1)];
    }
    // Newest first with rising ids, so the page after a cursor holds the higher ids.
    $after = str_starts_with((string) $_GET['param_cursor_id'], 'ffffffff') ? '' : (string) $_GET['param_cursor_id'];
    $rows = array_values(array_filter($rows, fn (array $row): bool => $row['status'] >= $minimum && $row['event_id'] > $after));
    if (! str_contains($sql, 'edge_id, cell, pop, region')) {
        $rows = array_map(fn (array $row): array => array_diff_key($row, array_flip(['edge_id', 'cell', 'pop', 'region'])), $rows);
    }
    foreach (array_slice($rows, 0, (int) $_GET['param_limit']) as $row) {
        echo json_encode($row, JSON_UNESCAPED_SLASHES)."\n";
    }

    return;
}

// Response time: one overall row, or a few awkward groups (a very long hostname and path, punycode, a group with no origin time).
if (str_contains($sql, 'AS total_quantiles')) {
    $timing = fn (int $total, array $totalQuantiles, int $origin, array $originQuantiles): array => ['total_requests' => (string) $total, 'total_quantiles' => $totalQuantiles, 'origin_requests' => (string) $origin, 'origin_quantiles' => $originQuantiles];
    $groups = match (true) {
        str_contains($sql, 'GROUP BY hostname, path') => [['hostname' => 'alpha-browser.example', 'path' => '/downloads/releases/2026/an-exceptionally-long-file-name-that-keeps-going-past-the-column-width.tar.zst']],
        str_contains($sql, 'GROUP BY hostname') => [['hostname' => 'alpha-browser.example'], ['hostname' => 'a-very-long-subdomain-label-for-layout-checks.xn--bcher-kva.alpha-browser.example']],
        str_contains($sql, 'GROUP BY country') => [['country' => 'DE'], ['country' => 'ZZ']],
        str_contains($sql, 'GROUP BY edge_id') => [['edge_id' => 'edge-without-a-registration']],
        default => [[]],
    };
    // Like the real query, a breakdown ranked by origin time lists no group without one.
    if (str_contains($sql, 'HAVING origin_requests > 0')) {
        $groups = array_slice($groups, 0, 1);
    }
    foreach ($groups as $index => $group) {
        echo json_encode($group + ($index === 0
            ? $timing(1284903, [38, 412, 2210], 98211, [91, 640, 3105])
            : $timing(312, [4, 9, 31], 0, [null, null, null])), JSON_UNESCAPED_SLASHES)."\n";
    }

    return;
}

// Cache and origin diagnosis: awkward rows (a very long hostname and path, punycode, failover attempts, no cache lookup).
$longHost = 'a-very-long-subdomain-label-for-layout-checks.xn--bcher-kva.alpha-browser.example';
$longPath = '/downloads/releases/2026/an-exceptionally-long-file-name-that-keeps-going-past-the-column-width.tar.zst';
$diagnosis = match (true) {
    str_contains($sql, 'AS failures') => [['hostname' => 'alpha-browser.example', 'failures' => '1284', 'origin_error' => '504'], ['hostname' => $longHost, 'failures' => '12', 'origin_error' => '']],
    str_contains($sql, 'GROUP BY origin_error') => [['origin_error' => '504', 'requests' => '1100'], ['origin_error' => '502, 200', 'requests' => '184']],
    str_contains($sql, 'AS average_ms') => [['hostname' => $longHost, 'average_ms' => 3105, 'samples' => '12'], ['hostname' => 'alpha-browser.example', 'average_ms' => 91, 'samples' => '98211']],
    str_contains($sql, 'GROUP BY hostname, path, status') => [['hostname' => 'alpha-browser.example', 'path' => $longPath, 'status' => 504, 'requests' => '640']],
    str_contains($sql, 'GROUP BY hostname, path, cache_status') => [['hostname' => 'alpha-browser.example', 'path' => $longPath, 'cache_status' => 'MISS', 'requests' => '5120'], ['hostname' => $longHost, 'path' => '/', 'cache_status' => 'BYPASS', 'requests' => '88']],
    str_contains($sql, "IN ('MISS', 'BYPASS', 'EXPIRED') AND interval_start") || (str_contains($sql, 'GROUP BY hostname ORDER BY') && str_contains($sql, "IN ('MISS', 'BYPASS', 'EXPIRED')")) => [['hostname' => 'alpha-browser.example', 'requests' => '98211'], ['hostname' => $longHost, 'requests' => '312']],
    str_contains($sql, 'GROUP BY cache_status ORDER BY sum(requests) DESC LIMIT 15') => [['cache_status' => 'HIT', 'requests' => '1186692', 'bytes_out' => '48318382080'], ['cache_status' => 'MISS', 'requests' => '98211', 'bytes_out' => '2147483648'], ['cache_status' => '', 'requests' => '725', 'bytes_out' => '104857']],
    default => null,
};
if ($diagnosis !== null) {
    foreach ($diagnosis as $row) {
        echo json_encode($row, JSON_UNESCAPED_SLASHES)."\n";
    }

    return;
}

if (str_contains($sql, 'AS dns_queries')) {
    echo json_encode(['dns_queries' => 77])."\n";

    return;
}
// Click to filter: the hourly rollup answers only while a hostname filter is set, so every other screen keeps its
// unavailable state. The status filter changes the numbers, so a click is visible in them.
if (($_GET['param_dim_hostname'] ?? '') === 'alpha-browser.example' && str_contains($sql, 'FROM cdnf.edge_hourly')) {
    $status = isset($_GET['param_dim_status']) ? (int) $_GET['param_dim_status'] : null;
    $factor = $status === null ? 1.0 : ($status === 404 ? 0.03 : 0.02);
    if (str_contains($sql, 'GROUP BY bucket')) {
        for ($hour = 24; $hour >= 1; $hour--) {
            echo json_encode(['bucket' => gmdate('Y-m-d H:00:00', time() - $hour * 3600), 'requests' => (int) (round(400 + 120 * sin($hour / 3)) * $factor), 'bytes_in' => 1000, 'bytes_out' => 900000,
                'cache_hits' => (int) (300 * $factor), 'cache_misses' => 40, 'cache_bypass' => 0, 'cache_stale' => 0, 'cache_bytes_out' => 600000,
                'requests_4xx' => (int) (30 * $factor), 'requests_5xx' => (int) (6 * $factor), 'origin_errors' => 1, 'origin_latency_sum_ms' => 0, 'origin_latency_samples' => 0])."\n";
        }

        return;
    }
    if (str_contains($sql, 'GROUP BY status')) {
        foreach ([200 => 4000, 404 => 120, 502 => 80] as $code => $requests) {
            if ($status === null || $status === $code) {
                echo json_encode(['status' => $code, 'requests' => $requests])."\n";
            }
        }

        return;
    }
    if (str_contains($sql, 'AS tls_failures')) {
        echo json_encode(['requests' => (int) (4200 * $factor), 'bytes_in' => 1000000, 'bytes_out' => 900000000, 'cache_hits' => (int) (3000 * $factor), 'origin_errors' => 3, 'tls_failures' => 0, 'security_blocks' => 0])."\n";

        return;
    }
}
if (str_contains($sql, 'FROM cdnf.dns_hourly WHERE 1 AND') && str_contains($sql, 'GROUP BY qtype, rcode')) {
    echo json_encode(['qtype' => 'AAAA', 'rcode' => 'NOERROR', 'queries' => 27])."\n";

    return;
}
if (($_GET['param_domain_id'] ?? '') === '3' && (str_contains($sql, 'solved_challenges') || str_contains($sql, 'GROUP BY minute'))) {
    return;
}
// Per-rule match counts and the impact estimate: fixed numbers for the firewall rules screen.
if (str_contains($sql, 'cdnf.rule_matches_hourly')) {
    echo json_encode(['rule_ref' => 'r1', 'mode' => 'enforce', 'requests' => '1284'])."\n".json_encode(['rule_ref' => 'r4', 'mode' => 'shadow', 'requests' => '37'])."\n";

    return;
}
// The impact estimate is one ungrouped row; the security path and user agent breakdowns also count with countIf but group.
if (str_contains($sql, 'countIf(') && str_contains($sql, 'cdnf.edge_events') && ! str_contains($sql, 'GROUP BY')) {
    echo json_encode(['examined' => '48210', 'matched' => '312'])."\n";

    return;
}
// Security analytics: the same fixed numbers for every domain and range.
$security = [
    'GROUP BY attack_band' => [['attack_band' => 0, 'requests' => 52000, 'mitigated' => 120], ['attack_band' => 1, 'requests' => 640, 'mitigated' => 640], ['attack_band' => 3, 'requests' => 85, 'mitigated' => 85], ['attack_band' => 5, 'requests' => 410000, 'mitigated' => 0]],
    'GROUP BY action' => [['action' => 'allowed', 'requests' => 461000, 'mitigated' => 0], ['action' => 'blocked', 'requests' => 725, 'mitigated' => 725], ['action' => 'logged', 'requests' => 100, 'mitigated' => 100]],
    'GROUP BY country' => [['country' => 'US', 'requests' => 300000, 'mitigated' => 540], ['country' => 'DE', 'requests' => 160000, 'mitigated' => 285]],
    'GROUP BY asn' => [['asn' => 15169, 'requests' => 300000, 'mitigated' => 540], ['asn' => 0, 'requests' => 900, 'mitigated' => 20]],
    'GROUP BY path' => [['path' => '/wp-login.php', 'requests' => 400, 'mitigated' => 400], ['path' => '/', 'requests' => 9000, 'mitigated' => 3]],
    'GROUP BY user_agent' => [['user_agent' => 'sqlmap/1.7.2#stable (https://sqlmap.org)', 'requests' => 320, 'mitigated' => 320], ['user_agent' => '', 'requests' => 15, 'mitigated' => 2]],
];
foreach ($security as $marker => $rows) {
    if (str_contains($sql, $marker) && (str_contains($sql, 'cdnf.security_hourly') || str_contains($sql, "event_type = 'request'"))) {
        foreach ($rows as $row) {
            echo json_encode($row)."\n";
        }

        return;
    }
}
// The possible false positives sheet: one client blocked by a rule and then solving a challenge.
if (str_contains($sql, 'solved_challenges')) {
    echo json_encode(['client_key' => '0a1b2c3d4e5f', 'blocked_requests' => 7, 'solved_challenges' => 1, 'first_blocked' => gmdate('Y-m-d H:i:s.000', time() - 3000), 'last_solved' => gmdate('Y-m-d H:i:s.000', time() - 2900), 'top_rule' => 'r1'])."\n";

    return;
}
// The attack episodes sheet: two blocked minutes make one episode, with its top client keys, paths, and rules.
if (str_contains($sql, 'GROUP BY minute')) {
    foreach ([[40, 60], [39, 90]] as [$minutesAgo, $blocked]) {
        echo json_encode(['minute' => gmdate('Y-m-d H:i:00', time() - $minutesAgo * 60), 'blocked' => $blocked])."\n";
    }

    return;
}
// The episode blocked 150 requests. Most carry no rule (a rate limit sets none), and the client and path columns each leave a
// remainder below the listed row, so the sheet has to account for all 150 in every column.
foreach ([
    'client_key AS value' => [['0a1b2c3d4e5f', 120]],
    'path AS value' => [['/wp-login.php', 140]],
    'security_rule AS value' => [['', 100], ['r1', 50]],
] as $marker => $values) {
    if (str_contains($sql, $marker)) {
        foreach ($values as [$value, $blocked]) {
            echo json_encode(['value' => $value, 'blocked' => $blocked])."\n";
        }

        return;
    }
}
if (! str_contains($sql, 'FROM cdnf.edge_events') || ! str_contains($sql, "security_rule != ''")) {
    http_response_code(500);
    echo 'unavailable';

    return;
}
$ago = fn (int $minutes): string => gmdate('Y-m-d H:i:s.000', time() - $minutes * 60);
$rows = [
    ['occurred_at' => $ago(3), 'event_id' => '11111111-1111-4111-8111-111111111111', 'hostname' => 'alpha-browser.example', 'method' => 'GET', 'path' => '/admin/login', 'status' => 403, 'security_action' => 'block', 'security_reason' => 'custom_rule_block', 'security_rule' => 'r1', 'attack_score' => 0, 'country' => 'DE', 'asn' => 64500, 'user_agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 with a very long suffix to check truncation in the table', 'request_id' => 'aaaaaaaaaaaa0001', 'client_ip' => '203.0.113.77'],
    ['occurred_at' => $ago(9), 'event_id' => '22222222-2222-4222-8222-222222222222', 'hostname' => 'alpha-browser.example', 'method' => 'GET', 'path' => "/search?q=1'%20UNION%20SELECT%20username,password%20FROM%20users--%20and%20a%20deliberately%20long%20query%20string%20that%20keeps%20going%20beyond%20the%20column%20width", 'status' => 403, 'security_action' => 'block', 'security_reason' => 'waf_block', 'security_rule' => 'waf', 'attack_score' => 4, 'country' => 'US', 'asn' => 15169, 'user_agent' => 'sqlmap/1.7.2#stable (https://sqlmap.org)', 'request_id' => 'aaaaaaaaaaaa0002', 'client_ip' => '2001:db8:abcd:12::77'],
    ['occurred_at' => $ago(14), 'event_id' => '33333333-3333-4333-8333-333333333333', 'hostname' => 'alpha-browser.example', 'method' => 'POST', 'path' => '/wp-login.php', 'status' => 403, 'security_action' => 'block', 'security_reason' => 'platform_rule_block', 'security_rule' => 'p1', 'attack_score' => 0, 'country' => 'FR', 'asn' => 0, 'user_agent' => '', 'request_id' => 'aaaaaaaaaaaa0003', 'client_ip' => '198.51.100.9'],
    ['occurred_at' => $ago(22), 'event_id' => '44444444-4444-4444-8444-444444444444', 'hostname' => 'alpha-browser.example', 'method' => 'GET', 'path' => '/old', 'status' => 200, 'security_action' => 'allow', 'security_reason' => '', 'security_rule' => 'r999', 'attack_score' => 61, 'country' => 'ZZ', 'asn' => 0, 'user_agent' => 'curl/8.16.0', 'request_id' => 'aaaaaaaaaaaa0004', 'client_ip' => '192.0.2.1'],
];
parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $query);
$rows = array_values(array_filter($rows, fn (array $row): bool => (! isset($query['param_country']) || $row['country'] === $query['param_country'])
    && (! isset($query['param_request_id']) || $row['request_id'] === $query['param_request_id'])
    && (! isset($query['param_score_max']) || ($row['attack_score'] >= 1 && $row['attack_score'] <= (int) $query['param_score_max']))));
foreach ($rows as $row) {
    echo json_encode($row)."\n";
}
