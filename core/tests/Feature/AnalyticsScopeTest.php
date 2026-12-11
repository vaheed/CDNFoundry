<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * A domain set is one clause on the domain id whatever its size, so the bound on a set is the size of the query parameters,
 * which ClickHouse refuses at about 100 KB each.
 */
class AnalyticsScopeTest extends TestCase
{
    public function test_a_set_larger_than_the_old_bound_is_one_id_clause_without_names(): void
    {
        $requests = $this->capture();
        $set = $this->domains(150);

        app(AnalyticsStore::class)->summary($set, $this->hourlyRange());

        $dns = $this->only($requests, 'cdnf.dns_hourly');
        $this->assertStringContainsString('(domain_id IN {domain_ids:Array(UInt64)} OR (domain_id = 0 AND indexOf({domain_ids:Array(UInt64)}, dictGetOrDefault(', $dns['sql']);
        $this->assertStringNotContainsString('excluded_zones', $dns['sql']);
        $this->assertStringNotContainsString('domain_name', $dns['sql']);
        $this->assertCount(150, explode(',', trim($dns['query']['param_domain_ids'], '[]')));
        $this->assertArrayNotHasKey('param_domain_names', $dns['query']);
        $this->assertArrayNotHasKey('param_domain_name_0', $dns['query']);
    }

    public function test_ownership_dates_are_sent_as_unix_seconds(): void
    {
        $requests = $this->capture();
        $set = $this->domains(2);
        $set[0]->created_at = CarbonImmutable::parse('2026-03-01 10:00:00.000000', 'UTC');
        $set[1]->created_at = CarbonImmutable::parse('2026-03-01 11:30:00', 'UTC');

        app(AnalyticsStore::class)->summary($set, $this->hourlyRange());

        $start = CarbonImmutable::parse('2026-03-01 10:00:00', 'UTC')->getTimestamp();
        $this->assertSame('['.$start.','.($start + 5400).']', $this->only($requests, 'cdnf.dns_hourly')['query']['param_owned_since_list']);
    }

    public function test_raw_dns_events_of_a_set_and_of_one_domain_match_the_served_domain_id(): void
    {
        $requests = $this->capture();
        $set = $this->domains(3);
        $range = ['from' => CarbonImmutable::now('UTC')->subHour(), 'to' => CarbonImmutable::now('UTC'), 'raw' => true, 'error' => null, 'bucket' => 'minute'];

        app(AnalyticsStore::class)->logs($set, $range, 'dns', null);
        app(AnalyticsStore::class)->logs($set[0], $range, 'dns', null);

        $this->assertStringContainsString('(served_domain_id IN {domain_ids:Array(UInt64)} AND occurred_at >= toDateTime(arrayElement({owned_since_list:Array(UInt64)}, indexOf({domain_ids:Array(UInt64)}, served_domain_id))))', $requests[0]['sql']);
        $this->assertStringContainsString('(served_domain_id = {domain_id:UInt64} AND occurred_at >= {owned_since:DateTime64})', $requests[1]['sql']);
        $this->assertSame((string) $set[0]->id, $requests[1]['query']['param_domain_id']);
    }

    public function test_the_largest_set_keeps_every_parameter_below_the_clickhouse_field_limit(): void
    {
        $requests = $this->capture();
        $set = $this->domains(AnalyticsStore::MAX_SCOPE_DOMAINS, 10_000_000_000);

        app(AnalyticsStore::class)->summary($set, $this->hourlyRange());

        foreach ($requests as $request) {
            foreach ($request['query'] as $name => $value) {
                $this->assertLessThan(64 * 1024, strlen((string) $value), "{$name} is too long for one ClickHouse URL parameter");
            }
        }
    }

    public function test_a_set_above_the_bound_is_refused(): void
    {
        $this->capture();

        $this->expectException(ValidationException::class);
        app(AnalyticsStore::class)->summary($this->domains(AnalyticsStore::MAX_SCOPE_DOMAINS + 1), $this->hourlyRange());
    }

    /** @return list<Domain> */
    private function domains(int $count, int $firstId = 1): array
    {
        $domains = [];
        for ($index = 0; $index < $count; $index++) {
            $domain = new Domain(['name' => "scope-{$index}.example.test"]);
            $domain->id = $firstId + $index;
            $domain->created_at = CarbonImmutable::parse('2026-01-01 00:00:00', 'UTC');
            $domains[] = $domain;
        }

        return $domains;
    }

    private function hourlyRange(): array
    {
        $now = CarbonImmutable::now('UTC');

        return ['from' => $now->subDays(7), 'to' => $now, 'raw' => false, 'error' => null, 'bucket' => 'hour'];
    }

    /** @return \ArrayObject<int, array{sql: string, query: array<string, string>}> */
    private function capture(): \ArrayObject
    {
        $requests = new \ArrayObject;
        Http::fake([config('services.clickhouse.url').'*' => function (Request $request) use ($requests) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $requests[] = ['sql' => $request->body(), 'query' => $query];

            return Http::response('');
        }]);

        return $requests;
    }

    /** @param \ArrayObject<int, array{sql: string, query: array<string, string>}> $requests */
    private function only(\ArrayObject $requests, string $table): array
    {
        $matching = array_values(array_filter($requests->getArrayCopy(), fn (array $request): bool => str_contains($request['sql'], $table)));
        $this->assertCount(1, $matching);

        return $matching[0];
    }
}
