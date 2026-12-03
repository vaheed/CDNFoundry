@if ($coverage !== null && $coverage['hours'] > 0)
    @php
        $builtAt = $coverage['last_built_at'] === null ? null : \Carbon\CarbonImmutable::parse($coverage['last_built_at'], 'UTC');
        $finalizedAt = $coverage['last_finalized_at'] === null ? null : \Carbon\CarbonImmutable::parse($coverage['last_finalized_at'], 'UTC');
    @endphp
    <p class="mb-3" data-testid="{{ $coverageTestId }}">
        @if ($coverage['freshness'] === 'current')
            All {{ $coverage['hours'] }} closed hours are finalized.
        @else
            Coverage {{ $coverage['freshness'] }}. {{ $coverage['complete'] }} of {{ $coverage['hours'] }} closed hours finalized.
        @endif
        @if ($builtAt)
            Last built <time datetime="{{ $builtAt->toIso8601String() }}" title="{{ $formatCoverageTime($builtAt->toIso8601String()) }}">{{ $builtAt->diffForHumans() }}</time>.
        @endif
        @if ($finalizedAt && ($builtAt === null || ! $finalizedAt->equalTo($builtAt)))
            Last finalized <time datetime="{{ $finalizedAt->toIso8601String() }}" title="{{ $formatCoverageTime($finalizedAt->toIso8601String()) }}">{{ $finalizedAt->diffForHumans() }}</time>.
        @endif
    </p>
@endif
@if (($counters ?? null) !== null)
    <div class="mb-3 flex flex-wrap items-center gap-2" data-testid="{{ $coverageTestId }}-counters">
        <span class="text-sm text-gray-500 dark:text-gray-400">Cell counters</span>
        @if ($counters['covered'] > 0)<x-ui.status-pill tone="success" appearance="dot">{{ number_format($counters['covered']) }} {{ \Illuminate\Support\Str::plural('hour', $counters['covered']) }} covered</x-ui.status-pill>@endif
        @if ($counters['partial'] > 0)<x-ui.status-pill tone="warning" appearance="dot" title="The counters cannot prove these hours, so nothing was compared">{{ number_format($counters['partial']) }} partial</x-ui.status-pill>@endif
        @if ($counters['agreed'] > 0)<x-ui.status-pill tone="success" appearance="dot">{{ number_format($counters['agreed']) }} agree with analytics</x-ui.status-pill>@endif
        @if ($counters['differ'] > 0)<x-ui.status-pill tone="warning" appearance="dot">{{ number_format($counters['differ']) }} differ from analytics</x-ui.status-pill>@endif
        @if ($counters['counted'] > 0)<x-ui.status-pill tone="info" appearance="dot" title="Analytics had nothing for these intervals">{{ number_format($counters['counted']) }} counted from cells</x-ui.status-pill>@endif
    </div>
@endif
