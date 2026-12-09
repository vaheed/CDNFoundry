<x-filament-widgets::widget>
    <div @if ($unfinished) wire:poll.5s @endif data-testid="log-exports">
        @if ($exports !== [])
            <x-filament::section heading="Exports" description="Files are kept for 24 hours and then deleted.">
                @foreach ($exports as $export)
                    <x-ui.list-row :title="$export['window']" :meta="$export['status'] === 'succeeded' ? number_format($export['rows']).' requests, '.\Illuminate\Support\Number::fileSize($export['bytes']).($export['truncated'] ? ', stopped at the size limit' : '') : ($export['status'] === 'failed' ? $export['reason'] : null)" wire:key="log-export-{{ $export['id'] }}" data-testid="log-export">
                        <x-slot:aside>
                            <x-ui.status-pill :tone="match (true) { $export['ready'] => 'success', $export['status'] === 'failed' => 'danger', $export['status'] === 'succeeded' => 'neutral', default => 'info' }">
                                {{ match (true) { $export['ready'] => $export['format'], $export['status'] === 'failed' => 'Failed', $export['status'] === 'succeeded' => 'Deleted', $export['status'] === 'running' => 'Writing', default => 'Waiting' } }}
                            </x-ui.status-pill>
                            @if ($export['ready'])
                                <x-filament::button tag="a" size="sm" color="gray" icon="phosphor-download-simple" :href="route('log-exports.download', $export['id'])" data-testid="log-export-download">Download</x-filament::button>
                            @endif
                        </x-slot:aside>
                    </x-ui.list-row>
                @endforeach
            </x-filament::section>
        @endif
    </div>
</x-filament-widgets::widget>
