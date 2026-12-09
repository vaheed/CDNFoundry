{{-- The detail tables of AnalyticsStore::investigation(), shared by the administrator drill-down and the domain diagnosis card. --}}
@php $numbers = ['requests', 'queries', 'failures', 'samples', 'average_ms', 'bytes_out', 'share']; @endphp
<div class="cdn-dashboard-columns">
    @foreach ($tables as $table)
        @php
            // The path is what the reader looks for, so it leads and takes the slack; its hostname gives way on a phone.
            $paths = array_key_exists('path', $table['columns']);
            $columns = $paths ? ['path' => $table['columns']['path']] + $table['columns'] : $table['columns'];
            $hidden = match (true) {
                $paths => ['hostname', 'bytes_out'],
                // The reasons table below carries the errors, and a phone has no room for them beside the hostname.
                $table['key'] === 'failures' => ['origin_error'],
                default => ['bytes_out'],
            };
        @endphp
        <div @class(['min-w-0', 'lg:col-span-2' => array_key_exists('path', $table['columns']) || array_key_exists('qname', $table['columns']) || array_key_exists('origin_error', $table['columns'])]) data-testid="investigation-table-{{ str_replace('_', '-', $table['key']) }}">
            <div class="cdn-row-title">{{ $table['title'] }}</div>
            <p class="cdn-row-meta mb-2">{{ $table['description'] }}</p>
            <x-ui.data-table :caption="$table['title']" auto role="region" tabindex="0" :aria-label="$table['title']">
                <x-slot:header><tr>@foreach ($columns as $key => $label)<th @class(['text-right' => in_array($key, $numbers, true), 'text-left' => ! in_array($key, $numbers, true), 'hidden md:table-cell' => in_array($key, $hidden, true)])>{{ $label }}</th>@endforeach</tr></x-slot:header>
                @forelse (array_slice($table['rows'], 0, 10) as $row)
                    <tr>@foreach ($columns as $key => $label)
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
                        <td @class([
                            'px-3 py-2', 'hidden md:table-cell' => in_array($key, $hidden, true),
                            'text-right tabular-nums' => in_array($key, $numbers, true),
                            'truncate' => ! in_array($key, $numbers, true),
                            'max-w-[10rem] md:max-w-[18rem]' => ! in_array($key, $numbers, true) && ! $loop->first,
                        ]) @if (! in_array($key, $numbers, true) && mb_strlen($text) > 16) title="{{ $text }}" @endif><span @class(['cdn-code' => $key === 'path'])>{{ $text }}</span></td>
                    @endforeach</tr>
                @empty
                    <tr><td colspan="{{ count($columns) }}" class="px-3 py-6 text-center text-gray-500">Nothing was recorded for this table in the selected range.</td></tr>
                @endforelse
            </x-ui.data-table>
        </div>
    @endforeach
</div>
