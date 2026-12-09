<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\LogFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsRequestLogs;
use Tests\TestCase;

class LogFilterApiTest extends TestCase
{
    use BuildsRequestLogs;
    use RefreshDatabase;

    public function test_filters_reach_clickhouse_as_parameters_and_never_as_sql(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['*' => Http::response('')]);
        $hostile = "/x' OR 1=1 --\\";

        $response = $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/requests?".$this->filters(
            ['path', 'contains', $hostile], ['status', 'at_least', '500'], ['method', 'equals', 'post'], ['country', 'not_equals', 'de'],
        ))->assertOk()->assertJsonPath('meta.filters.2.value', 'POST')->assertJsonPath('meta.filters.3.value', 'DE');
        $this->assertSame($hostile, $response->json('meta.filters.0.value'));

        Http::assertSent(function (Request $request) use ($domain, $hostile): bool {
            $query = $this->parametersOf($request);

            return str_contains($request->body(), 'domain_id = {domain_id:UInt64}')
                && str_contains($request->body(), 'positionCaseInsensitiveUTF8(path, {lf0:String}) > 0')
                && str_contains($request->body(), 'status >= {lf1:UInt64}')
                && str_contains($request->body(), 'country != {lf3:String}')
                && ! str_contains($request->body(), 'OR 1=1')
                && $query['param_domain_id'] === (string) $domain->id
                && $query['param_lf0'] === str_replace('\\', '\\\\', $hostile)
                && $query['param_lf1'] === '500';
        });
    }

    public function test_a_client_filter_matches_the_masked_network_and_cannot_be_narrowed_to_one_address(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Http::fake(['*' => Http::response('')]);

        // Any address or narrower prefix inside the network asks exactly the same question as the network itself.
        foreach (['203.0.113.77', '203.0.113.77/32', '203.0.113.200/28', '203.0.113.0/24'] as $value) {
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/requests?".$this->filters(['client_ip', 'equals', $value]))
                ->assertOk()->assertJsonPath('meta.filters.0.value', '203.0.113.0/24');
        }
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/requests?".$this->filters(['client_ip', 'equals', '2001:db8:1234:5678::1/128']))
            ->assertOk()->assertJsonPath('meta.filters.0.value', '2001:db8:1234::/48');
        $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/dns?".$this->filters(['client_ip', 'equals', '198.51.100.9']))
            ->assertOk()->assertJsonPath('meta.filters.0.value', '198.51.100.0/24');

        Http::assertSent(fn (Request $request): bool => ($this->parametersOf($request)['param_lf0_a'] ?? '') === '203.0.113.0' && $this->parametersOf($request)['param_lf0_b'] === '203.0.113.255');
        Http::assertSent(fn (Request $request): bool => ($this->parametersOf($request)['param_lf0_a'] ?? '') === '2001:db8:1234::' && $this->parametersOf($request)['param_lf0_b'] === '2001:db8:1234:ffff:ffff:ffff:ffff:ffff');
        Http::assertNotSent(fn (Request $request): bool => str_contains(urldecode($request->url()), '203.0.113.77') || str_contains($request->body(), '203.0.113'));
        // There is no operator that orders or partially matches an address.
        foreach (['contains', 'starts_with', 'at_least', 'at_most'] as $operator) {
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/requests?".$this->filters(['client_ip', $operator, '203.0.113.7']))
                ->assertUnprocessable()->assertJsonValidationErrors('filters.0.operator');
        }
    }

    public function test_invalid_filters_are_refused_before_any_query(): void
    {
        [$user, $domain] = $this->ownedDomain();
        Http::fake();
        $url = "/api/domains/{$domain->id}/logs/requests?";
        $cases = [
            'filters.0.field' => [['occurred_at', 'equals', 'x']],
            'filters.0.operator' => [['status', 'contains', '5']],
            'filters.0.value' => [['status', 'equals', '5xx']],
            'filters.1.value' => [['status', 'equals', '500'], ['path', 'equals', str_repeat('a', LogFilters::MAX_VALUE + 1)]],
            'filters' => array_fill(0, LogFilters::MAX_FILTERS + 1, ['status', 'equals', '200']),
        ];
        foreach ($cases as $key => $filters) {
            $this->actingAs($user)->getJson($url.$this->filters(...$filters))->assertUnprocessable()
                ->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors($key);
        }
        foreach (['filters=status', 'filters[a][field]=status', 'filters[0][field]=status&filters[0][operator]=equals&filters[0][value]=1&filters[0][sql]=1',
            'filters[0][field]=status&filters[0][operator]=equals', 'filters[0][field][]=status&filters[0][operator]=equals&filters[0][value]=1'] as $query) {
            $this->actingAs($user)->getJson($url.$query)->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
        }
        foreach ([['path', "a\nb"], ['attack_score', '0'], ['client_ip', '203.0.113'], ['client_ip', '203.0.113.0/33'], ['cache_status', 'HOT'], ['country', 'Narnia']] as [$field, $value]) {
            $operator = $field === 'attack_score' ? 'at_most' : 'equals';
            $this->actingAs($user)->getJson($url.$this->filters([$field, $operator, $value]))->assertUnprocessable()->assertJsonValidationErrors('filters.0.value');
        }
        Http::assertNothingSent();
    }

    public function test_domain_users_cannot_filter_by_or_read_platform_names_and_see_only_their_domains(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $admin = User::factory()->admin()->create();
        [$other, $foreign] = $this->ownedDomain('foreign.example.test');
        Http::fake(['*' => Http::response(json_encode($this->event($domain, ['edge_id' => 'edge-secret-1', 'dns_cluster' => 'cluster-secret'])))]);

        foreach (['edge', 'cell', 'pop', 'region', 'domain_id'] as $field) {
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/requests?".$this->filters([$field, 'equals', '1']))
                ->assertUnprocessable()->assertJsonValidationErrors('filters.0.field');
        }
        $this->actingAs($user)->getJson("/api/domains/{$foreign->id}/logs/requests?".$this->filters(['status', 'equals', '200']))->assertNotFound();
        $this->actingAs($user)->getJson('/api/admin/logs/requests')->assertForbidden();
        Http::assertNothingSent();

        foreach (['requests', 'errors', 'security', 'dns'] as $stream) {
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/{$stream}")->assertOk()
                ->assertJsonMissingPath('data.0.edge_id')->assertJsonMissingPath('data.0.dns_cluster')
                ->assertJsonPath('data.0.client_ip', '203.0.113.0/24');
        }
        $this->actingAs($admin)->getJson('/api/admin/logs/requests?'.$this->filters(['edge', 'equals', 'edge-secret-1'], ['domain_id', 'equals', (string) $domain->id]))
            ->assertOk()->assertJsonPath('data.0.edge_id', 'edge-secret-1');
        Http::assertSent(fn (Request $request): bool => str_contains($request->body(), 'edge_id = {lf0:String}') && str_contains($request->body(), 'domain_id = {lf1:UInt64}') && str_contains($request->body(), "event_type = 'request'"));
        foreach (['errors', 'security', 'edges'] as $stream) {
            $this->actingAs($admin)->getJson("/api/admin/logs/{$stream}?".$this->filters(['cell', 'equals', 'cell-01']))->assertOk();
        }
        Http::assertSent(fn (Request $request): bool => str_contains($request->body(), 'cell = {lf0:String}'));
    }

    public function test_outcomes_cover_every_request_once(): void
    {
        $this->assertSame('blocked', LogFilters::outcomeOf(['security_action' => 'block', 'cache_status' => 'HIT']));
        $this->assertSame('cache', LogFilters::outcomeOf(['security_action' => 'allow', 'cache_status' => 'STALE', 'origin_latency_ms' => 5]));
        $this->assertSame('origin', LogFilters::outcomeOf(['security_action' => 'allow', 'cache_status' => '', 'origin_latency_ms' => 0]));
        $this->assertSame('origin', LogFilters::outcomeOf(['security_action' => 'allow', 'cache_status' => '', 'origin_latency_ms' => null, 'origin_error' => '502']));
        $this->assertSame('edge', LogFilters::outcomeOf(['security_action' => 'allow', 'cache_status' => '', 'origin_latency_ms' => null, 'origin_error' => '']));
    }

    public function test_every_field_builds_a_condition_with_each_of_its_operators(): void
    {
        foreach (['requests', 'dns'] as $stream) {
            foreach (LogFilters::fields($stream, true) as $name => $field) {
                foreach ($field['operators'] as $operator) {
                    $value = $field['kind'] === 'network' ? '192.0.2.1' : (string) (isset($field['options']) ? array_key_first($field['options']) : $field['example']);
                    try {
                        $filters = LogFilters::parse([['field' => $name, 'operator' => $operator, 'value' => $value]], $stream, true);
                    } catch (ValidationException $exception) {
                        $this->fail("{$name} {$operator} refused its own example: ".json_encode($exception->errors()));
                    }
                    $this->assertNotSame('1', $filters->sql());
                    foreach (array_keys($filters->parameters()) as $parameter) {
                        $this->assertStringContainsString('{'.$parameter.':', $filters->sql());
                    }
                }
            }
        }
    }
}
