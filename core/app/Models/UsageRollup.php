<?php

namespace App\Models;

use App\Models\Concerns\StoredInUsageDatabase;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $counted_requests
 * @property int $counted_bytes_in
 * @property int $counted_bytes_out
 * @property int $counted_cache_hits
 * @property int $counted_cache_bytes
 * @property int $counted_origin_requests
 * @property int $counted_mitigations
 * @property string|null $counter_state
 * @property array<string, mixed>|null $reconciliation
 */
#[Fillable(['domain_id', 'interval_start', 'interval_end', 'granularity', 'requests', 'bytes_in', 'bytes_out', 'cache_hits', 'dns_queries', 'status', 'source_finalized_at', 'domain_name', 'owner_user_ids', 'corrections', 'counted_requests', 'counted_bytes_in', 'counted_bytes_out', 'counted_cache_hits', 'counted_cache_bytes', 'counted_origin_requests', 'counted_mitigations', 'counter_state', 'reconciliation'])]
class UsageRollup extends Model
{
    use StoredInUsageDatabase;

    /**
     * The one word a usage interval shows, and why. The word follows what the two measurements proved, never a color alone.
     *
     * @return array{label: string, tone: string, title: string|null}
     */
    public function stateBadge(): array
    {
        $reconciliation = is_array($this->reconciliation) ? ($this->reconciliation['state'] ?? null) : null;

        return match (true) {
            $this->status === 'corrected' => ['label' => 'Corrected', 'tone' => 'warning', 'title' => 'A late report changed this interval'],
            $reconciliation === 'disagreed' => ['label' => 'Differs', 'tone' => 'warning', 'title' => 'Cell counters and analytics differ by more than 1 percent'],
            $this->status === 'reconciled' => ['label' => 'Reconciled', 'tone' => 'success', 'title' => 'Cell counters and analytics agree'],
            $reconciliation === 'counted' => ['label' => 'Counted', 'tone' => 'info', 'title' => 'Analytics had nothing for this interval, so the values are the cell counters'],
            default => ['label' => 'Finalized', 'tone' => 'success', 'title' => null],
        };
    }

    /**
     * What the cell counters proved for the hourly rows of a range: hours they covered completely or only in part, and how many
     * intervals agree with, differ from, or were supplied instead of the analytics values. Null when no counter reached the range.
     *
     * @param  list<int>|null  $domainIds
     * @return array{covered: int, partial: int, agreed: int, differ: int, counted: int}|null
     */
    public static function counterSummary(CarbonInterface $from, CarbonInterface $to, ?array $domainIds = null): ?array
    {
        $rows = static fn () => self::query()->where('granularity', 'hour')->where('interval_start', '>=', $from)->where('interval_start', '<', $to)
            ->when($domainIds !== null, fn ($query) => $query->whereIn('domain_id', $domainIds === [] ? [0] : $domainIds));
        $hours = $rows()->whereNotNull('counter_state')->selectRaw('counter_state, count(distinct interval_start) as total')->groupBy('counter_state')->pluck('total', 'counter_state');
        if ($hours->isEmpty()) {
            return null;
        }
        $state = static fn (string $name): int => $rows()->where('reconciliation->state', $name)->count();

        return ['covered' => (int) ($hours['complete'] ?? 0), 'partial' => (int) ($hours['partial'] ?? 0), 'agreed' => $state('agreed'), 'differ' => $state('disagreed'), 'counted' => $state('counted')];
    }

    /** The domain lives on the control database. A plain belongsTo would inherit this model's usage connection, so the query is built on the domain's own. */
    public function domain(): BelongsTo
    {
        return new BelongsTo(Domain::query(), $this, 'domain_id', 'id', 'domain');
    }

    protected function casts(): array
    {
        return ['interval_start' => 'immutable_datetime', 'interval_end' => 'immutable_datetime', 'source_finalized_at' => 'immutable_datetime', 'owner_user_ids' => 'array', 'corrections' => 'array', 'reconciliation' => 'array'];
    }
}
