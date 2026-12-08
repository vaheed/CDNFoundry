{{-- The detail tables of AnalyticsStore::investigation(), shared by the administrator drill-down and the domain diagnosis card. --}}
@php $numbers = ['requests', 'queries', 'failures', 'samples', 'average_ms', 'bytes_out', 'share']; @endphp
<div class="cdn-dashboard-columns">
    @foreach ($tables as $table)
        <div @class(['min-w-0', 'lg:col-span-2' => array_key_exists('path', $table['columns']) || array_key_exists('qname', $table['columns']) || array_key_exists('origin_error', $table['columns'])]) data-testid="investigation-table-{{ str_replace('_', '-', $table['key']) }}">
            <div class="cdn-row-title">{{ $table['title'] }}</div>
            <p class="cdn-row-meta mb-2">{{ $table['description'] }}</p>
            <x-ui.data-table :caption="$table['title']" auto class="[&_.cdn-data-table]:min-w-[28rem]" role="region" tabindex="0" :aria-label="$table['title'] . ', scrolls sideways on a narrow screen'">
                <x-slot:header><tr>@foreach ($table['columns'] as $key => $label)<th class="{{ in_array($key, $numbers, true) ? 'text-right' : 'text-left' }}">{{ $label }}</th>@endforeach</tr></x-slot:header>
                @forelse (array_slice($table['rows'], 0, 10) as $row)
                    <tr>@foreach ($table['columns'] as $key => $label)
                        @php
                            $value = (string) ($row[$key] ?? '');
                            $text = match (true) {
                                $key === 'bytes_out' => $formatBytes($value),
                                $key === 'share' => number_format((float) $value, 1) . '%',
                                in_array($key, $numbers, true) => number_format((float) $value),
                                $key === 'cache_status' => \App\Support\EdgeLogRow::cacheResult($value),
                                $value === '' => 'None',
                                $key === 'origin_error' => \App\Support\EdgeLogRow::originError($value),
                                default => $value,
                            };
                        @endphp
                        @if (in_array($key, $numbers, true))<td class="px-3 py-2 text-right tabular-nums">{{ $text }}</td>
                        @else<td class="px-3 py-2" style="max-width: 18rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap" @if (mb_strlen($text) > 24) title="{{ $text }}" @endif><span @class(['cdn-code' => $key === 'path'])>{{ $text }}</span></td>@endif
                    @endforeach</tr>
                @empty
                    <tr><td colspan="{{ count($table['columns']) }}" class="px-3 py-6 text-center text-gray-500">Nothing was recorded for this table in the selected range.</td></tr>
                @endforelse
            </x-ui.data-table>
        </div>
    @endforeach
</div>
