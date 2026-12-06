<?php

namespace Tests\Feature;

use App\Exceptions\AnalyticsUnavailableException;
use App\Models\Domain;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AnalyticsAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_widget_shares_one_budget_across_queries(): void
    {
        config(['services.clickhouse.timeout' => 0.05]);
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                usleep(75_000);
            }

            return Http::response('');
        });
        $store = app(AnalyticsStore::class);
        $range = ['from' => CarbonImmutable::now()->subHour(), 'to' => CarbonImmutable::now()];

        try {
            $store->withinWidgetBudget()->summary(null, $range);
            $this->fail('The second summary query should not start after the widget deadline.');
        } catch (AnalyticsUnavailableException) {
            $this->assertSame(1, $calls);
        }

        $this->assertSame([], $store->withinWidgetBudget()->aggregate(null, $range, 'traffic'));
        $this->assertSame(2, $calls);
    }

    public function test_a_connected_widget_query_timeout_does_not_mark_the_store_down(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls === 1) {
                $timeout = new NetworkTimeoutException('Widget read timed out', new Request('POST', 'http://clickhouse.test'));

                throw new ConnectionException($timeout->getMessage(), 0, $timeout);
            }

            return Http::response('');
        });
        $store = app(AnalyticsStore::class);
        $range = ['from' => CarbonImmutable::now()->subHour(), 'to' => CarbonImmutable::now()];

        try {
            $store->withinWidgetBudget()->aggregate(null, $range, 'traffic');
            $this->fail('The timed out query should be unavailable.');
        } catch (AnalyticsUnavailableException) {
            $this->assertSame([], $store->withinWidgetBudget()->aggregate(null, $range, 'dns'));
        }

        $this->assertSame(2, $calls);
    }

    public function test_a_query_error_keeps_other_widgets_available(): void
    {
        Http::fakeSequence()->push('query exceeded its memory limit', 500)->push('');
        $store = app(AnalyticsStore::class);
        $range = ['from' => CarbonImmutable::now()->subHour(), 'to' => CarbonImmutable::now()];
        try {
            $store->aggregate(null, $range, 'traffic');
            $this->fail('The failed query must remain unavailable.');
        } catch (AnalyticsUnavailableException) {
            $this->assertSame([], $store->aggregate(null, $range, 'cache'));
        }
        Http::assertSentCount(2);
    }

    public function test_one_store_failure_is_remembered_across_widgets_and_retried_after_a_short_window(): void
    {
        $this->freezeTime();
        $domain = Domain::query()->create(['name' => 'availability.example', 'display_name' => 'Availability', 'revision' => 1]);
        $range = ['from' => CarbonImmutable::now()->subHour(), 'to' => CarbonImmutable::now()];
        Http::fakeSequence()->push('unavailable', 503)->push('');
        $store = app(AnalyticsStore::class);

        foreach (['traffic', 'cache'] as $view) {
            try {
                $store->aggregate($domain, $range, $view);
                $this->fail('A widget must reuse the short-lived store failure instead of starting another query.');
            } catch (AnalyticsUnavailableException) {
                $this->assertTrue(true);
            }
        }
        Http::assertSentCount(1);
        $this->travel(11)->seconds();
        $this->assertSame([], $store->aggregate($domain, $range, 'traffic'));
        Http::assertSentCount(2);
    }

    public function test_a_different_store_does_not_inherit_an_endpoint_failure(): void
    {
        $range = ['from' => CarbonImmutable::now()->subHour(), 'to' => CarbonImmutable::now()];
        Http::fakeSequence()->push('unavailable', 503)->push('');
        $store = app(AnalyticsStore::class);
        try {
            $store->aggregate(null, $range, 'traffic');
            $this->fail('The first endpoint is unavailable.');
        } catch (AnalyticsUnavailableException) {
            config(['services.clickhouse.url' => 'http://different-store.test:8123']);
        }

        $this->assertSame([], $store->aggregate(null, $range, 'traffic'));
        Http::assertSentCount(2);
    }

    public function test_failure_memory_is_optional_when_the_cache_itself_fails(): void
    {
        Cache::shouldReceive('get')->twice()->andThrow(new RuntimeException('Synthetic cache outage'));
        Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('Synthetic cache outage'));
        Http::fakeSequence()->push('unavailable', 503)->push('');
        $range = ['from' => CarbonImmutable::now()->subHour(), 'to' => CarbonImmutable::now()];
        $store = app(AnalyticsStore::class);
        try {
            $store->aggregate(null, $range, 'traffic');
            $this->fail('A failed query must remain unavailable.');
        } catch (AnalyticsUnavailableException) {
            $this->assertTrue(true);
        }

        $this->assertSame([], $store->aggregate(null, $range, 'traffic'));
        Http::assertSentCount(2);
    }
}
