<?php

namespace Tests\Feature;

use App\Ai\AdminAssistant;
use App\Ai\AssistantProvider;
use App\Ai\AssistantProviderEndpoint;
use App\Ai\AssistantScope;
use App\Ai\DomainAssistant;
use App\Ai\PlatformAssistant;
use App\Ai\Tools\InspectAssistantDomain;
use App\Ai\Tools\InspectAssistantDomainTraffic;
use App\Ai\Tools\InspectAssistantPlatformHealth;
use App\Ai\Tools\SearchAssistantDocumentation;
use App\Enums\AssistantTopic;
use App\Enums\UserType;
use App\Models\AssistantSetting;
use App\Models\Domain;
use App\Models\GeneratedReport;
use App\Models\UsageRollup;
use App\Models\User;
use App\Support\SystemHealth;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Tools\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class PlatformAssistantTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_role_and_selected_domain_determine_the_available_tools(): void
    {
        $admin = User::factory()->admin()->create();
        $actor = User::factory()->create();
        $domain = $this->domain($actor);

        $platform = PlatformAssistant::forPanelUser($admin);
        $customer = PlatformAssistant::forPanelUser($actor, $domain);
        $this->assertInstanceOf(AdminAssistant::class, $platform);
        $this->assertInstanceOf(DomainAssistant::class, $customer);
        $this->assertSame([SearchAssistantDocumentation::class, InspectAssistantPlatformHealth::class], array_map(get_class(...), $platform->tools()));
        $this->assertSame([SearchAssistantDocumentation::class, InspectAssistantDomain::class, InspectAssistantDomainTraffic::class], array_map(get_class(...), $customer->tools()));
        $this->assertSame([SearchAssistantDocumentation::class], array_map(get_class(...), PlatformAssistant::forPanelUser($actor)->tools()));

        $this->expectException(NotFoundHttpException::class);
        PlatformAssistant::forPanelUser(User::factory()->create(), $domain);
    }

    public function test_domain_tool_uses_server_context_rechecks_membership_and_rejects_model_ids(): void
    {
        $actor = User::factory()->create();
        $domain = $this->domain($actor);
        $content = 'do-not-include-record-content';
        $domain->dnsRecords()->create([
            'name' => '_verification.example.test', 'type' => 'TXT', 'content' => $content,
            'content_hash' => hash('sha256', $content), 'mode' => 'dns_only', 'ttl' => 60,
        ]);
        $origin = 'upstream.example.test';
        $record = $domain->dnsRecords()->create([
            'name' => 'www.example.test', 'type' => 'A', 'content' => $origin, 'mode' => 'proxied', 'ttl' => 60,
            'content_hash' => hash('sha256', $origin), 'origin' => ['host' => $origin],
        ]);
        $record->update(['origin_health' => ['status' => 'healthy', 'reported_at' => now()->toIso8601String()]]);
        $certificate = $domain->tlsCertificates()->create([
            'kind' => 'custom', 'status' => 'active', 'certificate_pem' => 'certificate-fixture', 'chain_pem' => '',
            'private_key_ciphertext' => 'private-key-fixture', 'names' => [$domain->name],
            'fingerprint_sha256' => str_repeat('b', 64), 'not_before' => now()->subDay(), 'expires_at' => now()->addMonth(),
        ]);
        $domain->update(['tls_mode' => 'custom', 'active_tls_certificate_id' => $certificate->id]);
        $tool = PlatformAssistant::forPanelUser($actor, $domain)->tools()[1];

        $response = $tool->handle(new Request);
        $data = json_decode($response, true);
        $this->assertSame($domain->name, $data['domain']);
        $this->assertSame('TXT', $data['dns_records'][0]['type']);
        $this->assertSame('proxied', $data['dns_records'][1]['mode']);
        $this->assertSame('healthy', $data['dns_records'][1]['origin_status']);
        $this->assertSame('custom', $data['tls']['certificate_kind']);
        $this->assertSame($certificate->expires_at->toIso8601String(), $data['tls']['expires_at']);
        foreach ([$content, $origin, 'certificate-fixture', 'private-key-fixture'] as $withheld) {
            $this->assertStringNotContainsString($withheld, $response);
        }
        $this->assertNotContains('cache_policy_review', $data['conditions']);
        $this->assertNotContains('active_certificate_expiring', $data['conditions']);

        $domain->update(['cache_settings' => ['enabled' => false]]);
        $certificate->update(['expires_at' => now()->addDay()]);
        $conditions = json_decode($tool->handle(new Request), true)['conditions'];
        $this->assertContains('cache_policy_review', $conditions);
        $this->assertContains('active_certificate_expiring', $conditions);
        $this->assertNotContains('active_certificate_expired', $conditions);

        $domain->users()->detach($actor);
        $this->assertSame('{"availability":"unavailable"}', $tool->handle(new Request));

        $this->expectException(ValidationException::class);
        $tool->handle(new Request(['domain_id' => $domain->id]));
    }

    public function test_platform_health_tool_returns_fresh_summary_and_denies_an_admin_after_demotion(): void
    {
        $admin = User::factory()->admin()->create();
        $tool = PlatformAssistant::forPanelUser($admin)->tools()[1];
        Cache::put(SystemHealth::PUBLIC_CACHE_KEY, [
            'checked_at' => now()->toIso8601String(),
            'groups' => [['key' => 'dns', 'status' => 'degraded', 'description' => 'ignored diagnostic detail']],
        ]);
        Cache::put(SystemHealth::ASSISTANT_CACHE_KEY, app(SystemHealth::class)->assistantSnapshot([
            'edge_capacity' => ['details' => ['pressured_cells' => 3, 'scan_truncated' => false, 'host' => 'private-edge-fixture']],
            'backups' => ['status' => 'degraded', 'details' => ['target' => 'private-backup-fixture']],
        ], now()->toIso8601String()));
        GeneratedReport::query()->create([
            'kind' => 'operations', 'format' => 'csv', 'period' => '2026-W48', 'path' => 'private-storage-path-fixture',
            'size_bytes' => 1, 'checksum_sha256' => str_repeat('a', 64), 'created_at' => now(),
        ]);
        $response = $tool->handle(new Request);
        $data = json_decode($response, true);
        $this->assertSame(['dns' => 'degraded'], $data['groups']);
        $this->assertSame('2026-W48', $data['latest_operations_report']['period']);
        $this->assertStringNotContainsString('private-storage-path-fixture', $response);
        $this->assertSame(['pressured_cells' => 3, 'scan_truncated' => false], $data['operational_details']['counts']['edge_capacity']);
        $this->assertSame('degraded', $data['operational_details']['backups']);
        $this->assertStringNotContainsString('ignored diagnostic detail', $response);
        $this->assertStringNotContainsString('private-edge-fixture', $response);
        $this->assertStringNotContainsString('private-backup-fixture', $response);

        $this->travel(SystemHealth::PUBLIC_FRESH_SECONDS + 1)->seconds();
        $this->assertSame('{"availability":"unavailable"}', $tool->handle(new Request));
        Cache::put(SystemHealth::PUBLIC_CACHE_KEY, [
            'checked_at' => now()->toIso8601String(),
            'groups' => [['key' => 'dns', 'status' => 'operational']],
        ]);
        $admin->update(['type' => UserType::User]);
        $this->assertSame('{"availability":"unavailable"}', $tool->handle(new Request));
    }

    public function test_platform_health_remains_available_during_report_catalog_repair(): void
    {
        $admin = User::factory()->admin()->create();
        $tool = new InspectAssistantPlatformHealth(AssistantScope::forPanelUser($admin));
        Cache::put(SystemHealth::PUBLIC_CACHE_KEY, [
            'checked_at' => now()->toIso8601String(),
            'groups' => [['key' => 'dns', 'status' => 'operational']],
        ]);
        Schema::drop('generated_reports');

        $data = json_decode($tool->handle(new Request), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('available', $data['availability']);
        $this->assertSame(['dns' => 'operational'], $data['groups']);
        $this->assertNull($data['latest_operations_report']);

        $repair = require database_path('migrations/2026_12_07_000500_ensure_generated_reports_catalog_exists.php');
        $repair->up();
        $repair->up();
        $this->assertTrue(Schema::hasColumns('generated_reports', ['kind', 'period', 'format', 'created_at']));
    }

    public function test_platform_health_adds_platform_wide_traffic_errors_and_average_origin_time(): void
    {
        $admin = User::factory()->admin()->create();
        $tool = new InspectAssistantPlatformHealth(AssistantScope::forPanelUser($admin));
        Cache::put(SystemHealth::PUBLIC_CACHE_KEY, ['checked_at' => now()->toIso8601String(), 'groups' => [['key' => 'telemetry', 'status' => 'operational']]]);
        $hour = fn (int $requests, int $failed, int $sum, int $samples): string => json_encode([
            'requests' => $requests, 'requests_5xx' => $failed, 'origin_latency_sum_ms' => $sum, 'origin_latency_samples' => $samples,
        ]);
        Http::preventStrayRequests();
        Http::fake([config('services.clickhouse.url').'*' => Http::sequence()
            ->push($hour(100, 2, 900, 10)."\n".$hour(50, 1, 300, 10))
            ->push('')
            ->push('private-backend-error-fixture', 503)]);

        $traffic = json_decode($tool->handle(new Request), true)['traffic'];
        $this->assertSame('available', $traffic['availability']);
        $this->assertSame(150, $traffic['last_24_hours']['requests']);
        $this->assertSame(3, $traffic['last_24_hours']['responses_5xx']);
        $this->assertEquals(60.0, $traffic['last_24_hours']['origin_response_average_ms']);
        $this->assertSame(0, $traffic['previous_24_hours']['requests']);
        $this->assertNull($traffic['previous_24_hours']['origin_response_average_ms']);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->body(), 'cdnf.edge_hourly') && ! str_contains($request->url(), 'param_domain_id'));

        $response = $tool->handle(new Request);
        $this->assertSame(['availability' => 'unavailable'], json_decode($response, true)['traffic']);
        $this->assertStringNotContainsString('private-backend-error-fixture', $response);
    }

    public function test_domain_traffic_uses_bounded_aggregate_queries_and_labels_outages(): void
    {
        $actor = User::factory()->create();
        $domain = $this->domain($actor);
        $tools = PlatformAssistant::forPanelUser($actor, $domain)->tools();
        $tool = $tools[2];
        Http::preventStrayRequests();
        Http::fake([config('services.clickhouse.url').'*' => Http::sequence()
            ->push(json_encode(['requests' => 10, 'bytes_out' => 900, 'cache_hits' => 8, 'origin_errors' => 1, 'responses_502' => 2, 'cache_misses' => 1]))
            ->push(json_encode(['dns_queries' => 14]))
            ->push('private-backend-error-fixture', 503)]);

        $result = json_decode($tool->handle(new Request), true);
        $this->assertSame(10, $result['requests']);
        $this->assertSame(2, $result['responses_502']);
        $this->assertSame(1, $result['cache_misses']);
        $this->assertSame(14, $result['dns_queries']);
        $this->assertSame(86400, strtotime($result['to']) - strtotime($result['from']));
        $this->assertArrayHasKey('partial', $result);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->body(), 'cdnf.edge_hourly')
            && str_contains($request->body(), 'domain_id = {domain_id:UInt64}')
            && str_contains($request->url(), 'param_domain_id='.$domain->id)
        );
        $this->assertSame('{"availability":"unavailable","reason":"analytics_unavailable"}', $tool->handle(new Request));
        $domain->users()->detach($actor);
        $this->assertSame('{"availability":"unavailable"}', $tool->handle(new Request));
        Http::assertSentCount(3);
    }

    public function test_traffic_falls_back_to_partial_accounting_for_the_selected_domain(): void
    {
        $actor = User::factory()->create();
        $domain = $this->domain($actor);
        $other = Domain::query()->create(['name' => 'other.example.test', 'display_name' => 'Other', 'lifecycle_state' => 'active']);
        $to = now()->startOfHour();
        foreach ([$domain->id => 12, $other->id => 90] as $domainId => $requests) {
            UsageRollup::query()->create([
                'domain_id' => $domainId, 'interval_start' => $to->copy()->subHour(), 'interval_end' => $to,
                'granularity' => 'hour', 'requests' => $requests, 'status' => 'finalized', 'source_finalized_at' => $to,
            ]);
        }
        Http::fake([config('services.clickhouse.url').'*' => Http::response('', 503)]);

        $tool = PlatformAssistant::forPanelUser($actor, $domain)->toolFor(AssistantTopic::Traffic);
        $data = json_decode($tool?->handle(new Request) ?? '', true);
        $this->assertSame('accounting', $data['source']);
        $this->assertSame(12, $data['requests']);
        $this->assertSame(1, $data['accounting_hours']);
        $this->assertTrue($data['partial']);
        $this->assertArrayNotHasKey('security_blocks', $data);
        $this->assertArrayNotHasKey('responses_502', $data);
        $this->assertArrayNotHasKey('cache_misses', $data);
    }

    public function test_sdk_sends_the_domain_catalogue_and_executes_a_read_only_tool_turn(): void
    {
        $actor = User::factory()->create();
        $domain = $this->domain($actor);
        $agent = PlatformAssistant::forPanelUser($actor, $domain);
        $setting = new AssistantSetting;
        $provider = new AssistantProvider($setting, AssistantProviderEndpoint::fromUrl('https://inference.test/v1', '10.12.0.4'), app(Dispatcher::class));
        $sequence = Http::sequence()
            ->push(['model' => 'test-model', 'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => ['role' => 'assistant', 'tool_calls' => [[
                    'id' => 'tool-call', 'type' => 'function',
                    'function' => ['name' => 'InspectAssistantDomain', 'arguments' => '{}'],
                ]]],
            ]]])
            ->push(['model' => 'test-model', 'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => 'The selected domain is active.'],
            ]]]);
        Http::preventStrayRequests();
        Http::fake(['https://inference.test/v1/chat/completions' => $sequence]);

        $response = $provider->prompt(new AgentPrompt($agent, 'Is the selected domain active?', [], $provider, 'test-model', 5));

        $this->assertSame('The selected domain is active.', $response->text);
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $request): bool => array_column(array_column($request['tools'] ?? [], 'function'), 'name')
            === ['SearchAssistantDocumentation', 'InspectAssistantDomain', 'InspectAssistantDomainTraffic']);
        Http::assertSent(fn (HttpRequest $request): bool => collect($request['messages'])->contains(
            fn (array $message): bool => $message['role'] === 'tool' && str_contains($message['content'], $domain->name),
        ));
    }

    private function domain(User $actor): Domain
    {
        $domain = Domain::query()->create([
            'name' => 'selected.example.test', 'display_name' => 'Selected', 'revision' => 1,
            'lifecycle_state' => 'active', 'nameservers_verified_at' => now(),
        ]);
        $domain->users()->attach($actor);

        return $domain;
    }
}
