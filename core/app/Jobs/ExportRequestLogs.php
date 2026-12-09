<?php

namespace App\Jobs;

use App\Exceptions\AnalyticsUnavailableException;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\User;
use App\Support\AnalyticsStore;
use App\Support\LogFilters;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Writes the request events of one bounded window to a private file that the requester downloads. The window, the filters and
 * the domains are fixed when the export is requested, so what the file holds is what the requester was allowed to read then.
 * An export stops at MAX_ROWS or MAX_BYTES and says so, keeps its file for RETENTION_HOURS, and a requester has one
 * unfinished export at a time. Client addresses stay masked, as on the page.
 */
class ExportRequestLogs implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TYPE = 'logs.export';

    public const FORMATS = ['csv' => 'text/csv; charset=UTF-8', 'ndjson' => 'application/x-ndjson'];

    public const MAX_ROWS = 100000;

    public const MAX_BYTES = 67108864;

    public const RETENTION_HOURS = 24;

    private const PAGE = 1000;

    public int $tries = 1;

    public int $timeout = 270;

    public function __construct(public string $operationId)
    {
        $this->onQueue('bulk_maintenance');
    }

    /**
     * Accepts an export. The domains are the ones the requester may read now: null for every domain.
     *
     * @param  list<int>|null  $domainIds
     * @param  array{from: CarbonImmutable, to: CarbonImmutable}  $window
     */
    public static function request(User $user, ?array $domainIds, ?int $singleDomainId, array $window, LogFilters $filters, string $format, bool $internal, ?string $ipAddress = null): Operation
    {
        abort_unless(isset(self::FORMATS[$format]), 422, 'The export format must be csv or ndjson.');
        abort_if(Operation::query()->where('type', self::TYPE)->whereIn('status', ['pending', 'running'])->where('input->user_id', $user->getKey())->exists(), 409, 'An export of yours is still running. Wait for it to finish.');
        $operation = Operation::query()->create([
            'actor_id' => $user->getKey(), 'type' => self::TYPE, 'status' => 'pending', 'domain_id' => $singleDomainId,
            'input' => [
                'user_id' => $user->getKey(), 'domain_ids' => $domainIds, 'format' => $format, 'internal' => $internal,
                'from' => $window['from']->utc()->toIso8601String(), 'to' => $window['to']->utc()->toIso8601String(), 'filters' => $filters->toArray(),
            ],
        ]);
        AuditLog::record($user, 'logs.export_requested', $operation, ['domain_id' => $singleDomainId, 'from' => $window['from']->toIso8601String(), 'to' => $window['to']->toIso8601String(), 'format' => $format], $ipAddress);
        self::dispatch($operation->id)->afterCommit();

        return $operation;
    }

    public static function path(Operation $operation): string
    {
        return "log-exports/{$operation->id}.{$operation->input['format']}";
    }

    public function handle(AnalyticsStore $store): void
    {
        $operation = Operation::query()->find($this->operationId);
        if ($operation === null || $operation->status !== 'pending') {
            return;
        }
        if (! app(PlatformSettings::class)->requestLogsEnabled()) {
            $operation->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'request_logs_disabled: Request logs are turned off by the administrator.']);

            return;
        }
        $operation->update(['status' => 'running', 'started_at' => now()]);
        $disk = Storage::disk('local');
        $final = self::path($operation);
        $partial = "{$final}.part";
        try {
            $disk->makeDirectory('log-exports');
            $result = $this->write($store, $operation, $disk->path($partial));
            $disk->move($partial, $final);
            $operation->update(['status' => 'succeeded', 'finished_at' => now(), 'result' => [
                ...$result, 'available' => true, 'expires_at' => now()->addHours(self::RETENTION_HOURS)->toIso8601String(),
            ]]);
        } catch (Throwable $exception) {
            $disk->delete($partial);
            $unavailable = $exception instanceof AnalyticsUnavailableException;
            $operation->update(['status' => 'failed', 'finished_at' => now(), 'error' => $unavailable ? 'analytics_unavailable: Analytics are temporarily unavailable.' : 'export_failed: The export could not be written.']);
            if (! $unavailable) {
                report($exception);
            }
        }
    }

    /** A job that dies outside the writer, or runs past its timeout, must not leave the export waiting and block the next one. */
    public function failed(Throwable $exception): void
    {
        Operation::query()->whereKey($this->operationId)->whereIn('status', ['pending', 'running'])
            ->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'export_failed: The export could not be written.']);
        Storage::disk('local')->delete(self::path(Operation::query()->findOrFail($this->operationId)).'.part');
    }

    /** @return array{format: string, rows: int, bytes: int, sha256: string, truncated: bool} */
    private function write(AnalyticsStore $store, Operation $operation, string $file): array
    {
        $input = $operation->input;
        $format = $input['format'];
        $internal = (bool) $input['internal'];
        $filters = LogFilters::parse($input['filters'], 'requests', $internal);
        $range = ['from' => CarbonImmutable::parse($input['from'])->utc(), 'to' => CarbonImmutable::parse($input['to'])->utc(), 'raw' => true];
        $scope = $input['domain_ids'] === null ? null : Domain::query()->whereKey($input['domain_ids'])->orderBy('name')->limit(AnalyticsStore::MAX_SCOPE_DOMAINS)->get()->all();
        $handle = fopen($file, 'wb');
        $hash = hash_init('sha256');
        $bytes = $rows = 0;
        $truncated = false;
        $emit = function (string $line) use ($handle, $hash, &$bytes): void {
            fwrite($handle, $line);
            hash_update($hash, $line);
            $bytes += strlen($line);
        };
        try {
            $cursor = null;
            $header = false;
            do {
                // An empty scope means every domain was removed from the requester since the request.
                $page = $scope === [] ? ['items' => [], 'next_cursor' => null] : $store->logEvents($scope, $range, $filters, $cursor, $internal, min(self::PAGE, self::MAX_ROWS - $rows));
                foreach ($page['items'] as $row) {
                    if ($format === 'csv' && ! $header) {
                        $emit(self::csvLine(array_keys($row)));
                        $header = true;
                    }
                    $emit($format === 'csv' ? self::csvLine(array_values($row)) : json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
                    $rows++;
                }
                $cursor = $page['next_cursor'];
                if ($cursor !== null && ($rows >= self::MAX_ROWS || $bytes >= self::MAX_BYTES)) {
                    $truncated = true;
                    break;
                }
            } while ($cursor !== null);
        } finally {
            fclose($handle);
        }

        return ['format' => $format, 'rows' => $rows, 'bytes' => $bytes, 'sha256' => hash_final($hash), 'truncated' => $truncated];
    }

    /**
     * One CSV line. A cell a spreadsheet would read as a formula starts with an apostrophe: paths and user agents come from
     * clients, so any of them can begin with `=`, `+`, `-` or `@`.
     *
     * @param  list<mixed>  $cells
     */
    private static function csvLine(array $cells): string
    {
        $cells = array_map(function (mixed $cell): string {
            $text = is_array($cell) ? json_encode($cell, JSON_UNESCAPED_SLASHES) : (string) $cell;

            return $text !== '' && ! is_numeric($text) && str_contains("=+-@\t\r", $text[0]) ? "'{$text}" : $text;
        }, $cells);
        $stream = fopen('php://memory', 'w+b');
        fputcsv($stream, $cells, ',', '"', '');
        rewind($stream);
        $line = stream_get_contents($stream);
        fclose($stream);

        return $line;
    }
}
