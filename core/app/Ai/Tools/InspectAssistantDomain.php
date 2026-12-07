<?php

namespace App\Ai\Tools;

use App\Ai\AssistantScope;
use App\Models\DnsRecord;
use App\Models\DomainEdgePlacement;
use App\Models\NotificationChannel;
use App\Models\TlsCertificate;
use App\Support\CachePolicy;
use App\Support\CompressionPolicy;
use App\Support\ManagedWaf;
use App\Support\OriginHealth;
use App\Support\SecurityConfig;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

final readonly class InspectAssistantDomain implements Tool
{
    private const RECORD_LIMIT = 20;

    public function __construct(private AssistantScope $scope) {}

    public function description(): string
    {
        return 'Read verification, deployment, TLS, cache, DNS metadata, origin health, and security configuration for the selected domain.';
    }

    public function handle(Request $request): string
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages(['arguments' => 'This tool uses only the domain selected in the panel.']);
        }

        $domain = $this->scope->domain();
        if ($domain === null) {
            return '{"availability":"unavailable"}';
        }

        $records = DnsRecord::query()->where('domain_id', $domain->id)->orderBy('id')->limit(self::RECORD_LIMIT + 1)
            ->get(['name', 'type', 'mode', 'ttl', 'origin', 'origin_health', 'origin_signals', 'created_at']);
        $summarizedAt = now();
        $certificate = $domain->active_tls_certificate_id === null ? null : TlsCertificate::query()
            ->where('domain_id', $domain->id)->whereKey($domain->active_tls_certificate_id)->first(['kind', 'status', 'expires_at']);
        $cache = CachePolicy::normalize($domain->cache_settings);
        /** @var DomainEdgePlacement|null $placement */
        $placement = $domain->edgePlacement()->first(['active_pool_id']);
        $compression = $placement?->activePool()->value('compression_profile');
        $securityProfile = $domain->security_settings['profile'] ?? 'standard';
        $wafProfile = $domain->waf_profile;
        $securityState = $domain->effectiveSecurityState();
        $recordSummaries = $records->take(self::RECORD_LIMIT)
            ->map(fn (DnsRecord $record): array => $record->only(['name', 'type', 'mode', 'ttl']) + [
                'origin_status' => $record->mode === 'proxied' ? OriginHealth::summarize($record, $summarizedAt)['state'] : null,
            ]);
        $expiresAt = $certificate?->expires_at;
        $certificateExpired = $expiresAt !== null && $expiresAt->lte($summarizedAt);
        $conditions = array_filter([
            'origin_needs_attention' => $recordSummaries->contains(fn (array $record): bool => in_array($record['origin_status'], ['unhealthy', 'degraded'], true)),
            'active_certificate_expired' => $certificateExpired,
            'active_certificate_expiring' => $expiresAt !== null && ! $certificateExpired
                && $expiresAt->lte($summarizedAt->copy()->addDays((int) config('services.acme.expiry_alert_days'))),
            'security_state_active' => $securityState !== 'normal',
            'cache_policy_review' => ! $cache['enabled']
                && $recordSummaries->contains(fn (array $record): bool => $record['origin_status'] === 'healthy'),
        ]);

        return json_encode([
            'availability' => 'available',
            'domain' => $domain->name,
            'lifecycle' => $domain->getRawOriginal('lifecycle_state'),
            'verified_at' => $domain->nameservers_verified_at?->toIso8601String(),
            'revision' => $domain->revision,
            'active_edge_revision' => $domain->active_edge_revision,
            'tls' => [
                'mode' => $domain->tls_mode, 'certificate_kind' => $certificate?->kind,
                'certificate_status' => $certificate?->status, 'expires_at' => $certificate?->expires_at?->toIso8601String(),
            ],
            'configured_cache' => ['enabled' => $cache['enabled'], 'mode' => $cache['mode']],
            'active_compression_profile' => is_string($compression) && isset(CompressionPolicy::PROFILES[$compression]) ? $compression : null,
            'configured_security' => [
                'state' => $securityState,
                'profile' => array_key_exists($securityProfile, SecurityConfig::profileOptions()) ? $securityProfile : 'standard',
                'waf' => array_key_exists($wafProfile, ManagedWaf::PROFILES) ? $wafProfile : 'off',
                'has_firewall_rules' => $domain->securityRules()->where('enabled', true)->exists(),
                'has_rate_limits' => $domain->securityRules()->where('enabled', true)->whereNotNull('rate_limit')->exists(),
            ],
            'has_request_rules' => $domain->requestRules()->where('enabled', true)->exists(),
            'has_active_log_push' => $domain->logPushDestinations()->where('status', 'active')->exists(),
            'has_active_notification_channel' => NotificationChannel::query()
                ->where('user_id', $this->scope->administrator ? null : $this->scope->actorId)->where('status', 'active')->exists(),
            'conditions' => array_keys($conditions),
            'origin_summary_at' => $summarizedAt->toIso8601String(),
            'dns_records' => $recordSummaries->all(),
            'dns_records_truncated' => $records->count() > self::RECORD_LIMIT,
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
