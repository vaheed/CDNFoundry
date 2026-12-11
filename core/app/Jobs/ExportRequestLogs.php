<?php

namespace App\Jobs;

use App\Exceptions\AnalyticsUnavailableException;
use App\Exceptions\ExportStorageFailedException;
use App\Exceptions\ExportStorageFullException;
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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Writes the request events of one bounded window to a private file that the requester downloads. The window, the filters and
 * the domains are fixed when the export is requested, so what the file holds is what the requester was allowed to read then.
 * An export stops at MAX_ROWS or MAX_BYTES and says which, keeps its file for RETENTION_HOURS, and a requester has one
 * unfinished export at a time, held by a unique index. Client addresses stay masked, as on the page.
 *
 * Rows are written one domain at a time in domain id order, newest first within a domain, so each page reads only its own
 * domain's part of the table. Every write is checked and the file is synced before it is renamed: a short or failed write
 * fails the export with export_storage_failed instead of a short file with a full file's hash. All stored exports together stay
 * under MAX_STORED_BYTES.
 */
class ExportRequestLogs implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const TYPE = 'logs.export';

    public const FORMATS = ['csv' => 'text/csv; charset=UTF-8', 'ndjson' => 'application/x-ndjson'];

    public const MAX_ROWS = 100000;

    public const MAX_BYTES = 67108864;

    public const RETENTION_HOURS = 24;

    /** The total size of every stored export, finished or being written. A new export needs room for MAX_BYTES more. */
    public const MAX_STORED_BYTES = 2147483648;

    /** A running export that has not finished a page for this long is closed, so its owner can start another. */
    public const STALL_MINUTES = 10;

    /**
     * Rows per query. ClickHouse reads at least one granule of 8,192 rows from every part that holds the window, so a page
     * reads several rows for each row it returns. Measured with every field: 1,000 rows add about 34 MiB to the worker, and
     * 2,500 already passed 128 MiB, so the page stays at 1,000.
     */
    protected const PAGE = 1000;

    private const BUSY = 'An export of yours is still running. Wait for it to finish.';

    /**
     * A failed page is tried again after these pauses. Each outlasts the ten seconds for which the store, after a failure,
     * answers unavailable without asking ClickHouse, so every retry is a real query.
     */
    private const RETRY_SECONDS = [11, 11];

    public int $tries = 1;

    public int $timeout = 270;

    public function __construct(public string $operationId)
    {
        // Exports have their own lane with one worker, so they never delay bulk maintenance or each other's owners' changes.
        $this->onQueue('log_exports');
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
        self::closeStalled($user);
        abort_if(Operation::query()->where('type', self::TYPE)->whereIn('status', ['pending', 'running'])->where('input->user_id', $user->getKey())->exists(), 409, self::BUSY);
        if (! self::hasRoom()) {
            throw new ExportStorageFullException;
        }
        try {
            $operation = Operation::query()->create([
                'actor_id' => $user->getKey(), 'type' => self::TYPE, 'status' => 'pending', 'domain_id' => $singleDomainId,
                'input' => [
                    'user_id' => $user->getKey(), 'domain_ids' => $domainIds, 'format' => $format, 'internal' => $internal,
                    'from' => $window['from']->utc()->toIso8601String(), 'to' => $window['to']->utc()->toIso8601String(), 'filters' => $filters->toArray(),
                ],
            ]);
        } catch (UniqueConstraintViolationException) {
            abort(409, self::BUSY);
        }
        AuditLog::record($user, 'logs.export_requested', $operation, ['domain_id' => $singleDomainId, 'from' => $window['from']->toIso8601String(), 'to' => $window['to']->toIso8601String(), 'format' => $format], $ipAddress);
        self::dispatch($operation->id)->afterCommit();

        return $operation;
    }

    /** A worker killed while writing leaves its export running; after STALL_MINUTES without a page it is closed. */
    public static function closeStalled(User $user): void
    {
        Operation::query()->where('type', self::TYPE)->where('status', 'running')->where('input->user_id', $user->getKey())
            ->where('updated_at', '<', now()->subMinutes(self::STALL_MINUTES))->get()
            ->each(function (Operation $operation): void {
                $operation->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'export_stalled: The export stopped making progress. Request a new one.']);
                Storage::disk('local')->delete(self::path($operation).'.part');
            });
    }

    /** Room for one more export of the largest size, both under the total for stored exports and on the disk itself. */
    public static function hasRoom(): bool
    {
        $disk = Storage::disk('local');
        $stored = 0;
        foreach ($disk->files('log-exports') as $file) {
            $stored += (int) $disk->size($file);
        }
        $free = @disk_free_space($disk->path(''));

        return $stored + self::MAX_BYTES <= self::MAX_STORED_BYTES && ($free === false || $free >= self::MAX_BYTES);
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
            if (! @$disk->move($partial, $final) || ! $disk->exists($final) || (int) $disk->size($final) !== $result['bytes']) {
                throw new ExportStorageFailedException('The finished export could not be moved into place.');
            }
            $operation->update(['status' => 'succeeded', 'finished_at' => now(), 'result' => [
                ...$result, 'available' => true, 'expires_at' => now()->addHours(self::RETENTION_HOURS)->toIso8601String(),
            ]]);
        } catch (Throwable $exception) {
            $disk->delete([$partial, $final]);
            $error = match (true) {
                $exception instanceof AnalyticsUnavailableException => 'analytics_unavailable: Analytics are temporarily unavailable.',
                $exception instanceof ExportStorageFailedException => 'export_storage_failed: The export could not be stored. Try again later.',
                default => 'export_failed: The export could not be written.',
            };
            $operation->update(['status' => 'failed', 'finished_at' => now(), 'error' => $error]);
            if (! $exception instanceof AnalyticsUnavailableException) {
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

    /**
     * @return array{format: string, rows: int, bytes: int, sha256: string, truncated: bool, stopped_by: ?string, covered_from: string, covered_to: string, domains_complete: int, domains_total: int}
     */
    private function write(AnalyticsStore $store, Operation $operation, string $file): array
    {
        $input = $operation->input;
        $format = $input['format'];
        $internal = (bool) $input['internal'];
        $filters = LogFilters::parse($input['filters'], 'requests', $internal);
        $range = ['from' => CarbonImmutable::parse($input['from'])->utc(), 'to' => CarbonImmutable::parse($input['to'])->utc(), 'raw' => true];
        // An empty list means every domain was removed from the requester since the request.
        $domains = $input['domain_ids'] === null
            ? array_map(fn (int $id): Domain => tap(new Domain, fn (Domain $domain) => $domain->id = $id), $this->attempt(fn (): array => $store->logDomainIds($range, $filters, static::MAX_ROWS)))
            : Domain::query()->whereKey($input['domain_ids'])->orderBy('id')->limit(AnalyticsStore::MAX_SCOPE_DOMAINS)->get()->all();
        $handle = @fopen($file, 'wb') ?: throw new ExportStorageFailedException('The export file could not be opened.');
        $hash = hash_init('sha256');
        $bytes = $rows = $complete = 0;
        $stoppedBy = null;
        $oldest = null;
        $emit = function (string $line) use ($handle, $hash, &$bytes): void {
            if (@fwrite($handle, $line) !== strlen($line)) {
                throw new ExportStorageFailedException('A write to the export file was short.');
            }
            hash_update($hash, $line);
            $bytes += strlen($line);
        };
        try {
            $header = false;
            foreach ($domains as $domain) {
                if ($rows >= static::MAX_ROWS || $bytes >= static::MAX_BYTES) {
                    $stoppedBy = $rows >= static::MAX_ROWS ? 'rows' : 'bytes';
                    break;
                }
                $cursor = null;
                do {
                    $page = $this->attempt(fn (): array => $store->logEvents($domain, $range, $filters, $cursor, $internal, min(static::PAGE, static::MAX_ROWS - $rows)));
                    foreach ($page['items'] as $row) {
                        if ($format === 'csv' && ! $header) {
                            $emit(self::csvLine(array_keys($row)));
                            $header = true;
                        }
                        $emit($format === 'csv' ? self::csvLine(array_values($row)) : json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n");
                        $oldest = (string) ($row['occurred_at'] ?? $oldest);
                        $rows++;
                    }
                    // Progress: a running export whose row stops moving is closed after STALL_MINUTES.
                    $operation->touch();
                    $cursor = $page['next_cursor'];
                    $stoppedBy = $cursor === null ? null : ($rows >= static::MAX_ROWS ? 'rows' : ($bytes >= static::MAX_BYTES ? 'bytes' : null));
                } while ($cursor !== null && $stoppedBy === null);
                if ($stoppedBy !== null) {
                    break;
                }
                $complete++;
            }
            if (! @fflush($handle) || ! @fsync($handle)) {
                throw new ExportStorageFailedException('The export file could not be synced to disk.');
            }
        } finally {
            $closed = @fclose($handle);
        }
        clearstatcache(true, $file);
        if (! $closed || filesize($file) !== $bytes) {
            throw new ExportStorageFailedException('The export file is not the size that was written.');
        }

        return [
            'format' => $format, 'rows' => $rows, 'bytes' => $bytes, 'sha256' => hash_final($hash), 'truncated' => $stoppedBy !== null, 'stopped_by' => $stoppedBy,
            // With one domain a stopped file holds the newest rows, from covered_from to the end of the window.
            'covered_from' => $stoppedBy !== null && $oldest !== null ? CarbonImmutable::parse($oldest, 'UTC')->toIso8601String() : $range['from']->toIso8601String(),
            'covered_to' => $range['to']->toIso8601String(), 'domains_complete' => $complete, 'domains_total' => count($domains),
        ];
    }

    /**
     * One page, tried again after a short pause when the store is unavailable.
     *
     * @template T
     *
     * @param  \Closure(): T  $read
     * @return T
     */
    private function attempt(\Closure $read): mixed
    {
        foreach (self::RETRY_SECONDS as $pause) {
            try {
                return $read();
            } catch (AnalyticsUnavailableException) {
                Sleep::for($pause)->seconds();
            }
        }

        return $read();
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
