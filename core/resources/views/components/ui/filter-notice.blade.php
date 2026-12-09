@props(['names' => []])

@php
    $labels = collect($names)->map(fn (string $name): string => strtolower(\App\Filament\Domain\Widgets\Concerns\AnalyticsFilterOptions::DIMENSIONS[$name] ?? $name))->values();
@endphp

@if ($labels->isNotEmpty())
    <p {{ $attributes->class('cdn-row-meta mb-2') }} data-testid="analytics-filter-notice">
        <x-filament::icon icon="phosphor-funnel" class="inline h-4 w-4 align-text-bottom" aria-hidden="true" />
        Not narrowed by the {{ $labels->join(', ', ' and ') }} {{ $labels->count() === 1 ? 'filter' : 'filters' }}: this data does not carry {{ $labels->count() === 1 ? 'it' : 'them' }}.
    </p>
@endif
