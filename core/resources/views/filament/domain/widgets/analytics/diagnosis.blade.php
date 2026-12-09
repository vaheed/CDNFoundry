<x-filament-widgets::widget>
    <x-filament::section heading="Cache and origin" data-testid="analytics-diagnosis">
        <x-ui.filter-notice :names="$this->ignoredFilterNames()" />
        <x-filament::tabs label="Cache and origin" class="cdn-widget-tabs">
            @foreach ($tabs as $key => $label)
                <x-filament::tabs.item :active="$active === $key" wire:click="selectTab('{{ $key }}')" data-testid="analytics-diagnosis-tab-{{ $key }}">{{ $label }}</x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
        <div class="mt-4" wire:loading.class="opacity-60" wire:target="selectTab">
            @if ($state === 'unavailable')
                <x-ui.widget-state state="unavailable" description="These details could not be loaded. Serving is not affected." />
            @elseif ($state === 'no_data')
                <x-ui.widget-state state="no_data" description="Nothing was recorded for these domains in this range." />
            @else
                @include('filament.shared.investigation-tables')
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
