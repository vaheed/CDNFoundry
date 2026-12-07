<x-filament-panels::page>
    <div class="grid items-start gap-4 lg:grid-cols-[16rem_minmax(0,1fr)]" @if (in_array($purge?->status, ['pending', 'running'], true) || in_array($ruleOperation?->status, ['pending', 'running'], true)) wire:poll.3s.visible @endif>
        <x-filament::section :heading="__('Conversations')" compact>
            <div class="flex flex-col items-start gap-3">
                <x-filament::button color="gray" icon="phosphor-plus" wire:click="newConversation">
                    {{ __('New conversation') }}
                </x-filament::button>

                @foreach ($conversations as $conversation)
                    <div class="w-full space-y-1" wire:key="conversation-{{ $conversation->id }}">
                        <x-filament::button
                            :color="$this->conversationId === $conversation->id ? 'primary' : 'gray'"
                            :aria-pressed="$this->conversationId === $conversation->id ? 'true' : 'false'"
                            outlined
                            wire:click="selectConversation('{{ $conversation->id }}')"
                            class="max-w-full break-all"
                        >
                            {{ $conversation->domain?->name ?? __('General') }}
                        </x-filament::button>
                        <time class="block text-xs text-gray-700 dark:text-gray-300" datetime="{{ $conversation->updated_at?->toIso8601String() }}">
                            {{ $conversation->updated_at?->translatedFormat('M j, H:i') }}
                        </time>
                    </div>
                @endforeach
                @if ($this->conversationId !== null)
                    <x-filament::button color="danger" outlined size="sm" wire:click="deleteConversation" wire:confirm="{{ __('Delete this conversation and all its replies?') }}">
                        {{ __('Delete conversation') }}
                    </x-filament::button>
                @endif
            </div>
        </x-filament::section>

        <x-filament::section :heading="$domain?->name ?? __('General conversation')">
            <div class="space-y-5">
                @if ($advisories !== [])
                    <ul aria-label="{{ __('Current conditions') }}" class="list-disc space-y-1 ps-4 text-sm">
                        @foreach ($advisories as $advisory)
                            <li>{{ $advisory }}</li>
                        @endforeach
                    </ul>
                @endif
                <div
                    wire:key="assistant-transcript-{{ $this->conversationId ?? 'new' }}"
                    role="region"
                    aria-label="{{ __('Conversation transcript') }}"
                    tabindex="0"
                    x-data
                    x-init="$nextTick(() => { $el.scrollTop = $el.scrollHeight })"
                    x-on:assistant-scroll-to-latest.window="$nextTick(() => { $el.scrollTop = $el.scrollHeight })"
                    class="max-h-[min(48dvh,28rem)] min-w-0 overflow-y-auto pe-2"
                >
                    @if ($history === [])
                        <p class="py-3 text-sm text-gray-600 dark:text-gray-400">{{ __('Choose a topic and ask about your CDN. Use the example if you are unsure where to start.') }}</p>
                    @else
                        <ol class="space-y-6" aria-live="polite">
                            @foreach ($history as $turn)
                                <li wire:key="turn-{{ $turn->id }}" class="space-y-4 pb-2">
                                    <div class="ms-auto w-fit max-w-[85%] rounded-lg bg-gray-100 px-4 py-2 dark:bg-white/10">
                                        <p class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('You') }}</p>
                                        <p dir="auto" class="whitespace-pre-wrap break-words">{{ $turn->question }}</p>
                                    </div>
                                    <div class="min-w-0 max-w-3xl space-y-2 break-words">
                                        <p class="flex items-center gap-1.5 text-xs font-medium text-gray-600 dark:text-gray-300">
                                            <x-filament::icon icon="phosphor-sparkle" class="size-4" />
                                            {{ __('Assistant') }}
                                        </p>
                                        @if ($turn->status === 'succeeded')
                                            <div dir="auto" class="fi-prose max-w-none" wire:stream="assistant-reply-{{ $turn->id }}">{{ \App\Support\AssistantReplyMarkup::render((string) $turn->answer) }}</div>
                                        @elseif (in_array($turn->status, ['pending', 'running'], true))
                                            <div dir="auto" class="fi-prose max-w-none" wire:poll.3s.visible="streamReply('{{ $turn->id }}')" wire:stream="assistant-reply-{{ $turn->id }}">{{ $turn->status === 'pending' ? __('Reply queued') : __('Preparing reply') }}</div>
                                            <x-filament::button color="gray" outlined size="sm" wire:click="cancelReply('{{ $turn->id }}')">
                                                {{ __('Cancel reply') }}
                                            </x-filament::button>
                                        @elseif ($turn->status === 'cancelled')
                                            <p class="text-sm">{{ __('Reply cancelled') }}</p>
                                        @else
                                            <p class="text-sm">{{ match (true) {
                                                $turn->error === 'assistant_scope_unclear' || ($turn->error === 'assistant_evidence_unavailable' && $turn->topic === \App\Enums\AssistantTopic::Documentation)
                                                    => __('Name the CDNFoundry resource or behavior you want to check. For example, “:example”', ['example' => $turn->topic->exampleQuestion()]),
                                                $turn->error === 'assistant_provider_unavailable' => __('The configured model did not respond. You can try the question again.'),
                                                $turn->error === 'assistant_evidence_unavailable' => __('Current data for this topic is unavailable. Try again after it refreshes.'),
                                                default => __('The assistant could not complete this reply.'),
                                            } }}</p>
                                            <x-filament::button color="gray" outlined size="sm" wire:click="editFailedQuestion('{{ $turn->id }}')">
                                                {{ __('Edit and retry') }}
                                            </x-filament::button>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </div>

                <form wire:submit="send" class="space-y-3 border-t border-gray-200 pt-4 dark:border-white/10" x-data x-on:assistant-focus-question.window="$refs.question.focus()">
                    @if ($availableDomains->isNotEmpty())
                        <div class="space-y-1">
                            <label for="assistant-domain" class="text-sm font-medium">{{ __('Domain') }}</label>
                            <x-filament::input.wrapper>
                                <x-filament::input.select id="assistant-domain" wire:change="selectDomain($event.target.value)">
                                    <option value="">{{ __('Choose a domain') }}</option>
                                    @foreach ($availableDomains as $availableDomain)
                                        <option value="{{ $availableDomain->id }}">{{ $availableDomain->name }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>
                    @elseif ($domain !== null)
                        <x-filament::link tag="button" type="button" color="gray" wire:click="selectDomain('')">{{ __('Change domain') }}</x-filament::link>
                    @endif

                    <div class="space-y-1">
                        <label for="assistant-topic" class="text-sm font-medium">{{ __('Topic') }}</label>
                        <x-filament::input.wrapper :valid="! $errors->has('topic')">
                            <x-filament::input.select id="assistant-topic" wire:model.live="topic" :aria-invalid="$errors->has('topic') ? 'true' : 'false'" aria-describedby="assistant-topic-error">
                                @foreach ($topics as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        <p id="assistant-topic-error" role="status">@error('topic'){{ $message }}@enderror</p>
                    </div>

                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <label for="assistant-question" class="text-sm font-medium">{{ __('Question') }}</label>
                            <x-filament::link tag="button" type="button" color="gray" size="sm" wire:click="useExample">
                                {{ __('Use example') }}
                            </x-filament::link>
                        </div>
                        <x-filament::input.wrapper :valid="! $errors->has('question')">
                            <x-filament::input id="assistant-question" x-ref="question" wire:model="question" :placeholder="$questionExample" maxlength="240" dir="auto" required :aria-invalid="$errors->has('question') ? 'true' : 'false'" aria-describedby="assistant-question-error" />
                        </x-filament::input.wrapper>
                        <p id="assistant-question-error" role="status">@error('question'){{ $message }}@enderror</p>
                    </div>

                    <x-filament::button type="submit" :disabled="$pending" wire:loading.attr="disabled" wire:target="send">
                        {{ __('Send question') }}
                    </x-filament::button>
                </form>

                @if ($canPreviewChanges)
                    <div class="space-y-3">
                        @if ($this->purgePreview === null)
                            <x-filament::button color="gray" outlined wire:click="previewPurge">
                                {{ __('Preview full cache purge') }}
                            </x-filament::button>
                        @else
                            <p>{{ __('Purging :domain advances the cache epoch from :before to :after. Requests will repopulate the cache from the origin. This purge cannot be undone.', ['domain' => $domain->name, 'before' => $this->purgePreview['from'], 'after' => $this->purgePreview['to']]) }}</p>
                            <div class="flex flex-wrap gap-2">
                                <x-filament::button color="danger" wire:click="confirmPurge" wire:loading.attr="disabled" wire:target="confirmPurge">
                                    {{ __('Confirm full cache purge') }}
                                </x-filament::button>
                                <x-filament::button color="gray" outlined wire:click="dismissPurge">
                                    {{ __('Cancel purge preview') }}
                                </x-filament::button>
                            </div>
                        @endif
                        <div role="status">
                            @error('purge') <p>{{ $message }}</p> @enderror
                            @if ($purge !== null)
                                <p>{{ match ($purge->status) {
                                    'succeeded' => __('Cache purge completed.'),
                                    'failed' => __('Cache purge failed.'),
                                    default => __('Cache purge is awaiting delivery.'),
                                } }}</p>
                                <p class="break-all font-mono">{{ __('Operation :id', ['id' => $purge->operation_id]) }}</p>
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        </x-filament::section>

        @if ($canPreviewChanges)
            <x-filament::section :heading="__('Monitor requests by path')" compact class="lg:col-start-2">
                @if ($this->rulePreview === null)
                    <form wire:submit="previewMonitorRule" class="space-y-2">
                        <label for="assistant-prefix" class="text-sm font-medium">{{ __('Path prefix') }}</label>
                        <x-filament::input.wrapper :valid="! $errors->has('prefix')">
                            <x-filament::input id="assistant-prefix" wire:model="prefix" maxlength="120" placeholder="/account/" required aria-describedby="assistant-prefix-error" :aria-invalid="$errors->has('prefix') ? 'true' : 'false'" />
                        </x-filament::input.wrapper>
                        <x-filament::button type="submit" color="gray" outlined>{{ __('Preview monitoring rule') }}</x-filament::button>
                    </form>
                @else
                    <p class="mb-3 break-words">{{ __('Add a firewall rule for :domain at position :position. Requests whose path starts with :prefix will be logged without blocking them. You can remove the rule from domain security settings.', ['domain' => $domain->name, 'prefix' => $this->rulePreview['prefix'], 'position' => $this->rulePreview['position']]) }}</p>
                    <div class="flex flex-wrap gap-2">
                        <x-filament::button wire:click="confirmMonitorRule" wire:loading.attr="disabled" wire:target="confirmMonitorRule">
                            {{ __('Confirm monitoring rule') }}
                        </x-filament::button>
                        <x-filament::button color="gray" outlined wire:click="dismissRule">
                            {{ __('Cancel rule preview') }}
                        </x-filament::button>
                    </div>
                @endif
                <p id="assistant-prefix-error" role="status">@error('prefix'){{ $message }}@enderror</p>
                @if ($ruleOperation !== null)
                    <div role="status">
                        <p>{{ match ($ruleOperation->status) {
                            'succeeded' => ($ruleOperation->result['awaiting_acknowledgements'] ?? false)
                                ? __('Monitoring rule saved. Edge deployment is unconfirmed.')
                                : __('Monitoring rule deployed.'),
                            'failed' => __('Monitoring rule deployment failed.'),
                            default => __('Monitoring rule is awaiting deployment.'),
                        } }}</p>
                        <p class="break-all font-mono">{{ __('Operation :id', ['id' => $ruleOperation->id]) }}</p>
                    </div>
                @endif
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
