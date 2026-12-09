<x-filament-widgets::widget>
    @if ($chips !== [] || $window)
        <div class="cdn-active-filters" data-testid="analytics-active-filters" role="group" aria-label="Active filters">
            @foreach ($chips as $chip)
                <button type="button" class="cdn-filter-chip" wire:click="$dispatch('analytics-filter-remove', { field: '{{ $chip['field'] }}' })" data-testid="analytics-filter-chip-{{ $chip['field'] }}" aria-label="Remove the {{ strtolower($chip['label']) }} filter {{ $chip['value'] }}">
                    <span class="cdn-filter-chip-name">{{ $chip['label'] }}</span>
                    <span class="cdn-code cdn-filter-chip-value">{{ $chip['value'] }}</span>
                    <x-filament::icon icon="phosphor-x" class="h-4 w-4" aria-hidden="true" />
                </button>
            @endforeach
            @if ($window)
                <button type="button" class="cdn-filter-chip" wire:click="$dispatch('analytics-window-clear')" data-testid="analytics-filter-chip-window" aria-label="Go back to the last 24 hours">
                    <span class="cdn-filter-chip-name">Period</span>
                    <span class="cdn-filter-chip-value">Selected on the chart</span>
                    <x-filament::icon icon="phosphor-x" class="h-4 w-4" aria-hidden="true" />
                </button>
            @endif
            @if (count($chips) + ($window ? 1 : 0) > 1)
                <button type="button" class="cdn-filter-clear" wire:click="$dispatch('analytics-filters-clear')" data-testid="analytics-filters-clear">Clear all</button>
            @endif
        </div>
    @endif
</x-filament-widgets::widget>
