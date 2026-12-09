<?php

namespace App\Models;

use App\Jobs\ReconcileAllEdgeDomains;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Edge extends Model
{
    /** Production Compose runs exactly this many cells per PoP, so the API accepts no other count. */
    public const CELL_SLOT_COUNT = 8;

    use HasUuids;

    /** An unused bootstrap token stops working after this many hours. */
    public const BOOTSTRAP_TOKEN_HOURS = 24;

    protected $guarded = [];

    protected $hidden = ['bootstrap_token_hash', 'identity_hash', 'identity_csr_hash', 'identity_certificate', 'pending_identity_certificate', 'pending_identity_csr_hash'];

    protected static function booted(): void
    {
        static::updated(function (Edge $edge): void {
            if (! $edge->wasChanged('country_code')) {
                return;
            }
            $operation = Operation::query()->create([
                'type' => 'edges.global_reconcile', 'status' => 'pending',
                'input' => ['edge_id' => $edge->id],
            ]);
            ReconcileAllEdgeDomains::dispatch($operation->id)->afterCommit();
        });
    }

    public function cells(): HasMany
    {
        return $this->hasMany(EdgeCell::class);
    }

    public function poolEndpoints(): HasMany
    {
        return $this->hasMany(EdgePoolEndpoint::class);
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(EdgeArtifact::class);
    }

    public function domainCells(): HasMany
    {
        return $this->hasMany(DomainEdgeCell::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(EdgeTask::class);
    }

    public function rolloutEdges(): HasMany
    {
        return $this->hasMany(FleetRolloutEdge::class);
    }

    public function probeResults(): HasMany
    {
        return $this->hasMany(EdgeProbeResult::class, 'target_edge_id');
    }

    /** Whether the control plane has heard from this edge recently. Says nothing about whether it serves traffic. */
    public function controlLinkFresh(): bool
    {
        return $this->last_heartbeat_at?->gte(now()->subSeconds(app(PlatformSettings::class)->integer('edge_runtime', 'heartbeat_fresh_seconds'))) ?? false;
    }

    /**
     * Whether other PoPs can reach this edge's listeners, from their recent probes: true when most succeed, false when
     * most fail, null when too few vantage points have reported to say. Independent of the heartbeat.
     */
    public function servingByProbes(): ?bool
    {
        $settings = app(PlatformSettings::class);
        $results = $this->probeResults()
            ->where('checked_at', '>=', now()->subSeconds($settings->integer('edge_runtime', 'probe_result_max_age_seconds')))
            ->whereHas('observer', fn ($query) => $query->where('enabled', true)->whereNull('identity_revoked_at'))
            ->get(['ok']);
        if ($results->count() < $settings->integer('edge_runtime', 'probe_min_vantage_points')) {
            return null;
        }

        return $results->where('ok', true)->count() * 2 > $results->count();
    }

    public function servingLabel(): string
    {
        return match ($this->servingByProbes()) {
            true => 'Serving',
            false => 'Not serving',
            null => 'Unknown',
        };
    }

    /** A pool on this edge promises upload scanning, so the host must run a working scanner. */
    public function expectsUploadScanner(): bool
    {
        return $this->cells()->whereHas('pool', fn (Builder $pool) => $pool->where('upload_scan_capable', true))->exists();
    }

    public function uploadScannerLabel(): string
    {
        return match ($this->capacity['upload_scanner']['ready'] ?? null) {
            true => 'Ready',
            false => 'Unavailable',
            default => 'Not reported',
        };
    }

    public function uploadScannerSignaturesAt(): ?CarbonImmutable
    {
        $time = $this->capacity['upload_scanner']['signatures_at'] ?? null;

        return is_numeric($time) ? CarbonImmutable::createFromTimestamp((int) $time) : null;
    }

    public function scopeReadyForTraffic(Builder $query): Builder
    {
        return $query->where('enabled', true)->where('drained', false)
            ->whereNull('identity_revoked_at')->whereNotNull('registered_at')
            ->where('last_heartbeat_at', '>=', now()->subSeconds(app(PlatformSettings::class)->integer('edge_runtime', 'heartbeat_fresh_seconds')))
            ->where('capacity->listener_ready', true);
    }

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'drained' => 'boolean', 'capacity' => 'array', 'origin_probe_worker_ready' => 'boolean', 'origin_probe_ipv4' => 'boolean', 'origin_probe_ipv6' => 'boolean', 'origin_probe_reported_at' => 'immutable_datetime', 'runtime_versions' => 'array', 'desired_runtime_versions' => 'array', 'runtime_versions_reported_at' => 'immutable_datetime', 'cell_slot_count' => 'integer', 'bootstrap_consumed_at' => 'immutable_datetime', 'bootstrap_expires_at' => 'immutable_datetime', 'identity_revoked_at' => 'immutable_datetime', 'identity_certificate_expires_at' => 'immutable_datetime', 'pending_identity_certificate_expires_at' => 'immutable_datetime', 'reported_identity_expires_at' => 'immutable_datetime', 'registered_at' => 'immutable_datetime', 'last_heartbeat_at' => 'immutable_datetime'];
    }
}
