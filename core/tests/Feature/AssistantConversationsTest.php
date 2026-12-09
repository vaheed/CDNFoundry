<?php

namespace Tests\Feature;

use App\Ai\AssistantBudget;
use App\Ai\AssistantContentGuard;
use App\Ai\AssistantConversations;
use App\Ai\AssistantDomainChanges;
use App\Ai\AssistantProviderEndpoint;
use App\Enums\AssistantTopic;
use App\Filament\Shared\Pages\Assistant;
use App\Jobs\GenerateAssistantReply;
use App\Jobs\ReconcileEdgeDomain;
use App\Models\AssistantSetting;
use App\Models\AssistantTurn;
use App\Models\AuditLog;
use App\Models\CachePurge;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\User;
use App\Support\SystemHealth;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class AssistantConversationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $docs = Storage::fake('assistant-docs');
        $docs->put('guides/tls.md', "# TLS\n\nCDNFoundry uses DNS-01 to validate a managed certificate.\n");
        config([
            'assistant.documentation_path' => $docs->path(''), 'assistant.documentation_version' => '2.3.2-fixture',
        ]);
        $setting = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $setting->forceFill([
            'provider' => 'private', 'model' => 'test-model', 'credential' => 'fixture-key', 'enabled' => true,
            'domain_enabled' => true, 'admin_enabled' => true,
            'endpoint_url' => 'https://inference.test/v1', 'endpoint_address' => '10.12.0.4',
            'endpoint_fingerprint' => AssistantProviderEndpoint::fromUrl('https://inference.test/v1', '10.12.0.4')->fingerprint(),
        ])->save();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_it_queues_and_persists_an_encrypted_grounded_reply_once(): void
    {
        $actor = User::factory()->create();
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor);
        $requestId = (string) Str::uuid();
        $question = 'How does CDNFoundry validate a managed certificate?';
        $turn = $service->send($actor, $conversation, AssistantTopic::Documentation, $question, $requestId);
        $retry = $service->send($actor, $conversation, AssistantTopic::Documentation, $question, strtoupper($requestId));
        $this->assertSame($turn->id, $retry->id);
        $this->assertStringNotContainsString($question, (string) DB::table('assistant_turns')->where('id', $turn->id)->value('question'));
        Queue::assertPushedOn('assistant', GenerateAssistantReply::class);
        Queue::assertPushed(GenerateAssistantReply::class, 1);
        Http::fake(['https://inference.test/v1/chat/completions' => Http::response($this->reply())]);

        app()->call([new GenerateAssistantReply($turn->id), 'handle']);
        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $turn->refresh();
        $this->assertSame('succeeded', $turn->status);
        $this->assertSame('The managed certificate uses DNS-01.', $turn->answer);
        $this->assertArrayNotHasKey('answer', $turn->toArray());
        $this->assertStringNotContainsString($turn->answer, (string) DB::table('assistant_turns')->where('id', $turn->id)->value('answer'));
        $this->assertSame('succeeded', Operation::query()->findOrFail($turn->operation_id)->status);
        $this->assertSame([$turn->id], array_column($service->history($actor, $conversation), 'id'));
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => ! str_contains($request->body(), $question)
            && str_contains($request->body(), 'DNS-01')
        );
    }

    public function test_inactive_history_expires_and_cancels_its_pending_operation(): void
    {
        $actor = User::factory()->create();
        $service = app(AssistantConversations::class);
        $expired = $service->start($actor);
        $turn = $service->send($actor, $expired, AssistantTopic::Documentation, 'Managed certificate validation', (string) Str::uuid());
        $expired->forceFill(['updated_at' => now()->subDays(31)])->save();
        $current = $service->start($actor);

        $this->artisan('cdnf:history:prune --batch=1')->assertSuccessful();

        $this->assertNull($expired->fresh());
        $this->assertNull($turn->fresh());
        $this->assertNotNull($current->fresh());
        $this->assertSame('assistant_history_expired', Operation::query()->findOrFail($turn->operation_id)->error);
    }

    public static function certificateExpiryCases(): array
    {
        return [
            'full days' => [23 * 86400 + 7200, '23 full days remaining.'],
            'one full day' => [86400, '1 full day remaining.'],
            'expires today' => [3600, 'Less than one day remaining.'],
            'expired' => [-1, 'The active certificate expired at'],
            'missing' => [null, 'This domain has no active TLS certificate.'],
        ];
    }

    #[DataProvider('certificateExpiryCases')]
    public function test_certificate_expiry_is_calculated_locally_without_unrelated_evidence(?int $seconds, string $expected): void
    {
        $this->travelTo(now('UTC')->startOfDay());
        $domain = Domain::query()->create(['name' => 'expiry.example.test', 'display_name' => 'Expiry', 'lifecycle_state' => 'active']);
        $actor = User::factory()->create();
        $domain->users()->attach($actor);
        if ($seconds !== null) {
            $expiresAt = now('UTC')->addSeconds($seconds);
            $certificate = $domain->tlsCertificates()->create([
                'kind' => 'managed', 'status' => 'active', 'certificate_pem' => 'fixture', 'chain_pem' => '',
                'private_key_ciphertext' => 'fixture', 'names' => [$domain->name], 'fingerprint_sha256' => hash('sha256', 'fixture'),
                'not_before' => now()->subDays(30), 'expires_at' => $expiresAt,
            ]);
            $domain->update(['active_tls_certificate_id' => $certificate->id]);
        }
        Http::fake();
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor, $domain);
        $turn = $service->send($actor, $conversation, AssistantTopic::Domain, 'How many days are left on the cert?', (string) Str::uuid());

        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $this->assertSame('succeeded', $turn->refresh()->status);
        $this->assertStringStartsWith($expected, $turn->answer);
        if (isset($expiresAt)) {
            $this->assertStringContainsString($expiresAt->format('Y-m-d H:i:s').' UTC.', $turn->answer);
        }
        $this->assertStringNotContainsString('DNS', $turn->answer);
        Http::assertNothingSent();
    }

    public function test_domain_evidence_omits_hostnames_raw_records_and_previous_answers(): void
    {
        $actor = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'context.example.test', 'display_name' => 'Context', 'lifecycle_state' => 'active']);
        $domain->users()->attach($actor);
        $recordContent = 'synthetic-untrusted-record-content';
        $domain->dnsRecords()->create([
            'name' => 'txt.context.example.test', 'type' => 'TXT', 'content' => $recordContent,
            'content_hash' => hash('sha256', $recordContent), 'mode' => 'dns_only', 'ttl' => 60,
        ]);
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor, $domain);
        $previousAnswer = 'Synthetic previous answer marker.';
        $conversation->turns()->create([
            'request_id' => (string) Str::uuid(), 'provider_revision' => AssistantSetting::query()->findOrFail(AssistantSetting::ID)->revision,
            'topic' => AssistantTopic::Domain, 'question' => 'Does this domain have DNS records?',
            'status' => 'succeeded', 'answer' => $previousAnswer, 'finished_at' => now(),
        ]);
        $turn = $service->send($actor, $conversation, AssistantTopic::Domain, 'Is this domain active?', (string) Str::uuid());
        Http::fake(['https://inference.test/v1/chat/completions' => Http::response($this->reply())]);

        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $this->assertSame('succeeded', $turn->refresh()->status);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->body(), 'dns_records')
            && ! str_contains($request->body(), 'context.example.test')
            && ! str_contains($request->body(), $recordContent)
            && ! str_contains($request->body(), $previousAnswer)
            && ! str_contains($request->body(), 'Is this domain active?'));
    }

    public function test_traffic_investigation_uses_origin_health_when_analytics_is_unavailable(): void
    {
        $actor = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'traffic-context.example.test', 'display_name' => 'Traffic context', 'lifecycle_state' => 'active']);
        $domain->users()->attach($actor);
        $domain->dnsRecords()->create([
            'name' => 'traffic-context.example.test', 'type' => 'A', 'content' => '192.0.2.1',
            'content_hash' => hash('sha256', '192.0.2.1'), 'mode' => 'proxied', 'ttl' => 60,
        ]);
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor, $domain);
        $turn = $service->send($actor, $conversation, AssistantTopic::Traffic, 'Why is this domain returning 502?', (string) Str::uuid());
        Http::fake([
            config('services.clickhouse.url').'*' => Http::response('', 503),
            'https://inference.test/v1/chat/completions' => Http::response($this->reply()),
        ]);

        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $this->assertSame('succeeded', $turn->refresh()->status);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->body(), 'proxied_records_by_health')
            && str_contains($request->body(), 'analytics_unavailable')
            && ! str_contains($request->body(), 'traffic-context.example.test')
            && ! str_contains($request->body(), '192.0.2.1'));
    }

    public function test_purge_proposals_are_bound_to_actor_domain_revision_and_expiry(): void
    {
        $actor = User::factory()->create();
        $colleague = User::factory()->create();
        $domain = Domain::query()->create([
            'name' => 'purge.example.test', 'display_name' => 'Purge', 'lifecycle_state' => 'active', 'nameservers_verified_at' => now(),
        ]);
        $domain->refresh()->users()->attach([$actor->id, $colleague->id]);
        $service = app(AssistantDomainChanges::class);
        $preview = $service->previewPurge($actor, $domain);
        $this->assertSame(1, $preview['from']);
        $this->assertSame(2, $preview['to']);
        $this->assertSame(0, CachePurge::query()->count());

        $denied = function (User $requester, string $token, int $status) use ($service, $domain): void {
            try {
                $service->confirmPurge($requester, $domain, $token, null);
                $this->fail('A cache purge was accepted from an invalid proposal.');
            } catch (HttpException $exception) {
                $this->assertSame($status, $exception->getStatusCode());
            }
        };
        $denied($colleague, $preview['token'], 409);
        $denied($actor, 'tampered', 422);
        $this->withSession(['impersonator_id' => $colleague->id]);
        $denied($actor, $preview['token'], 403);
        session()->forget('impersonator_id');
        $domain->increment('revision');
        $denied($actor, $preview['token'], 409);
        $preview = $service->previewPurge($actor, $domain->refresh());
        $this->travel(6)->minutes();
        $denied($actor, $preview['token'], 409);
        $preview = $service->previewPurge($actor, $domain);
        $domain->users()->detach($actor);
        $denied($actor, $preview['token'], 404);
        $this->assertSame(0, CachePurge::query()->count());

        $domain->users()->attach($actor);
        $purge = $service->confirmPurge($actor, $domain, $preview['token'], null);
        $denied($actor, $preview['token'], 409);
        $this->assertSame(2, $domain->refresh()->cache_epoch);
        $this->assertSame(1, CachePurge::query()->count());
        $this->assertSame('cache.purge', Operation::query()->findOrFail($purge->operation_id)->type);
        $this->assertSame(1, AuditLog::query()->where('action', 'cache.purge_requested')->count());
        Queue::assertPushed(ReconcileEdgeDomain::class, 1);
    }

    public function test_monitoring_preview_adds_only_the_confirmed_rule_through_reconciliation(): void
    {
        $actor = User::factory()->create();
        $domain = Domain::query()->create([
            'name' => 'monitor.example.test', 'display_name' => 'Monitor', 'lifecycle_state' => 'active', 'nameservers_verified_at' => now(),
        ]);
        $domain->refresh()->users()->attach($actor);
        $service = app(AssistantDomainChanges::class);
        $preview = $service->previewMonitorRule($actor, $domain, '/account/');
        $this->assertSame('/account/', $preview['prefix']);
        $this->assertSame(1, $preview['position']);
        $this->assertSame(0, $domain->securityRules()->count());
        Queue::assertNothingPushed();

        try {
            $service->confirmPurge($actor, $domain, $preview['token'], null);
            $this->fail('A monitoring proposal was accepted as a cache purge.');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $operation = $service->confirmMonitorRule($actor, $domain, $preview['token'], null);
        $rule = $domain->securityRules()->sole();
        $this->assertSame('log', $rule->action);
        $this->assertSame([['field' => 'path', 'operator' => 'starts_with', 'value' => '/account/']], $rule->conditions);
        $this->assertSame('edge.domain_reconcile', $operation->type);
        $this->assertSame(2, $domain->refresh()->revision);
        Queue::assertPushed(ReconcileEdgeDomain::class, 1);
        $this->assertSame(1, AuditLog::query()->where('action', 'security.rule_created')->count());
    }

    public function test_a_deployed_platform_leaves_visibility_to_the_assistant_settings(): void
    {
        $original = $_SERVER['APP_ENV'] ?? null;
        try {
            $_SERVER['APP_ENV'] = 'production';
            $this->assertTrue((require config_path('assistant.php'))['panel_conversations']);
        } finally {
            $_SERVER['APP_ENV'] = $original;
        }
    }

    public function test_monitoring_rule_status_distinguishes_saving_from_an_acknowledged_deployment(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $actor = User::factory()->create();
        $domain = Domain::query()->create([
            'name' => 'delivery.example.test', 'display_name' => 'Delivery', 'lifecycle_state' => 'active', 'nameservers_verified_at' => now(),
        ]);
        $domain->users()->attach($actor);

        $this->actingAs($actor);
        $panel = Livewire::withQueryParams(['domain' => (string) $domain->id])->test(Assistant::class)
            ->set('prefix', '/account/')->call('previewMonitorRule')->call('confirmMonitorRule')
            ->assertSee('Monitoring rule is awaiting deployment.');

        $operation = Operation::query()->where('type', 'edge.domain_reconcile')->sole();
        $operation->update([
            'status' => 'succeeded',
            'result' => ['revision' => 2, 'edges' => 0, 'awaiting_acknowledgements' => true],
        ]);
        $panel->call('$refresh')->assertSee('Monitoring rule saved. Edge deployment is unconfirmed.');

        $operation->update(['result' => ['revision' => 2, 'awaiting_acknowledgements' => false]]);
        $panel->call('$refresh')->assertSee('Monitoring rule deployed.');
    }

    public function test_it_denies_history_to_other_users_and_stops_queued_work_after_membership_revocation(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'selected.example.test', 'display_name' => 'Selected', 'revision' => 1, 'lifecycle_state' => 'active']);
        $domain->users()->attach([$owner->id, $other->id]);
        $service = app(AssistantConversations::class);
        $conversation = $service->start($owner, $domain);
        $this->assertSame([$conversation->id], array_column($service->recent($owner), 'id'));
        $this->assertSame([], $service->recent($other));
        $turn = $service->send($owner, $conversation, AssistantTopic::Domain, 'Is this domain active?', (string) Str::uuid());
        $domain->users()->detach($owner);
        $this->assertSame([], $service->recent($owner));

        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $this->assertSame('assistant_context_unavailable', $turn->refresh()->error);
        Http::assertNothingSent();
        $this->expectException(NotFoundHttpException::class);
        $service->history($other, $conversation);
    }

    public function test_a_cancelled_turn_cannot_publish_a_reply_and_deletion_keeps_the_budget_receipt(): void
    {
        $actor = User::factory()->create();
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor);
        $turn = $service->send($actor, $conversation, AssistantTopic::Documentation, 'Managed certificate validation', (string) Str::uuid());
        Http::fake(['https://inference.test/v1/chat/completions' => function () use ($service, $actor, $conversation, $turn) {
            $service->cancel($actor, $conversation, $turn->id);

            return Http::response($this->reply());
        }]);
        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $this->assertSame('cancelled', $turn->refresh()->status);
        $this->assertNull($turn->answer);
        $service->delete($actor, $conversation);
        $this->assertDatabaseMissing('assistant_turns', ['id' => $turn->id]);
        $this->assertDatabaseHas('operations', ['id' => $turn->operation_id, 'type' => AssistantBudget::REPLY, 'status' => 'failed']);
    }

    public function test_connection_probes_and_replies_share_the_daily_budget(): void
    {
        $actor = User::factory()->create();
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor);
        AssistantSetting::query()->findOrFail(AssistantSetting::ID)->update(['daily_requests' => 1, 'daily_user_requests' => 1]);
        Operation::query()->create(['actor_id' => $actor->id, 'type' => AssistantBudget::CONNECTION_TEST, 'status' => 'succeeded', 'input' => []]);
        try {
            $service->send($actor, $conversation, AssistantTopic::Documentation, 'Managed certificate validation', (string) Str::uuid());
            $this->fail('A request was accepted beyond the shared quota.');
        } catch (HttpException $exception) {
            $this->assertSame(429, $exception->getStatusCode());
        }
        Queue::assertNothingPushed();
    }

    public function test_the_panel_loads_platform_health_before_the_first_question(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->admin()->create());
        Cache::put(SystemHealth::PUBLIC_CACHE_KEY, [
            'checked_at' => now()->toIso8601String(),
            'groups' => [['key' => 'dns', 'status' => 'degraded'], ['key' => 'edge', 'status' => 'operational']],
        ]);

        Livewire::test(Assistant::class)->assertSee('Platform health')->assertSee('Published platform health reports a problem with DNS.')
            ->assertSeeInOrder(['DNS', 'Degraded', 'Edge network', 'Operational']);

        Cache::forget(SystemHealth::PUBLIC_CACHE_KEY);
        Livewire::test(Assistant::class)->assertSee('Current status is unavailable.');
    }

    public function test_the_panel_loads_the_selected_domain_before_the_first_question(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $actor = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'context.example.test', 'display_name' => 'Context', 'lifecycle_state' => 'active']);
        $domain->users()->attach($actor);
        $this->actingAs($actor);

        Livewire::test(Assistant::class)->assertSee('Choose a domain to load its status')
            ->call('selectDomain', (string) $domain->id)
            ->assertSee('Domain status')->assertSeeInOrder(['Status', 'Active', 'Certificate', 'None active', 'Cache', 'Security', 'DNS records']);
    }

    public function test_the_history_names_each_conversation_by_its_first_question(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $actor = User::factory()->create();
        $this->actingAs($actor);
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor);
        $service->send($actor, $conversation, AssistantTopic::Documentation, 'How does managed TLS work?', (string) Str::uuid());
        $service->start($actor);

        Livewire::test(Assistant::class)->assertSee('How does managed TLS work?')->assertSee('General');
        $this->assertCount(2, $service->recent($actor));
    }

    public function test_a_full_history_says_which_conversation_to_delete_instead_of_blaming_a_reply(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $actor = User::factory()->create();
        $this->actingAs($actor);
        $service = app(AssistantConversations::class);
        for ($i = 0; $i < AssistantConversations::CONVERSATION_LIMIT; $i++) {
            $service->start($actor);
        }

        Livewire::test(Assistant::class)->set('question', 'How does managed TLS work?')->call('send')
            ->assertHasErrors('question')->assertSee('Open History, choose one, and delete it');
    }

    public function test_a_reply_that_just_finished_is_revealed_once_and_an_old_reply_is_not(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $actor = User::factory()->create();
        $this->actingAs($actor);
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor);
        $turn = $service->send($actor, $conversation, AssistantTopic::Documentation, 'How does managed TLS work?', (string) Str::uuid());

        $panel = Livewire::test(Assistant::class)->call('selectConversation', $conversation->id)
            ->assertSee('wire:poll.3s.visible', false)->assertSet('revealTurnId', null);
        $turn->finish('succeeded', 'Managed TLS uses DNS-01.');

        $panel->call('streamReply', $turn->id, true)->assertSet('revealTurnId', $turn->id)
            ->assertSeeHtml('reply-reveal-'.$turn->id);
        // Opening the conversation again, as a reload does, shows the stored reply at once.
        Livewire::test(Assistant::class)->call('selectConversation', $conversation->id)
            ->assertSet('revealTurnId', null)->assertDontSeeHtml('reply-reveal-')->assertSee('Managed TLS uses DNS-01.');
        // A reply that is already on screen is never replayed.
        $panel->call('streamReply', $turn->id)->assertSet('revealTurnId', null);
    }

    public function test_every_suggested_question_is_accepted_for_its_topic_and_queues_a_reply(): void
    {
        foreach (AssistantTopic::cases() as $topic) {
            foreach ($topic->suggestions() as $suggestion) {
                $this->assertTrue(AssistantContentGuard::allowsQuestion($topic, $suggestion), "{$topic->value}: {$suggestion}");
            }
        }

        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs(User::factory()->create());
        Livewire::test(Assistant::class)->call('askSuggestion', 1)->assertHasNoErrors()->assertSet('question', '');
        $this->assertSame(AssistantTopic::Documentation->suggestions()[1], AssistantTurn::query()->sole()->question);
        Livewire::test(Assistant::class)->call('askSuggestion', 9)->assertForbidden();
    }

    public function test_admin_panel_uses_published_health_for_a_short_question(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $actor = User::factory()->admin()->create();
        $this->actingAs($actor);
        Cache::put(SystemHealth::PUBLIC_CACHE_KEY, [
            'checked_at' => now()->toIso8601String(),
            'groups' => [['key' => 'dns', 'status' => 'degraded']],
        ]);

        $panel = Livewire::test(Assistant::class)->set('topic', 'platform')
            ->set('question', 'What looks unhealthy right now?')->call('send')->assertHasNoErrors();
        $turn = AssistantTurn::query()->sole();
        Queue::assertPushed(GenerateAssistantReply::class, 1);
        $reply = $this->reply();
        $reply['choices'][0]['message']['content'] = 'Published health reports degraded DNS.';
        Http::fake(['https://inference.test/v1/chat/completions' => Http::response($reply)]);

        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $this->assertSame('succeeded', $turn->refresh()->status);
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->body(), 'degraded')
            && ! str_contains($request->body(), 'What looks unhealthy right now?'));
        $panel->call('$refresh')->assertSee('Published health reports degraded DNS.');
    }

    public function test_platform_questions_use_distinct_evidence_for_priority_and_focus(): void
    {
        $actor = User::factory()->admin()->create();
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor);
        Cache::put(SystemHealth::PUBLIC_CACHE_KEY, [
            'checked_at' => now()->toIso8601String(),
            'groups' => [
                ['key' => 'edge', 'status' => 'degraded'],
                ['key' => 'dns', 'status' => 'outage'],
            ],
        ]);
        Http::fake(['https://inference.test/v1/chat/completions' => Http::response($this->reply())]);

        foreach (['Which service should I investigate first?', 'Why is edge traffic failing?'] as $question) {
            $turn = $service->send($actor, $conversation, AssistantTopic::Platform, $question, (string) Str::uuid());
            app()->call([new GenerateAssistantReply($turn->id), 'handle']);
            $this->assertSame('succeeded', $turn->refresh()->status);
        }

        $requests = Http::recorded()->map(fn (array $record): array => json_decode($record[0]['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame('dns', $requests[0]['evidence']['first_check']['area']);
        $this->assertStringContainsString('DNS primary', $requests[0]['evidence']['first_check']['check']);
        $this->assertArrayNotHasKey('groups', $requests[0]['evidence']);
        $this->assertSame(['edge'], $requests[1]['focus']);
        $this->assertSame(['edge' => 'degraded'], $requests[1]['evidence']['groups']);
        $this->assertStringContainsString('unverified root cause', $requests[1]['goal']);
    }

    public function test_naming_a_domain_routes_platform_questions_without_reusing_the_wrong_conversation(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'sample.example.test', 'display_name' => 'Sample', 'lifecycle_state' => 'active']);
        $service = app(AssistantConversations::class);
        $general = $service->start($admin);
        $this->actingAs($admin);
        Livewire::test(Assistant::class)->call('selectConversation', $general->id)->set('topic', 'platform')
            ->set('question', 'Check the origin for sample.example.test.')->call('send')->assertHasNoErrors()
            ->assertSet('domainId', $domain->id)->assertSet('topic', 'domain');

        $turn = AssistantTurn::query()->sole();
        $this->assertSame($domain->id, $turn->conversation->domain_id);
        $this->assertSame(0, $general->turns()->count());
        Queue::assertPushed(GenerateAssistantReply::class, 1);
    }

    public function test_a_domain_user_cannot_queue_a_question_for_an_unassigned_domain(): void
    {
        config(['assistant.panel_conversations' => true]);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $actor = User::factory()->create();
        Domain::query()->create(['name' => 'other.example.test', 'display_name' => 'Other', 'lifecycle_state' => 'active']);
        $this->actingAs($actor);
        Livewire::test(Assistant::class)->set('question', 'Check health for other.example.test.')
            ->call('send')->assertHasErrors('question')->assertSet('domainId', null);
        Queue::assertNothingPushed();
    }

    public static function classificationDecisions(): array
    {
        return [
            'accepted' => ['in_scope', false, null],
            'clarification' => ['clarify', false, 'assistant_scope_unclear'],
            'invalid output' => ['in_scope, platform health', false, 'assistant_scope_unclear'],
            'permission revoked during classification' => ['in_scope', true, 'assistant_context_unavailable'],
        ];
    }

    #[DataProvider('classificationDecisions')]
    public function test_it_classifies_only_fixed_signals_before_retrieving_evidence(string $decision, bool $revoke, ?string $error): void
    {
        $actor = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'scope.example.test', 'display_name' => 'Scope', 'lifecycle_state' => 'active']);
        $domain->users()->attach($actor);
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor, $domain);
        $question = 'Check upstream availability?';
        $turn = $service->send($actor, $conversation, AssistantTopic::Domain, $question, (string) Str::uuid());
        Http::fake(['https://inference.test/v1/chat/completions' => function (HttpRequest $request) use ($decision, $revoke, $domain, $actor) {
            $reply = $this->reply();
            if ($request['max_tokens'] === 16) {
                if ($revoke) {
                    $domain->users()->detach($actor);
                }
                $reply['choices'][0]['message']['content'] = $decision;
            }

            return Http::response($reply);
        }]);

        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $this->assertSame($error, $turn->refresh()->error);
        $this->assertSame($error === null ? 'succeeded' : 'failed', $turn->status);
        Http::assertSentCount($error === null ? 2 : 1);
        $request = Http::recorded()->first()[0];
        $this->assertSame(['topic' => 'domain', 'signal' => 'upstream availability'], json_decode($request['messages'][1]['content'], true));
        $this->assertEmpty($request['tools'] ?? []);
        $this->assertStringNotContainsString($question, $request->body());
        $this->assertStringNotContainsString($domain->name, $request->body());

        if ($error === 'assistant_scope_unclear') {
            config(['assistant.panel_conversations' => true]);
            Filament::setCurrentPanel(Filament::getPanel('app'));
            $this->actingAs($actor);
            Livewire::test(Assistant::class)->call('selectConversation', $conversation->id)
                ->assertSee('Name the CDNFoundry resource or behavior you want to check.');
        }
    }

    public static function unsafeProviderChoices(): array
    {
        return [
            'truncated' => [['finish_reason' => 'length']],
            'unexpected tool' => [['message' => ['tool_calls' => [[
                'id' => 'call_fixture', 'type' => 'function',
                'function' => ['name' => 'unexpected_fixture_action', 'arguments' => '{}'],
            ]]]]],
            'credential' => [['message' => ['content' => 'Authorization: Bearer synthetic_key_for_tests_only']]],
        ];
    }

    #[DataProvider('unsafeProviderChoices')]
    public function test_it_never_publishes_an_unsafe_provider_reply(array $choice): void
    {
        $actor = User::factory()->create();
        $service = app(AssistantConversations::class);
        $conversation = $service->start($actor);
        $turn = $service->send($actor, $conversation, AssistantTopic::Documentation, 'Managed certificate validation', (string) Str::uuid());
        $reply = $this->reply();
        $reply['choices'][0] = array_replace_recursive($reply['choices'][0], $choice);
        Http::fake(['https://inference.test/v1/chat/completions' => Http::response($reply)]);

        app()->call([new GenerateAssistantReply($turn->id), 'handle']);

        $this->assertSame('failed', $turn->refresh()->status);
        $this->assertSame('assistant_unexpected_response', $turn->error);
        $this->assertNull($turn->answer);
        Http::assertSentCount(1);
    }

    public function test_both_roles_reject_unrelated_requests_before_queueing_work(): void
    {
        $service = app(AssistantConversations::class);
        foreach ([User::factory()->create(), User::factory()->admin()->create()] as $actor) {
            $conversation = $service->start($actor);
            try {
                $service->send($actor, $conversation, AssistantTopic::Documentation, 'Write a Python calculator.', (string) Str::uuid());
                $this->fail('The assistant accepted an unrelated request.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('question', $exception->errors());
            }
        }
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('assistant_turns', 0);
    }

    private function reply(): array
    {
        return [
            'model' => 'test-model',
            'choices' => [['finish_reason' => 'stop', 'message' => ['role' => 'assistant', 'content' => 'The managed certificate uses DNS-01.']]],
        ];
    }
}
