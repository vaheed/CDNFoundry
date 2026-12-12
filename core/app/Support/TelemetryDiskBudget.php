<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Keeps free space on the ClickHouse disk by dropping the oldest telemetry partitions when it runs low.
 *
 * Retention (TTL) is the normal bound. This is the emergency bound for a disk that fills before retention expires: when free
 * space, counting parts already waiting for removal, falls under the platform minimum, whole partitions are dropped oldest
 * first until the minimum plus a margin is reached. Partitions go in tiers, and a tier is touched only when the one before it
 * has nothing left to give: ClickHouse's own diagnostic logs, then raw events and the short-lived rollups, then the hourly
 * rollups, then the daily rollups. Each tier keeps a floor that is never dropped: today's raw data, and the current and the
 * previous month of every rollup, which the usage build and 95th-percentile billing read. Dropping a partition is instant and
 * never rewrites data. Telemetry never decides serving, so losing it never stops traffic.
 */
final class TelemetryDiskBudget
{
    /** Points of free space above the minimum to reach once dropping starts, so the next run does not start again at once. */
    public const MARGIN_PERCENT = 5;

    /** Partitions one run may drop; a disk that needs more is relieved over the next runs. */
    public const MAXIMUM_DROPS = 100;

    public const STATE_KEY = 'telemetry:disk_budget';

    /** @var array<string, list<string>> Tiers in the order they give up space. */
    public const TIERS = [
        'raw' => ['edge_events', 'dns_events', 'edge_traffic_1m', 'edge_volume_1m', 'dns_traffic_1m'],
        'hourly' => ['edge_hourly', 'security_hourly', 'rule_matches_hourly', 'dns_hourly', 'dns_top_names', 'edge_traffic_hourly',
            'edge_usage_5m', 'edge_usage_hourly', 'edge_volume_hourly', 'tls_failures_hourly'],
        'daily' => ['edge_daily', 'dns_daily', 'edge_traffic_daily'],
    ];

    /** ClickHouse's own logs, including the copies it renames to `<name>_<n>` when an upgrade changes their columns. */
    private const DIAGNOSTIC_TABLE = '/^[a-z_]+_log(_[0-9]+)?$/';

    /**
     * @return array{free_ratio: float, minimum_ratio: float, dropped: list<array{table: string, partition: string, bytes: int}>, exhausted: bool}
     */
    public function enforce(int $minimumFreePercent): array
    {
        $disk = $this->select("SELECT toUInt64(free_space) AS free, toUInt64(total_space) AS total FROM system.disks WHERE name = 'default'")[0] ?? null;
        if ($disk === null || (int) $disk['total'] === 0) {
            throw new RuntimeException('ClickHouse reported no default disk.');
        }
        $total = (int) $disk['total'];
        $pending = (int) ($this->select("SELECT toUInt64(sum(bytes_on_disk)) AS bytes FROM system.parts WHERE NOT active AND disk_name = 'default'")[0]['bytes'] ?? 0);
        $free = (int) $disk['free'] + $pending;
        $minimum = $minimumFreePercent / 100;
        $result = ['free_ratio' => round($free / $total, 4), 'minimum_ratio' => $minimum, 'dropped' => [], 'exhausted' => false];
        if ($free >= $minimum * $total) {
            $this->remember($result);

            return $result;
        }
        $needed = (int) ceil(($minimumFreePercent + self::MARGIN_PERCENT) / 100 * $total) - $free;
        $released = 0;
        foreach ($this->candidates(CarbonImmutable::now('UTC')) as $candidate) {
            if ($released >= $needed || count($result['dropped']) >= self::MAXIMUM_DROPS) {
                break;
            }
            $this->execute("ALTER TABLE {$candidate['database']}.{$candidate['table']} DROP PARTITION ID '{$candidate['partition']}'");
            $released += $candidate['bytes'];
            $result['dropped'][] = ['table' => "{$candidate['database']}.{$candidate['table']}", 'partition' => $candidate['partition'], 'bytes' => $candidate['bytes']];
            Log::warning('Dropped a telemetry partition because the ClickHouse disk is low on free space', [
                'event' => 'telemetry_partition_dropped', 'error_code' => "{$candidate['database']}.{$candidate['table']}:{$candidate['partition']}",
            ]);
        }
        $result['exhausted'] = $released < $needed && count($result['dropped']) < self::MAXIMUM_DROPS;
        $this->remember($result);

        return $result;
    }

    /**
     * Every partition that may be dropped now, in the order it goes: tier by tier, oldest first inside a tier.
     *
     * @return list<array{database: string, table: string, partition: string, bytes: int, end: int, tier: int}>
     */
    public function candidates(CarbonImmutable $now): array
    {
        $tables = array_merge(...array_values(self::TIERS));
        $rows = $this->select("SELECT database, table, partition_id AS partition, toUInt64(sum(bytes_on_disk)) AS bytes FROM system.parts WHERE active AND disk_name = 'default' AND ("
            ."(database = 'cdnf' AND table IN ('".implode("', '", $tables)."')) OR (database = 'system' AND match(table, '^[a-z_]+_log(_[0-9]+)?$'))"
            .') GROUP BY database, table, partition_id');
        $today = $now->startOfDay()->getTimestamp();
        // A month partition ends at the start of the next month: ending by the start of last month keeps the current and the previous one.
        $rollupFloor = $now->startOfMonth()->subMonth()->getTimestamp();
        $candidates = [];
        foreach ($rows as $row) {
            $end = self::partitionEnd((string) $row['partition']);
            if ($end === null) {
                continue;
            }
            if ($row['database'] === 'system') {
                if (preg_match(self::DIAGNOSTIC_TABLE, (string) $row['table']) !== 1 || $end > $today && preg_match('/_[0-9]+$/', (string) $row['table']) !== 1) {
                    continue;
                }
                $tier = 0;
            } else {
                $name = self::tierOf((string) $row['table']);
                // Only the listed tables are ever dropped, whatever else the server reports.
                if ($name === null) {
                    continue;
                }
                $tier = 1 + (int) array_search($name, array_keys(self::TIERS), true);
                if ($end > ($tier === 1 ? $today : $rollupFloor)) {
                    continue;
                }
            }
            $candidates[] = ['database' => (string) $row['database'], 'table' => (string) $row['table'], 'partition' => (string) $row['partition'], 'bytes' => (int) $row['bytes'], 'end' => $end, 'tier' => $tier];
        }
        usort($candidates, fn (array $a, array $b): int => [$a['tier'], $a['end'], $a['table']] <=> [$b['tier'], $b['end'], $b['table']]);

        return $candidates;
    }

    /** The end of a partition named by day (`YYYYMMDD`) or month (`YYYYMM`), as a UTC timestamp; null for any other name. */
    public static function partitionEnd(string $partition): ?int
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})?$/', $partition, $parts) !== 1 || ! checkdate((int) $parts[2], isset($parts[3]) ? (int) $parts[3] : 1, (int) $parts[1])) {
            return null;
        }
        $start = CarbonImmutable::create((int) $parts[1], (int) $parts[2], isset($parts[3]) ? (int) $parts[3] : 1, 0, 0, 0, 'UTC');

        return (isset($parts[3]) ? $start->addDay() : $start->addMonth())->getTimestamp();
    }

    private static function tierOf(string $table): ?string
    {
        foreach (self::TIERS as $tier => $tables) {
            if (in_array($table, $tables, true)) {
                return $tier;
            }
        }

        return null;
    }

    /** @param array{free_ratio: float, minimum_ratio: float, dropped: list<array>, exhausted: bool} $result */
    private function remember(array $result): void
    {
        $previous = Cache::get(self::STATE_KEY);
        Cache::forever(self::STATE_KEY, [
            'checked_at' => now()->getTimestamp(), 'free_ratio' => $result['free_ratio'], 'minimum_ratio' => $result['minimum_ratio'],
            'exhausted' => $result['exhausted'], 'dropped_total' => (int) (is_array($previous) ? ($previous['dropped_total'] ?? 0) : 0) + count($result['dropped']),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function select(string $sql): array
    {
        $body = trim($this->execute($sql.' FORMAT JSONEachRow'));

        return $body === '' ? [] : array_map(fn (string $line): array => json_decode($line, true, 8, JSON_THROW_ON_ERROR), explode("\n", $body));
    }

    /** Runs as the control-plane writer, the account allowed to drop these partitions and nothing else. */
    private function execute(string $sql): string
    {
        $configuration = config('services.clickhouse');
        try {
            $response = Http::baseUrl(rtrim($configuration['url'], '/'))
                ->withBasicAuth($configuration['zones_username'], $configuration['zones_password'])
                ->connectTimeout(2)->timeout(30)->withBody($sql, 'text/plain')
                ->post('/?'.http_build_query(['database' => $configuration['database']]));
        } catch (ConnectionException $exception) {
            throw new RuntimeException('ClickHouse is unavailable.', previous: $exception);
        }
        if (! $response->successful()) {
            preg_match('/Code: (\d+)\..*\(([A-Z][A-Z_]+)\) \(version /s', $response->body(), $error);
            throw new RuntimeException('ClickHouse refused a disk budget statement: '.($error[2] ?? 'HTTP '.$response->status()));
        }

        return $response->body();
    }
}
