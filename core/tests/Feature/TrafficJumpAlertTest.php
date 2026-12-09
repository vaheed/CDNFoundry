<?php

namespace Tests\Feature;

use App\Jobs\DeliverNotification;
use App\Models\Domain;
use App\Models\NotificationChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TrafficJumpAlertTest extends TestCase
{
    use RefreshDatabase;

    private function channel(): void
    {
        $channel = new NotificationChannel(['type' => 'telegram', 'name' => 'Ops', 'destination_hint' => 'Telegram chat 1']);
        $channel->storeSecrets(['bot_token' => '123456789:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'chat_id' => '1']);
        $channel->save();
    }

    private function domain(string $name = 'jumps.example.test'): Domain
    {
        return Domain::query()->create(['name' => $name, 'display_name' => 'Jumps', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
    }

    /** @return array<string, int|null> */
    private function row(Domain $domain, array $overrides = []): array
    {
        return ['domain_id' => $domain->id, 'window_requests' => 1000, 'window_errors_5xx' => 0, 'base_requests' => 12000, 'base_errors_5xx' => 0,
            'window_timed_requests' => 1000, 'base_timed_requests' => 12000, 'p95_ms' => 120, 'base_p95_ms' => 110, ...$overrides];
    }

    private function rows(array ...$rows): void
    {
        // ClickHouse answers one JSON object per line. The quantile arrays carry the P95 at index 1.
        $lines = array_map(fn (array $row): string => json_encode([...array_diff_key($row, ['p95_ms' => 1, 'base_p95_ms' => 1]),
            'window_quantiles' => [0, $row['p95_ms'], 0], 'base_quantiles' => [0, $row['base_p95_ms'], 0]]), $rows);
        Http::fake([config('services.clickhouse.url').'*' => Http::response(implode("\n", $lines))]);
    }

    private function sent(string $event): int
    {
        return Queue::pushed(DeliverNotification::class, fn (DeliverNotification $job): bool => $job->message['event'] === $event)->count();
    }

    public function test_a_jump_in_server_errors_notifies_once_while_it_lasts(): void
    {
        Queue::fake();
        Cache::flush();
        $this->channel();
        $domain = $this->domain();
        $this->rows($this->row($domain, ['window_errors_5xx' => 300, 'base_errors_5xx' => 120]));

        foreach (range(1, 4) as $_) {
            $this->artisan('cdnf:notifications:traffic-jumps')->assertSuccessful();
        }

        $this->assertSame(1, $this->sent('server.errors_high'));
        $this->assertSame(0, $this->sent('response_time.high'));
        Queue::assertPushed(DeliverNotification::class, fn (DeliverNotification $job): bool => str_contains($job->message['body'], '30% of 1,000 requests') && str_contains($job->message['body'], '1% in the hour before'));
    }

    public function test_it_notifies_again_after_the_condition_has_ended(): void
    {
        Queue::fake();
        Cache::flush();
        $this->channel();
        $domain = $this->domain();
        $this->rows($this->row($domain, ['window_errors_5xx' => 300]));
        $this->artisan('cdnf:notifications:traffic-jumps')->assertSuccessful();
        $this->travel(20)->minutes();
        $this->artisan('cdnf:notifications:traffic-jumps')->assertSuccessful();

        $this->assertSame(2, $this->sent('server.errors_high'));
    }

    public function test_a_site_that_always_fails_a_little_or_has_few_requests_is_not_a_jump(): void
    {
        Queue::fake();
        Cache::flush();
        $this->channel();
        $steady = $this->domain('steady.example.test');
        $quiet = $this->domain('quiet.example.test');
        $mild = $this->domain('mild.example.test');
        $this->rows(
            // Already failing this much for the hour before: not a jump.
            $this->row($steady, ['window_errors_5xx' => 200, 'base_errors_5xx' => 2400]),
            // Too few requests to judge.
            $this->row($quiet, ['window_requests' => 40, 'window_timed_requests' => 40, 'window_errors_5xx' => 40, 'p95_ms' => 9000]),
            // Below the share threshold.
            $this->row($mild, ['window_errors_5xx' => 50]),
        );

        $this->artisan('cdnf:notifications:traffic-jumps')->assertSuccessful();

        Queue::assertNotPushed(DeliverNotification::class);
    }

    public function test_a_response_time_jump_needs_the_ratio_the_floor_and_a_baseline(): void
    {
        Queue::fake();
        Cache::flush();
        $this->channel();
        $slow = $this->domain('slow.example.test');
        $fast = $this->domain('fast.example.test');
        $small = $this->domain('small.example.test');
        $new = $this->domain('new.example.test');
        $this->rows(
            $this->row($slow, ['p95_ms' => 1800, 'base_p95_ms' => 400]),
            // Doubled, but still under the 500 ms floor.
            $this->row($fast, ['p95_ms' => 240, 'base_p95_ms' => 100]),
            // Slow, but only 50% above its baseline.
            $this->row($small, ['p95_ms' => 900, 'base_p95_ms' => 600]),
            // No timed baseline to compare with.
            $this->row($new, ['p95_ms' => 5000, 'base_p95_ms' => null, 'base_timed_requests' => 0]),
        );

        $this->artisan('cdnf:notifications:traffic-jumps')->assertSuccessful();

        $this->assertSame(1, $this->sent('response_time.high'));
        Queue::assertPushed(DeliverNotification::class, fn (DeliverNotification $job): bool => $job->message['domain'] === 'slow.example.test' && str_contains($job->message['body'], '1800 ms'));
    }

    public function test_an_analytics_outage_sends_nothing_and_does_not_fail(): void
    {
        Queue::fake();
        Cache::flush();
        $this->channel();
        Http::fake(['*' => Http::response('down', 500)]);

        $this->artisan('cdnf:notifications:traffic-jumps')->assertSuccessful();

        Queue::assertNotPushed(DeliverNotification::class);
    }
}
