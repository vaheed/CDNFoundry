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
