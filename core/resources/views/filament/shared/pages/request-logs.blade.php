<x-filament-panels::page>
    <div class="cdn-logs">
        {{ $this->queryForm }}

        @if ($chips !== [])
            <div class="cdn-log-filters" data-testid="logs-filters">
                <ul class="cdn-log-filter-list" aria-label="Active filters">
                    @foreach ($chips as $chip)
                        <li class="cdn-log-filter" wire:key="logs-filter-{{ $chip['index'] }}">
                            <span class="cdn-log-filter-text" title="{{ $chip['field'] }} {{ $chip['operator'] }} {{ $chip['value'] }}">
                                <span>{{ $chip['field'] }}</span>
                                <span class="cdn-log-filter-operator">{{ $chip['operator'] }}</span>
                                <strong>{{ $chip['value'] }}</strong>
                            </span>
                            <button type="button" class="cdn-log-filter-remove" wire:click="removeFilter({{ $chip['index'] }})" aria-label="Remove filter {{ $chip['field'] }} {{ $chip['operator'] }} {{ $chip['value'] }}" data-testid="logs-filter-remove">
                                <x-filament::icon icon="phosphor-x" class="size-3.5" />
                            </button>
                        </li>
                    @endforeach
                </ul>
                @if (count($chips) > 1)
                    <button type="button" class="cdn-widget-link" wire:click="clearFilters" data-testid="logs-filters-clear">Clear all</button>
                @endif
            </div>
        @endif

        @if ($note)
            <p class="cdn-row-meta" data-testid="logs-note">{{ $note }}</p>
        @endif

        @if ($state === 'invalid')
            <x-ui.widget-state state="invalid" title="This query cannot run" :description="$problem" data-testid="logs-invalid" />
        @else
            @if ($chart)
                <x-filament::section heading="Outcomes" data-testid="logs-chart">
                    @if ($chart['state'] === 'unavailable')
                        <x-ui.widget-state state="unavailable" description="The chart could not be loaded. Serving is not affected." />
                    @elseif ($chart['state'] === 'no_data')
                        <x-ui.widget-state state="no_data" description="No request in this window matches." />
                    @else
                        <ul class="cdn-outcome-legend" data-testid="logs-chart-legend">
                            @foreach (\App\Support\LogFilters::OUTCOMES as $key => $label)
                                <li><span class="cdn-outcome-swatch" data-outcome="{{ $key }}" aria-hidden="true"></span>{{ $label }} <strong>{{ number_format($chart['totals'][$key]) }}</strong></li>
                            @endforeach
                        </ul>
                        <p class="cdn-row-meta">Tallest bar {{ number_format($chart['peak']) }} requests. One bar per {{ $chart['step'] }}; choose a bar to narrow the window.</p>
                        <div class="cdn-outcome-bars" role="group" aria-label="Requests by outcome over time" wire:loading.class="opacity-60" wire:target="narrow">
                            @foreach ($chart['bars'] as $bar)
                                @php($tag = $bar['total'] > 0 ? 'button' : 'span')
                                <{{ $tag }} class="cdn-outcome-bar" wire:key="logs-bar-{{ $bar['bucket'] }}-{{ $bar['total'] }}" title="{{ $bar['label'] }}" @if ($tag === 'button') type="button" wire:click="narrow({{ $bar['bucket'] }})" aria-label="Narrow to {{ $bar['label'] }}" data-testid="logs-chart-bar" @endif>
                                    @foreach (['blocked', 'edge', 'origin', 'cache'] as $key)
                                        @if ($bar['counts'][$key] > 0)<span data-outcome="{{ $key }}" style="height: {{ round(100 * $bar['counts'][$key] / $chart['peak'], 2) }}%"></span>@endif
                                    @endforeach
                                </{{ $tag }}>
                            @endforeach
                        </div>
                        <div class="cdn-outcome-axis" aria-hidden="true"><span>{{ $chart['bars'][0]['start'] }}</span><span>{{ $chart['middle'] }}</span><span>{{ $chart['last'] }}</span></div>
                    @endif
                </x-filament::section>
            @endif

            <x-filament::section heading="Requests" data-testid="logs-events">
                @if ($state === 'ready')
                    <x-slot name="afterHeader">
                        <div class="hidden md:block">
                            <x-filament::dropdown placement="bottom-end" width="xs">
                                <x-slot name="trigger">
                                    <x-filament::button color="gray" size="sm" icon="phosphor-columns" data-testid="logs-columns">Columns</x-filament::button>
                                </x-slot>
                                <fieldset class="cdn-log-columns">
                                    <legend class="sr-only">Columns shown</legend>
                                    @foreach ($available as $key => $column)
                                        <label><input type="checkbox" class="fi-checkbox-input" value="{{ $key }}" wire:model.live="columns" data-testid="logs-column-{{ $key }}"> {{ $column['label'] }}</label>
                                    @endforeach
                                </fieldset>
                            </x-filament::dropdown>
                        </div>
                    </x-slot>
                @endif

                @if ($state === 'unavailable')
                    <x-ui.widget-state state="unavailable" description="Request logs could not be loaded. Serving is not affected. Try again, or choose a shorter window." data-testid="logs-unavailable" />
                @elseif ($state === 'no_data')
                    <x-ui.widget-state state="no_data" description="No request in this window matches. Remove a filter or choose a longer window." data-testid="logs-empty" />
                @else
                    <div wire:loading.class="opacity-60" wire:target="older,newer,columns">
                        <div class="cdn-table-wrap cdn-log-table" role="region" tabindex="0" aria-label="Requests, newest first" data-testid="logs-table">
                        <table class="cdn-data-table">
                            <caption class="sr-only">Requests, newest first</caption>
                            <thead><tr>
                                <th class="text-left"><span class="sr-only md:not-sr-only">Time</span></th>
                                <th class="cdn-log-request text-left">Request</th>
                                @foreach ($shown as $key => $column)
                                    <th @class(['text-right' => $column['numeric'], 'text-left' => ! $column['numeric'], 'hidden md:table-cell' => $key !== 'status'])>{{ $column['label'] }}</th>
                                @endforeach
                            </tr></thead>
                            @foreach ($rows as $row)
                                {{-- One body per request keeps the row and its detail under one open state. --}}
                                <tbody wire:key="log-{{ $row['id'] }}" x-data="{ open: false }">
                                <tr class="cdn-log-row" x-on:click="if (! $event.target.closest('button, a') && ! window.getSelection().toString()) open = ! open" x-bind:data-open="open.toString()" data-testid="logs-row">
                                    <td>
                                        <button type="button" class="cdn-log-toggle" x-on:click="open = ! open" x-bind:aria-expanded="open.toString()" aria-controls="log-detail-{{ $row['id'] }}" aria-label="Request at {{ $row['time'] }}" data-testid="logs-row-toggle">
                                            <x-filament::icon icon="phosphor-caret-right" class="size-3.5" x-bind:class="open && 'rotate-90'" />
                                            <span class="cdn-log-time hidden md:inline" title="{{ $row['full_time'] }}">{{ $row['time'] }}</span>
                                        </button>
                                    </td>
                                    <td class="cdn-log-request" title="{{ $row['method'] }} {{ $row['host'] }}{{ $row['path'] }}">
                                        <div class="cdn-log-line"><span class="font-medium">{{ $row['method'] }}</span> <span class="cdn-code">{{ $row['path'] }}</span></div>
                                        {{-- A phone has no room for a time column, so the time leads the host line. --}}
                                        <div class="cdn-row-meta cdn-log-line"><span class="cdn-log-time md:hidden">{{ $row['time'] }}</span> {{ $row['host'] }}</div>
                                    </td>
                                    @foreach ($shown as $key => $column)
                                        <td @class(['text-right tabular-nums' => $column['numeric'], 'hidden md:table-cell' => $key !== 'status'])>
                                            @if ($key === 'status')
                                                @if ($row['status'])<x-ui.status-pill :tone="$row['status']['tone']">{{ $row['status']['label'] }}</x-ui.status-pill>@endif
                                            @elseif ($key === 'outcome')
                                                <x-ui.status-pill :tone="['cache' => 'info', 'origin' => 'warning', 'blocked' => 'danger', 'edge' => 'neutral'][$row['outcome']]" appearance="dot">{{ ['cache' => 'Cache', 'origin' => 'Origin', 'blocked' => 'Blocked', 'edge' => 'Edge'][$row['outcome']] }}</x-ui.status-pill>
                                            @elseif ($row['cells'][$key] === '')
                                                <span class="cdn-row-meta">-</span>
                                            @else
                                                <span @class(['cdn-log-clip', 'cdn-code' => in_array($key, ['client', 'request_id'], true)]) @if (mb_strlen($row['cells'][$key]) > 28) title="{{ $row['cells'][$key] }}" @endif>{{ $row['cells'][$key] }}</span>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                                <tr class="cdn-log-detail" id="log-detail-{{ $row['id'] }}" x-show="open" x-cloak data-testid="logs-row-detail">
                                    <td colspan="{{ 2 + count($shown) }}">
                                        <div class="cdn-log-detail-body">
                                            <div class="cdn-log-groups">
                                                @foreach ($row['detail'] as $group => $fields)
                                                    <section aria-label="{{ $group }}">
                                                        <h3>{{ $group }}</h3>
                                                        <dl>
                                                            @foreach ($fields as $label => $value)
                                                                <div>
                                                                    <dt>{{ $label }}</dt>
                                                                    <dd>
                                                                        <span>{{ $value }}</span>
                                                                        @if ($label === 'Request ID')
                                                                            <button type="button" class="cdn-copy" aria-label="Copy request ID" title="Copy" x-data="{ done: false }" x-on:click="navigator.clipboard.writeText(@js($value)); done = true; setTimeout(() => done = false, 1500)">
                                                                                <x-filament::icon x-show="! done" icon="phosphor-copy" class="size-4" />
                                                                                <x-filament::icon x-show="done" x-cloak icon="phosphor-check" class="size-4" />
                                                                            </button>
                                                                        @endif
                                                                    </dd>
                                                                </div>
                                                            @endforeach
                                                        </dl>
                                                    </section>
                                                @endforeach
                                            </div>
                                            @if ($row['empty'] !== [])
                                                <p class="cdn-row-meta">No value recorded: {{ implode(', ', $row['empty']) }}.</p>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                                </tbody>
                            @endforeach
                        </table>
                        </div>
                    </div>
                @endif

                @if (count($this->cursors) > 0 || ($state === 'ready' && $this->olderCursor !== null))
                    <nav class="cdn-log-pages" aria-label="Request pages">
                        <span class="cdn-row-meta">Page {{ count($this->cursors) + 1 }}, {{ \App\Support\AnalyticsStore::LOG_PAGE }} requests a page</span>
                        <span class="flex gap-2">
                            <x-filament::button size="sm" color="gray" icon="phosphor-caret-left" wire:click="newer" :disabled="count($this->cursors) === 0" data-testid="logs-newer">Newer</x-filament::button>
                            <x-filament::button size="sm" color="gray" icon="phosphor-caret-right" icon-position="after" wire:click="older" :disabled="$this->olderCursor === null" data-testid="logs-older">Older</x-filament::button>
                        </span>
                    </nav>
                @endif
            </x-filament::section>
        @endif
        @livewire(\App\Filament\Shared\Widgets\RequestLogExports::class)
    </div>
</x-filament-panels::page>
