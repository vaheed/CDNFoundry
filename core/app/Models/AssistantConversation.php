<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssistantConversation extends Model
{
    use HasUuids;

    protected $fillable = ['actor_id', 'domain_id', 'administrator'];

    protected function casts(): array
    {
        return ['administrator' => 'boolean'];
    }

    /** @return HasMany<AssistantTurn, $this> */
    public function turns(): HasMany
    {
        return $this->hasMany(AssistantTurn::class);
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
