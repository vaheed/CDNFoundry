<?php

namespace App\Models;

use App\Models\Concerns\StoredInUsageDatabase;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['edge_id', 'kind', 'name', 'generation', 'last_contiguous_sequence', 'highest_sequence', 'first_bucket_start', 'through', 'open_gaps', 'lost_intervals', 'closed_at', 'last_report_at'])]
class UsageCounterProducer extends Model
{
    use StoredInUsageDatabase;

    public const BUCKET_SECONDS = 300;

    protected function casts(): array
    {
        return [
            'first_bucket_start' => 'immutable_datetime', 'through' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'last_report_at' => 'immutable_datetime',
            'open_gaps' => 'array', 'lost_intervals' => 'array',
        ];
    }
}
