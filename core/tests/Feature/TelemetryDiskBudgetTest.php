<?php

namespace Tests\Feature;

use App\Support\TelemetryDiskBudget;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The oldest telemetry goes first when the ClickHouse disk runs low, and the kept floor is never dropped. */
class TelemetryDiskBudgetTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $statements = [];

    /** @param list<array{database: string, table: string, partition: string, bytes: int}> $parts */
    private function clickhouse(int $free, int $total, array $parts, int $pending = 0): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00:00', 'UTC'));
        Http::fake(function (Request $request) use ($free, $total, $parts, $pending) {
            $sql = $request->body();
            $this->statements[] = $sql;
            if (str_contains($sql, 'FROM system.disks')) {
                return Http::response(json_encode(['free' => $free, 'total' => $total]));
            }
            if (str_contains($sql, 'WHERE NOT active')) {
                return Http::response(json_encode(['bytes' => $pending]));
            }
            if (str_contains($sql, 'FROM system.parts')) {
                return Http::response(implode("\n", array_map(fn (array $part): string => json_encode($part), $parts)));
            }

            return Http::response('');
        });
    }

    /** @return list<string> */
    private function drops(): array
    {
        return array_values(array_filter($this->statements, fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));
    }

    private function part(string $database, string $table, string $partition, int $bytes = 100): array
    {
        return ['database' => $database, 'table' => $table, 'partition' => $partition, 'bytes' => $bytes];
    }

    public function test_nothing_is_dropped_while_free_space_is_above_the_minimum(): void
    {
        $this->clickhouse(200, 1000, [$this->part('cdnf', 'edge_events', '20261201')]);

        $result = app(TelemetryDiskBudget::class)->enforce(15);

        $this->assertSame([], $this->drops());
        $this->assertSame([0.2, false], [$result['free_ratio'], $result['exhausted']]);
    }

    public function test_parts_waiting_for_removal_count_as_free_space(): void
    {
        $this->clickhouse(100, 1000, [$this->part('cdnf', 'edge_events', '20261201')], 60);

        app(TelemetryDiskBudget::class)->enforce(15);

        $this->assertSame([], $this->drops(), 'a drop already waiting for removal frees its space within minutes');
    }

    public function test_the_oldest_partitions_go_first_until_the_minimum_plus_the_margin_is_reached(): void
    {
        // 10% free of 1000 bytes; 20% is the target, so 100 bytes must go.
        $this->clickhouse(100, 1000, [
            $this->part('cdnf', 'edge_events', '20261210', 60),
            $this->part('cdnf', 'dns_events', '20261208', 60),
            $this->part('cdnf', 'edge_events', '20261209', 60),
        ]);

        $result = app(TelemetryDiskBudget::class)->enforce(15);

        $this->assertSame([
            "ALTER TABLE cdnf.dns_events DROP PARTITION ID '20261208'",
            "ALTER TABLE cdnf.edge_events DROP PARTITION ID '20261209'",
        ], $this->drops());
        $this->assertFalse($result['exhausted']);
        $this->assertSame(2, Cache::get(TelemetryDiskBudget::STATE_KEY)['dropped_total']);
    }

    public function test_tiers_give_up_space_in_order_and_the_kept_floor_is_never_dropped(): void
    {
        $this->clickhouse(0, 1000, [
            $this->part('cdnf', 'edge_daily', '202601', 1),
            $this->part('cdnf', 'edge_traffic_hourly', '202609', 1),
            $this->part('cdnf', 'edge_traffic_hourly', '202611', 1),
            $this->part('cdnf', 'edge_usage_5m', '202612', 1),
            $this->part('cdnf', 'edge_events', '20261212', 1),
            $this->part('cdnf', 'edge_events', '20261211', 1),
            $this->part('system', 'query_log', '202612', 1),
            $this->part('system', 'query_log_2', '202612', 1),
            $this->part('system', 'text_log', '202611', 1),
            $this->part('system', 'parts', '202611', 1),
            $this->part('cdnf', 'served_zones', 'all', 1),
            $this->part('cdnf', 'schema_migrations', '202611', 1),
        ]);

        $result = app(TelemetryDiskBudget::class)->enforce(15);

        $this->assertSame([
            "ALTER TABLE system.text_log DROP PARTITION ID '202611'",
            "ALTER TABLE system.query_log_2 DROP PARTITION ID '202612'",
            "ALTER TABLE cdnf.edge_events DROP PARTITION ID '20261211'",
            "ALTER TABLE cdnf.edge_traffic_hourly DROP PARTITION ID '202609'",
            "ALTER TABLE cdnf.edge_daily DROP PARTITION ID '202601'",
        ], $this->drops(), 'today, the current and previous month of rollups, live logs of this month and unknown tables stay');
        $this->assertTrue($result['exhausted']);
    }

    public function test_the_command_reports_an_unreachable_clickhouse_without_failing(): void
    {
        Http::fake(fn () => Http::response('', 503));

        $this->artisan('cdnf:telemetry:enforce-disk-budget')->expectsOutputToContain('Telemetry disk budget not checked')->assertSuccessful();
        $this->assertNull(Cache::get(TelemetryDiskBudget::STATE_KEY));
    }

    public function test_metrics_report_the_last_check(): void
    {
        $this->clickhouse(50, 1000, [$this->part('cdnf', 'edge_events', '20261201', 500)]);
        $this->artisan('cdnf:telemetry:enforce-disk-budget')->expectsOutputToContain('dropped 1 partition(s)')->assertSuccessful();

        config(['services.metrics.token' => 'metrics-test-token']);
        $response = $this->withToken('metrics-test-token')->get('/metrics')->assertOk();

        foreach (['cdnfoundry_telemetry_disk_free_ratio 0.05', 'cdnfoundry_telemetry_disk_minimum_free_ratio 0.15', 'cdnfoundry_telemetry_partitions_dropped_total 1', 'cdnfoundry_telemetry_disk_budget_exhausted 0'] as $line) {
            $this->assertStringContainsString($line, $response->getContent());
        }
    }

    public function test_partition_names_by_day_and_by_month_have_an_end(): void
    {
        $this->assertSame(CarbonImmutable::parse('2026-12-11', 'UTC')->getTimestamp(), TelemetryDiskBudget::partitionEnd('20261210'));
        $this->assertSame(CarbonImmutable::parse('2027-01-01', 'UTC')->getTimestamp(), TelemetryDiskBudget::partitionEnd('202612'));
        $this->assertNull(TelemetryDiskBudget::partitionEnd('all'));
        $this->assertNull(TelemetryDiskBudget::partitionEnd('20261340'));
    }
}
