<x-filament-panels::page>
    <div class="grid gap-4 lg:grid-cols-[16rem_minmax(0,1fr)]" @if (in_array($purge?->status, ['pending', 'running'], true) || in_array($ruleOperation?->status, ['pending', 'running'], true)) wire:poll.3s.visible @endif>
        <x-filament::section :heading="__('Conversations')" compact>
            <div class="flex flex-col items-start gap-3">
                <x-filament::button color="gray" icon="phosphor-plus" wire:click="newConversation">
                    {{ __('New conversation') }}
                </x-filament::button>

                @foreach ($conversations as $conversation)
                    <x-filament::button
                        :color="$this->conversationId === $conversation->id ? 'primary' : 'gray'"
                        :aria-pressed="$this->conversationId === $conversation->id ? 'true' : 'false'"
                        outlined
                        wire:key="conversation-{{ $conversation->id }}"
                        wire:click="selectConversation('{{ $conversation->id }}')"
                        class="max-w-full break-all"
                    >
                        {{ $conversation->domain?->name ?? __('General') }}
                        <time datetime="{{ $conversation->updated_at?->toIso8601String() }}">
                            {{ $conversation->updated_at?->translatedFormat('M j, H:i') }}
                        </time>
                    </x-filament::button>
                @endforeach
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
                @if ($history === [])
                    <p class="text-sm">{{ __('Ask about CDNFoundry documentation or the resource shown above.') }}</p>
                @else
                    <ol class="space-y-5" aria-live="polite">
                        @foreach ($history as $turn)
                            <li wire:key="turn-{{ $turn->id }}" class="space-y-2 break-words">
                                <p dir="auto" class="font-medium whitespace-pre-wrap">{{ $turn->question }}</p>
                                @if ($turn->status === 'succeeded')
                                    <p dir="auto" class="whitespace-pre-wrap" wire:stream="assistant-reply-{{ $turn->id }}">{{ $turn->answer }}</p>
                                @elseif (in_array($turn->status, ['pending', 'running'], true))
                                    <p dir="auto" class="whitespace-pre-wrap" wire:poll.3s.visible="streamReply('{{ $turn->id }}')" wire:stream="assistant-reply-{{ $turn->id }}">{{ $turn->status === 'pending' ? __('Reply queued') : __('Preparing reply') }}</p>
                                    <x-filament::button color="gray" outlined size="sm" wire:click="cancelReply('{{ $turn->id }}')">
                                        {{ __('Cancel reply') }}
                                    </x-filament::button>
                                @elseif ($turn->status === 'cancelled')
                                    <p>{{ __('Reply cancelled') }}</p>
                                @elseif ($turn->error === 'assistant_scope_unclear')
                                    <p>{{ __('Name the CDNFoundry resource or behavior you want to check.') }}</p>
                                @else
                                    <p>{{ __('Reply unavailable. Try again or choose another topic.') }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                @endif

                <form wire:submit="send" class="space-y-3">
                    <div class="space-y-1">
                        <label for="assistant-topic" class="text-sm font-medium">{{ __('Topic') }}</label>
                        <x-filament::input.wrapper :valid="! $errors->has('topic')">
                            <x-filament::input.select id="assistant-topic" wire:model="topic" :aria-invalid="$errors->has('topic') ? 'true' : 'false'" aria-describedby="assistant-topic-error">
                                @foreach ($topics as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        <p id="assistant-topic-error" role="status">@error('topic'){{ $message }}@enderror</p>
                    </div>

                    <div class="space-y-1">
                        <label for="assistant-question" class="text-sm font-medium">{{ __('Question') }}</label>
                        <x-filament::input.wrapper :valid="! $errors->has('question')">
                            <x-filament::input id="assistant-question" wire:model="question" maxlength="240" dir="auto" required :aria-invalid="$errors->has('question') ? 'true' : 'false'" aria-describedby="assistant-question-error" />
                        </x-filament::input.wrapper>
                        <p id="assistant-question-error" role="status">@error('question'){{ $message }}@enderror</p>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        <x-filament::button type="submit" :disabled="$pending" wire:loading.attr="disabled" wire:target="send">
                            {{ __('Send question') }}
                        </x-filament::button>
                        @if ($this->conversationId !== null)
                            <x-filament::button color="danger" outlined wire:click="deleteConversation" wire:confirm="{{ __('Delete this conversation and all its replies?') }}">
                                {{ __('Delete conversation') }}
                            </x-filament::button>
                        @endif
                    </div>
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
