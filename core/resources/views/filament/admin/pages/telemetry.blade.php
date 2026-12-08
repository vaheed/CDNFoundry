<x-filament-panels::page>
    @php
        $state = $this->state;
        $display = app(\App\Support\PlatformSettings::class);
        $filterOptions = $this->filterOptions;
        $summary = $state['summary'];
        $failed = $state['failedSections'];
        $formatBytes = function (int|float|string|null $value): string {
            $bytes = max(0, (float) ($value ?? 0));
            $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
            $index = $bytes > 0 ? min((int) floor(log($bytes, 1024)), count($units) - 1) : 0;

            return number_format($bytes / (1024 ** $index), $index === 0 ? 0 : 1) . ' ' . $units[$index];
        };
    @endphp

    <div class="cdn-dashboard">
        <x-filament::section heading="Filters" icon="phosphor-funnel">
            <form method="get" class="cdn-investigation-form">
                <label><span class="cdn-field-label">Time range</span><select name="range" class="cdn-filter-select"><option value="1h" @selected($this->range === '1h')>1 hour</option><option value="6h" @selected($this->range === '6h')>6 hours</option><option value="24h" @selected($this->range === '24h')>24 hours</option><option value="7d" @selected($this->range === '7d')>7 days</option></select></label>
                <label><span class="cdn-field-label">Domain</span><select name="domain" class="cdn-filter-select"><option value="">All domains</option>@foreach ($filterOptions['domains'] as $domainId => $domainName)<option value="{{ $domainId }}" @selected((string) $domainId === (string) $this->domain)>{{ $domainName }}</option>@endforeach</select></label>
                <label><span class="cdn-field-label">Edge</span><select name="edge" class="cdn-filter-select"><option value="">All edges</option>@foreach ($filterOptions['edges'] as $edgeId => $edgeName)<option value="{{ $edgeId }}" @selected((string) $edgeId === (string) $this->edge)>{{ $edgeName }}</option>@endforeach</select></label>
                <label><span class="cdn-field-label">Analytics focus</span><select name="view" class="cdn-filter-select"><option value="">All telemetry</option><option value="traffic" @selected($this->investigationView === 'traffic')>Traffic and egress</option><option value="cache" @selected($this->investigationView === 'cache')>Cache</option><option value="origin" @selected($this->investigationView === 'origin')>Origin health</option><option value="dns" @selected($this->investigationView === 'dns')>DNS</option></select></label>
                <label><span class="cdn-field-label">HTTP status</span><select name="status_family" class="cdn-filter-select"><option value="">All statuses</option><option value="4xx" @selected($this->statusFamily === '4xx')>4xx client errors</option><option value="5xx" @selected($this->statusFamily === '5xx')>5xx server errors</option></select></label>
                <x-filament::button type="submit" icon="phosphor-funnel">Apply filters</x-filament::button>
            </form>
            <div class="mt-3 flex flex-wrap gap-2">
                <x-ui.status-pill tone="info">{{ $state['filters']['domain']?->name ?? 'All domains' }}</x-ui.status-pill>
                @if ($state['filters']['edge'])<x-ui.status-pill tone="warning" title="The charts and response time follow this edge; detail tables do not">Edge {{ $state['filters']['edge'] }}</x-ui.status-pill>@endif
                @if ($state['filters']['view'])<x-ui.status-pill tone="info">{{ str($state['filters']['view'])->headline() }} focus</x-ui.status-pill>@endif
                @if ($state['filters']['status_family'])<x-ui.status-pill tone="warning">HTTP {{ $state['filters']['status_family'] }} log focus</x-ui.status-pill>@endif
                @foreach ($state['filters']['errors'] as $error)<x-ui.status-pill tone="danger">{{ $error }}</x-ui.status-pill>@endforeach
            </div>
        </x-filament::section>

        <x-filament::section heading="Telemetry status" :description="'Finalized through ' . $display->formatTimestamp($state['meta']['finalized_until'] ?? null, 'Y-m-d H:i')" icon="phosphor-pulse">
            <div class="flex flex-wrap gap-3">
                @if (!$state['available'])
                    <x-ui.status-pill tone="danger">ClickHouse unavailable</x-ui.status-pill>
                @elseif ($failed)
                    <x-ui.status-pill tone="warning">Some analytics unavailable</x-ui.status-pill>
                @else
                    <x-ui.status-pill tone="success">ClickHouse available</x-ui.status-pill>
                @endif
                <x-ui.status-pill :tone="$state['buffer']['available'] ? 'success' : 'warning'">Vector metrics {{ $state['buffer']['available'] ? 'available' : 'unavailable' }}</x-ui.status-pill>
                <x-ui.status-pill :tone="($state['meta']['partial'] ?? true) ? 'info' : 'success'">{{ ($state['meta']['partial'] ?? true) ? 'Live window included' : 'Fully finalized range' }}</x-ui.status-pill>
            </div>
            @if (in_array($state['meta']['aggregate_state'] ?? null, ['delayed', 'stale'], true))
                <x-ui.widget-state class="cdn-widget-state--compact mt-3" :state="$state['meta']['aggregate_state']" :description="'Latest complete traffic bucket: ' . $display->formatTimestamp($state['meta']['aggregate_source_timestamp'] ?? null)" />
            @endif
            @if ($state['meta']['partial'] ?? true)
                <p class="cdn-row-meta mt-3">The latest {{ $state['meta']['finalization_delay_minutes'] ?? 15 }} minutes are provisional.</p>
            @endif
            @if (!$state['available'])
                <x-ui.empty-state class="mt-4" title="Analytics unavailable" description="Traffic serving is independent and remains active." />
            @endif
        </x-filament::section>

        @if ($state['available'])
            @if ($state['filters']['view'])
                <x-filament::section :heading="str($state['filters']['view'])->headline() . ' details'" description="Detail tables for the selected focus, filtered by the range and domain above." icon="phosphor-magnifying-glass" data-testid="telemetry-investigation">
                    <div class="cdn-dashboard-columns">
                        @if (isset($failed['investigation']))
                            <x-ui.empty-state title="Analytics details unavailable" />
                        @endif
                        @foreach ($state['investigation'] as $table)
                            <div @class(['min-w-0', 'lg:col-span-2' => array_key_exists('path', $table['columns']) || array_key_exists('qname', $table['columns']) || array_key_exists('origin_error', $table['columns'])])>
                                <div class="cdn-row-title">{{ $table['title'] }}</div>
                                <p class="cdn-row-meta mb-2">{{ $table['description'] }}</p>
                                <x-ui.data-table :caption="$table['title']" auto class="[&_.cdn-data-table]:min-w-[28rem]" role="region" tabindex="0" :aria-label="$table['title'] . ', scrolls sideways on a narrow screen'">
                                    <x-slot:header><tr>@foreach ($table['columns'] as $key => $label)<th class="{{ in_array($key, ['requests', 'queries', 'bytes_out', 'failures', 'samples', 'average_ms'], true) ? 'text-right' : 'text-left' }}">{{ $label }}</th>@endforeach</tr></x-slot:header>
                                    @forelse (array_slice($table['rows'], 0, 10) as $row)
                                        <tr>@foreach ($table['columns'] as $key => $label)
                                            @php $value = $row[$key] ?? ''; @endphp
                                            @if (in_array($key, ['requests', 'queries', 'failures', 'samples', 'average_ms'], true))<td class="px-3 py-2 text-right tabular-nums">{{ number_format((float) $value) }}</td>
                                            @elseif ($key === 'bytes_out')<td class="px-3 py-2 text-right tabular-nums">{{ $formatBytes($value) }}</td>
                                            @else<td class="px-3 py-2" @if (! $loop->first) style="max-width: 18rem; overflow: hidden; text-overflow: ellipsis" @endif @if (strlen((string) $value) > 24) title="{{ $value }}" @endif>{{ $value === '' ? 'None' : $value }}</td>@endif
                                        @endforeach</tr>
                                    @empty
                                        <tr><td colspan="{{ count($table['columns']) }}" class="px-3 py-6 text-center text-gray-500">Nothing was recorded for this table in the selected range.</td></tr>
                                    @endforelse
                                </x-ui.data-table>
                            </div>
                        @endforeach
                    </div>
                </x-filament::section>
            @endif

            @if (isset($failed['summary']))
                <x-ui.empty-state title="Analytics summary unavailable" />
            @else
                <div class="cdn-stat-grid">
                    @foreach ([
                        ['label' => 'Requests', 'value' => number_format((int) ($summary['requests'] ?? 0)), 'description' => null, 'tone' => 'success'],
                        ['label' => 'Bandwidth', 'value' => $formatBytes(((int) ($summary['bytes_in'] ?? 0)) + ((int) ($summary['bytes_out'] ?? 0))), 'description' => null, 'tone' => 'success'],
                        ['label' => 'Cache hit ratio', 'value' => number_format(((float) ($summary['cache_ratio'] ?? 0)) * 100, 1) . '%', 'description' => number_format((int) ($summary['cache_hits'] ?? 0)) . ' cached', 'tone' => 'success'],
                        ['label' => 'DNS queries', 'value' => number_format((int) ($summary['dns_queries'] ?? 0)), 'description' => null, 'tone' => 'success'],
                        ['label' => 'Origin errors', 'value' => number_format((int) ($summary['origin_errors'] ?? 0)), 'description' => null, 'tone' => ((int) ($summary['origin_errors'] ?? 0)) > 0 ? 'warning' : 'success'],
                        ['label' => 'Security blocks', 'value' => number_format((int) ($summary['security_blocks'] ?? 0)), 'description' => null, 'tone' => 'warning'],
                    ] as $stat)
                        <x-ui.stat-card :label="$stat['label']" :value="$stat['value']" :description="$stat['description']" :tone="$stat['tone']" />
                    @endforeach
                </div>
            @endif

            <div class="cdn-dashboard-columns">
                @livewire(\App\Filament\Admin\Widgets\TrafficOverviewChart::class, ['pageFilters' => ['range' => $state['filters']['range'], 'compare' => true, 'domain_id' => $state['filters']['domain']?->id, 'edge_id' => $state['filters']['edge']]], key('telemetry-traffic-'.$state['filters']['range'].'-'.($state['filters']['domain']?->id ?? 'all').'-'.($state['filters']['edge'] ?? 'all')))
                @livewire(\App\Filament\Admin\Widgets\ErrorLatencyChart::class, ['pageFilters' => ['range' => $state['filters']['range'], 'compare' => true, 'domain_id' => $state['filters']['domain']?->id, 'edge_id' => $state['filters']['edge']]], key('telemetry-errors-'.$state['filters']['range'].'-'.($state['filters']['domain']?->id ?? 'all').'-'.($state['filters']['edge'] ?? 'all')))
            </div>

            @livewire(\App\Filament\Admin\Widgets\ResponseTime::class, ['pageFilters' => ['range' => $state['filters']['range'], 'domain_id' => $state['filters']['domain']?->id, 'edge_id' => $state['filters']['edge']]], key('telemetry-response-time-'.$state['filters']['range'].'-'.($state['filters']['domain']?->id ?? 'all').'-'.($state['filters']['edge'] ?? 'all')))

            <div class="cdn-dashboard-columns">
                <x-filament::section heading="Global traffic" icon="phosphor-chart-bar">
                    @if (isset($failed['traffic']))
                        <x-ui.empty-state title="Traffic analytics unavailable" />
                    @else
                        <x-ui.data-table caption="Global hourly traffic" auto class="[&_.cdn-data-table]:min-w-[24rem]" role="region" tabindex="0" aria-label="Global hourly traffic, scrolls sideways on a narrow screen">
                            <x-slot:header><tr><th>Hour</th><th class="text-right">Requests</th><th class="text-right">Transfer</th></tr></x-slot:header>
                                    @forelse ($state['traffic']['items'] as $row)
                                        <tr><td class="px-3 py-2" title="{{ $display->formatTimestamp($row['bucket'] ?? null) }}">{{ $display->formatTimestamp($row['bucket'] ?? null, 'M j, H:i') }}</td><td class="px-3 py-2 text-right tabular-nums">{{ number_format((int) ($row['requests'] ?? 0)) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ $formatBytes(((int) ($row['bytes_in'] ?? 0)) + ((int) ($row['bytes_out'] ?? 0))) }}</td></tr>
                                    @empty
                                        <tr><td colspan="3" class="px-3 py-6 text-center text-gray-500">No traffic was recorded in this range.</td></tr>
                                    @endforelse
                        </x-ui.data-table>
                        @if ($state['traffic']['has_more'] || $state['traffic']['expanded'])
                            <div class="mt-3 flex justify-end gap-2">
                                @if ($state['traffic']['has_more'])
                                    <x-filament::button size="sm" color="gray" icon="phosphor-caret-down" wire:click="showMoreTraffic">Show more</x-filament::button>
                                @endif
                                @if ($state['traffic']['expanded'])
                                    <x-filament::button size="sm" color="gray" icon="phosphor-caret-up" wire:click="showFewerTraffic">Show fewer</x-filament::button>
                                @endif
                            </div>
                        @endif
                    @endif
                </x-filament::section>

                <x-filament::section heading="Global DNS" icon="phosphor-globe">
                    @if (isset($failed['dns']))
                        <x-ui.empty-state title="DNS analytics unavailable" />
                    @else
                        <x-ui.data-table caption="Global DNS responses" auto class="[&_.cdn-data-table]:min-w-[24rem]" role="region" tabindex="0" aria-label="Global DNS responses, scrolls sideways on a narrow screen">
                            <x-slot:header><tr><th>Type</th><th>Response</th><th class="text-right">Queries</th></tr></x-slot:header>
                                    @forelse ($state['dns']['items'] as $row)
                                        <tr><td class="px-3 py-2 font-medium">{{ $row['qtype'] ?? 'Unknown' }}</td><td class="px-3 py-2">{{ $row['rcode'] ?? 'Unknown' }}</td><td class="px-3 py-2 text-right tabular-nums">{{ number_format((int) ($row['queries'] ?? 0)) }}</td></tr>
                                    @empty
                                        <tr><td colspan="3" class="px-3 py-6 text-center text-gray-500">No DNS activity was recorded in this range.</td></tr>
                                    @endforelse
                        </x-ui.data-table>
                        @if ($state['dns']['has_more'] || $state['dns']['expanded'])
                            <div class="mt-3 flex justify-end gap-2">
                                @if ($state['dns']['has_more'])
                                    <x-filament::button size="sm" color="gray" icon="phosphor-caret-down" wire:click="showMoreDns" data-testid="telemetry-dns-more">Show more</x-filament::button>
                                @endif
                                @if ($state['dns']['expanded'])
                                    <x-filament::button size="sm" color="gray" icon="phosphor-caret-up" wire:click="showFewerDns">Show fewer</x-filament::button>
                                @endif
                            </div>
                        @endif
                    @endif
                </x-filament::section>
            </div>

            <x-filament::section heading="Compression savings" :description="'Latest ' . $state['meta']['raw_window_hours'] . ' hours'" icon="phosphor-arrows-in" data-testid="telemetry-compression">
                @if (isset($failed['compression']))
                    <x-ui.empty-state title="Compression analytics unavailable" />
                @else
                    <x-ui.data-table caption="Compression savings by encoding" class="[&_.cdn-data-table]:min-w-[48rem]" role="region" tabindex="0" aria-label="Compression savings by encoding">
                        <x-slot:header><tr><th class="text-left">Encoding / profile</th><th class="text-left">Fallback</th><th class="text-right">Requests</th><th class="text-right">Delivered</th><th class="text-right">Saved</th><th class="text-right">Savings</th></tr></x-slot:header>
                        @forelse ($state['compression']['items'] as $row)
                            @php
                                $encoding = strtolower((string) ($row['encoding'] ?? 'identity'));
                                $encodingLabel = strtoupper($encoding);
                                $profileLabel = $encoding === 'identity'
                                    ? 'No content encoding'
                                    : str($row['profile'] ?? 'off')->replace('_', ' ')->headline()->toString();
                                $fallback = (string) ($row['fallback'] ?? 'none');
                                $fallbackLabel = match ($fallback) {
                                    'client_identity' => 'Client requested uncompressed',
                                    'cpu_pressure_identity' => 'Skipped to protect CPU capacity',
                                    'emergency_disabled' => 'Skipped: compression disabled',
                                    'range_identity' => 'Skipped: partial range response',
                                    'none', '' => $encoding === 'identity'
                                        ? 'Normal: not eligible or below size limit'
                                        : 'Not needed',
                                    default => str($fallback)->replace('_', ' ')->headline()->toString(),
                                };
                            @endphp
                            <tr>
                                <td class="px-3 py-2 text-left"><div class="font-medium">{{ $encodingLabel }}</div><div class="text-xs text-gray-500">{{ $profileLabel }}</div></td>
                                <td class="px-3 py-2 text-left">{{ $fallbackLabel }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ number_format((int) ($row['requests'] ?? 0)) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ $formatBytes($row['delivered_bytes'] ?? 0) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ $formatBytes($row['bytes_saved'] ?? 0) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ number_format(((float) ($row['savings_ratio'] ?? 0)) * 100, 1) }}%</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-3 py-6 text-center text-gray-500">No compression events were recorded in the latest {{ $state['meta']['raw_window_hours'] }} hours.</td></tr>
                        @endforelse
                    </x-ui.data-table>
                    @if ($state['compression']['has_more'] || $state['compression']['expanded'])
                        <div class="mt-3 flex justify-end gap-2">
                            @if ($state['compression']['has_more'])
                                <x-filament::button size="sm" color="gray" icon="phosphor-caret-down" wire:click="showMoreCompression">Show more</x-filament::button>
                            @endif
                            @if ($state['compression']['expanded'])
                                <x-filament::button size="sm" color="gray" icon="phosphor-caret-up" wire:click="showFewerCompression">Show fewer</x-filament::button>
                            @endif
                        </div>
                    @endif
                @endif
            </x-filament::section>

            <x-filament::section heading="Recent logs" :description="'Masked previews, latest ' . $state['meta']['raw_window_hours'] . ' hours'" icon="phosphor-file-magnifying-glass">
                <div class="grid gap-5 xl:grid-cols-3">
                    @foreach ($state['logs'] as $stream => $logState)
                        <div class="min-w-0">
                            <div class="cdn-row-title mb-2">{{ $stream === 'requests' ? 'Edge requests' : str($stream)->headline() }}</div>
                            <div class="cdn-activity-list">
                                @forelse ($logState['items'] as $row)
                                    @php $status = \App\Support\EdgeLogRow::status($row); @endphp
                                    <div class="cdn-activity-row">
                                        <div class="min-w-0">
                                            <div class="cdn-row-title truncate" title="{{ \App\Support\EdgeLogRow::title($row) }}">{{ \App\Support\EdgeLogRow::title($row) }}</div>
                                            <div class="cdn-row-meta truncate" title="{{ \App\Support\EdgeLogRow::summary($row) }}">{{ \App\Support\EdgeLogRow::summary($row) }}</div>
                                            @php $reason = \App\Support\EdgeLogRow::reason($row); @endphp
                                            @if ($reason)<div class="cdn-row-meta truncate" title="{{ $reason }}">{{ $reason }}</div>@endif
                                            <div class="cdn-row-meta">{{ $display->formatTimestamp($row['occurred_at'] ?? null) }}</div>
                                        </div>
                                        @if ($status)<span class="cdn-status-pill" data-tone="{{ $status['tone'] === 'success' ? 'success' : $status['tone'] }}">{{ $status['label'] }}</span>@endif
                                    </div>
                                @empty
                                    @if (isset($failed[$stream]))
                                        <x-ui.empty-state title="Log preview unavailable" />
                                    @else
                                        <x-ui.empty-state :title="'No ' . ($stream === 'requests' ? 'edge request' : $stream) . ' events'" :description="'Nothing was recorded in the latest ' . $state['meta']['raw_window_hours'] . ' hours.'" />
                                    @endif
                                @endforelse
                            </div>
                            @if (!isset($failed[$stream]) && ($logState['has_more'] || $logState['expanded']))
                                <div class="mt-3 flex justify-center gap-2">
                                    @if ($logState['has_more'])
                                        <x-filament::button size="sm" color="gray" icon="phosphor-caret-down" wire:click="showMoreLogs('{{ $stream }}')">Show more</x-filament::button>
                                    @endif
                                    @if ($logState['expanded'])
                                        <x-filament::button size="sm" color="gray" icon="phosphor-caret-up" wire:click="showFewerLogs('{{ $stream }}')">Show fewer</x-filament::button>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif

        <div class="cdn-dashboard-columns">
            <x-filament::section heading="Vector buffer and delivery" icon="phosphor-database">
                <div class="cdn-queue-list">
                    @forelse ($state['buffer']['metrics'] as $metric => $value)
                        @php
                            $problem = (str_contains($metric, 'discarded') || str_contains($metric, 'errors')) && (float) $value > 0;
                            $metricLabel = match ($metric) {
                                'vector_buffer_byte_size' => 'Buffered data',
                                'vector_buffer_events' => 'Buffered events',
                                'vector_component_discarded_events_total' => 'Discarded events since start',
                                'vector_component_errors_total' => 'Component errors since start',
                                default => str($metric)->after('vector_')->replace('_', ' ')->headline(),
                            };
                            $metricValue = $metric === 'vector_buffer_byte_size'
                                ? $formatBytes($value)
                                : number_format((float) $value, 0);
                        @endphp
                        <div class="cdn-queue-row">
                            <div class="min-w-0"><div class="cdn-row-title">{{ $metricLabel }}</div><div class="cdn-row-meta"><code>{{ $metric }}</code></div></div>
                            <span class="cdn-status-pill" data-tone="{{ $problem ? 'danger' : 'success' }}">{{ $metricValue }}</span>
                        </div>
                    @empty
                        <x-ui.empty-state title="Vector metrics unavailable" description="Serving is unaffected." />
                    @endforelse
                </div>
                @if (($state['buffer']['metrics']['vector_component_discarded_events_total'] ?? 0) > 0 || ($state['buffer']['metrics']['vector_component_errors_total'] ?? 0) > 0)
                    <p class="cdn-row-meta mt-3">Lifetime counters; do not add them together.</p>
                    <x-ui.data-table caption="Vector components with discarded events or errors">
                        <x-slot:header><tr><th>Component</th><th class="text-right">Discarded</th><th class="text-right">Errors</th></tr></x-slot:header>
                        @foreach ($state['buffer']['components'] as $component => $metrics)
                            <tr><td class="px-3 py-2"><code>{{ $component }}</code></td><td class="px-3 py-2 text-right tabular-nums">{{ number_format($metrics['vector_component_discarded_events_total'] ?? 0) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ number_format($metrics['vector_component_errors_total'] ?? 0) }}</td></tr>
                        @endforeach
                    </x-ui.data-table>
                @endif
            </x-filament::section>

            <x-filament::section heading="Finalized usage" icon="phosphor-receipt">
                @if ($state['usageUnavailable'])
                    <x-ui.widget-state state="unavailable" title="Usage is unavailable" description="The usage database does not answer. Everything else on this page is current, and usage returns when the database does." data-testid="admin-usage-unavailable" />
                @else
                @include('filament.shared.usage-coverage', [
                    'coverage' => $state['usageCoverage'],
                    'coverageTestId' => 'admin-usage-coverage',
                    'formatCoverageTime' => $display->formatTimestamp(...),
                    'counters' => $state['usageCounters'],
                ])
                <div class="mb-4">
                    <x-filament::button tag="a" icon="phosphor-download-simple" :href="route('admin.telemetry.usage.csv')">Global usage CSV</x-filament::button>
                </div>
                <x-ui.data-table caption="Finalized global usage intervals" fixed>
                    <x-slot:header><tr><th>Domain / interval</th><th class="text-right">Requests</th><th class="hidden text-right md:table-cell">Transfer</th><th class="hidden text-right md:table-cell">DNS</th><th class="cdn-col-state">State</th></tr></x-slot:header>
                            @forelse ($state['usage'] as $row)
                                <tr><td class="px-3 py-2"><div class="font-medium">{{ $row['domain'] }}</div><div class="text-xs text-gray-500">{{ $display->formatTimestamp($row['interval']) }}</div></td><td class="px-3 py-2 text-right tabular-nums">{{ number_format($row['requests']) }}</td><td class="hidden px-3 py-2 text-right tabular-nums md:table-cell">{{ $formatBytes($row['bytes']) }}</td><td class="hidden px-3 py-2 text-right tabular-nums md:table-cell">{{ number_format($row['dns_queries']) }}</td><td class="cdn-col-state px-3 py-2"><x-ui.status-pill :tone="$row['state']['tone']" appearance="dot" :title="$row['state']['title']">{{ $row['state']['label'] }}</x-ui.status-pill></td></tr>
                            @empty
                                <tr><td colspan="5" class="px-3 py-6 text-center text-gray-500">No finalized usage intervals are available yet.</td></tr>
                            @endforelse
                </x-ui.data-table>
                @endif
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
