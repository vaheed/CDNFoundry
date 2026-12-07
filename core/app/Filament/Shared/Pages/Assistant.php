<?php

namespace App\Filament\Shared\Pages;

use App\Ai\AssistantContentGuard;
use App\Ai\AssistantConversations;
use App\Ai\AssistantDomainChanges;
use App\Ai\AssistantQuestionIntent;
use App\Ai\AssistantScope;
use App\Ai\PlatformAssistant;
use App\Enums\AssistantTopic;
use App\Enums\DomainLifecycleState;
use App\Models\AssistantConversation;
use App\Models\AssistantSetting;
use App\Models\CachePurge;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\User;
use App\Support\AssistantReplyMarkup;
use App\Support\Impersonation;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Ai\Tools\Request as ToolRequest;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class Assistant extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-sparkle';

    protected static string|\UnitEnum|null $navigationGroup = 'Account';

    protected static ?string $title = 'Assistant';

    protected string $view = 'filament.shared.pages.assistant';

    #[Locked]
    public ?int $domainId = null;

    #[Locked]
    public ?string $conversationId = null;

    #[Locked]
    public string $requestId;

    /** @var array{token: string, from: int, to: int}|null */
    #[Locked]
    public ?array $purgePreview = null;

    #[Locked]
    public ?string $purgeId = null;

    /** @var array{token: string, prefix: string, position: int}|null */
    #[Locked]
    public ?array $rulePreview = null;

    #[Locked]
    public ?string $ruleOperationId = null;

    public string $prefix = '';

    public string $topic = 'documentation';

    public string $question = '';

    public static function canAccess(): bool
    {
        $actor = Filament::auth()->user();

        return config('assistant.panel_conversations') === true && $actor instanceof User
            && Impersonation::impersonatorId() === null
            && AssistantSetting::query()->find(AssistantSetting::ID)?->permits($actor) === true;
    }

    public function mount(): void
    {
        $this->requestId = (string) Str::uuid();
        $domain = request()->query('domain');
        if ($domain !== null) {
            abort_unless(is_string($domain) && ctype_digit($domain), 404);
            $record = Domain::query()->findOrFail($domain);
            AssistantScope::forPanelUser($this->actor(), $record);
            $this->domainId = $record->id;
            $this->topic = AssistantTopic::Domain->value;
        }
    }

    public function selectConversation(string $id): void
    {
        $conversation = $this->conversation($id);
        $this->continueWith($conversation->domain_id, $conversation->id);
    }

    public function newConversation(): void
    {
        $this->actor();
        $this->continueWith($this->domainId);
    }

    public function selectDomain(string $id): void
    {
        if ($id === '') {
            $this->continueWith(null);

            return;
        }

        abort_unless(ctype_digit($id), 404);
        $domain = Domain::query()->findOrFail((int) $id);
        AssistantScope::forPanelUser($this->actor(), $domain);
        $this->continueWith($domain->id);
    }

    public function send(AssistantConversations $conversations): void
    {
        $actor = $this->actor();
        $topic = AssistantTopic::tryFrom($this->topic);
        $topics = $this->topicChoices();
        if ($topic === null || ! array_key_exists($this->topic, $topics)) {
            $this->addError('topic', __('Choose an available topic.'));

            return;
        }
        $this->validate(['question' => ['required', 'string', 'max:240']]);
        $question = trim($this->question);
        $domain = $this->domain();
        $intent = AssistantQuestionIntent::from($question);
        if ($topic !== AssistantTopic::Documentation || $intent['domain_diagnostic']) {
            $names = AssistantContentGuard::namedDomains($question);
            if ($names !== []) {
                $target = count($names) === 1 ? $this->namedDomain($actor, $domain, $names[0]) : null;
                if ($target === null || Gate::forUser($actor)->denies('view', $target)) {
                    $this->addError('question', __('Choose one domain you can access, then ask again.'));

                    return;
                }
                $domain = $target;
                $topic = $topic === AssistantTopic::Traffic || $intent['domain_traffic'] ? AssistantTopic::Traffic : AssistantTopic::Domain;
            }
        }

        if ($intent['certificate_expiry'] && $domain !== null) {
            $topic = AssistantTopic::Domain;
        } elseif ($intent['certificate_expiry'] && $topic === AssistantTopic::Platform) {
            $this->addError('question', __('Choose a domain to check its certificate expiry.'));

            return;
        }

        if (! AssistantContentGuard::allowsQuestion($topic, $question)) {
            $alternative = AssistantContentGuard::suggestedTopic($question, array_map(AssistantTopic::from(...), array_keys($topics)));
            $this->addError('question', $alternative !== null
                ? __('Choose :topic for this question.', ['topic' => $topics[$alternative->value]])
                : __('Try a question about this topic, such as “:example”', ['example' => $topic->exampleQuestion()]));

            return;
        }

        try {
            if ($this->domainId !== $domain?->id) {
                AssistantScope::forPanelUser($actor, $domain);
                $this->continueWith($domain?->id);
                $this->question = $question;
            }
            $this->topic = $topic->value;
            $conversation = $this->conversationId === null
                ? $conversations->start($actor, $domain) : $this->conversation($this->conversationId);
            $this->conversationId = $conversation->id;
            $conversations->send($actor, $conversation, $topic, $question, $this->requestId);
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [409, 429], true)) {
                throw $exception;
            }
            $this->addError('question', $exception->getStatusCode() === 429
                ? __('The assistant is at capacity. Try again later.')
                : __('Wait for your current reply or delete a conversation to make room.'));

            return;
        }

        $this->requestId = (string) Str::uuid();
        $this->reset('question');
        $this->dispatch('assistant-scroll-to-latest');
    }

    public function useExample(): void
    {
        $topic = AssistantTopic::tryFrom($this->topic);
        abort_unless($topic !== null && array_key_exists($this->topic, $this->topicChoices()), 403);

        $this->question = $topic->exampleQuestion();
        $this->resetValidation('question');
        $this->dispatch('assistant-focus-question');
    }

    public function editFailedQuestion(string $id): void
    {
        abort_if($this->conversationId === null || ! Str::isUuid($id), 404);
        $turn = $this->conversation($this->conversationId)->turns()->where('status', 'failed')->findOrFail($id);
        abort_unless(array_key_exists($turn->topic->value, $this->topicChoices()), 403);

        $this->topic = $turn->topic->value;
        $this->question = $turn->question;
        $this->resetValidation();
        $this->dispatch('assistant-focus-question');
    }

    public function streamReply(string $id): void
    {
        abort_if($this->conversationId === null || ! Str::isUuid($id), 404);
        $turn = $this->conversation($this->conversationId)->turns()->findOrFail($id, ['status', 'answer']);
        if ($turn->status !== 'succeeded' || ! is_string($turn->answer) || ! AssistantContentGuard::allowsAnswer($turn->answer)) {
            return;
        }

        $this->stream(to: 'assistant-reply-'.$id, content: AssistantReplyMarkup::render($turn->answer)->toHtml(), replace: true);
    }

    public function cancelReply(string $id, AssistantConversations $conversations): void
    {
        abort_if($this->conversationId === null, 404);
        $conversations->cancel($this->actor(), $this->conversation($this->conversationId), $id);
    }

    public function deleteConversation(AssistantConversations $conversations): void
    {
        abort_if($this->conversationId === null, 404);
        $conversations->delete($this->actor(), $this->conversation($this->conversationId));
        $this->continueWith($this->domainId);
    }

    public function previewPurge(AssistantDomainChanges $changes): void
    {
        $domain = $this->domain();
        abort_if($domain === null, 404);
        $this->purgePreview = $changes->previewPurge($this->actor(), $domain);
        $this->resetValidation('purge');
    }

    public function dismissPurge(): void
    {
        $this->purgePreview = null;
        $this->resetValidation('purge');
    }

    public function confirmPurge(AssistantDomainChanges $changes): void
    {
        $domain = $this->domain();
        abort_if($domain === null || $this->purgePreview === null, 404);
        try {
            $purge = $changes->confirmPurge($this->actor(), $domain, $this->purgePreview['token'], request()->ip());
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }
            $this->dismissPurge();
            $this->addError('purge', __('The domain changed or the preview expired. Preview the purge again.'));

            return;
        }

        $this->purgeId = $purge->id;
        $this->dismissPurge();
    }

    public function previewMonitorRule(AssistantDomainChanges $changes): void
    {
        $domain = $this->domain();
        abort_if($domain === null, 404);
        $this->rulePreview = null;
        $this->rulePreview = $changes->previewMonitorRule($this->actor(), $domain, trim($this->prefix));
        $this->resetValidation('prefix');
    }

    public function dismissRule(): void
    {
        $this->rulePreview = null;
        $this->resetValidation('prefix');
    }

    public function confirmMonitorRule(AssistantDomainChanges $changes): void
    {
        $domain = $this->domain();
        abort_if($domain === null || $this->rulePreview === null, 404);
        try {
            $operation = $changes->confirmMonitorRule($this->actor(), $domain, $this->rulePreview['token'], request()->ip());
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }
            $this->dismissRule();
            $this->addError('prefix', __('The domain changed, the rule limit was reached, or the preview expired.'));

            return;
        }

        $this->ruleOperationId = $operation->id;
        $this->reset('prefix');
        $this->dismissRule();
    }

    protected function getViewData(): array
    {
        $actor = $this->actor();
        $service = app(AssistantConversations::class);
        $history = $this->conversationId === null ? [] : $service->history($actor, $this->conversation($this->conversationId));
        $domain = $this->domain();
        $purge = $this->purgeId === null || $domain === null ? null : CachePurge::query()
            ->where('domain_id', $domain->id)->where('requested_by', $actor->id)->find($this->purgeId);
        $ruleOperation = $this->ruleOperationId === null || $domain === null ? null : Operation::query()
            ->where('domain_id', $domain->id)->where('type', 'edge.domain_reconcile')->find($this->ruleOperationId);

        return [
            'domain' => $domain,
            'advisories' => $this->advisories($actor, $domain),
            'canPreviewChanges' => $domain?->isVerified() && $domain->lifecycle_state === DomainLifecycleState::Active,
            'purge' => $purge,
            'ruleOperation' => $ruleOperation,
            'conversations' => $service->recent($actor),
            'history' => $history,
            'pending' => collect($history)->contains(fn ($turn): bool => in_array($turn->status, ['pending', 'running'], true)),
            'topics' => $this->topicChoices(),
            'availableDomains' => $domain === null ? Domain::query()
                ->when(! $actor->isAdmin(), fn ($query) => $query->whereHas('users', fn ($users) => $users->whereKey($actor->id)))
                ->orderBy('name')->limit(25)->get(['id', 'name']) : collect(),
            'questionExample' => AssistantTopic::tryFrom($this->topic)?->exampleQuestion(),
        ];
    }

    private function actor(): User
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User && self::canAccess(), 403);

        return $actor;
    }

    /** @return list<string> */
    private function advisories(User $actor, ?Domain $domain): array
    {
        $topic = $domain === null ? AssistantTopic::Platform : AssistantTopic::Domain;
        $tool = PlatformAssistant::forPanelUser($actor, $domain)->toolFor($topic);
        $data = json_decode($tool?->handle(new ToolRequest) ?? '{}', true);
        if (($data['availability'] ?? null) !== 'available') {
            return [];
        }

        if ($topic === AssistantTopic::Platform) {
            $groups = array_keys(array_filter($data['groups'], fn (string $status): bool => in_array($status, ['degraded', 'outage'], true)));

            $messages = $groups === [] ? [] : [__('Published platform health reports a problem with :groups.', ['groups' => implode(', ', $groups)])];
            $pressuredCells = $data['operational_details']['counts']['edge_capacity']['pressured_cells'] ?? 0;
            if ($pressuredCells > 0) {
                $messages[] = trans_choice('Capacity pressure was reported in :count edge cell.|Capacity pressure was reported in :count edge cells.', $pressuredCells);
            }
            $reportPeriod = $data['latest_operations_report']['period'] ?? null;
            if ($reportPeriod !== null) {
                $messages[] = __('An operations report is available for :period.', ['period' => $reportPeriod]);
            }

            return $messages;
        }

        $messages = [
            'origin_needs_attention' => __('Recent origin health signals show a problem.'),
            'active_certificate_expired' => __('The active TLS certificate has expired.'),
            'active_certificate_expiring' => __('The active TLS certificate is approaching expiry.'),
            'cache_policy_review' => __('Caching is disabled. Review whether eligible proxied routes could benefit from caching.'),
            'security_state_active' => __('This domain is outside its normal security state.'),
        ];

        return array_values(array_intersect_key($messages, array_flip($data['conditions'])));
    }

    private function namedDomain(User $actor, ?Domain $selected, string $name): ?Domain
    {
        if ($selected?->name === $name) {
            return $selected;
        }

        $candidates = Domain::query()->where('name', $name)
            ->when(! $actor->isAdmin(), fn ($query) => $query->whereHas('users', fn ($users) => $users->whereKey($actor->id)))
            ->orderByRaw('CASE WHEN lifecycle_state = ? THEN 0 ELSE 1 END', [DomainLifecycleState::Active->value])
            ->limit(2)->get();
        $target = $candidates->first();

        return $candidates->count() === 1 || $target?->lifecycle_state === DomainLifecycleState::Active ? $target : null;
    }

    private function domain(): ?Domain
    {
        if ($this->domainId === null) {
            return null;
        }
        $domain = Domain::query()->findOrFail($this->domainId);
        AssistantScope::forPanelUser($this->actor(), $domain);

        return $domain;
    }

    private function conversation(string $id): AssistantConversation
    {
        $actor = $this->actor();
        abort_unless(Str::isUuid($id), 404);
        $conversation = AssistantConversation::query()->where('actor_id', $actor->id)->where('administrator', $actor->isAdmin())->findOrFail($id);
        abort_unless(AssistantScope::fromConversation($conversation)->isCurrent(), 404);

        return $conversation;
    }

    private function continueWith(?int $domainId, ?string $conversationId = null): void
    {
        $this->domainId = $domainId;
        $this->conversationId = $conversationId;
        $this->topic = $domainId === null ? AssistantTopic::Documentation->value : AssistantTopic::Domain->value;
        $this->requestId = (string) Str::uuid();
        $this->purgePreview = null;
        $this->purgeId = null;
        $this->rulePreview = null;
        $this->ruleOperationId = null;
        $this->reset('question', 'prefix');
        $this->resetValidation();
    }

    /** @return array<string, string> */
    private function topicChoices(): array
    {
        $scope = AssistantScope::forPanelUser($this->actor(), $this->domain());
        $topics = [
            'documentation' => __('Documentation'), 'domain' => __('Domain health'),
            'traffic' => __('Domain traffic'), 'platform' => __('Platform health'),
        ];

        return array_filter($topics, fn (string $topic): bool => $scope->allows(AssistantTopic::from($topic)), ARRAY_FILTER_USE_KEY);
    }
}
