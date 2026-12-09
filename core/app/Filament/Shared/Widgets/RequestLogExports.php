<?php

namespace App\Filament\Shared\Widgets;

use App\Jobs\ExportRequestLogs;
use App\Models\Operation;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

/** The signed-in account's recent request log exports, with a download once one is ready. It polls only while one is unfinished. */
class RequestLogExports extends Widget
{
    protected string $view = 'filament.shared.widgets.request-log-exports';

    protected int|string|array $columnSpan = 'full';

    #[On('log-export-requested')]
    public function refreshExports(): void {}

    protected function getViewData(): array
    {
        $exports = Operation::query()->where('type', ExportRequestLogs::TYPE)->where('input->user_id', auth()->id())
            ->where('created_at', '>=', now()->subHours(ExportRequestLogs::RETENTION_HOURS))->latest()->limit(5)->get();

        return [
            'exports' => $exports->map(function (Operation $operation): array {
                $ready = $operation->status === 'succeeded' && ($operation->result['available'] ?? false) === true;

                return [
                    'id' => $operation->id, 'status' => $operation->status, 'ready' => $ready,
                    'format' => strtoupper($operation->input['format']), 'rows' => (int) ($operation->result['rows'] ?? 0),
                    'bytes' => (int) ($operation->result['bytes'] ?? 0), 'truncated' => (bool) ($operation->result['truncated'] ?? false),
                    'window' => str_replace('T', ' ', substr($operation->input['from'], 0, 16)).' to '.substr($operation->input['to'], 11, 5).' UTC',
                    'reason' => match (true) {
                        str_starts_with((string) $operation->error, 'analytics_unavailable') => 'Analytics were unavailable. Try again.',
                        str_starts_with((string) $operation->error, 'request_logs_disabled') => 'Request logs were turned off.',
                        default => 'The export could not be written. Try again.',
                    },
                ];
            })->all(),
            'unfinished' => $exports->contains(fn (Operation $operation): bool => in_array($operation->status, ['pending', 'running'], true)),
        ];
    }
}
