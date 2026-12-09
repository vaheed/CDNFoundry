<?php

namespace App\Models;

use App\Enums\DomainLifecycleState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class EdgePool extends Model
{
    protected $guarded = [];

    // Retained only for mixed-version database compatibility during contract.
    protected $hidden = ['waf_canary_state'];

    /** @return HasMany<EdgeCell, $this> */
    public function cells(): HasMany
    {
        return $this->hasMany(EdgeCell::class);
    }

    public function endpoints(): HasMany
    {
        return $this->hasMany(EdgePoolEndpoint::class);
    }

    /**
     * Why a change may not remove a capability, or null when it may.
     *
     * @param  array<string, mixed>  $changes
     * @return array{field: string, code: string, domains: int, message: string}|null
     */
    public function capabilityRefusal(array $changes): ?array
    {
        $capabilities = [
            'waf_capable' => ['waf_capability_in_use', 'managed WAF'],
            'upload_scan_capable' => ['upload_scan_capability_in_use', 'upload scanning'],
        ];
        foreach ($capabilities as $field => [$code, $label]) {
            if ($this->{$field} && array_key_exists($field, $changes) && ! $changes[$field] && ($domains = $this->dependentDomains($field)->count()) > 0) {
                return ['field' => $field, 'code' => $code, 'domains' => $domains,
                    'message' => "{$domains} domain(s) use {$label} and no other pool can host them. Turn it off for them or add a shared pool that offers it first."];
            }
        }

        return null;
    }

    /** @return array{reported: int, total: int, versions: list<string>} */
    public function ipListVersionSummary(): array
    {
        $reported = $total = 0;
        $versions = [];
        foreach ($this->cells as $cell) {
            if ($cell->status === 'stopped') {
                continue;
            }
            $total++;
            if (($version = $cell->ipListVersion()) !== null) {
                $reported++;
                $versions[$version] = true;
                ksort($versions);
                $versions = array_slice($versions, 0, 3, true);
            }
        }

        return ['reported' => $reported, 'total' => $total, 'versions' => array_keys($versions)];
    }

    /** The pool that serves proxied names before a domain has an active placement. */
    public static function defaultShared(): ?self
    {
        return static::query()->where('enabled', true)->where('withdrawn', false)->where('kind', 'shared')->orderBy('id')->first();
    }

    /**
     * Proxied domains a change to this pool can reach: those placed on it, and those still
     * without a placement that automatic placement could put here.
     *
     * @return Builder<Domain>
     */
    public function affectedDomains(): Builder
    {
        $acceptsNew = $this->enabled && ! $this->withdrawn && $this->kind === 'shared';

        return self::proxiedDomains()->where(function (Builder $query) use ($acceptsNew): void {
            $query->whereHas('edgePlacement', fn (Builder $placement) => $placement->where('active_pool_id', $this->id)->orWhere('target_pool_id', $this->id));
            if ($acceptsNew) {
                $query->orWhere(fn (Builder $unplaced) => $unplaced->whereDoesntHave('edgePlacement')
                    ->when(! $this->waf_capable, fn (Builder $domains) => $domains->where('waf_profile', 'off'))
                    ->when(! $this->upload_scan_capable, fn (Builder $domains) => self::whereUploadScanning($domains, false)));
            }
        });
    }

    /**
     * Proxied domains using a capability that no pool could host if this one stopped offering it.
     *
     * @param  'waf_capable'|'upload_scan_capable'  $capability
     * @return Builder<Domain>
     */
    public function dependentDomains(string $capability): Builder
    {
        $others = self::query()->whereKeyNot($this->id)->where('enabled', true)->where('withdrawn', false)->where($capability, true);
        $domains = $capability === 'waf_capable' ? self::proxiedDomains()->where('waf_profile', '!=', 'off')
            : self::whereUploadScanning(self::proxiedDomains(), true);
        if ((clone $others)->where('kind', 'shared')->exists()) {
            return $domains->whereRaw('1 = 0');
        }
        $otherIds = $others->pluck('id')->all();

        return $domains->where(function (Builder $query) use ($otherIds): void {
            $query->whereHas('edgePlacement', fn (Builder $placement) => $placement->whereRaw('COALESCE(target_pool_id, active_pool_id) = ?', [$this->id]));
            if ($this->kind === 'shared') {
                $query->orWhereDoesntHave('edgePlacement', fn (Builder $placement) => $placement->whereIn(DB::raw('COALESCE(target_pool_id, active_pool_id)'), $otherIds));
            }
        });
    }

    /**
     * Whether a domain that turns a capability on could be placed: on a shared pool, or on the pool it already uses.
     *
     * @param  'waf_capable'|'upload_scan_capable'  $capability
     */
    public static function canHost(Domain $domain, string $capability): bool
    {
        $placement = DomainEdgePlacement::query()->where('domain_id', $domain->id)->first();
        $current = $placement === null ? null : ($placement->target_pool_id ?? $placement->active_pool_id);

        return self::query()->where('enabled', true)->where('withdrawn', false)->where($capability, true)
            ->where(fn (Builder $query) => $query->where('kind', 'shared')->when($current !== null, fn (Builder $pool) => $pool->orWhere('id', $current)))
            ->exists();
    }

    /**
     * @param  Builder<Domain>  $domains
     * @return Builder<Domain>
     */
    private static function whereUploadScanning(Builder $domains, bool $on): Builder
    {
        return $on ? $domains->whereIn('safe_upload->mode', ['observe', 'block'])
            : $domains->where(fn (Builder $query) => $query->whereNull('safe_upload')->orWhere('safe_upload->mode', 'off'));
    }

    /** @return Builder<Domain> */
    private static function proxiedDomains(): Builder
    {
        return Domain::query()->where('lifecycle_state', '!=', DomainLifecycleState::Deprovisioning->value)
            ->whereHas('dnsRecords', fn (Builder $query) => $query->where('mode', 'proxied'));
    }

    public function isReady(): bool
    {
        $cells = $this->cells()->whereHas('edge', fn ($query) => $query->where('enabled', true)->where('drained', false))
            ->get(['edge_id', 'status', 'drained']);

        return $cells->isNotEmpty() && $cells->groupBy('edge_id')->every(fn ($edgeCells): bool => $edgeCells->where('drained', false)->where('status', 'ready')->count() >= $this->minimum_ready_cells
        );
    }

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'withdrawn' => 'boolean', 'dns_fail_static' => 'boolean', 'waf_capable' => 'boolean', 'upload_scan_capable' => 'boolean', 'minimum_ready_cells' => 'integer', 'replicas_per_edge' => 'integer', 'maximum_domains_per_cell' => 'integer'];
    }

    public function isSimpleAnycast(): bool
    {
        return $this->routing_mode === 'simple_anycast';
    }

    public function routingStatus(): string
    {
        if ($this->withdrawn) {
            return 'withdrawn';
        }
        if (! $this->enabled) {
            return 'disabled';
        }
        $endpoints = $this->endpoints()->with(['edge', 'pool'])->get();
        if ($endpoints->isEmpty() || $endpoints->every(fn (EdgePoolEndpoint $endpoint): bool => ! $endpoint->isReady())) {
            return 'unavailable';
        }

        return $endpoints->every(fn (EdgePoolEndpoint $endpoint): bool => $endpoint->isReady()) ? 'ready' : 'degraded';
    }
}
