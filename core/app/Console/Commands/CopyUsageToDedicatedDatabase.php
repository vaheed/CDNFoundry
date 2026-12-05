<?php

namespace App\Console\Commands;

use App\Support\UsageDatabase;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the usage history of a colocated install to the dedicated usage database, and proves the copy. It only reads the control
 * database and only writes the usage database, in bounded chunks, so the application keeps running and keeps writing while it runs.
 * It is safe to run again: a row is matched by its natural key, and a row already on the usage database is replaced only by a source
 * row that was updated later, so a second pass after the switch never overwrites newer data.
 */
class CopyUsageToDedicatedDatabase extends Command
{
    protected $signature = 'cdnf:usage:copy {--verify : Only compare row counts and totals of both databases} {--chunk=1000 : Rows read per step}';

    protected $description = 'Copy the usage tables from the control database to the dedicated usage database and verify the copy';

    /** Natural key and the column that orders two versions of a row. */
    private const TABLES = [
        'usage_rollups' => ['key' => ['domain_id', 'interval_start', 'granularity'], 'version' => 'updated_at', 'totals' => ['requests', 'bytes_in', 'bytes_out', 'cache_hits', 'dns_queries', 'counted_requests', 'counted_bytes_in', 'counted_bytes_out']],
        'usage_coverage' => ['key' => ['interval_start'], 'version' => 'built_at', 'totals' => ['domains_with_traffic']],
        'usage_counter_producers' => ['key' => ['edge_id', 'kind', 'name', 'generation'], 'version' => 'updated_at', 'totals' => ['highest_sequence', 'last_contiguous_sequence']],
        'usage_counter_unattributed' => ['key' => ['interval_start'], 'version' => 'updated_at', 'totals' => ['requests', 'bytes_in', 'bytes_out']],
    ];

    public function handle(): int
    {
        if (! UsageDatabase::dedicated()) {
            $this->error('USAGE_DB_HOST is not set: usage is on the control database and there is nothing to copy.');

            return self::FAILURE;
        }
        if (! UsageDatabase::reachable()) {
            $this->error('The usage database does not answer.');

            return self::FAILURE;
        }
        $source = DB::connection();
        $target = UsageDatabase::connection();
        foreach (array_keys(self::TABLES) as $table) {
            if (! Schema::connection($target->getName())->hasTable($table)) {
                $this->error("The usage database has no {$table}. Run: php artisan migrate --database=usage --path=database/migrations/usage --force");

                return self::FAILURE;
            }
        }
        if (! $this->option('verify')) {
            $chunk = max(100, min(5000, (int) $this->option('chunk')));
            foreach (self::TABLES as $table => $definition) {
                $this->info("Copied {$this->copy($source, $target, $table, $definition, $chunk)} rows of {$table}.");
            }
        }

        return $this->verify($source, $target) ? self::SUCCESS : self::FAILURE;
    }

    private function copy(Connection $source, Connection $target, string $table, array $definition, int $chunk): int
    {
        $columns = array_values(array_diff(Schema::connection($source->getName())->getColumnListing($table), ['id']));
        $names = implode(', ', array_map(fn (string $column): string => '"'.$column.'"', $columns));
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $key = implode(', ', array_map(fn (string $column): string => '"'.$column.'"', $definition['key']));
        $version = $definition['version'];
        $assignments = implode(', ', array_map(fn (string $column): string => '"'.$column.'" = excluded."'.$column.'"', array_values(array_diff($columns, $definition['key']))));
        $sql = "INSERT INTO {$table} ({$names}) VALUES ({$placeholders}) ON CONFLICT ({$key}) DO UPDATE SET {$assignments} WHERE excluded.\"{$version}\" > {$table}.\"{$version}\"";
        $copied = 0;
        $source->table($table)->orderBy('id')->chunkById($chunk, function ($rows) use ($target, $columns, $sql, &$copied): void {
            $target->transaction(function () use ($rows, $target, $columns, $sql, &$copied): void {
                foreach ($rows as $row) {
                    $values = (array) $row;
                    $target->statement($sql, array_map(fn (string $column) => $values[$column] ?? null, $columns));
                    $copied++;
                }
            });
        });

        return $copied;
    }

    private function verify(Connection $source, Connection $target): bool
    {
        $same = true;
        foreach (self::TABLES as $table => $definition) {
            $left = $this->measure($source, $table, $definition['totals']);
            $right = $this->measure($target, $table, $definition['totals']);
            $match = $left === $right;
            $same = $same && $match;
            $line = "{$table}: control {$left['rows']} rows, usage {$right['rows']} rows";
            $match ? $this->info("{$line}, totals equal.") : $this->error("{$line}, totals differ: ".json_encode(['control' => $left, 'usage' => $right]));
        }

        return $same;
    }

    /** @return array<string, int> */
    private function measure(Connection $connection, string $table, array $totals): array
    {
        $selects = ['count(*) as rows_total'];
        foreach ($totals as $column) {
            $selects[] = "coalesce(sum({$column}), 0) as {$column}";
        }
        $row = (array) $connection->table($table)->selectRaw(implode(', ', $selects))->first();

        return ['rows' => (int) $row['rows_total'], ...array_map('intval', array_diff_key($row, ['rows_total' => 0]))];
    }
}
