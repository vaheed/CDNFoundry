<?php

namespace App\Support;

use App\Exceptions\UsageUnavailableException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;

/**
 * The one place that knows where the usage tables live. With USAGE_DB_HOST unset they are on the control database and every
 * method resolves to the default connection. With it set they are on the dedicated usage database, which shares no
 * transaction, foreign key or join with the control database.
 */
final class UsageDatabase
{
    private const RETRY_SECONDS = 5.0;

    private static ?float $failedAt = null;

    /** The dedicated connection name, or null while usage is colocated with the control data. */
    public static function name(): ?string
    {
        $name = config('database.usage_connection');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public static function dedicated(): bool
    {
        return self::name() !== null;
    }

    public static function connection(): Connection
    {
        return DB::connection(self::name());
    }

    public static function table(string $table): Builder
    {
        return self::connection()->table($table);
    }

    /**
     * Run a usage read. When the dedicated usage database cannot be reached the read yields `$unavailable` instead of failing the page, and the
     * caller shows a bounded unavailable state. A colocated store has no separate failure mode: its errors are the control database's
     * errors and are not hidden here. After a failure no new attempt is made for a few seconds, so one page never waits per query.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @param  mixed  $unavailable  what the read yields when the store cannot be reached
     * @return T|mixed
     */
    public static function attempt(callable $read, mixed $unavailable = null): mixed
    {
        if (! self::dedicated()) {
            return $read();
        }
        if (self::$failedAt !== null && microtime(true) - self::$failedAt < self::RETRY_SECONDS) {
            return $unavailable;
        }
        try {
            $result = $read();
            self::$failedAt = null;

            return $result;
        } catch (QueryException|PDOException $exception) {
            self::$failedAt = microtime(true);
            Log::warning('The usage database did not answer.', ['error' => mb_substr($exception->getMessage(), 0, 300)]);

            return $unavailable;
        }
    }

    /** Forget a recorded failure. */
    public static function forgetFailure(): void
    {
        self::$failedAt = null;
    }

    /** Whether the usage database answers now. A colocated store is as available as the control database, which the caller already needs. */
    public static function reachable(): bool
    {
        if (! self::dedicated()) {
            return true;
        }

        return self::attempt(static function (): bool {
            self::connection()->selectOne('select 1');

            return true;
        }, false);
    }

    /** @throws UsageUnavailableException when the dedicated usage database cannot be reached */
    public static function require(): void
    {
        if (! self::reachable()) {
            throw new UsageUnavailableException('The usage database is unavailable.');
        }
    }
}
