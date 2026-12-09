<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\RequestRule;
use App\Models\User;
use App\Support\CacheDecisionExplanation;
use App\Support\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CacheDecisionExplanationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->domain = Domain::query()->create(['name' => 'explain.example.test', 'display_name' => 'Explain', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now(),
            'cache_settings' => ['query_policy' => 'ignore_selected', 'query_parameters' => ['utm_source'], 'ignore_cookie_names' => ['_ga*']]]);
        $this->domain->users()->attach($this->user, ['created_at' => now()]);
    }

    private function explain(array $query): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->getJson("/api/domains/{$this->domain->id}/cache/explain?".http_build_query(['url' => 'https://explain.example.test/a/b.css?v=2&utm_source=x', ...$query]));
    }

    private function rule(array $conditions, array $action, int $priority = 10): RequestRule
    {
        return RequestRule::query()->create(['domain_id' => $this->domain->id, 'type' => 'cache', 'name' => 'Assets', 'enabled' => true, 'priority' => $priority,
            'conditions' => $conditions, 'action' => $action, 'fingerprint' => md5(json_encode([$conditions, $action, $priority]))]);
    }

    public function test_the_key_is_the_one_a_purge_of_the_same_url_uses_and_names_the_query_inputs(): void
    {
        $response = $this->explain([])->assertOk()->assertJsonPath('data.prediction', true);

        $this->assertSame(CacheKey::fromUrl($this->domain, 'https://explain.example.test/a/b.css?v=2&utm_source=x', 'ignore_selected', ['utm_source']), $response->json('data.key.canonical'));
        $this->assertSame('/a/b.css?v=2', $response->json('data.key.target'));
        $this->assertStringContainsString('Left out: utm_source', collect($response->json('data.steps'))->firstWhere('check', 'Query string')['detail']);
        $this->assertSame('cacheable', $response->json('data.outcome'));
    }

    public function test_request_side_checks_explain_each_bypass(): void
    {
        $this->explain(['method' => 'POST'])->assertJsonPath('data.outcome', 'not_stored')->assertJsonPath('data.edge_ttl_seconds', 0);
        $this->assertStringContainsString('Authorization', collect($this->explain(['authorization' => 1])->json('data.steps'))->firstWhere('check', 'Authorization and Range')['detail']);
        $personal = $this->explain(['cookie_names' => ['session']]);
        $this->assertStringContainsString('cookie session', collect($personal->json('data.steps'))->firstWhere('check', 'Cookies')['detail']);
        $personal->assertJsonPath('data.outcome', 'not_stored');
        // A listed analytics cookie, matched by prefix, does not make the request personal.
        $this->explain(['cookie_names' => ['_ga_ABC']])->assertJsonPath('data.outcome', 'cacheable');
        $this->domain->update(['cache_development_mode_until' => now()->addHour()]);
        $this->explain([])->assertJsonPath('data.outcome', 'not_stored');
    }

    public function test_the_first_matching_cache_rule_decides_and_an_undecidable_one_is_flagged(): void
    {
        $this->rule([['field' => 'path', 'operator' => 'starts_with', 'value' => '/a/']], ['mode' => 'bypass']);

        $this->explain([])->assertJsonPath('data.rule.mode', 'bypass')->assertJsonPath('data.outcome', 'not_stored')->assertJsonPath('data.edge_ttl_seconds', 0);

        RequestRule::query()->delete();
        $this->rule([['field' => 'client_ip', 'operator' => 'equals', 'value' => '203.0.113.7']], ['mode' => 'bypass'], 5);
        $this->rule([['field' => 'file_extension', 'operator' => 'equals', 'value' => 'css']], ['mode' => 'override', 'edge_ttl_seconds' => 600]);
        $response = $this->explain([])->assertJsonPath('data.rule.mode', 'override')->assertJsonPath('data.edge_ttl_seconds', 600);
        $this->assertStringContainsString('could not decide', $response->json('data.summary'));
        $this->assertContains('unknown', collect($response->json('data.steps'))->pluck('result')->all());
    }

    public function test_the_origin_response_decides_whether_it_would_be_stored(): void
    {
        $stored = $this->explain(['response' => ['status' => 200, 'cache_control' => 'public, max-age=120']])->assertJsonPath('data.outcome', 'stored')->assertJsonPath('data.edge_ttl_seconds', 120);
        $this->assertStringContainsString('120 seconds', $stored->json('data.summary'));
        $this->explain(['response' => ['status' => 200]])->assertJsonPath('data.edge_ttl_seconds', 3600);
        foreach ([
            ['status' => 200, 'cache_control' => 'private'], ['status' => 200, 'set_cookie' => 1], ['status' => 500],
            ['status' => 200, 'vary' => 'Cookie'], ['status' => 200, 'content_length' => 999999999999], ['status' => 200, 'cache_control' => 'max-age=0'],
        ] as $response) {
            $this->explain(['response' => $response])->assertJsonPath('data.outcome', 'not_stored');
        }
        $this->explain(['response' => ['status' => 200, 'vary' => 'Accept-Encoding']])->assertJsonPath('data.outcome', 'stored');
    }

    public function test_urls_of_other_domains_and_other_users_are_refused(): void
    {
        $this->explain(['url' => 'https://other.example.net/'])->assertUnprocessable()->assertJsonValidationErrors('url');
        $this->explain(['url' => 'https://explain.example.test/#fragment'])->assertUnprocessable();
        $this->actingAs(User::factory()->create())->getJson("/api/domains/{$this->domain->id}/cache/explain?url=".urlencode('https://explain.example.test/'))->assertNotFound();
    }

    public function test_the_domain_page_explains_a_url_in_a_result_sheet_and_rejects_a_foreign_one(): void
    {
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('app'));
        $this->actingAs($this->user);

        \Livewire\Livewire::test(\App\Filament\Domain\Resources\Domains\Pages\ViewDomain::class, ['record' => $this->domain->id])
            ->callAction('explainCache', ['url' => 'https://explain.example.test/a/b.css?v=2', 'method' => 'GET', 'status' => 200, 'cache_control' => 'private'])
            ->assertSet('cacheExplanation.outcome', 'not_stored')->assertSet('cacheExplanation.key.target', '/a/b.css?v=2');
        $html = view('filament.domain.cache-explanation', ['explanation' => \App\Support\CacheDecisionExplanation::explain($this->domain, 'GET', 'https://explain.example.test/a/b.css?v=2', [], ['status' => 200, 'cache_control' => 'private'])])->render();
        $this->assertStringContainsString('Would not be stored', $html);
        $this->assertStringContainsString('Cache-Control: private', $html);
        \Livewire\Livewire::test(\App\Filament\Domain\Resources\Domains\Pages\ViewDomain::class, ['record' => $this->domain->id])
            ->callAction('explainCache', ['url' => 'https://elsewhere.example.net/', 'method' => 'GET'])
            ->assertNotified('This URL cannot be explained');
    }

    /** The cases in this file are also run against a real cell by tests/e2e/cache_decision_parity.py. */
    public function test_the_prediction_matches_the_outcomes_recorded_for_a_real_cell(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/cache_decision_cases.json'), true, 512, JSON_THROW_ON_ERROR);
        $domain = Domain::query()->create(['name' => 'parity.example.test', 'display_name' => 'Parity', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now(), 'cache_settings' => $fixture['settings']]);
        foreach ($fixture['rules'] as $rule) {
            RequestRule::query()->create(['domain_id' => $domain->id, 'type' => 'cache', 'name' => 'Rule '.$rule['id'], 'enabled' => true, 'priority' => $rule['id'],
                'conditions' => $rule['conditions'], 'action' => $rule['action'], 'fingerprint' => md5(json_encode($rule))]);
        }
        foreach ($fixture['cases'] as $case) {
            $path = strtok($case['path'], '?');
            $origin = $fixture['origin_paths'][$path] ?? [];
            $request = array_filter(['cookie_names' => $case['cookies'] ?? null, 'authorization' => $case['authorization'] ?? null, 'range' => $case['range'] ?? null]);
            $result = CacheDecisionExplanation::explain($domain, $case['method'] ?? 'GET', 'https://parity.example.test'.$case['path'], $request, ['status' => 200, ...$origin]);
            $this->assertSame($case['expect'], $result['outcome'], $case['name']);
        }
        foreach ($fixture['same_key'] as $pair) {
            $key = fn (string $path): string => CacheDecisionExplanation::explain($domain, 'GET', 'https://parity.example.test'.$path)['key']['canonical'];
            $this->assertSame($pair['same'], $key($pair['first']) === $key($pair['second']), $pair['first'].' and '.$pair['second']);
        }
    }
}
