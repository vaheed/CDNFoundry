<x-filament-panels::page>
    <div class="cdn-assistant" @if (in_array($purge?->status, ['pending', 'running'], true) || in_array($ruleOperation?->status, ['pending', 'running'], true)) wire:poll.3s.visible @endif>
        <section class="cdn-panel cdn-assistant-chat" aria-label="{{ __('Conversation') }}">
            <div class="cdn-panel-head">
                <h2 class="cdn-panel-title">{{ $domain?->name ?? __('General conversation') }}</h2>
                <div class="cdn-panel-actions">
                    @if ($conversations !== [])
                        <x-filament::dropdown placement="bottom-end" teleport width="sm" max-height="20rem">
                            <x-slot name="trigger">
                                <x-filament::button color="gray" size="xs" icon="phosphor-clock-counter-clockwise" data-testid="assistant-history-button">
                                    {{ __('History') }}
                                </x-filament::button>
                            </x-slot>
                            <x-filament::dropdown.list>
                                @foreach ($conversations as $conversation)
                                    <x-filament::dropdown.list.item
                                        wire:key="conversation-{{ $conversation->id }}"
                                        wire:click="selectConversation('{{ $conversation->id }}')"
                                        :icon="$this->conversationId === $conversation->id ? 'phosphor-check' : null"
                                        data-testid="assistant-conversation-row"
                                    >
                                        <span class="cdn-assistant-conversation-text">
                                            <span class="cdn-assistant-conversation-title">{{ \Illuminate\Support\Str::limit($conversation->firstTurn?->question ?? __('New conversation'), 60) }}</span>
                                            <span class="cdn-assistant-conversation-time" title="{{ $conversation->updated_at?->translatedFormat('M j, H:i') }}">{{ $conversation->domain?->name ?? __('General') }} · {{ $conversation->updated_at?->diffForHumans() }}</span>
                                        </span>
                                    </x-filament::dropdown.list.item>
                                @endforeach
                            </x-filament::dropdown.list>
                        </x-filament::dropdown>
                    @endif
                    <x-filament::button color="gray" size="xs" icon="phosphor-plus" wire:click="newConversation" data-testid="assistant-new-conversation">
                        {{ __('New conversation') }}
                    </x-filament::button>
                    @if ($this->conversationId !== null)
                        <x-filament::button color="danger" outlined size="xs" icon="phosphor-trash" wire:click="deleteConversation" wire:confirm="{{ __('Delete this conversation and all its replies?') }}" data-testid="assistant-delete-conversation">
                            {{ __('Delete conversation') }}
                        </x-filament::button>
                    @endif
                </div>
            </div>

            @if ($context !== null && $context['advisories'] !== [])
                <ul aria-label="{{ __('Current conditions') }}" class="cdn-condition-list" data-testid="assistant-advisories">
                    @foreach ($context['advisories'] as $advisory)
                        <li class="cdn-condition-row" data-tone="warning">
                            <span class="cdn-assistant-advisory">
                                <x-filament::icon icon="phosphor-warning" class="size-4" aria-hidden="true" />
                                {{ $advisory }}
                            </span>
                        </li>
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
                class="cdn-assistant-transcript"
            >
                @if ($history === [])
                    <x-ui.empty-state icon="phosphor-chat-circle-text" :title="__('Ask about your CDN')" :description="$domain !== null ? __('Answers use this domain’s current status and the installed documentation.') : __('Choose a topic, or pick a suggested question to start.')" />
                @else
                    <ol class="cdn-assistant-turns" aria-live="polite">
                        @foreach ($history as $turn)
                            <li wire:key="turn-{{ $turn->id }}" class="cdn-assistant-turn">
                                <div class="cdn-assistant-you">
                                    <p class="cdn-assistant-who">{{ __('You') }}</p>
                                    <p dir="auto" class="whitespace-pre-wrap break-words">{{ $turn->question }}</p>
                                </div>
                                <div class="cdn-assistant-reply">
                                    <p class="cdn-assistant-who">
                                        <x-filament::icon icon="phosphor-sparkle" class="size-4" aria-hidden="true" />
                                        {{ __('Assistant') }}
                                    </p>
                                    @if ($turn->status === 'succeeded' && $this->revealTurnId === $turn->id)
                                        {{-- The reply is already validated. It is shown a few characters at a time, once, and wire:ignore keeps the later renders from restarting it. --}}
                                        <div
                                            wire:key="reply-reveal-{{ $turn->id }}"
                                            wire:ignore
                                            dir="auto"
                                            class="fi-prose max-w-none"
                                            x-data
                                            x-init="
                                                if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
                                                const nodes = [];
                                                const walker = document.createTreeWalker($el, NodeFilter.SHOW_TEXT);
                                                while (walker.nextNode()) nodes.push(walker.currentNode);
                                                const full = nodes.map(node => node.textContent);
                                                nodes.forEach(node => { node.textContent = ''; });
                                                $el.setAttribute('aria-busy', 'true');
                                                let node = 0, offset = 0;
                                                const step = () => {
                                                    let budget = 5;
                                                    while (budget > 0 && node < nodes.length) {
                                                        const take = Math.min(budget, full[node].length - offset);
                                                        nodes[node].textContent = full[node].slice(0, offset + take);
                                                        offset += take; budget -= take;
                                                        if (offset >= full[node].length) { node++; offset = 0; }
                                                    }
                                                    $dispatch('assistant-scroll-to-latest');
                                                    if (node < nodes.length) requestAnimationFrame(step); else $el.removeAttribute('aria-busy');
                                                };
                                                step();
                                            "
                                        >{{ \App\Support\AssistantReplyMarkup::render((string) $turn->answer) }}</div>
                                    @elseif ($turn->status === 'succeeded')
                                        <div dir="auto" class="fi-prose max-w-none" wire:stream="assistant-reply-{{ $turn->id }}">{{ \App\Support\AssistantReplyMarkup::render((string) $turn->answer) }}</div>
                                    @elseif (in_array($turn->status, ['pending', 'running'], true))
                                        <div wire:key="reply-pending-{{ $turn->id }}" dir="auto" class="fi-prose max-w-none" wire:poll.3s.visible="streamReply('{{ $turn->id }}', true)" wire:stream="assistant-reply-{{ $turn->id }}">{{ $turn->status === 'pending' ? __('Reply queued') : __('Preparing reply') }}</div>
                                        <div>
                                            <x-filament::button color="gray" outlined size="sm" wire:click="cancelReply('{{ $turn->id }}')">
                                                {{ __('Cancel reply') }}
                                            </x-filament::button>
                                        </div>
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
                                        <div>
                                            <x-filament::button color="gray" outlined size="sm" wire:click="editFailedQuestion('{{ $turn->id }}')">
                                                {{ __('Edit and retry') }}
                                            </x-filament::button>
                                        </div>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </div>

            <form wire:submit="send" class="cdn-assistant-composer" x-data x-on:assistant-focus-question.window="$refs.question.focus()">
                @if (! $pending && $suggestions !== [])
                    <div class="cdn-assistant-suggestions" role="group" aria-label="{{ __('Suggested questions') }}">
                        @foreach ($suggestions as $index => $suggestion)
                            <button type="button" class="cdn-assistant-chip" wire:click="askSuggestion({{ $index }})" wire:loading.attr="disabled" wire:target="askSuggestion,send" data-testid="assistant-suggestion">{{ $suggestion }}</button>
                        @endforeach
                    </div>
                @endif

                <div class="cdn-assistant-field">
                    <label for="assistant-question" class="cdn-assistant-label">{{ __('Question') }}</label>
                    <x-filament::input.wrapper :valid="! $errors->has('question')">
                        <textarea
                            id="assistant-question"
                            x-ref="question"
                            wire:model="question"
                            rows="2"
                            maxlength="240"
                            dir="auto"
                            required
                            placeholder="{{ $questionExample }}"
                            aria-invalid="{{ $errors->has('question') ? 'true' : 'false' }}"
                            aria-describedby="assistant-question-error"
                            class="fi-input cdn-assistant-input"
                            data-testid="assistant-question"
                            x-on:keydown.enter="if (! $event.shiftKey && ! $event.isComposing) { $event.preventDefault(); $el.form.requestSubmit() }"
                        ></textarea>
                    </x-filament::input.wrapper>
                    <p id="assistant-question-error" role="status" class="cdn-assistant-error">@error('question'){{ $message }}@enderror</p>
                </div>

                <div class="cdn-assistant-send">
                    <span class="cdn-assistant-hint">{{ __('Enter sends, Shift+Enter adds a line. Up to 240 characters.') }}</span>
                    <x-filament::button type="submit" :disabled="$pending" wire:loading.attr="disabled" wire:target="send,askSuggestion" data-testid="assistant-send">
                        {{ __('Send question') }}
                    </x-filament::button>
                </div>
            </form>

            @if ($canPreviewChanges)
                <div class="cdn-assistant-changes">
                    <h3 class="cdn-assistant-subtitle">{{ __('Changes to preview') }}</h3>
                    <div class="cdn-assistant-change">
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

                    <div class="cdn-assistant-change">
                        <h4 class="cdn-assistant-subtitle">{{ __('Monitor requests by path') }}</h4>
                        @if ($this->rulePreview === null)
                            <form wire:submit="previewMonitorRule" class="space-y-2">
                                <label for="assistant-prefix" class="cdn-assistant-label">{{ __('Path prefix') }}</label>
                                <x-filament::input.wrapper :valid="! $errors->has('prefix')">
                                    <x-filament::input id="assistant-prefix" wire:model="prefix" maxlength="120" placeholder="/account/" required aria-describedby="assistant-prefix-error" :aria-invalid="$errors->has('prefix') ? 'true' : 'false'" />
                                </x-filament::input.wrapper>
                                <x-filament::button type="submit" color="gray" outlined>{{ __('Preview monitoring rule') }}</x-filament::button>
                            </form>
                        @else
                            <p class="break-words">{{ __('Add a firewall rule for :domain at position :position. Requests whose path starts with :prefix will be logged without blocking them. You can remove the rule from domain security settings.', ['domain' => $domain->name, 'prefix' => $this->rulePreview['prefix'], 'position' => $this->rulePreview['position']]) }}</p>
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
                    </div>
                </div>
            @endif
        </section>

        <aside class="cdn-panel cdn-assistant-side" aria-label="{{ __('Session context') }}">
            <div class="cdn-panel-head">
                <h2 class="cdn-panel-title">{{ __('Session context') }}</h2>
            </div>
            <div class="cdn-assistant-body">
                @if ($availableDomains->isNotEmpty())
                    <div class="cdn-assistant-field">
                        <label for="assistant-domain" class="cdn-assistant-label">{{ __('Domain') }}</label>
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

                <div class="cdn-assistant-field">
                    <label for="assistant-topic" class="cdn-assistant-label">{{ __('Topic') }}</label>
                    <x-filament::input.wrapper :valid="! $errors->has('topic')">
                        <x-filament::input.select id="assistant-topic" wire:model.live="topic" :aria-invalid="$errors->has('topic') ? 'true' : 'false'" aria-describedby="assistant-topic-error">
                            @foreach ($topics as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <p id="assistant-topic-error" role="status" class="cdn-assistant-error">@error('topic'){{ $message }}@enderror</p>
                </div>

                <div class="cdn-assistant-facts" data-testid="assistant-context">
                    @if ($context === null)
                        <p class="cdn-assistant-note">{{ __('Choose a domain to load its status, certificate, and origin health.') }}</p>
                    @else
                        <div class="cdn-assistant-facts-head">
                            <h3 class="cdn-assistant-subtitle">{{ $context['heading'] }}</h3>
                            @if ($context['observed_at'] !== null)
                                <span class="cdn-assistant-hint" title="{{ $context['observed_at']->toIso8601String() }}">{{ __('Checked :when', ['when' => $context['observed_at']->diffForHumans()]) }}</span>
                            @endif
                        </div>
                        @if (! $context['available'])
                            <p class="cdn-assistant-note">{{ __('Current status is unavailable. Try again after it refreshes.') }}</p>
                        @else
                            <dl>
                                @foreach ($context['facts'] as $fact)
                                    <div class="cdn-assistant-fact" data-testid="assistant-context-fact">
                                        <dt>{{ $fact['label'] }}</dt>
                                        <dd><x-ui.status-pill appearance="dot" :tone="$fact['tone']">{{ $fact['value'] }}</x-ui.status-pill></dd>
                                    </div>
                                @endforeach
                            </dl>
                        @endif
                    @endif
                </div>
            </div>
        </aside>
    </div>
</x-filament-panels::page>
