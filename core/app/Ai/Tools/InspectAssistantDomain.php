<?php

namespace App\Ai\Tools;

use App\Ai\AssistantScope;
use App\Models\DnsRecord;
use App\Models\TlsCertificate;
use App\Support\CachePolicy;
use App\Support\OriginHealth;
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
        return 'Read verification, deployment, TLS, cache, DNS metadata, and origin health for the selected domain.';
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
            'origin_summary_at' => $summarizedAt->toIso8601String(),
            'dns_records' => $records->take(self::RECORD_LIMIT)
                ->map(fn (DnsRecord $record): array => $record->only(['name', 'type', 'mode', 'ttl']) + [
                    'origin_status' => $record->mode === 'proxied' ? OriginHealth::summarize($record, $summarizedAt)['state'] : null,
                ])->all(),
            'dns_records_truncated' => $records->count() > self::RECORD_LIMIT,
        ], JSON_THROW_ON_ERROR);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
