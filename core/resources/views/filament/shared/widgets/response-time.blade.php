<x-filament-widgets::widget>
    <x-filament::section heading="Response time" description="Total time includes sending the response to the client. Origin time covers only requests sent to the origin." data-testid="response-time">
        @if ($filtered)
            <p class="cdn-row-meta mb-2" data-testid="response-time-filtered">{{ $filtered }}</p>
        @endif
        @if (method_exists($this, 'ignoredFilterNames'))
            <x-ui.filter-notice :names="$this->ignoredFilterNames()" />
        @endif
        @if ($state === 'unavailable')
            <x-ui.widget-state state="unavailable" description="Response times could not be loaded. Serving is not affected." />
        @elseif ($state === 'no_data')
            <x-ui.widget-state state="no_data" description="No request with a recorded timing is in this range." />
        @else
            {{-- One column per timing, so every value fits a phone without cutting a label or scrolling. --}}
            <x-ui.data-table caption="Response time percentiles" data-testid="response-time-overall">
                <x-slot:header><tr>
                    <th class="text-left">Percentile</th>
                    @foreach ($overall as $row)<th class="text-right">{{ $row['label'] }}</th>@endforeach
                </tr></x-slot:header>
                @foreach (['p50' => 'P50 (ms)', 'p95' => 'P95 (ms)', 'p99' => 'P99 (ms)', 'requests' => 'Requests measured'] as $key => $label)
                    <tr>
                        <td class="px-3 py-2 font-medium">{{ $label }}</td>
                        @foreach ($overall as $row)<td class="px-3 py-2 text-right tabular-nums">{{ $row[$key] }}</td>@endforeach
                    </tr>
                @endforeach
            </x-ui.data-table>

            <div class="mt-5 flex flex-wrap items-center justify-between gap-3">
                <x-filament::tabs label="Response time breakdown" class="cdn-widget-tabs">
                    @foreach ($tabs as $key => $label)
                        <x-filament::tabs.item :active="$active === $key" wire:click="selectTab('{{ $key }}')" data-testid="response-time-tab-{{ $key }}">{{ $label }}</x-filament::tabs.item>
                    @endforeach
                </x-filament::tabs>
                <label class="w-40">
                    <span class="sr-only">Timing in the breakdown</span>
                    <select wire:model.live="measure" class="cdn-filter-select" data-testid="response-time-measure">
                        @foreach ($measures as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <div class="mt-3" wire:loading.class="opacity-60" wire:target="selectTab,measure,showMore,showFewer">
                @if ($note)
                    <p class="cdn-row-meta mb-2">{{ $note }}</p>
                @endif
                @if ($breakdownState === 'unavailable')
                    <x-ui.widget-state state="unavailable" description="This breakdown could not be loaded. Serving is not affected." />
                @elseif ($breakdownState === 'no_data')
                    <x-ui.widget-state state="no_data" :description="'No ' . strtolower($measures[$shown]) . ' was recorded for this breakdown.'" />
                @else
                    <x-ui.data-table :caption="$measures[$shown] . ' by ' . strtolower($tabs[$active])" auto class="[&_.cdn-data-table]:min-w-[36rem]" role="region" tabindex="0" :aria-label="$measures[$shown] . ' by ' . strtolower($tabs[$active]) . ', scrolls sideways on a narrow screen'" data-testid="response-time-breakdown">
                        <x-slot:header><tr>
                            <th class="text-left">{{ str($tabs[$active])->singular() }}</th>
                            @if ($active === 'path')<th class="hidden text-left md:table-cell">Hostname</th>@endif
                            <th class="text-right">P50 (ms)</th><th class="text-right">P95 (ms)</th><th class="text-right">P99 (ms)</th><th class="text-right">Requests measured</th>
                        </tr></x-slot:header>
                        @foreach ($rows as $row)
                            <tr>
                                <td class="px-3 py-2 font-medium" @if (mb_strlen($row['label']) > 32) title="{{ $row['label'] }}" @endif><span @class(['cdn-code' => $active === 'path'])>{{ $row['label'] }}</span></td>
                                @if ($active === 'path')<td class="hidden px-3 py-2 md:table-cell">{{ $row['hostname'] }}</td>@endif
                                <td class="px-3 py-2 text-right tabular-nums">{{ $row['p50'] }}</td><td class="px-3 py-2 text-right tabular-nums">{{ $row['p95'] }}</td><td class="px-3 py-2 text-right tabular-nums">{{ $row['p99'] }}</td><td class="px-3 py-2 text-right tabular-nums">{{ $row['requests'] }}</td>
                            </tr>
                        @endforeach
                    </x-ui.data-table>
                    @include('filament.domain.widgets.analytics.more', ['hasMore' => $hasMore, 'expanded' => $this->limit > 10, 'more' => 'showMore', 'fewer' => 'showFewer', 'testid' => 'response-time-more'])
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
