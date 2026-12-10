<?php

namespace App\Filament\Shared\Widgets;

use App\Jobs\ExportRequestLogs;
use App\Models\Operation;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Illuminate\Support\Number;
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
                    'meta' => match ($operation->status) {
                        'succeeded' => self::summary($operation->result ?? []),
                        'failed' => match (true) {
                            str_starts_with((string) $operation->error, 'analytics_unavailable') => 'Analytics were unavailable. Try again.',
                            str_starts_with((string) $operation->error, 'request_logs_disabled') => 'Request logs were turned off.',
                            str_starts_with((string) $operation->error, 'export_storage_failed') => 'The file could not be stored. Try again later.',
                            str_starts_with((string) $operation->error, 'export_stalled') => 'The export stopped making progress. Try again.',
                            default => 'The export could not be written. Try again.',
                        },
                        default => null,
                    },
                    'window' => str_replace('T', ' ', substr($operation->input['from'], 0, 16)).' to '.substr($operation->input['to'], 11, 5).' UTC',
                ];
            })->all(),
            'unfinished' => $exports->contains(fn (Operation $operation): bool => in_array($operation->status, ['pending', 'running'], true)),
        ];
    }

    /**
     * Rows and size, and for a file that stopped early: which limit stopped it and what it holds. One domain keeps its newest
     * rows, so the file covers a later part of the window; several domains are written one after another.
     *
     * @param  array<string, mixed>  $result
     */
    private static function summary(array $result): string
    {
        $text = number_format((int) ($result['rows'] ?? 0)).' requests, '.Number::fileSize((int) ($result['bytes'] ?? 0));
        if (($result['truncated'] ?? false) !== true) {
            return $text;
        }
        $text .= match ($result['stopped_by'] ?? null) {
            'rows' => ', stopped at the '.number_format(ExportRequestLogs::MAX_ROWS).' request limit',
            'bytes' => ', stopped at the '.Number::fileSize(ExportRequestLogs::MAX_BYTES).' size limit',
            default => ', stopped at a limit',
        };
        $total = (int) ($result['domains_total'] ?? 0);
        if ($total > 1) {
            return $text.', '.number_format((int) ($result['domains_complete'] ?? 0)).' of '.number_format($total).' domains complete';
        }
        if (isset($result['covered_from'], $result['covered_to'])) {
            return $text.', covers '.CarbonImmutable::parse($result['covered_from'])->utc()->format('H:i').' to '.CarbonImmutable::parse($result['covered_to'])->utc()->format('H:i').' UTC';
        }

        return $text;
    }
}
