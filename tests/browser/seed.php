<?php

use App\Ai\AssistantBudget;
use App\Ai\AssistantProviderEndpoint;
use App\Enums\AssistantTopic;

use App\Enums\UserType;
use App\Models\AuditLog;
use App\Models\AssistantConversation;
use App\Models\AssistantSetting;
use App\Models\DnsCluster;
use App\Models\DnsDeployment;
use App\Models\Domain;
use App\Models\DomainEdgeCell;
use App\Models\DomainEdgePlacement;
use App\Models\Edge;
use App\Models\EdgeArtifact;
use App\Models\EdgePool;
use App\Models\EdgeProbeResult;
use App\Models\EdgeRevision;
use App\Models\LogPushDestination;
use App\Models\NotificationChannel;
use App\Models\Operation;
use App\Models\PlatformRuleset;
use App\Models\SystemSetting;
use App\Models\SecurityEvent;
use App\Models\UsageCoverage;
use App\Models\UsageRollup;
use App\Models\UpdateRequest;
use App\Models\UpstreamRelease;
use App\Support\RulesetPins;
use App\Models\User;
use App\Support\DnsRecordData;
use App\Support\OriginHealth;
use App\Support\RequestRuleData;
use App\Support\RequestRulePresets;
use App\Support\SecurityRuleData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

// Seeds the disposable browser database only. Credentials come from the environment, generated per run.
// The data is deliberately awkward (long names, IPv6, many rows, failures) so layout problems show up in tests.
$admin = User::query()->create([
    'name' => 'Browser Admin', 'email' => 'admin@browser.test', 'type' => UserType::Admin,
    'password' => Hash::make(getenv('CDNF_BROWSER_ADMIN_PASSWORD')), 'email_verified_at' => now(),
]);
$user = User::query()->create([
    'name' => 'Browser User', 'email' => 'user@browser.test', 'type' => UserType::User,
    'password' => Hash::make(getenv('CDNF_BROWSER_USER_PASSWORD')), 'email_verified_at' => now(),
]);
foreach (range(1, 18) as $n) {
    User::query()->create([
        'name' => "Customer Contact Number {$n}", 'email' => "customer-{$n}-with-a-long-address@subdomain.example-company.test",
        'type' => UserType::User, 'password' => Hash::make(bin2hex(random_bytes(12))), 'email_verified_at' => now(),
        'disabled_at' => $n % 7 === 0 ? now() : null,
    ]);
}

$names = ['alpha-browser.example', 'beta-browser.example', 'gamma-browser.example',
    'a-remarkably-long-customer-domain-name-for-layout-testing.subdomain.example-company.co.uk',
    'xn--bcher-kva.example', 'shop.example', 'blog.example', 'api.example', 'status.example', 'docs.example'];
foreach (range(1, 30) as $n) {
    $names[] = "tenant-{$n}.example.net";
}
$domains = [];
foreach ($names as $name) {
    $domains[$name] = Domain::createPendingFor($user, $name, '127.0.0.1');
    DB::table('domains')->where('id', $domains[$name]->id)->update(['nameservers_verified_at' => now()]);
}
Domain::createPendingFor($admin, 'private-browser.example', '127.0.0.1');

if (config('assistant.panel_conversations')) {
    $received = now('UTC')->startOfDay();
    Operation::query()->create([
        'type' => AssistantBudget::REPLY, 'status' => 'succeeded', 'actor_id' => $admin->id,
        'created_at' => $received, 'started_at' => $received->copy()->addSecond(), 'finished_at' => $received->copy()->addSeconds(3),
    ]);
    DB::table('domains')->where('id', $domains['gamma-browser.example']->id)->update(['automatic_security_state' => 'suspected']);
    $settings = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
    $endpoint = AssistantProviderEndpoint::fromUrl('https://inference.browser.test/v1');
    $settings->forceFill([
        'enabled' => true, 'admin_enabled' => true, 'domain_enabled' => true, 'external_sharing' => true,
        'provider' => $endpoint->storageMode(), 'endpoint_url' => $endpoint->url, 'credential' => 'test-inference-key',
        'model' => 'browser-test-model', 'endpoint_fingerprint' => $endpoint->fingerprint(),
    ])->save();
    $conversation = AssistantConversation::query()->create([
        'actor_id' => $user->id, 'administrator' => false, 'domain_id' => $domains['alpha-browser.example']->id,
    ]);
    $conversation->forceFill(['updated_at' => '2026-01-02 12:00:00'])->save();
    $conversation->turns()->create([
        'request_id' => (string) Str::uuid(), 'provider_revision' => $settings->revision, 'topic' => AssistantTopic::Domain,
        'question' => 'Is this domain active?', 'answer' => '**The selected domain is active.**', 'status' => 'succeeded', 'finished_at' => now(),
    ]);
    $conversation->turns()->create([
        'request_id' => (string) Str::uuid(), 'provider_revision' => $settings->revision, 'topic' => AssistantTopic::Domain,
        'question' => 'Is the certificate ready?', 'status' => 'pending',
    ]);
    $adminConversation = AssistantConversation::query()->create(['actor_id' => $admin->id, 'administrator' => true]);
    $adminConversation->turns()->create([
        'request_id' => (string) Str::uuid(), 'provider_revision' => $settings->revision, 'topic' => AssistantTopic::Platform,
        'question' => 'What is the current platform health?', 'status' => 'pending',
    ]);
    $adminConversation->turns()->create([
        'request_id' => (string) Str::uuid(), 'provider_revision' => $settings->revision, 'topic' => AssistantTopic::Platform,
        'question' => 'Which services are unavailable?', 'status' => 'failed', 'error' => 'assistant_provider_unavailable', 'finished_at' => now(),
    ]);
}

$clusters = [
    DnsCluster::query()->create(['name' => 'dns-primary', 'location' => 'Singapore', 'enabled' => true, 'api_url' => 'http://dns-primary.test', 'api_key' => 'secret-1', 'nameservers' => ['ns1.cdnf.test', 'ns2.cdnf.test'], 'last_health_status' => 'healthy']),
    DnsCluster::query()->create(['name' => 'dns-secondary-with-a-long-name', 'location' => 'Frankfurt', 'enabled' => false, 'api_url' => 'http://dns-secondary.test', 'api_key' => 'secret-2', 'nameservers' => ['ns3.cdnf.test', 'ns4.cdnf.test'], 'last_health_status' => 'unhealthy']),
];
$shared = EdgePool::query()->where('kind', 'shared')->orderBy('id')->first()
    ?? EdgePool::query()->create(['name' => 'shared-default', 'kind' => 'shared', 'enabled' => true]);
$shared->update(['upload_scan_capable' => true]);
$reserved = EdgePool::query()->create(['name' => 'quarantine-pool-for-suspicious-traffic', 'kind' => 'reserved', 'enabled' => true]);
$edges = [];
foreach (['edge-singapore-a', 'edge-singapore-b', 'edge-frankfurt-a', 'edge-with-a-very-long-point-of-presence-name'] as $i => $edgeName) {
    $edge = Edge::query()->create([
        'name' => $edgeName, 'country_code' => $i < 2 ? 'SG' : 'DE', 'continent_code' => $i < 2 ? 'AS' : 'EU',
        'registered_at' => now(), 'last_heartbeat_at' => $i >= 2 ? now()->subDays(2) : now(),
        // One working scanner, one that does not answer, and two edges that report none.
        'capacity' => match ($i) {
            0 => ['upload_scanner' => ['ready' => true, 'engine' => '1.4.7', 'signatures' => 28203, 'signatures_at' => now()->subDay()->timestamp]],
            1 => ['upload_scanner' => ['ready' => false]],
            default => [],
        },
    ]);
    $edges[] = [$edge, $edge->cells()->create(['slot' => 1, 'edge_pool_id' => $shared->id, 'status' => 'assigned',
        'capacity' => $i === 2 ? [] : ['dataset_versions' => ['ip_lists' => str_repeat($i === 1 ? 'b' : 'a', 64)]],
    ])];
}
// Both German edges stay stale throughout long capture runs, keeping the inventory header stable.
// Other PoPs still reach the fourth edge; the third remains unreachable.
// Probe results count only while recent, and the suite runs for many minutes, so the fixture is dated ahead.
foreach ([0, 1] as $observer) {
    EdgeProbeResult::query()->create(['observer_edge_id' => $edges[$observer][0]->id, 'target_edge_id' => $edges[3][0]->id, 'address' => '192.0.2.44', 'ok' => true, 'checked_at' => now()->addYear()]);
    EdgeProbeResult::query()->create(['observer_edge_id' => $edges[$observer][0]->id, 'target_edge_id' => $edges[2][0]->id, 'address' => '192.0.2.43', 'ok' => false, 'checked_at' => now()->addYear()]);
}

// A finished, a failed and a waiting request, so every row action and status is on screen.
// All are dated in whole days: a "12 seconds ago" cell changes the column widths with the run time.
foreach ([['managed_waf', 'succeeded', 'v2.4.1', null, 5], ['upload_scanner', 'failed', 'v2.5.0', 'edge-frankfurt-a did not pass its health check; the fleet was returned to the previous release', 2], ['managed_waf', 'requested', null, null, 1]] as [$component, $status, $release, $detail, $days]) {
    UpdateRequest::query()->create(['component' => $component, 'status' => $status, 'release' => $release, 'detail' => $detail,
        'note' => $status === 'requested' ? 'New protocol attack rules announced upstream' : null, 'created_at' => now()->subDays($days),
        'image' => $status === 'failed' ? 'clamav/clamav@sha256:'.str_repeat('a1b2', 16) : null, 'manifest_sha256' => $status === 'failed' ? str_repeat('c3d4', 16) : null,
        'hosts' => $status === 'failed' ? ['edge-frankfurt-a' => 'rolled_back', 'edge-singapore-with-a-long-name-b' => 'unchanged'] : null]);
}
foreach ([['crs', '4.31.0', str_repeat('c', 40), 'coreruleset/coreruleset', 'v4.31.0'], ['modsecurity', '3.0.17', RulesetPins::pinned()['modsecurity'], 'owasp-modsecurity/ModSecurity', 'v3.0.17'],
    ['clamav', '1.5.1', 'sha256:'.str_repeat('b', 64), 'Cisco-Talos/clamav', 'clamav-1.5.1']] as [$name, $version, $reference, $repository, $tag]) {
    UpstreamRelease::query()->create(['name' => $name, 'version' => $version, 'reference' => $reference, 'source_url' => "https://github.com/{$repository}/releases/tag/{$tag}",
        'released_at' => '2026-11-20 09:00:00', 'checked_at' => now()->subHours(3)]);
}

$showcase = $domains['alpha-browser.example'];
DB::table('domains')->whereIn('id', collect($domains)->pluck('id'))->update(['lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
DB::table('domains')->where('id', $domains['beta-browser.example']->id)->update(['nameservers_verified_at' => null, 'lifecycle_state' => 'pending_verification']);
$showcase->refresh();
$records = [
    ['A', '@', '192.0.2.10'], ['A', 'www', '192.0.2.10'], ['AAAA', '@', '2001:db8:85a3::8a2e:370:7334'],
    ['AAAA', 'www', '2001:db8:85a3::8a2e:370:7334'], ['CNAME', 'blog', 'hosting.provider-with-a-long-name.example.net.'],
    ['MX', '@', 'mail.provider.example.', 10], ['TXT', '@', 'v=spf1 include:_spf.google.com include:sendgrid.net include:mailgun.org ~all'],
    ['TXT', 'selector1-domainkey', 'v=DKIM1; k=rsa; p='.str_repeat('MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA', 6)],
    ['TXT', 'dmarc', 'v=DMARC1; p=quarantine; rua=mailto:dmarc-reports@alpha-browser.example'],
];
foreach (range(1, 14) as $n) {
    $records[] = ['A', "service-{$n}", '198.51.100.'.$n];
}
foreach ($records as $record) {
    [$type, $name, $content] = $record;
    $priority = $record[3] ?? null;
    $showcase->dnsRecords()->create(DnsRecordData::validate(compact('type', 'name', 'content') + ['ttl' => 300] + ($priority === null ? [] : ['priority' => $priority]), $showcase->name));
}
$showcase->dnsRecords()->whereIn('name', ['@', 'www'])->whereIn('type', ['A', 'AAAA'])->update(['mode' => 'proxied']);

$monitoring = SystemSetting::query()->findOrFail('origin_monitoring');
$monitoring->update(['values' => [...$monitoring->values, 'enabled' => true]]);
app()->forgetInstance(\App\Support\PlatformSettings::class);
$healthDomain = $domains['tenant-30.example.net'];
$healthOrigin = ['host' => '8.8.8.8', 'port' => 443, 'scheme' => 'https', 'host_header' => 'origin.example', 'sni' => 'origin.example', 'verify_tls' => true,
    'connect_timeout_ms' => 1000, 'response_timeout_ms' => 5000, 'retry_count' => 0, 'websocket' => false,
    'health_check' => ['enabled' => true, 'path' => '/', 'interval_seconds' => 3600]];
foreach (['observed', 'pending', 'disabled'] as $healthName) {
    $origin = $healthOrigin;
    $origin['health_check']['enabled'] = $healthName !== 'disabled';
    $healthRecord = $healthDomain->dnsRecords()->create(['type' => 'A', 'name' => $healthName.'.'.$healthDomain->name, 'content' => '8.8.8.8',
        'content_hash' => hash('sha256', '8.8.8.8'), 'mode' => 'proxied', 'ttl' => 60, 'origin' => $origin]);
    if ($healthName === 'observed') {
        OriginHealth::record($healthRecord, 'primary', 'active', ['status' => 'unhealthy', 'scope' => 'regional', 'at' => now()->toIso8601String(),
            'checksum' => OriginHealth::checksum($origin), 'regions' => [
                ['group' => 'Frankfurt', 'state' => 'healthy', 'at' => now()->subSeconds(30)->toIso8601String(), 'address_family' => 4, 'latency_ms' => 0],
                ['group' => 'Tokyo', 'state' => 'unhealthy', 'at' => now()->subMinute()->toIso8601String(), 'address_family' => 6, 'latency_ms' => 5000],
                ['group' => 'London', 'state' => 'healthy', 'at' => now()->subDay()->toIso8601String(), 'address_family' => 4, 'latency_ms' => 24],
                ['group' => 'Singapore-with-a-long-probe-group-name-for-layout-testing', 'state' => 'unknown', 'address_family' => 6],
            ]]);
    }
}

$showcase->dnsRecords()->create(DnsRecordData::validate([
    'type' => 'A', 'name' => 'geo-routed', 'ttl' => 60, 'mode' => 'geo_dns',
    'geo' => ['default' => ['203.0.113.10'], 'countries' => ['SG' => ['203.0.113.30'], 'GB' => ['203.0.113.40']], 'continents' => ['EU' => ['203.0.113.20']]],
], $showcase->name));

DomainEdgePlacement::query()->create(['domain_id' => $showcase->id, 'active_pool_id' => $shared->id, 'desired_revision' => 100, 'state' => 'active']);
foreach (array_slice($edges, 0, 3) as $i => [$edge, $cell]) {
    DomainEdgeCell::query()->create(['domain_id' => $showcase->id, 'edge_id' => $edge->id, 'replica' => 1, 'active_cell_id' => $cell->id, 'desired_revision' => 100, 'state' => 'active']);
}
foreach (range(91, 100) as $revision) {
    EdgeRevision::query()->create(['domain_id' => $showcase->id, 'revision' => $revision, 'status' => 'validated', 'snapshot' => ['revision' => $revision], 'checksum' => hash('sha256', (string) $revision)]);
}
DB::table('domains')->where('id', $showcase->id)->update(['revision' => 100, 'active_edge_revision' => 100]);

$certificate = $showcase->tlsCertificates()->create([
    'kind' => 'managed', 'status' => 'active', 'certificate_pem' => 'pem', 'chain_pem' => '', 'private_key_ciphertext' => 'key',
    'names' => ['alpha-browser.example', '*.alpha-browser.example', 'www.alpha-browser.example', 'mail.alpha-browser.example',
        'a-very-long-subject-alternative-name.internal.alpha-browser.example', 'api.alpha-browser.example'],
    'fingerprint_sha256' => hash('sha256', 'cert'), 'not_before' => now()->subDays(30), 'expires_at' => getenv('CDNF_BROWSER_ASSISTANT_LIVE') === 'true' ? now()->addDays(23)->addHours(6) : now()->addDays(60), 'activated_at' => now(),
]);
DB::table('domains')->where('id', $showcase->id)->update(['active_tls_certificate_id' => $certificate->id]);
foreach ($clusters as $i => $cluster) {
    DnsDeployment::query()->create([
        'domain_id' => $showcase->id, 'dns_cluster_id' => $cluster->id, 'desired_revision' => 100, 'deployed_revision' => $i === 0 ? 100 : 97,
        'status' => $i === 0 ? 'succeeded' : 'failed', 'deployed_at' => now()->subHour(),
        'last_error' => $i === 0 ? null : 'PowerDNS API returned 502 Bad Gateway while patching the zone; the previous valid zone stays active and the job will retry with backoff.',
    ]);
}
// One edge has applied the latest configuration and two silent ones have not, so the delivery status shows work in progress.
// Only edges without a live heartbeat wait, so the card reads the same however long the run has been going.
foreach ([$edges[0], $edges[2], $edges[3]] as $i => [$edge]) {
    $artifact = EdgeArtifact::query()->create(['edge_id' => $edge->id, 'domain_id' => $showcase->id, 'revision' => 100, 'kind' => 'domain',
        'checksum' => hash('sha256', $edge->id), 'signature' => 'browser', 'payload' => []]);
    if ($i === 0) {
        $edge->forceFill(['active_sequence' => $artifact->sequence])->save();
    }
}
foreach (['waf_block_sqli', 'rate_limit_client', 'origin_timeout', 'geo_block', 'bad_bot', 'rate_limit_domain', 'waf_block_xss', 'tls_handshake_fail', 'origin_5xx', 'ip_deny'] as $i => $reason) {
    SecurityEvent::query()->create(['domain_id' => $showcase->id, 'reason_code' => $reason, 'occurred_at' => now()->subMinutes($i * 7), 'details' => []]);
}

$statuses = ['succeeded', 'failed', 'pending', 'running'];
$spread = array_values($domains);
foreach (range(1, 45) as $n) {
    $status = $statuses[$n % 4];
    $target = $spread[intdiv($n, 6) % count($spread)];
    Operation::query()->create([
        'type' => ['dns.zone_reconcile', 'edge.domain_reconcile', 'cache.purge', 'tls.issue', 'domain.nameservers_verify', 'dns.zone_import'][$n % 6],
        'status' => $status, 'input' => ['domain_id' => $target->id], 'domain_id' => $target->id, 'actor_id' => $admin->id,
        'error' => $status === 'failed' ? "Edge edge-with-a-very-long-point-of-presence-name rejected revision {$n}: checksum mismatch after activation, previous valid state retained." : null,
    ]);
}
foreach (range(1, 40) as $n) {
    AuditLog::record($admin, ['domain.updated', 'tls.mode_updated', 'user.created', 'cache.purged'][$n % 4], $showcase, ['revision' => $n], '127.0.0.1')
        ->forceFill(['created_at' => now()->subMinutes($n + 5)])->save();
}

// Changes the platform made on its own: events in the history, never configuration revisions.
AuditLog::record(null, 'security.automatic_state_changed', $showcase, ['from' => 'normal', 'to' => 'suspected', 'cause' => 'event_rate', 'events_in_window' => 64, 'window_minutes' => 5, 'overlay_sequence' => 1])
    ->forceFill(['created_at' => now()->subMinutes(2)])->save();
AuditLog::record(null, 'security.automatic_state_changed', $showcase, ['from' => 'suspected', 'to' => 'normal', 'cause' => 'quiet_period', 'quiet_minutes' => 10, 'overlay_sequence' => 2])
    ->forceFill(['created_at' => now()->subMinute()])->save();

// Notifications: the switch for domain users is on, with an administrator channel, a user channel, and a paused channel whose reason is long.
$notifications = SystemSetting::query()->findOrFail('notifications');
$notifications->update(['values' => [...$notifications->values, 'domain_user_channels' => true]]);
foreach ([
    [null, 'telegram', 'Operations chat for the whole platform on call rotation', 'Telegram chat -1001234567890', null, 'paused', 'Paused so the browser suite makes no outbound calls: the stack runs queues synchronously.'],
    [null, 'webhook', 'Pager bridge', 'Webhook to alerts.example.com', null, 'paused', 'Paused so the browser suite makes no outbound calls: the stack runs queues synchronously.'],
    [$user->id, 'slack', 'Team channel', 'Slack webhook on hooks.slack.com, ending wxyz', ['certificate.failed', 'dns.deployment_failed'], 'active', null],
    [$user->id, 'discord', 'Weekend alerts with a deliberately long channel name to check truncation', 'Discord webhook on discord.com, ending 6789', ['certificate.expiring'], 'paused',
        'Paused after 10 failed deliveries in a row. Last error: Discord answered HTTP 404, so the webhook was probably deleted on the Discord side.'],
] as [$owner, $type, $name, $hint, $events, $status, $reason]) {
    $channel = new NotificationChannel(['user_id' => $owner, 'type' => $type, 'name' => $name, 'destination_hint' => $hint, 'events' => $events, 'status' => $status,
        'consecutive_failures' => $status === 'paused' ? 10 : 0, 'paused_reason' => $reason, 'last_error' => $reason === null ? null : 'Discord answered HTTP 404.']);
    $channel->storeSecrets(['webhook_url' => 'https://example.invalid/never-used', 'bot_token' => 'x', 'chat_id' => '1']);
    $channel->save();
}

// Firewall rules on the first assigned domain: a long name, IPv6, a list, and a five-condition rule, each with a different action.
$rulesDomain = Domain::query()->whereHas('users', fn ($users) => $users->whereKey($user->id))->orderBy('id')->firstOrFail();
foreach ([
    ['Block the admin area for visitors from outside the European Union with a deliberately long name', 'block', 10, [['field' => 'path', 'operator' => 'starts_with', 'value' => '/admin'], ['field' => 'continent', 'operator' => 'not_equals', 'value' => 'EU']]],
    ['Allow the office network', 'allow', 20, [['field' => 'client_ip', 'operator' => 'in_list', 'value' => ['203.0.113.0/24', '2001:db8:abcd::/48']]]],
    [null, 'challenge', 30, [['field' => 'path', 'operator' => 'starts_with', 'value' => '/login'], ['field' => 'method', 'operator' => 'equals', 'value' => 'POST'], ['field' => 'header', 'name' => 'x-api-key', 'operator' => 'equals', 'value' => 'none'], ['field' => 'cookie_present', 'operator' => 'equals', 'name' => 'session', 'value' => false], ['field' => 'body_size', 'operator' => 'less_than', 'value' => 4096]]],
] as [$name, $action, $priority, $conditions]) {
    $rulesDomain->securityRules()->create(['name' => $name, 'action' => $action, 'priority' => $priority, 'conditions' => $conditions, 'fingerprint' => SecurityRuleData::fingerprint($conditions, $action)]);
}
// Named IP lists on the same domain: a short one, and one with a long name, a long description, IPv4 and IPv6 networks.
$rulesDomain->ipLists()->create(['name' => 'office', 'description' => 'Office networks', 'entries' => \App\Support\IpListData::normalize(['203.0.113.0/24', '198.51.100.9', '2001:db8:abcd::/48']), 'entry_count' => 3]);
$partners = \App\Support\IpListData::normalize(array_map(fn (int $i): string => '192.0.2.'.$i, range(1, 200)));
$rulesDomain->ipLists()->create(['name' => 'partner-networks-and-payment-providers-eu', 'description' => 'Networks of the payment providers and partner agencies that call the webhook endpoints from fixed addresses', 'entries' => $partners, 'entry_count' => count($partners)]);
// A shadow rule that ends in three days: it records what it would block and acts on nothing.
$shadowConditions = [['field' => 'path', 'operator' => 'equals', 'value' => '/signup'], ['field' => 'user_agent', 'operator' => 'contains', 'value' => 'python-requests']];
$rulesDomain->securityRules()->create(['name' => 'Watch for scripted sign-ups', 'action' => 'block', 'priority' => 40, 'conditions' => $shadowConditions, 'mode' => 'shadow', 'expires_at' => now()->addDays(3),
    'fingerprint' => SecurityRuleData::fingerprint($shadowConditions, 'block')]);

// Redirects on the same domain: a preset, a long name, a prefix move, an IPv6 condition, and a disabled rule.
foreach (RequestRulePresets::rules($rulesDomain, RequestRulePresets::WWW_TO_APEX, ['status_code' => 301]) as $rule) {
    $rulesDomain->requestRules()->create([...$rule, 'preset' => RequestRulePresets::WWW_TO_APEX]);
}
foreach ([
    ['Move the old documentation section to its new home under the guides prefix', 10, [], ['target' => 'prefix', 'from_prefix' => '/docs/v1', 'to_prefix' => '/guides', 'status_code' => 308, 'preserve_query' => true], true],
    [null, 20, [['field' => 'path', 'operator' => 'equals', 'value' => '/promo'], ['field' => 'client_ip', 'operator' => 'in_list', 'value' => ['2001:db8:abcd::/48', '203.0.113.0/24']]],
        ['target' => 'url', 'url' => 'https://xn--bcher-kva.example/sale?campaign=winter', 'status_code' => 302, 'preserve_query' => false], true],
    ['Retired landing page', 30, [['field' => 'path', 'operator' => 'starts_with', 'value' => '/landing']], ['target' => 'url', 'url' => '/', 'status_code' => 301, 'preserve_query' => false], false],
] as [$name, $priority, $conditions, $action, $enabled]) {
    $rulesDomain->requestRules()->create(RequestRuleData::validate(['type' => 'redirect', 'name' => $name, 'priority' => $priority, 'conditions' => $conditions, 'action' => $action, 'enabled' => $enabled]));
}

// Rewrites, header rules, and cache rules: presets next to hand-written rules with long names, IPv6, punycode, and a disabled rule.
foreach ([
    RequestRulePresets::STRIP_PREFIX => ['prefix' => '/api'],
    RequestRulePresets::SECURITY_HEADERS => ['hsts_max_age' => 31536000, 'hsts_subdomains' => false, 'frame_options' => 'SAMEORIGIN', 'referrer_policy' => 'strict-origin-when-cross-origin'],
    RequestRulePresets::HIDE_ORIGIN_HEADERS => [],
    RequestRulePresets::BYPASS_COOKIES => ['cookies' => ['wordpress_logged_in', 'session']],
    RequestRulePresets::CACHE_STATIC => ['extensions' => RequestRulePresets::STATIC_EXTENSIONS, 'edge_ttl_days' => 30, 'browser_ttl_days' => 7],
] as $preset => $input) {
    foreach (RequestRulePresets::rules($rulesDomain, $preset, $input) as $rule) {
        $rulesDomain->requestRules()->create([...$rule, 'preset' => $preset]);
    }
}
foreach ([
    ['rewrite', 'Send the legacy storefront hostname to the single front controller of the old application', 10,
        [['field' => 'hostname', 'operator' => 'equals', 'value' => 'xn--bcher-kva.example']], ['path' => 'set', 'path_value' => '/index.php', 'query' => 'set', 'query_value' => 'store=legacy&lang=de'], true],
    ['rewrite', null, 20, [['field' => 'path', 'operator' => 'starts_with', 'value' => '/search']], ['path' => 'keep', 'query' => 'drop'], false],
    ['header', null, 10, [['field' => 'client_ip', 'operator' => 'in_list', 'value' => ['2001:db8:abcd::/48', '198.51.100.0/24']]],
        ['request' => [['op' => 'set', 'name' => 'X-Client-Type', 'value' => 'office']], 'response' => [['op' => 'set', 'name' => 'Cache-Control', 'value' => 'private, no-store']]], true],
    ['cache', 'Never cache the JSON endpoints that render the account dashboard for signed-in customers', 10, [['field' => 'file_extension', 'operator' => 'equals', 'value' => 'json']], ['mode' => 'bypass'], true],
    ['cache', null, 20, [['field' => 'path', 'operator' => 'starts_with', 'value' => '/downloads/']], ['mode' => 'override', 'edge_ttl_seconds' => 604800, 'respect_origin' => false], false],
] as [$type, $name, $priority, $conditions, $action, $enabled]) {
    $rulesDomain->requestRules()->create(RequestRuleData::validate(['type' => $type, 'name' => $name, 'priority' => $priority, 'conditions' => $conditions, 'action' => $action, 'enabled' => $enabled]));
}

// Client-side security on the same domain: awkward origins (IPv6, punycode, a long address) and one baseline entry among the new ones.
$rulesDomain->update(['client_security' => ['maximum_reports_per_minute' => 120, 'baseline_minutes' => 60, 'enabled_at' => now()->subDay()->toIso8601String()]]);
foreach ([
    ['script', '/checkout', 'https://cdn.example.net', now()->subHours(20), 'baseline'],
    ['script', '/checkout', 'https://xn--bcher-kva.example', now()->subHours(3), 'reported'],
    ['connection', '/products/a-very-long-page-name/with/nested/segments/that/keep/going/until/it/is/cut', 'https://tracking-and-analytics-collector.some-extremely-long-vendor-domain.example', now()->subMinutes(12), 'reported'],
    ['script', '/', 'https://[2001:db8::10]:8443', now()->subMinutes(5), 'reported'],
    ['script', '/cart', 'inline', now()->subMinutes(2), 'reported'],
] as [$kind, $page, $resource, $seen, $source]) {
    $rulesDomain->clientScriptSightings()->create(['kind' => $kind, 'page_path' => $page, 'resource' => $resource, 'first_seen_at' => $seen, 'last_seen_at' => $seen, 'approved_at' => $source === 'baseline' ? $seen : null, 'source' => $source]);
}

// Platform rulesets: one for a chosen list (the domain above) with a rate limit, and one for every domain, with long names.
$provider = PlatformRuleset::query()->create(['name' => 'Known scanner paths and credential-stuffing endpoints across every customer site we host', 'description' => 'Blocks requests that probe for admin pages and slows repeated login attempts', 'enabled' => true, 'applies_to_all' => false, 'created_by' => $admin->id]);
$provider->domains()->attach($rulesDomain->id);
foreach ([
    ['Block admin page probes', 'block', 10, [['field' => 'path', 'operator' => 'starts_with', 'value' => '/wp-admin']], null],
    ['Slow repeated logins', 'block', 20, [['field' => 'path', 'operator' => 'equals', 'value' => '/login']], ['key' => 'client_ip_path', 'threshold' => 20, 'period_seconds' => 60, 'duration_seconds' => 300]],
] as [$name, $action, $priority, $conditions, $rate]) {
    $provider->rules()->create(['name' => $name, 'action' => $action, 'priority' => $priority, 'conditions' => $conditions, 'rate_limit' => $rate, 'fingerprint' => SecurityRuleData::fingerprint($conditions, $action, $rate)]);
}
PlatformRuleset::query()->create(['name' => 'Staged scanner list', 'description' => 'Records first, then enforces on one site', 'enabled' => true, 'applies_to_all' => false, 'rollout_stage' => 'shadow', 'created_by' => $admin->id]);
PlatformRuleset::query()->create(['name' => 'Disabled test ruleset', 'enabled' => false, 'applies_to_all' => true, 'created_by' => $admin->id]);

// Log push: the switch is on, and the first assigned domain has a healthy destination and a failing one with a long error.
$logPush = SystemSetting::query()->findOrFail('log_push');
$logPush->update(['values' => [...$logPush->values, 'domain_user_log_push' => true]]);
$pushDomain = Domain::query()->whereHas('users', fn ($users) => $users->whereKey($user->id))->orderBy('id')->firstOrFail();
foreach ([
    ['SIEM at the security team with a long descriptive name to check truncation', 'https', 'HTTPS to logs.security-team.example-company.co.uk', ['http_requests', 'security_events'], 0, null, 48210, 12_400_000, 41],
    ['Archive bucket', 's3', 'S3 bucket cdn-logs on s3.eu-west-1.amazonaws.com', ['dns_queries'], 6, 'The destination answered HTTP 503. The receiver at logs.example.com is overloaded, so batches are retried with a growing delay and nothing is skipped.', 912, 220_000, 3600],
] as [$name, $kind, $hint, $datasets, $failures, $error, $rows, $bytes, $lag]) {
    $destination = new LogPushDestination(['domain_id' => $pushDomain->id, 'kind' => $kind, 'name' => $name, 'datasets' => $datasets, 'destination_hint' => $hint, 'status' => 'active', 'cursors' => [],
        'consecutive_failures' => $failures, 'failures_total' => $failures, 'rows_pushed' => $rows, 'bytes_pushed' => $bytes, 'lag_seconds' => $lag, 'last_error' => $error,
        'last_delivery_at' => now()->subMinutes($failures > 0 ? 40 : 1), 'next_run_at' => $failures > 0 ? now()->addMinutes(20) : null]);
    $destination->storeSecrets(['url' => 'https://example.invalid/never-used', 'auth' => 'bearer', 'bearer_token' => 'never-used-token']);
    $destination->save();
}
// Keep the original numeric rule references used by the telemetry fixture stable.
$navigationReview = $domains['gamma-browser.example'];
$navigationReview->update(['client_security' => ['maximum_reports_per_minute' => 120, 'baseline_minutes' => 60, 'enabled_at' => now()->subDay()->toIso8601String()]]);
$navigationReview->clientScriptSightings()->create([
    'kind' => 'script', 'page_path' => '/navigation', 'resource' => 'https://scripts.browser.invalid/navigation.js',
    'first_seen_at' => now()->subMinutes(10), 'last_seen_at' => now(), 'source' => 'reported',
]);
$navigationListName = 'navigation-review-office-and-partner-networks';
$navigationReview->ipLists()->create([
    'name' => $navigationListName, 'description' => 'Browser navigation review fixture with IPv4 and IPv6 networks',
    'entries' => ['192.0.2.0/24', '2001:db8:abcd::/48'], 'entry_count' => 2,
]);
$navigationConditions = [['field' => 'client_ip_list', 'operator' => 'equals', 'value' => $navigationListName]];
$navigationReview->securityRules()->create([
    'name' => 'Log requests from the navigation review networks', 'action' => 'log', 'priority' => 10,
    'conditions' => $navigationConditions, 'fingerprint' => SecurityRuleData::fingerprint($navigationConditions, 'log'),
]);
$usageHour = now()->utc()->startOfHour()->subHours(2);
UsageCoverage::query()->create([
    'interval_start' => $usageHour,
    'interval_end' => $usageHour->copy()->addHour(),
    'status' => 'finalized',
    'domains_with_traffic' => 0,
    'built_at' => $usageHour->copy()->addHour()->addMinutes(20),
]);
UsageCoverage::query()->create([
    'interval_start' => $usageHour->copy()->subHour(),
    'interval_end' => $usageHour,
    'status' => 'incomplete',
    'reason' => 'no_telemetry_for_interval',
    'built_at' => $usageHour->copy()->addHour()->addMinutes(20),
]);
// One interval for each state the usage cards can show: reconciled, differing, counted from cells, partial counters, corrected and analytics only.
foreach ([
    [2, 'reconciled', 'complete', 'agreed', 1204], [3, 'finalized', 'complete', 'disagreed', 987], [4, 'finalized', 'partial', 'partial', 640],
    [5, 'finalized', 'complete', 'counted', 412], [6, 'corrected', null, null, 233], [7, 'finalized', null, null, 58],
] as [$hoursAgo, $usageStatus, $counterState, $reconciliationState, $usageRequests]) {
    $usageStart = now()->utc()->startOfHour()->subHours($hoursAgo);
    UsageRollup::query()->create([
        'domain_id' => $navigationReview->id, 'interval_start' => $usageStart, 'interval_end' => $usageStart->copy()->addHour(), 'granularity' => 'hour',
        'requests' => $usageRequests, 'bytes_in' => $usageRequests * 900, 'bytes_out' => $usageRequests * 52000, 'cache_hits' => intdiv($usageRequests * 3, 4),
        'status' => $usageStatus, 'source_finalized_at' => $usageStart->copy()->addHour(), 'domain_name' => $navigationReview->name,
        'counter_state' => $counterState, 'reconciliation' => $reconciliationState === null ? null : ['state' => $reconciliationState],
    ]);
}
echo "browser seed complete\n";
