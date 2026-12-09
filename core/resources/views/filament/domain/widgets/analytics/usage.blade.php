<x-filament-widgets::widget>
    <x-filament::section heading="Finalized usage" description="Stored totals, newest first" data-testid="analytics-usage">
        <x-ui.filter-notice :names="$this->ignoredFilterNames()" />
        @if ($csvDomain)
            <x-slot:afterHeader>
                <x-filament::button size="sm" color="gray" tag="a" icon="phosphor-download-simple" :href="route('app.analytics.usage.csv', $csvDomain)" data-testid="analytics-usage-csv">Usage CSV</x-filament::button>
            </x-slot:afterHeader>
        @endif
        @if ($unavailable)
            <x-ui.widget-state state="unavailable" title="Usage is unavailable" description="The usage database does not answer. The rest of this page is current, and usage returns when the database does." data-testid="analytics-usage-unavailable" />
        @else
        @include('filament.shared.usage-coverage', ['coverageTestId' => 'analytics-usage-coverage', 'formatCoverageTime' => $this->displayTime(...), 'counters' => $counters])
        @if ($rows === [])
            <x-ui.widget-state state="no_data" description="No stored usage totals for these domains in this range." />
        @else
            <x-ui.data-table caption="Finalized usage intervals" fixed>
                <x-slot:header><tr>@if ($multiple)<th class="text-left">Domain</th>@endif<th class="cdn-col-time text-left">Interval</th><th class="text-right">Requests</th><th class="hidden text-right md:table-cell">Transfer</th><th class="hidden text-right md:table-cell">DNS queries</th><th class="cdn-col-state hidden text-left md:table-cell">State</th></tr></x-slot:header>
                @foreach ($rows as $row)
                    <tr>
                        @if ($multiple)<td class="px-3 py-2 font-medium" title="{{ $row['domain'] }}">{{ $row['domain'] }}</td>@endif
                        <td class="cdn-col-time px-3 py-2 tabular-nums"><span class="hidden md:inline">{{ $this->displayTime($row['interval']) }}</span><span class="md:hidden">{{ $this->displayTime($row['interval'], 'm-d H:i') }}</span><span class="mt-1 block md:hidden"><x-ui.status-pill :tone="$row['state']['tone']" appearance="dot" :title="$row['state']['title']" data-testid="analytics-usage-state-compact">{{ $row['state']['label'] }}</x-ui.status-pill></span></td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ $row['requests'] }}</td>
                        <td class="hidden px-3 py-2 text-right tabular-nums md:table-cell">{{ $row['bytes'] }}</td>
                        <td class="hidden px-3 py-2 text-right tabular-nums md:table-cell">{{ $row['dns'] }}</td>
                        <td class="cdn-col-state hidden px-3 py-2 md:table-cell"><x-ui.status-pill :tone="$row['state']['tone']" appearance="dot" :title="$row['state']['title']" data-testid="analytics-usage-state">{{ $row['state']['label'] }}</x-ui.status-pill></td>
                    </tr>
                @endforeach
            </x-ui.data-table>
            @include('filament.domain.widgets.analytics.more', ['hasMore' => $hasMore, 'expanded' => $this->limit > 10, 'more' => 'showMore', 'fewer' => 'showFewer', 'testid' => 'analytics-usage-more'])
        @endif
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
