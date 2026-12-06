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
</x-filament-panels::page>
