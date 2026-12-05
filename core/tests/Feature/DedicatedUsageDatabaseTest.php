<?php

namespace Tests\Feature;

use App\Enums\DomainLifecycleState;
use App\Models\Domain;
use App\Models\UsageCounterProducer;
use App\Models\UsageRollup;
use App\Support\UsageDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The usage tables can live on their own database. Here the dedicated store is a second in-memory connection, so the control
 * connection and the usage connection are provably different databases.
 */
class DedicatedUsageDatabaseTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        UsageDatabase::forgetFailure();
        parent::tearDown();
    }

    private function dedicated(string $database = ':memory:'): void
    {
        config(['database.connections.usage' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => false], 'database.usage_connection' => 'usage']);
        DB::purge('usage');
        UsageDatabase::forgetFailure();
    }

    private function migratedStore(): void
    {
        $this->dedicated();
        Artisan::call('migrate', ['--database' => 'usage', '--path' => 'database/migrations/usage', '--force' => true]);
    }

    private function domain(string $name): Domain
    {
        return Domain::query()->create(['name' => $name, 'display_name' => $name, 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
    }

    private function row(Domain $domain): void
    {
        $start = CarbonImmutable::now('UTC')->startOfHour()->subHours(2);
        UsageRollup::query()->create(['domain_id' => $domain->id, 'interval_start' => $start, 'interval_end' => $start->addHour(), 'granularity' => 'hour', 'requests' => 42, 'bytes_in' => 1, 'bytes_out' => 2, 'status' => 'finalized', 'source_finalized_at' => $start->addHour(), 'domain_name' => $domain->name]);
    }

    public function test_a_colocated_install_uses_the_default_connection(): void
    {
        $this->assertFalse(UsageDatabase::dedicated());
        $this->assertSame(DB::getDefaultConnection(), (new UsageRollup)->getConnection()->getName());
        $this->row($this->domain('colocated.example'));
        $this->assertDatabaseHas('usage_rollups', ['requests' => 42]);
    }

    public function test_usage_rows_are_written_to_the_usage_database_and_nowhere_else(): void
    {
        $this->migratedStore();
        $this->row($this->domain('split.example'));

        $this->assertSame(1, DB::connection('usage')->table('usage_rollups')->count());
        $this->assertSame(0, DB::connection()->table('usage_rollups')->count(), 'the control database receives no usage row');
        $this->assertSame(1, DB::connection()->table('domains')->count(), 'desired state stays on the control database');
        $this->assertSame(0, UsageCounterProducer::query()->count());
        $this->assertSame('usage', (new UsageCounterProducer)->getConnectionName());
    }

    public function test_the_store_recovers_without_a_restart(): void
    {
        $this->dedicated('/nonexistent-usage-directory/usage.sqlite');
        $this->assertFalse(UsageDatabase::reachable());
        $this->migratedStore();
        $this->assertTrue(UsageDatabase::reachable());
    }

    public function test_the_ledger_prunes_producers_of_a_deleted_edge_without_a_foreign_key(): void
    {
        $this->migratedStore();
        $gone = '11111111-1111-4111-8111-111111111111';
        UsageCounterProducer::query()->create(['edge_id' => $gone, 'kind' => 'cell', 'name' => 'cell-01', 'generation' => 'g1', 'last_report_at' => now(), 'closed_at' => null]);

        Artisan::call('cdnf:usage:reconcile');

        $this->assertSame(0, UsageCounterProducer::query()->count());
    }

    private function colocatedRow(int $domainId, string $start, int $requests, string $updatedAt): array
    {
        return ['domain_id' => $domainId, 'interval_start' => $start, 'interval_end' => CarbonImmutable::parse($start)->addHour()->toDateTimeString(), 'granularity' => 'hour', 'requests' => $requests, 'bytes_in' => 1, 'bytes_out' => 2, 'status' => 'finalized', 'created_at' => $updatedAt, 'updated_at' => $updatedAt];
    }

    public function test_the_copy_moves_the_history_proves_it_and_never_overwrites_newer_usage_rows(): void
    {
        // History written while usage was colocated.
        $domain = $this->domain('history.example');
        DB::table('usage_rollups')->insert([
            $this->colocatedRow($domain->id, '2026-12-01 10:00:00', 10, '2026-12-01 11:00:00'),
            $this->colocatedRow($domain->id, '2026-12-01 11:00:00', 20, '2026-12-01 12:00:00'),
        ]);
        DB::table('usage_coverage')->insert(['interval_start' => '2026-12-01 10:00:00', 'interval_end' => '2026-12-01 11:00:00', 'status' => 'finalized', 'domains_with_traffic' => 1, 'built_at' => '2026-12-01 11:05:00']);
        $this->migratedStore();

        $this->artisan('cdnf:usage:copy')->assertSuccessful();
        $this->assertSame(2, DB::connection('usage')->table('usage_rollups')->count());
        $this->assertSame(30, (int) DB::connection('usage')->table('usage_rollups')->sum('requests'));
        $this->assertSame(1, DB::connection('usage')->table('usage_coverage')->count());
        $this->assertSame(2, DB::connection()->table('usage_rollups')->count(), 'the control database keeps its rows until the owner drops them');

        // A pass after the switch: the usage database holds a newer value, the control database a late older one and a new row.
        DB::connection('usage')->table('usage_rollups')->where('requests', 10)->update(['requests' => 15, 'updated_at' => '2026-12-02 00:00:00']);
        DB::table('usage_rollups')->insert($this->colocatedRow($domain->id, '2026-12-01 12:00:00', 5, '2026-12-01 13:00:00'));
        $this->artisan('cdnf:usage:copy --verify')->assertFailed();
        $this->artisan('cdnf:usage:copy')->assertFailed();
        $this->assertSame(3, DB::connection('usage')->table('usage_rollups')->count());
        $this->assertSame(15, (int) DB::connection('usage')->table('usage_rollups')->where('interval_start', 'like', '2026-12-01 10:%')->value('requests'), 'a newer usage row is kept');
    }

    public function test_the_copy_refuses_a_colocated_install(): void
    {
        $this->artisan('cdnf:usage:copy')->assertFailed();
    }

    public function test_the_usage_restore_command_refuses_outside_a_maintenance_container_and_on_a_colocated_install(): void
    {
        $this->artisan('cdnf:backups:restore-usage')->assertFailed();
        config(['services.backups.restore_allowed' => true]);
        $this->artisan('cdnf:backups:restore-usage')->expectsOutputToContain('USAGE_DB_HOST is not set')->assertFailed();
        $this->migratedStore();
        $this->artisan('cdnf:backups:restore-usage not-a-snapshot')->expectsOutputToContain('Restic snapshot ID')->assertFailed();
    }
}
