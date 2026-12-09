@php
    $tones = ['pass' => 'success', 'fail' => 'danger', 'unknown' => 'warning', 'info' => 'neutral'];
    $words = ['pass' => 'Allows caching', 'fail' => 'Stops caching', 'unknown' => 'Undecided', 'info' => 'Note'];
    $outcome = ['stored' => ['success', 'Would be stored'], 'cacheable' => ['info', 'Can be cached'], 'not_stored' => ['danger', 'Would not be stored']][$explanation['outcome']];
@endphp
<div class="grid gap-3" data-testid="cache-explanation">
    <div>
        <x-ui.status-pill :tone="$outcome[0]">{{ $outcome[1] }}</x-ui.status-pill>
        <span class="cdn-row-meta">Prediction from the saved settings and rules. No edge or origin was asked.</span>
        <p class="cdn-row-title" data-testid="cache-explanation-summary">{{ $explanation['summary'] }}</p>
    </div>
    <dl class="cdn-dl" data-testid="cache-explanation-key">
        <div class="cdn-dl-row"><dt>Cache key</dt><dd class="cdn-mono break-all">{{ $explanation['key']['canonical'] }}</dd></div>
        <div class="cdn-dl-row"><dt>Purge epoch</dt><dd class="cdn-mono">{{ $explanation['key']['cache_epoch'] }}</dd></div>
        <div class="cdn-dl-row"><dt>Edge TTL</dt><dd class="tabular-nums">{{ $explanation['outcome'] === 'not_stored' ? 'Not stored' : number_format($explanation['edge_ttl_seconds']).' s' }}</dd></div>
        <div class="cdn-dl-row"><dt>Browser TTL</dt><dd class="tabular-nums">{{ number_format($explanation['browser_ttl_seconds']) }} s</dd></div>
    </dl>
    <ul class="cdn-condition-list" data-testid="cache-explanation-steps">
        @foreach ($explanation['steps'] as $step)
            <li class="cdn-condition-row" data-tone="{{ $tones[$step['result']] }}">
                <div class="min-w-0">
                    <div class="cdn-row-title">{{ $step['check'] }} <x-ui.status-pill :tone="$tones[$step['result']]">{{ $words[$step['result']] }}</x-ui.status-pill></div>
                    <div class="cdn-row-meta">{{ $step['detail'] }}</div>
                </div>
            </li>
        @endforeach
    </ul>
</div>
