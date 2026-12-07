<x-filament-panels::page>
    <form wire:submit="save" class="space-y-4" data-testid="assistant-settings">
        {{ $this->form }}
        <div class="flex justify-end">
            <x-filament::button type="submit" wire:loading.attr="disabled" data-testid="assistant-save">
                {{ __('Save changes') }}
            </x-filament::button>
        </div>
    </form>

    @php($status = $this->connectionStatus())
    <x-filament::section :heading="__('Provider connection')" compact>
        <div class="flex flex-wrap items-center gap-3" @if (in_array($status, ['pending', 'running'], true)) wire:poll.3s @endif>
            <x-filament::button type="button" color="gray" wire:click="testConnection" wire:loading.attr="disabled"
                :disabled="in_array($status, ['pending', 'running'], true)" data-testid="assistant-test-connection">
                {{ __('Test saved connection') }}
            </x-filament::button>
            <p role="status" data-testid="assistant-connection-status">
                {{ match ($status) {
                    'pending' => __('Connection test queued'),
                    'running' => __('Testing connection'),
                    'succeeded' => __('Connection verified'),
                    'failed' => __('Connection test failed. Check the provider settings and try again.'),
                    default => __('Connection has not been tested'),
                } }}
            </p>
        </div>
    </x-filament::section>
    @if ($usage !== null)
        <x-filament::section :heading="__('Usage today (UTC)')" compact>
            <dl class="grid gap-3 sm:grid-cols-2">
                <div>
                    <dt>{{ __('Requests reserved') }}</dt>
                    <dd class="font-mono">{{ number_format($usage['requests']) }} / {{ number_format($usage['request_limit']) }}</dd>
                </div>
                <div>
                    <dt>{{ __('Tokens reserved') }}</dt>
                    <dd class="font-mono">{{ number_format($usage['tokens_reserved']) }} / {{ number_format($usage['token_limit']) }}</dd>
                </div>
                <div>
                    <dt>{{ __('Failed or cancelled requests') }}</dt>
                    <dd class="font-mono">{{ number_format($usage['failures']) }}</dd>
                </div>
                <div>
                    <dt>{{ __('Last connection test duration') }}</dt>
                    <dd class="font-mono">{{ $usage['latency_ms'] === null ? __('Unavailable') : __(':ms ms', ['ms' => number_format($usage['latency_ms'])]) }}</dd>
                </div>
                <div>
                    <dt>{{ __('Last completed reply duration') }}</dt>
                    <dd class="font-mono">{{ $usage['reply_duration_ms'] === null ? __('Unavailable') : __(':ms ms', ['ms' => number_format($usage['reply_duration_ms'])]) }}</dd>
                </div>
            </dl>
        </x-filament::section>
    @endif
</x-filament-panels::page>
