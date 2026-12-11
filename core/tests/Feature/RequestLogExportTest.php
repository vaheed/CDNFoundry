<?php

namespace Tests\Feature;

use App\Filament\Domain\Pages\RequestLogs as DomainRequestLogs;
use App\Filament\Shared\Widgets\RequestLogExports;
use App\Jobs\ExportRequestLogs;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\User;
use App\Support\AnalyticsStore;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Tests\Concerns\BuildsRequestLogs;
use Tests\TestCase;

class RequestLogExportTest extends TestCase
{
    use BuildsRequestLogs;
    use RefreshDatabase;

    private function run_export(Operation $operation): Operation
    {
        (new ExportRequestLogs($operation->id))->handle(app(AnalyticsStore::class));

        return $operation->refresh();
    }

    public function test_an_export_is_accepted_validated_and_limited_to_one_unfinished_per_account(): void
    {
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        [, $foreign] = $this->ownedDomain('foreign.example.test');

        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports", ['format' => 'xml'])->assertStatus(422);
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports", ['filters' => [['field' => 'edge', 'operator' => 'equals', 'value' => 'x']]])->assertStatus(422);
        $this->actingAs($user)->postJson("/api/domains/{$foreign->id}/logs/requests/exports")->assertNotFound();
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports", ['from' => now()->subDays(2)->toIso8601String(), 'to' => now()->toIso8601String()])->assertStatus(422);

        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports", ['format' => 'ndjson', 'filters' => [['field' => 'status', 'operator' => 'at_least', 'value' => '500']]])
            ->assertStatus(202)->assertJsonPath('data.status', 'pending')->json('data.operation_id');
        Queue::assertPushed(ExportRequestLogs::class, fn (ExportRequestLogs $job): bool => $job->operationId === $id && $job->queue === 'log_exports');
        $this->assertSame($domain->id, Operation::query()->findOrFail($id)->domain_id);
        $this->actingAs($user)->getJson("/api/operations/{$id}")->assertOk()->assertJsonPath('data.type', 'logs.export');
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->assertStatus(409)->assertJsonPath('code', 'conflict');
        $this->assertDatabaseHas('audit_logs', ['action' => 'logs.export_requested']);

        $this->actingAs(User::factory()->create(['type' => 'admin']))->postJson('/api/admin/logs/requests/exports', ['domain_id' => $foreign->id])->assertStatus(202);
        $this->actingAs($user)->postJson('/api/admin/logs/requests/exports')->assertForbidden();
    }

    public function test_the_file_pages_through_the_window_masks_addresses_neutralizes_formulas_and_downloads_only_for_the_requester(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        $page = fn (int $count, string $prefix): string => collect(range(1, $count))->map(fn (int $n): string => json_encode($this->event($domain, [
            'event_id' => sprintf('%s-0000-4000-8000-%012d', $prefix, $n), 'path' => $n === 1 ? '=HYPERLINK("http://evil.example")' : "/p{$n}", 'status' => 200, 'user_agent' => '-1+1',
        ])))->implode("\n");
        Http::fake(['*' => fn (Request $request) => Http::response(($this->parametersOf($request)['param_cursor_id'] ?? '') === 'ffffffff-ffff-ffff-ffff-ffffffffffff' ? $page(1001, 'bbbbbbbb') : $page(2, 'aaaaaaaa'))]);
        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->json('data.operation_id');

        $operation = $this->run_export(Operation::query()->findOrFail($id));

        $this->assertSame('succeeded', $operation->status);
        $this->assertSame(1002, $operation->result['rows']);
        $this->assertFalse($operation->result['truncated']);
        $contents = Storage::disk('local')->get(ExportRequestLogs::path($operation));
        $this->assertSame($operation->result['sha256'], hash('sha256', $contents));
        $lines = explode("\n", trim($contents));
        $this->assertCount(1003, $lines);
        $this->assertStringStartsWith('occurred_at,event_id,', $lines[0]);
        $this->assertStringContainsString('203.0.113.0/24', $lines[1]);
        $this->assertStringNotContainsString('203.0.113.77', $contents);
        $this->assertStringContainsString("'=HYPERLINK", $contents);
        $this->assertStringContainsString("'-1+1", $contents);
        $this->assertStringNotContainsString('edge_id', $lines[0]);

        $this->actingAs($user)->get("/api/log-exports/{$id}/download")->assertOk()->assertHeader('X-Content-SHA256', $operation->result['sha256'])->assertDownload();
        $this->actingAs($user)->get("/log-exports/{$id}/download")->assertOk();
        $this->actingAs(User::factory()->create())->get("/api/log-exports/{$id}/download")->assertNotFound();
        $this->actingAs(User::factory()->create(['type' => 'admin']))->get("/api/log-exports/{$id}/download")->assertNotFound();
    }

    public function test_an_export_can_be_ndjson_and_an_admin_export_keeps_platform_fields(): void
    {
        Storage::fake('local');
        Queue::fake();
        [, $domain] = $this->ownedDomain();
        Http::fake(['*' => Http::response(json_encode($this->event($domain, ['edge_id' => 'edge-1', 'cell' => 'cell-a'])))]);
        $admin = User::factory()->create(['type' => 'admin']);
        $id = $this->actingAs($admin)->postJson('/api/admin/logs/requests/exports', ['format' => 'ndjson'])->json('data.operation_id');

        $operation = $this->run_export(Operation::query()->findOrFail($id));

        $row = json_decode(trim(Storage::disk('local')->get(ExportRequestLogs::path($operation))), true);
        $this->assertSame('edge-1', $row['edge_id']);
        $this->assertSame('203.0.113.0/24', $row['client_ip']);
        Http::assertSent(fn (Request $request): bool => str_contains($request->body(), 'edge_id') && ! str_contains($request->body(), 'domain_id IN'));
    }

    public function test_a_job_that_dies_marks_the_export_failed_so_the_next_one_can_start(): void
    {
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->assertStatus(202)->json('data.operation_id');

        (new ExportRequestLogs($id))->failed(new \RuntimeException('worker died'));

        $this->assertSame('failed', Operation::query()->findOrFail($id)->status);
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->assertStatus(202);
    }

    public function test_an_outage_fails_the_export_and_leaves_no_file(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        Sleep::fake(syncWithCarbon: true);
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->json('data.operation_id');

        $operation = $this->run_export(Operation::query()->findOrFail($id));

        $this->assertSame('failed', $operation->status);
        Sleep::assertSequence([Sleep::for(11)->seconds(), Sleep::for(11)->seconds()]);
        $this->assertStringStartsWith('analytics_unavailable', $operation->error);
        $this->assertSame([], Storage::disk('local')->files('log-exports'));
        $this->assertFalse(Operation::query()->unresolvedFailures()->whereKey($id)->exists(), 'a failed export belongs to the account that asked for it');
        $this->actingAs($user)->get("/api/log-exports/{$id}/download")->assertStatus(409);
        // The account may ask again once the first has finished.
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->assertStatus(202);
    }

    public function test_expired_files_are_deleted_and_answer_gone(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['*' => Http::response(json_encode($this->event($domain)))]);
        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->json('data.operation_id');
        $operation = $this->run_export(Operation::query()->findOrFail($id));
        Storage::disk('local')->put('log-exports/orphan.csv.part', 'x');
        touch(Storage::disk('local')->path('log-exports/orphan.csv.part'), now()->subDays(2)->getTimestamp());

        $this->artisan('cdnf:log-exports:prune')->assertSuccessful();
        Storage::disk('local')->assertExists(ExportRequestLogs::path($operation));

        $operation->update(['finished_at' => now()->subHours(25)]);
        $this->artisan('cdnf:log-exports:prune')->assertSuccessful();
        Storage::disk('local')->assertMissing(ExportRequestLogs::path($operation));
        Storage::disk('local')->assertMissing('log-exports/orphan.csv.part');
        $this->actingAs($user)->get("/api/log-exports/{$id}/download")->assertStatus(410)->assertJsonPath('code', 'gone');
    }

    public function test_the_page_starts_an_export_of_its_window_and_lists_it_with_a_download(): void
    {
        Storage::fake('local');
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('app'));
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['*' => fn (Request $request) => str_contains($request->body(), 'AS bucket')
            ? Http::response('')
            : Http::response(json_encode($this->event($domain)))]);

        $page = Livewire::actingAs($user)->test(DomainRequestLogs::class)
            ->callAction('addFilter', ['field' => 'status', 'operator' => 'at_least', 'value' => '500'])
            ->callAction('exportLogs', ['format' => 'csv'])->assertHasNoActionErrors();

        $operation = Operation::query()->where('type', 'logs.export')->firstOrFail();
        $this->assertSame([['field' => 'status', 'operator' => 'at_least', 'value' => '500']], $operation->input['filters']);
        $this->assertSame([$domain->id], $operation->input['domain_ids']);
        $this->assertNull($operation->domain_id, 'a page over every assigned domain is not one domain');
        $page->callAction('exportLogs', ['format' => 'csv']);
        $this->assertSame(1, Operation::query()->where('type', 'logs.export')->count(), 'the second export waits for the first');

        $this->run_export($operation);
        Livewire::actingAs($user)->test(RequestLogExports::class)
            ->assertSee('Download')->assertSee('1 requests')->assertSeeHtml(route('log-exports.download', $operation->id));
        Livewire::actingAs(User::factory()->create())->test(RequestLogExports::class)->assertDontSee('Download');
    }

    public function test_an_administrator_can_turn_request_logs_off_for_the_page_the_api_and_exports(): void
    {
        Storage::fake('local');
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('app'));
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['*' => Http::response(json_encode($this->event($domain)))]);
        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->json('data.operation_id');
        $this->assertTrue(DomainRequestLogs::canAccess());
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/requests")->assertOk();

        app(PlatformSettings::class)->row('request_logs')->update(['values' => ['enabled' => false]]);
        app()->forgetInstance(PlatformSettings::class);

        $this->assertFalse(DomainRequestLogs::canAccess());
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/requests")->assertForbidden();
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/errors")->assertOk();
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->assertForbidden();
        $this->actingAs(User::factory()->create(['type' => 'admin']))->getJson('/api/admin/logs/requests')->assertForbidden();
        $operation = $this->run_export(Operation::query()->findOrFail($id));
        $this->assertSame('failed', $operation->status);
        $this->assertStringStartsWith('request_logs_disabled', $operation->error);
    }

    public function test_a_failed_page_is_tried_again_after_the_outage_memory_and_the_export_finishes(): void
    {
        Storage::fake('local');
        Queue::fake();
        Sleep::fake(syncWithCarbon: true);
        [$user, $domain] = $this->ownedDomain();
        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->json('data.operation_id');
        Http::fakeSequence()->pushFailedConnection()->pushFailedConnection()->push(json_encode($this->event($domain)));

        $operation = $this->run_export(Operation::query()->findOrFail($id));

        $this->assertSame('succeeded', $operation->status);
        $this->assertSame(1, $operation->result['rows']);
        Sleep::assertSequence([Sleep::for(11)->seconds(), Sleep::for(11)->seconds()]);
    }

    public function test_a_file_that_cannot_be_opened_or_moved_fails_with_a_stable_code_and_leaves_no_file(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['*' => Http::response(json_encode($this->event($domain)))]);

        foreach (['.part', ''] as $blocked) {
            $operation = Operation::query()->findOrFail($this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->assertStatus(202)->json('data.operation_id'));
            // A directory where the file goes: opening the partial file, or moving it into place, fails like a full disk.
            Storage::disk('local')->makeDirectory(ExportRequestLogs::path($operation).$blocked.'/x');

            $operation = $this->run_export($operation);

            $this->assertSame('failed', $operation->status);
            $this->assertStringStartsWith('export_storage_failed', $operation->error);
            Storage::disk('local')->assertMissing(ExportRequestLogs::path($operation).($blocked === '' ? '.part' : ''));
            Storage::disk('local')->deleteDirectory(ExportRequestLogs::path($operation).$blocked);
            Livewire::actingAs($user)->test(RequestLogExports::class)->assertSee('The file could not be stored. Try again later.');
        }
        $this->assertSame([], Storage::disk('local')->allFiles('log-exports'));
    }

    public function test_the_database_holds_one_unfinished_export_per_account(): void
    {
        [$user] = $this->ownedDomain();
        $input = ['user_id' => $user->id, 'domain_ids' => [], 'format' => 'csv', 'internal' => false, 'from' => now()->toIso8601String(), 'to' => now()->toIso8601String(), 'filters' => []];
        Operation::query()->create(['actor_id' => $user->id, 'type' => ExportRequestLogs::TYPE, 'status' => 'running', 'input' => $input]);
        Operation::query()->create(['actor_id' => $user->id, 'type' => ExportRequestLogs::TYPE, 'status' => 'succeeded', 'input' => $input]);
        Operation::query()->create(['actor_id' => $user->id, 'type' => ExportRequestLogs::TYPE, 'status' => 'pending', 'input' => [...$input, 'user_id' => $user->id + 1]]);

        $this->expectException(UniqueConstraintViolationException::class);
        Operation::query()->create(['actor_id' => $user->id, 'type' => ExportRequestLogs::TYPE, 'status' => 'pending', 'input' => $input]);
    }

    public function test_a_running_export_without_progress_for_ten_minutes_is_closed_so_the_next_can_start(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        $url = "/api/domains/{$domain->id}/logs/requests/exports";
        $id = $this->actingAs($user)->postJson($url)->json('data.operation_id');
        Operation::query()->whereKey($id)->update(['status' => 'running', 'updated_at' => now()->subMinutes(9)]);
        $this->actingAs($user)->postJson($url)->assertStatus(409);

        Operation::query()->whereKey($id)->update(['updated_at' => now()->subMinutes(11)]);
        $this->actingAs($user)->postJson($url)->assertStatus(202);

        $this->assertStringStartsWith('export_stalled', Operation::query()->findOrFail($id)->error);
        Livewire::actingAs($user)->test(RequestLogExports::class)->assertSee('The export stopped making progress. Try again.');
    }

    public function test_new_exports_are_refused_while_stored_exports_are_at_their_total_limit(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        Storage::disk('local')->makeDirectory('log-exports');
        // A sparse file: the stored total counts its size without filling the test disk.
        $handle = fopen(Storage::disk('local')->path('log-exports/older.csv'), 'wb');
        ftruncate($handle, ExportRequestLogs::MAX_STORED_BYTES - ExportRequestLogs::MAX_BYTES + 1);
        fclose($handle);

        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")
            ->assertStatus(503)->assertJsonPath('code', 'export_storage_full');
        $this->assertSame(0, Operation::query()->where('type', ExportRequestLogs::TYPE)->count());

        Storage::disk('local')->delete('log-exports/older.csv');
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->assertStatus(202);
    }

    public function test_a_set_of_domains_is_written_one_domain_at_a_time_and_says_which_limit_stopped_it(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        $second = Domain::query()->create(['name' => 'second.example.test', 'display_name' => 'second.example.test', 'revision' => 1]);
        $second->users()->attach($user, ['created_at' => now()]);
        $operation = Operation::query()->create(['actor_id' => $user->id, 'type' => ExportRequestLogs::TYPE, 'status' => 'pending', 'input' => [
            'user_id' => $user->id, 'domain_ids' => [$second->id, $domain->id], 'format' => 'ndjson', 'internal' => false,
            'from' => now()->subHour()->toIso8601String(), 'to' => now()->toIso8601String(), 'filters' => [],
        ]]);
        $scopes = [];
        Http::fake(['*' => function (Request $request) use (&$scopes) {
            $scopes[] = $this->parametersOf($request)['param_domain_id'] ?? 'set';
            $owner = Domain::query()->findOrFail((int) $this->parametersOf($request)['param_domain_id']);

            return Http::response(collect(range(1, 3))->map(fn (int $n): string => json_encode($this->event($owner, ['occurred_at' => now('UTC')->subMinutes($n)->format('Y-m-d H:i:s.v')])))->implode("\n"));
        }]);

        (new class($operation->id) extends ExportRequestLogs
        {
            public const MAX_ROWS = 4;
        })->handle(app(AnalyticsStore::class));
        $operation->refresh();

        $this->assertSame([(string) $domain->id, (string) $second->id], $scopes, 'domains in id order, each read on its own');
        $this->assertSame('succeeded', $operation->status);
        $this->assertSame(4, $operation->result['rows']);
        $this->assertTrue($operation->result['truncated']);
        $this->assertSame('rows', $operation->result['stopped_by']);
        $this->assertSame([1, 2], [$operation->result['domains_complete'], $operation->result['domains_total']]);
        $this->assertSame(CarbonImmutable::parse($operation->input['to'])->toIso8601String(), $operation->result['covered_to']);
        $this->assertSame(Storage::disk('local')->size(ExportRequestLogs::path($operation)), $operation->result['bytes']);
        Livewire::actingAs($user)->test(RequestLogExports::class)->assertSee('stopped at the 100,000 request limit, 1 of 2 domains complete');
    }

    public function test_one_domain_that_stops_early_records_the_newest_part_of_the_window_it_covers(): void
    {
        Storage::fake('local');
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        $operation = Operation::query()->findOrFail($this->actingAs($user)->postJson("/api/domains/{$domain->id}/logs/requests/exports")->json('data.operation_id'));
        $oldest = now('UTC')->startOfSecond()->subMinutes(1);
        Http::fake(['*' => Http::response(collect([0, 1, 2])->map(fn (int $n): string => json_encode($this->event($domain, ['occurred_at' => now('UTC')->startOfSecond()->subMinutes($n)->format('Y-m-d H:i:s.v')])))->implode("\n"))]);

        (new class($operation->id) extends ExportRequestLogs
        {
            public const MAX_BYTES = 10;

            protected const PAGE = 2;
        })->handle(app(AnalyticsStore::class));
        $operation->refresh();

        $this->assertSame('bytes', $operation->result['stopped_by']);
        $this->assertSame($oldest->toIso8601String(), $operation->result['covered_from']);
        Livewire::actingAs($user)->test(RequestLogExports::class)->assertSee('size limit, covers '.$oldest->format('H:i').' to ');
    }

    public function test_an_export_of_every_domain_lists_the_domains_with_rows_and_reads_each_in_id_order(): void
    {
        Storage::fake('local');
        Queue::fake();
        [, $domain] = $this->ownedDomain();
        $admin = User::factory()->create(['type' => 'admin']);
        $id = $this->actingAs($admin)->postJson('/api/admin/logs/requests/exports')->assertStatus(202)->json('data.operation_id');
        $reads = [];
        Http::fake(['*' => function (Request $request) use (&$reads, $domain) {
            if (str_contains($request->body(), 'SELECT DISTINCT domain_id')) {
                return Http::response(json_encode(['domain_id' => 0])."\n".json_encode(['domain_id' => $domain->id]));
            }
            $reads[] = (int) $this->parametersOf($request)['param_domain_id'];

            return Http::response(json_encode($this->event($domain, ['domain_id' => end($reads)])));
        }]);

        $operation = $this->run_export(Operation::query()->findOrFail($id));

        $this->assertSame([0, $domain->id], $reads);
        $this->assertSame(2, $operation->result['rows']);
        $this->assertFalse($operation->result['truncated']);
        $this->assertNull($operation->result['stopped_by']);
    }
}
