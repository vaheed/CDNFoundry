<?php

namespace App\Support;

use App\Models\Domain;

/**
 * Reads one stored edge event for a person. The event store keeps an empty string, not null, for a field an event never had, so
 * every value is tested with filled(); `??` would show the empty string and hide the useful field behind it.
 */
class EdgeLogRow
{
    /** @param  array<string, mixed>  $row */
    public static function title(array $row): string
    {
        foreach (['hostname', 'edge_id'] as $key) {
            if (filled($row[$key] ?? null)) {
                return (string) $row[$key];
            }
        }

        return ((int) ($row['domain_id'] ?? 0) > 0 ? Domain::nameFor((int) $row['domain_id']) : null) ?? 'Platform event';
    }

    /** What happened: the request line, or the kind of event when there was no request. @param  array<string, mixed>  $row */
    public static function summary(array $row): string
    {
        $request = trim((string) ($row['method'] ?? '').' '.(string) ($row['path'] ?? ''));
        if ($request !== '') {
            return $request;
        }

        return str((string) ($row['event_type'] ?? ''))->replace('_', ' ')->ucfirst()->toString() ?: 'Event';
    }

    /** Gateway statuses the edge records when an origin fails. */
    private const ORIGIN_STATUSES = ['500' => 'Internal server error', '501' => 'Not implemented', '502' => 'Bad gateway', '503' => 'Service unavailable', '504' => 'Gateway timeout'];

    /** The stored origin error is the status of each origin attempt, for example "502, 200"; other text is shown as recorded. */
    public static function originError(string $error): string
    {
        $attempts = preg_split('/\s*[,:]\s*/', trim($error), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($attempts === [] || array_filter($attempts, fn (string $attempt): bool => ! ctype_digit($attempt) && $attempt !== '-') !== []) {
            return str($error)->replace('_', ' ')->ucfirst()->toString();
        }

        return implode(', then ', array_map(fn (string $status): string => $status === '-' ? 'no response' : trim($status.' '.(self::ORIGIN_STATUSES[$status] ?? '')), $attempts));
    }

    /** The cache result of a request; empty means the cache was not consulted. */
    public static function cacheResult(string $status): string
    {
        return $status === '' ? 'Not looked up' : ucfirst(strtolower($status));
    }

    /** One short reason in words, or null. @param  array<string, mixed>  $row */
    public static function reason(array $row): ?string
    {
        // An upload finding names itself better than the response code it led to, and Observe has no other trace.
        if (in_array($row['upload_verdict'] ?? '', ['detected', 'blocked', 'unsupported', 'timed_out', 'failed'], true)) {
            return 'Upload '.str((string) (($row['upload_reason'] ?? '') ?: $row['upload_verdict']))->replace('_', ' ')->toString();
        }
        foreach (['origin_error', 'tls_error', 'security_reason'] as $key) {
            if (filled($row[$key] ?? null)) {
                return str((string) $row[$key])->replace('_', ' ')->ucfirst()->toString();
            }
        }

        return filled($row['waf_action'] ?? null) && ($row['waf_action'] ?? '') !== 'pass' ? 'WAF '.$row['waf_action'] : null;
    }

    /**
     * The status as the person should read it. Status 0 means the cell never got a response, which is a failure, not a success to hide.
     *
     * @param  array<string, mixed>  $row
     * @return array{label: string, tone: string}|null
     */
    public static function status(array $row): ?array
    {
        if (! isset($row['status'])) {
            return null;
        }
        $status = (int) $row['status'];
        if ($status === 0) {
            return ['label' => 'No response', 'tone' => 'danger'];
        }

        return ['label' => (string) $status, 'tone' => $status >= 500 ? 'danger' : ($status >= 400 ? 'warning' : 'success')];
    }
}
