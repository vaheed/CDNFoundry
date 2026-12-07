<?php

namespace App\Models;

use App\Enums\AssistantTopic;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property AssistantTopic $topic */
class AssistantTurn extends Model
{
    use HasUuids;

    protected $fillable = ['operation_id', 'request_id', 'provider_revision', 'topic', 'status', 'question', 'answer', 'error', 'finished_at'];

    protected $hidden = ['question', 'answer'];

    protected function casts(): array
    {
        return [
            'topic' => AssistantTopic::class, 'question' => 'encrypted', 'answer' => 'encrypted',
            'provider_revision' => 'integer', 'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AssistantConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'assistant_conversation_id');
    }

    /** Finish a locked turn and its content-free operation in the same transaction. */
    public function finish(string $status, ?string $answer = null, ?string $error = null): void
    {
        $finishedAt = now();
        $this->update(['status' => $status, 'answer' => $answer, 'error' => $error, 'finished_at' => $finishedAt]);
        if ($this->operation_id !== null) {
            Operation::query()->whereKey($this->operation_id)->whereIn('status', ['pending', 'running'])->update([
                'status' => $status === 'succeeded' ? 'succeeded' : 'failed', 'error' => $error, 'finished_at' => $finishedAt,
            ]);
        }
    }
}
