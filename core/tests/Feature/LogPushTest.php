<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotification;
use App\Jobs\PushDomainLogs;
use App\Jobs\TestLogPushDestination;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\LogPushDestination;
use App\Models\NotificationChannel;
use App\Models\Operation;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\LogPush\LogDatasets;
use App\Support\LogPush\LogPushSender;
use App\Support\LogPush\LogRowReader;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LogPushTest extends TestCase
{
    use RefreshDatabase;

    private const HTTPS = ['kind' => 'https', 'name' => 'SIEM', 'datasets' => ['http_requests'], 'url' => 'https://93.184.216.34/ingest', 'auth' => 'bearer', 'bearer_token' => 'token-1234567890'];

    private function setting(array $values): void
    {
        $row = SystemSetting::query()->findOrFail('log_push');
        $row->update(['values' => [...$row->values, ...$values]]);
        app()->forgetInstance(PlatformSettings::class);
    }

    /** @return array{0: User, 1: Domain} */
    private function owner(string $name = 'push.example'): array
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => $name, 'display_name' => $name, 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user->id);

        return [$user, $domain];
    }

    public function test_adding_a_destination_needs_the_switch_and_never_returns_credentials(): void
    {
        [$user, $domain] = $this->owner();
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/log-push", self::HTTPS)->assertForbidden();

        $this->setting(['domain_user_log_push' => true]);
        $response = $this->postJson("/api/domains/{$domain->id}/log-push", self::HTTPS)->assertCreated()->assertJsonPath('data.status', 'active');
        $this->assertStringNotContainsString('token-1234567890', $response->getContent());
        $this->assertStringNotContainsString('93.184.216.34/ingest', $response->getContent());
        $this->assertStringNotContainsString('token-1234567890', LogPushDestination::query()->firstOrFail()->secret_ciphertext);

        $hmac = $this->postJson("/api/domains/{$domain->id}/log-push", [...self::HTTPS, 'name' => 'HMAC', 'auth' => 'hmac'])->assertCreated();
        $this->assertSame(48, strlen($hmac->json('meta.signing_secret')));
        $this->getJson("/api/domains/{$domain->id}/log-push")->assertOk()->assertJsonCount(2, 'data');
        $this->assertStringNotContainsString($hmac->json('meta.signing_secret'), $this->getJson("/api/domains/{$domain->id}/log-push")->getContent());
    }

    public function test_destinations_on_private_loopback_or_platform_addresses_and_plain_http_are_refused(): void
    {
        $this->setting(['domain_user_log_push' => true]);
        [$user, $domain] = $this->owner();
        $this->actingAs($user);
        foreach (['https://127.0.0.1/x', 'https://10.1.2.3/x', 'https://169.254.169.254/x', 'https://[::1]/x', 'http://93.184.216.34/x'] as $url) {
            $this->postJson("/api/domains/{$domain->id}/log-push", [...self::HTTPS, 'url' => $url])->assertUnprocessable()->assertJsonValidationErrors('url');
        }
        $this->postJson("/api/domains/{$domain->id}/log-push", ['kind' => 's3', 'name' => 'Bucket', 'datasets' => ['dns_queries'], 'endpoint' => 'https://127.0.0.1:9000', 'bucket' => 'logs', 'region' => 'us-east-1', 'access_key' => 'AKIAEXAMPLE1', 'secret_key' => 'secretsecret'])
            ->assertUnprocessable()->assertJsonValidationErrors('endpoint');
        $this->assertSame(0, LogPushDestination::query()->count());
    }

    public function test_bounds_and_tenancy(): void
    {
        $this->setting(['domain_user_log_push' => true, 'max_destinations_per_domain' => 2, 'max_destinations' => 3]);
        [$alice, $mine] = $this->owner('alice.example');
        [$bob, $theirs] = $this->owner('bob.example');
        $this->actingAs($alice);
        $this->postJson("/api/domains/{$mine->id}/log-push", self::HTTPS)->assertCreated();
        $second = $this->postJson("/api/domains/{$mine->id}/log-push", [...self::HTTPS, 'name' => 'two'])->assertCreated()->json('data.id');
        $this->postJson("/api/domains/{$mine->id}/log-push", [...self::HTTPS, 'name' => 'three'])->assertUnprocessable()->assertJsonValidationErrors('name');
        // Another customer's domain, destination, and test are not reachable.
        $this->getJson("/api/domains/{$theirs->id}/log-push")->assertNotFound();
        $this->postJson("/api/domains/{$theirs->id}/log-push", self::HTTPS)->assertNotFound();
        $this->actingAs($bob)->deleteJson("/api/domains/{$mine->id}/log-push/{$second}")->assertNotFound();
        $this->postJson("/api/domains/{$theirs->id}/log-push", self::HTTPS)->assertCreated();
        $this->postJson("/api/domains/{$theirs->id}/log-push", [...self::HTTPS, 'name' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->deleteJson("/api/domains/{$theirs->id}/log-push/{$second}")->assertNotFound();
    }

    public function test_the_dispatcher_queues_only_active_due_destinations_while_the_switch_is_on(): void
    {
        Queue::fake();
        [, $domain] = $this->owner();
        $make = function (string $name, array $attributes = []) use ($domain): LogPushDestination {
            $destination = new LogPushDestination(['domain_id' => $domain->id, 'kind' => 'https', 'name' => $name, 'datasets' => ['http_requests'], 'destination_hint' => 'x', 'status' => 'active', 'cursors' => [], ...$attributes]);
            $destination->storeSecrets(['url' => 'https://93.184.216.34/x', 'auth' => 'bearer', 'bearer_token' => 'token-1234567890']);
            $destination->save();

            return $destination;
        };
        $due = $make('due');
        $make('later', ['next_run_at' => now()->addMinutes(10)]);
        $make('paused', ['status' => 'paused']);

        $this->artisan('cdnf:log-push:dispatch')->assertSuccessful();
        Queue::assertNothingPushed();
        $this->setting(['domain_user_log_push' => true]);
        $this->artisan('cdnf:log-push:dispatch')->assertSuccessful();
        Queue::assertPushedOn('log-push', PushDomainLogs::class);
        Queue::assertPushed(PushDomainLogs::class, 1);
        Queue::assertPushed(PushDomainLogs::class, fn (PushDomainLogs $job): bool => $job->destinationId === $due->id);
    }

    private function destination(Domain $domain, array $attributes = []): LogPushDestination
    {
        $destination = new LogPushDestination(['domain_id' => $domain->id, 'kind' => 'https', 'name' => 'SIEM', 'datasets' => ['http_requests'], 'destination_hint' => 'x', 'status' => 'active', 'cursors' => [],
            'consecutive_failures' => 0, 'failures_total' => 0, 'rows_pushed' => 0, 'bytes_pushed' => 0, ...$attributes]);
        $destination->storeSecrets(['url' => 'https://93.184.216.34/ingest', 'auth' => 'hmac', 'signing_secret' => 'signing-secret']);
        $destination->save();

        return $destination;
    }

    private function fakeStore(array $rowsByCall): LogRowReader
    {
        return new class($rowsByCall) extends LogRowReader
        {
            public array $calls = [];

            public function __construct(private array $rowsByCall) {}

            public array $late = [];

            public array $lateWindows = [];

            public int $missed = 0;

            public function after(string $dataset, int $domainId, string $afterAt, string $afterId, CarbonImmutable $mark, int $limit): array
            {
                $this->calls[] = compact('dataset', 'domainId', 'afterAt', 'afterId');

                return array_shift($this->rowsByCall) ?? [];
            }

            public function late(string $dataset, int $domainId, array $window, string $afterAt, string $afterId, int $limit): array
            {
                $this->lateWindows[] = $window;

                return array_shift($this->late) ?? [];
            }

            public function missedLate(string $dataset, int $domainId, array $window, ?string $afterAt, ?string $afterId): int
            {
                return $this->missed;
            }
        };
    }

    public function test_a_push_sends_plain_ndjson_with_only_allowlisted_fields_and_advances_the_cursor(): void
    {
        $this->setting(['domain_user_log_push' => true]);
        Http::fake(['*' => Http::response('', 200)]);
        [, $domain] = $this->owner();
        $destination = $this->destination($domain, ['truncate_client_ip' => true]);
        $row = ['occurred_at' => '2026-11-12 10:00:00.123', 'event_id' => '11111111-1111-4111-8111-111111111111', 'edge_id' => 'edge-a', 'cell' => 'cell-01', 'origin_error' => '10.0.0.5 refused',
            ...array_fill_keys(LogDatasets::fields('http_requests'), 'v'), 'client_ip' => '203.0.113.77', 'status' => 200];
        $store = $this->fakeStore([[$row], []]);

        (new PushDomainLogs($destination->id))->handle($store, app(LogPushSender::class), app(PlatformSettings::class));

        Http::assertSent(function ($request) {
            $body = $request->body();
            $line = json_decode(trim($body), true);

            return $request->url() === 'https://93.184.216.34/ingest' && ! $request->hasHeader('Content-Encoding') && ! str_starts_with($body, "\x1f\x8b") && str_ends_with($body, "\n")
                && str_starts_with($request->header('X-CDNFoundry-Signature')[0], 'sha256=') && $request->header('X-CDNFoundry-Dataset')[0] === 'http_requests'
                && $line['client_ip'] === '203.0.113.0' && ! array_key_exists('edge_id', $line) && ! array_key_exists('cell', $line) && ! array_key_exists('origin_error', $line)
                && array_keys($line) === ['dataset', 'event_id', 'occurred_at', ...LogDatasets::fields('http_requests')];
        });
        $destination->refresh();
        $this->assertSame(['at' => '2026-11-12 10:00:00.123', 'id' => '11111111-1111-4111-8111-111111111111'], array_intersect_key($destination->cursors['http_requests'], ['at' => 1, 'id' => 1]));
        $this->assertArrayHasKey('mark', $destination->cursors['http_requests'], 'the run records the mark the next late pass starts after');
        $this->assertSame(1, $destination->rows_pushed);
        $this->assertGreaterThan(0, $destination->bytes_pushed);
        $this->assertNotNull($destination->last_delivery_at);
        $this->assertSame($domain->id, $store->calls[0]['domainId'], 'rows are read for the destination\'s own domain only');
    }

    public function test_a_failing_destination_keeps_its_cursor_backs_off_and_notifies_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-12 12:00:00', 'UTC'));
        $this->setting(['domain_user_log_push' => true, 'failure_notify_after' => 2]);
        Queue::fake();
        Http::fake(['*' => Http::response('no', 500)]);
        [, $domain] = $this->owner();
        $cursor = ['at' => '2026-11-12 09:00:00.000', 'id' => '00000000-0000-0000-0000-000000000000'];
        $destination = $this->destination($domain, ['cursors' => ['http_requests' => $cursor]]);
        $row = ['occurred_at' => '2026-11-12 10:00:00.123', 'event_id' => '11111111-1111-4111-8111-111111111111', ...array_fill_keys(LogDatasets::fields('http_requests'), 'v')];
        $channel = new NotificationChannel(['type' => 'telegram', 'name' => 'ops', 'destination_hint' => 'x', 'status' => 'active']);
        $channel->storeSecrets(['bot_token' => 'x', 'chat_id' => '1']);
        $channel->save();

        for ($run = 0; $run < 3; $run++) {
            (new PushDomainLogs($destination->id))->handle($this->fakeStore([[$row]]), app(LogPushSender::class), app(PlatformSettings::class));
        }
        $destination->refresh();
        $this->assertSame($cursor, array_intersect_key($destination->cursors['http_requests'], ['at' => 1, 'id' => 1]), 'the cursor stays where the last accepted batch left it');
        $this->assertSame(3, $destination->consecutive_failures);
        $this->assertStringContainsString('HTTP 500', $destination->last_error);
        $this->assertTrue($destination->next_run_at->isFuture());
        Queue::assertPushed(DeliverNotification::class, 1);
    }

    public function test_a_destination_behind_the_retention_window_skips_ahead_and_records_the_gap(): void
    {
        $this->setting(['domain_user_log_push' => true]);
        Http::fake();
        [, $domain] = $this->owner();
        $destination = $this->destination($domain, ['cursors' => ['http_requests' => ['at' => now()->subDays(30)->format('Y-m-d H:i:s.v'), 'id' => '00000000-0000-0000-0000-000000000000']]]);
        $store = $this->fakeStore([[]]);
        (new PushDomainLogs($destination->id))->handle($store, app(LogPushSender::class), app(PlatformSettings::class));
        $destination->refresh();
        $this->assertNotNull($destination->last_gap_at);
        $this->assertTrue(CarbonImmutable::parse($store->calls[0]['afterAt'], 'UTC')->gt(now()->subDays(8)), 'reading resumes inside the retention window');
    }

    public function test_a_row_that_arrives_behind_the_cursor_is_sent_once_and_one_too_old_is_counted(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-12 12:00:00', 'UTC'));
        $this->setting(['domain_user_log_push' => true]);
        Http::fake(['*' => Http::response('', 200)]);
        [, $domain] = $this->owner();
        $cursor = ['at' => '2026-11-12 11:59:00.000', 'id' => '00000000-0000-0000-0000-000000000000'];
        $destination = $this->destination($domain, ['cursors' => ['http_requests' => $cursor]]);
        $late = ['occurred_at' => '2026-11-12 11:50:00.000', 'event_id' => '22222222-2222-4222-8222-222222222222', ...array_fill_keys(LogDatasets::fields('http_requests'), 'v')];

        // The first run after the upgrade has no mark yet: nothing is read behind the cursor.
        $first = $this->fakeStore([[]]);
        (new PushDomainLogs($destination->id))->handle($first, app(LogPushSender::class), app(PlatformSettings::class));
        $this->assertSame([], $first->lateWindows);
        $this->assertSame('2026-11-12 11:59:30.000', $destination->refresh()->cursors['http_requests']['mark']);

        // A minute later a row from ten minutes behind the cursor has arrived, and three more beyond the 15 minute lookback.
        $this->travel(1)->minutes();
        $second = $this->fakeStore([[]]);
        $second->late = [[$late]];
        $second->missed = 3;
        (new PushDomainLogs($destination->id))->handle($second, app(LogPushSender::class), app(PlatformSettings::class));

        $window = $second->lateWindows[0];
        $this->assertSame([$cursor['at'], '2026-11-12 11:44:00', '2026-11-12 11:59:30', '2026-11-12 12:00:30'],
            [$window['cursor_at'], $window['from']->format('Y-m-d H:i:s'), $window['previous_mark']->format('Y-m-d H:i:s'), $window['mark']->format('Y-m-d H:i:s')]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains($request->body(), '22222222-2222-4222-8222-222222222222'));
        $destination->refresh();
        $this->assertSame(1, $destination->rows_pushed);
        $this->assertSame(3, $destination->missed_rows);
        $this->assertNotNull($destination->last_gap_at);
        $this->assertSame($cursor['at'], $destination->cursors['http_requests']['at'], 'a late row never moves the cursor');
        $this->assertSame('2026-11-12 12:00:30.000', $destination->cursors['http_requests']['mark']);
    }

    public function test_the_reads_select_by_ingest_time_and_dns_rows_by_their_served_domain(): void
    {
        $sql = [];
        Http::fake([config('services.clickhouse.url').'*' => function ($request) use (&$sql) {
            $sql[] = $request->body();

            return Http::response('');
        }]);
        $reader = app(LogRowReader::class);
        $mark = CarbonImmutable::parse('2026-11-12 12:00:30', 'UTC');
        $window = ['cursor_at' => '2026-11-12 11:59:00.000', 'cursor_id' => '00000000-0000-0000-0000-000000000000', 'from' => $mark->subMinutes(16), 'previous_mark' => $mark->subMinute(), 'mark' => $mark];

        $reader->after('dns_queries', 7, '2026-11-12 11:59:00.000', '00000000-0000-0000-0000-000000000000', $mark, 100);
        $reader->late('http_requests', 7, $window, '2026-11-12 11:44:00.000', '00000000-0000-0000-0000-000000000000', 100);
        $reader->missedLate('http_requests', 7, $window, null, null);

        $this->assertStringContainsString('FROM cdnf.dns_events WHERE served_domain_id = {domain:UInt64}', $sql[0]);
        $this->assertStringContainsString('AND ingested_at <= {mark:DateTime64(3)}', $sql[0]);
        foreach ([$sql[1], $sql[2]] as $query) {
            $this->assertStringContainsString('FROM cdnf.edge_events WHERE domain_id = {domain:UInt64}', $query);
            $this->assertStringContainsString('(occurred_at, event_id) <= ({cursorAt:DateTime64(3)}, {cursorId:UUID}) AND ingested_at > {previousMark:DateTime64(3)} AND ingested_at <= {mark:DateTime64(3)}', $query);
        }
        $this->assertStringContainsString('occurred_at < {from:DateTime64(3)}', $sql[2]);
    }

    public function test_the_switch_off_stops_a_queued_push_and_keeps_the_destination(): void
    {
        Http::fake();
        [, $domain] = $this->owner();
        $destination = $this->destination($domain);
        $store = $this->fakeStore([[['occurred_at' => '2026-11-12 10:00:00.123', 'event_id' => '11111111-1111-4111-8111-111111111111']]]);
        (new PushDomainLogs($destination->id))->handle($store, app(LogPushSender::class), app(PlatformSettings::class));
        Http::assertNothingSent();
        $this->assertSame([], $store->calls);
        $this->assertDatabaseHas('log_push_destinations', ['id' => $destination->id]);
    }

    public function test_a_test_is_an_operation_and_s3_destinations_use_signed_put(): void
    {
        $this->setting(['domain_user_log_push' => true]);
        Queue::fake();
        [$user, $domain] = $this->owner();
        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/log-push", ['kind' => 's3', 'name' => 'Bucket', 'datasets' => ['dns_queries', 'security_events'], 'endpoint' => 'https://93.184.216.34:9000',
            'bucket' => 'cdn-logs', 'region' => 'us-east-1', 'prefix' => 'cdnf', 'access_key' => 'AKIAEXAMPLE1', 'secret_key' => 'secretsecret'])->assertCreated()->json('data.id');
        $operationId = $this->postJson("/api/domains/{$domain->id}/log-push/{$id}/test")->assertStatus(202)->json('data.operation_id');
        Queue::assertPushedOn('log-push', TestLogPushDestination::class);
        $this->getJson("/api/operations/{$operationId}")->assertOk()->assertJsonPath('data.status', 'pending');

        Http::fake(['*' => Http::response('', 200)]);
        (new TestLogPushDestination($operationId))->handle(app(LogPushSender::class));
        $this->assertSame('succeeded', Operation::query()->findOrFail($operationId)->status);
        Http::assertSent(fn ($request): bool => $request->method() === 'PUT' && str_starts_with($request->url(), 'https://93.184.216.34:9000/cdn-logs/cdnf/'.$domain->name.'/test/')
            && str_contains($request->header('Authorization')[0], 'AWS4-HMAC-SHA256 Credential=AKIAEXAMPLE1/') && str_contains($request->header('Authorization')[0], 'Signature=')
            && str_ends_with($request->url(), '.ndjson') && ! $request->hasHeader('Content-Encoding') && ! str_starts_with($request->body(), "\x1f\x8b")
            && json_decode(trim($request->body()), true)['message'] === 'CDNFoundry log push test');
    }

    public function test_pause_resume_and_delete_are_audited(): void
    {
        $this->setting(['domain_user_log_push' => true]);
        [$user, $domain] = $this->owner();
        $id = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/log-push", self::HTTPS)->json('data.id');
        $this->patchJson("/api/domains/{$domain->id}/log-push/{$id}", ['status' => 'paused'])->assertOk()->assertJsonPath('data.status', 'paused');
        $this->patchJson("/api/domains/{$domain->id}/log-push/{$id}", ['status' => 'active'])->assertOk();
        $this->deleteJson("/api/domains/{$domain->id}/log-push/{$id}")->assertOk();
        $this->assertSame(4, AuditLog::query()->where('action', 'like', 'log_push.%')->count());
    }
}
