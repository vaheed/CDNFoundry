<?php

namespace App\Models;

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
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    protected function casts(): array
    {
        return ['interval_start' => 'immutable_datetime', 'interval_end' => 'immutable_datetime', 'source_finalized_at' => 'immutable_datetime', 'owner_user_ids' => 'array', 'corrections' => 'array', 'reconciliation' => 'array'];
    }
}
