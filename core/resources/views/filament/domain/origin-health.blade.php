@php
    $labels = ['none' => 'No observation', 'unknown' => 'Unknown', 'disabled' => 'Disabled', 'pending' => 'Pending', 'stale' => 'Stale', 'degraded' => 'Degraded', 'healthy' => 'Healthy', 'unhealthy' => 'Unhealthy'];
    $tone = fn (string $state): string => match ($state) { 'healthy' => 'success', 'unhealthy' => 'danger', 'degraded', 'stale' => 'warning', default => 'neutral' };
    $signals = [
        'active' => ['Scheduled probes', 'Timed check from the edges.'],
        'manual' => ['User tests', 'Last Test origin click, kept 24 hours.'],
        'passive' => ['Live traffic', 'Failures seen while serving, kept 15 minutes.'],
    ];
@endphp
<div class="space-y-4" data-testid="origin-health-details">
    @foreach ($health['roles'] as $role => $detail)
        <section class="cdn-panel" aria-label="{{ ucfirst($role) }} origin">
            <div class="cdn-panel-head">
                <h3 class="cdn-panel-title">{{ ucfirst($role) }} origin</h3>
                <x-ui.status-pill :tone="$tone($detail['state'])" appearance="dot">{{ $labels[$detail['state']] ?? 'Unknown' }}</x-ui.status-pill>
            </div>
            @if ($detail['state'] === 'disabled')
                <p class="cdn-dl-row cdn-dl-empty" data-testid="origin-health-disabled">Health check is off for this origin. Turn it on in the record's Health check section to see results.</p>
                @continue
            @endif
            <dl class="cdn-dl">
                @foreach ($signals as $kind => [$label, $explanation])
                    @php($signal = $detail['signals'][$kind])
                    <div class="cdn-dl-row">
                        <dt>{{ $label }}<span class="block cdn-dl-empty">{{ $explanation }}</span></dt>
                        <dd>
                            <x-ui.status-pill :tone="$tone($signal['state'])" appearance="dot">{{ $labels[$signal['state']] ?? 'Unknown' }}</x-ui.status-pill>
                            @if ($signal['state'] === 'stale' && in_array($signal['last_result'] ?? null, ['healthy', 'unhealthy'], true))
                                <span class="cdn-dl-empty">Last result: {{ $labels[$signal['last_result']] }}</span>
                            @endif
                            @if (isset($signal['at']))
                                <time datetime="{{ $signal['at'] }}" title="{{ \Carbon\CarbonImmutable::parse($signal['at'])->utc()->format('Y-m-d H:i:s').' UTC' }}">{{ \Carbon\CarbonImmutable::parse($signal['at'])->diffForHumans() }}</time>
                            @endif
                        </dd>
                    </div>
                @endforeach
            </dl>
            @if (! empty($detail['signals']['active']['regions']))
                <div class="cdn-panel-head"><p class="cdn-panel-title">Scheduled probe groups</p></div>
                <x-ui.data-table fixed caption="Latest scheduled readings by probe group" role="region" aria-label="{{ ucfirst($role) }} probe groups" tabindex="0" data-testid="origin-health-groups-{{ $role }}">
                    <x-slot:header>
                        <tr>
                            <th scope="col" class="text-left">Probe group</th>
                            <th scope="col" class="text-left" style="width: 7rem">Status</th>
                            <th scope="col" class="text-end">Observation</th>
                        </tr>
                    </x-slot:header>
                            @foreach ($detail['signals']['active']['regions'] as $region)
                                <tr class="align-top">
                                    <td>
                                        <span class="block truncate" x-data x-bind:title="$el.scrollWidth > $el.clientWidth ? $el.textContent.trim() : null">{{ $region['group'] }}</span>
                                        @if (isset($region['address_family']))
                                            <span class="block">IPv{{ $region['address_family'] }}</span>
                                        @endif
                                    </td>
                                    <td style="white-space: normal"><x-ui.status-pill :tone="$tone($region['state'])" appearance="dot">{{ $labels[$region['state']] ?? 'Unknown' }}</x-ui.status-pill></td>
                                    <td class="text-end" style="white-space: normal">
                                        @if ($region['at'] !== null)
                                            <time datetime="{{ $region['at'] }}" title="{{ \Carbon\CarbonImmutable::parse($region['at'])->utc()->format('Y-m-d H:i:s').' UTC' }}">{{ \Carbon\CarbonImmutable::parse($region['at'])->diffForHumans() }}</time>
                                        @else
                                            No observation
                                        @endif
                                        @if (isset($region['latency_ms']))
                                            <span class="block tabular-nums" title="Time to the first response bytes, including connection and TLS setup">{{ $region['latency_ms'] }} ms</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                </x-ui.data-table>
            @endif
        </section>
    @endforeach
    @if (collect($health['roles'])->contains(fn ($detail) => ! empty($detail['signals']['active']['regions'])))
    <p>Probe groups sample origin reachability. The time is a full request from the edge: connection, TLS setup, and the wait for the first response bytes from the health-check path, so it is longer than a ping. Live traffic can report a different result.</p>
    @endif
</div>
