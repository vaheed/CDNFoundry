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
                    ->when(! $this->waf_capable, fn (Builder $domains) => $domains->where('waf_profile', 'off')));
            }
        });
    }

    /**
     * Proxied domains with managed WAF on that no pool could host if this one stopped offering it.
     *
     * @return Builder<Domain>
     */
    public function wafDependentDomains(): Builder
    {
        $others = self::query()->whereKeyNot($this->id)->where('enabled', true)->where('withdrawn', false)->where('waf_capable', true);
        $domains = self::proxiedDomains()->where('waf_profile', '!=', 'off');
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
        return ['enabled' => 'boolean', 'withdrawn' => 'boolean', 'dns_fail_static' => 'boolean', 'waf_capable' => 'boolean', 'minimum_ready_cells' => 'integer', 'replicas_per_edge' => 'integer', 'maximum_domains_per_cell' => 'integer'];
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
