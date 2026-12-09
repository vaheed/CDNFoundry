<?php

namespace App\Ai;

use App\Enums\AssistantTopic;
use App\Jobs\GenerateAssistantReply;
use App\Models\AssistantConversation;
use App\Models\AssistantSetting;
use App\Models\AssistantTurn;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AssistantConversations
{
    public const CONVERSATION_LIMIT = 20;

    public const TURN_LIMIT = 12;

    public function start(User $actor, ?Domain $domain = null): AssistantConversation
    {
        $scope = AssistantScope::forPanelUser($actor, $domain);

        return DB::transaction(function () use ($scope): AssistantConversation {
            $actor = User::query()->lockForUpdate()->findOrFail($scope->actorId);
            abort_unless($scope->isCurrent() && AssistantSetting::query()->find(AssistantSetting::ID)?->permits($actor), 403);
            abort_if(AssistantConversation::query()->where('actor_id', $actor->id)->count() >= self::CONVERSATION_LIMIT, 409);

            return AssistantConversation::query()->create([
                'actor_id' => $actor->id, 'administrator' => $scope->administrator, 'domain_id' => $scope->domainId,
            ]);
        });
    }

    /** @return list<AssistantConversation> */
    public function recent(User $actor): array
    {
        $scope = AssistantScope::forPanelUser($actor);
        abort_unless($scope->actor() !== null, 403);

        $conversations = AssistantConversation::query()->with('domain:id,name')->where('actor_id', $actor->id)->where('administrator', $scope->administrator)
            ->where(function ($query) use ($scope): void {
                $query->whereNull('domain_id')->orWhereHas('domain', function ($domain) use ($scope): void {
                    if (! $scope->administrator) {
                        $domain->whereHas('users', fn ($users) => $users->whereKey($scope->actorId));
                    }
                });
            })->orderByDesc('updated_at')->orderByDesc('id')->limit(self::CONVERSATION_LIMIT)->get()->all();

        // The first question names a conversation in the history list. One bounded query, no per-row lookups.
        $first = AssistantTurn::query()->whereIn('assistant_conversation_id', collect($conversations)->pluck('id')->all())
            ->orderBy('created_at')->orderBy('id')->get(['id', 'assistant_conversation_id', 'question'])->unique('assistant_conversation_id');
        foreach ($conversations as $conversation) {
            $conversation->setRelation('firstTurn', $first->firstWhere('assistant_conversation_id', $conversation->id));
        }

        return $conversations;
    }

    public function send(User $actor, AssistantConversation $conversation, AssistantTopic $topic, string $question, string $requestId): AssistantTurn
    {
        $this->authorize($actor, $conversation);
        $question = trim($question);
        Validator::validate(['question' => $question, 'request_id' => $requestId], [
            'question' => ['required', 'string', 'max:240'], 'request_id' => ['required', 'uuid'],
        ]);
        $requestId = strtolower($requestId);
        if (! AssistantContentGuard::allowsQuestion($topic, $question)) {
            throw ValidationException::withMessages(['question' => __('Ask a CDNFoundry question for the selected topic.')]);
        }

        [$turn, $dispatch] = DB::transaction(function () use ($actor, $conversation, $topic, $question, $requestId): array {
            $setting = AssistantSetting::query()->lockForUpdate()->findOrFail(AssistantSetting::ID);
            $conversation = AssistantConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $scope = $this->authorize($actor, $conversation);
            $current = $scope->actor();
            abort_unless($current !== null && $scope->allows($topic) && $setting->permits($current), 403);
            if (! $scope->matchesQuestionDomain($topic, $question)) {
                throw ValidationException::withMessages(['question' => __('Select the domain named in your question.')]);
            }
            $existing = $conversation->turns()->where('request_id', $requestId)->first();
            if ($existing !== null) {
                abort_if($existing->topic !== $topic || ! hash_equals($existing->question, $question), 409);

                return [$existing, false];
            }

            $pending = AssistantTurn::query()->whereIn('status', ['pending', 'running'])->where('created_at', '>', now()->subMinutes(2));
            abort_if((clone $pending)->whereHas('conversation', fn ($query) => $query->where('actor_id', $actor->id))->exists(), 409);
            abort_if($pending->count() >= 10 || ! AssistantBudget::allows($setting, $actor->id, AssistantBudget::REPLY_TOKENS), 429);
            abort_if($conversation->turns()->count() >= self::TURN_LIMIT, 409);

            $operation = Operation::query()->create([
                'type' => AssistantBudget::REPLY, 'status' => 'pending', 'actor_id' => $actor->id,
                'input' => ['revision' => $setting->revision],
            ]);
            $turn = $conversation->turns()->create([
                'operation_id' => $operation->id, 'request_id' => $requestId, 'provider_revision' => $setting->revision,
                'topic' => $topic, 'status' => 'pending', 'question' => $question,
            ]);
            $conversation->touch();

            return [$turn, true];
        });

        if ($dispatch) {
            try {
                GenerateAssistantReply::dispatch($turn->id);
            } catch (Throwable) {
                DB::transaction(function () use ($turn): void {
                    $current = AssistantTurn::query()->lockForUpdate()->find($turn->id);
                    if ($current?->status === 'pending') {
                        $current->finish('failed', error: 'assistant_queue_unavailable');
                    }
                });
                $turn->refresh();
            }
        }

        return $turn;
    }

    /** @return list<AssistantTurn> */
    public function history(User $actor, AssistantConversation $conversation): array
    {
        $this->authorize($actor, $conversation);

        return $conversation->turns()->orderBy('created_at')->orderBy('id')->limit(self::TURN_LIMIT)->get()->all();
    }

    public function cancel(User $actor, AssistantConversation $conversation, string $turnId): void
    {
        $this->authorize($actor, $conversation);
        abort_unless(Str::isUuid($turnId), 404);
        DB::transaction(function () use ($actor, $conversation, $turnId): void {
            $this->authorize($actor, $conversation);
            $turn = $conversation->turns()->lockForUpdate()->findOrFail($turnId);
            if (in_array($turn->status, ['pending', 'running'], true)) {
                $turn->finish('cancelled', error: 'assistant_cancelled');
            }
        });
    }

    public function delete(User $actor, AssistantConversation $conversation): void
    {
        $this->authorize($actor, $conversation);
        DB::transaction(function () use ($actor, $conversation): void {
            $this->authorize($actor, $conversation);
            $conversation = AssistantConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            foreach ($conversation->turns()->whereIn('status', ['pending', 'running'])->lockForUpdate()->get() as $turn) {
                $turn->finish('cancelled', error: 'assistant_cancelled');
            }
            $conversation->delete();
        });
    }

    private function authorize(User $actor, AssistantConversation $conversation): AssistantScope
    {
        AssistantScope::forPanelUser($actor);
        $scope = AssistantScope::fromConversation($conversation);
        abort_unless($scope->actorId === $actor->id && $scope->isCurrent(), 404);

        return $scope;
    }
}
