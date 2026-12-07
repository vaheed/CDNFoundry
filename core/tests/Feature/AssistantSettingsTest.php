<?php

namespace Tests\Feature;

use App\Ai\AssistantProviderEndpoint;
use App\Ai\ManageAssistantSettings;
use App\Jobs\TestAssistantConnection;
use App\Models\AssistantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AssistantSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_are_disabled_and_domain_users_cannot_configure_the_provider(): void
    {
        $user = User::factory()->create();
        $setting = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $this->assertFalse($setting->permits($user));

        $this->expectException(HttpException::class);
        app(ManageAssistantSettings::class)->save($user, $this->settings());
    }

    public function test_credentials_are_encrypted_and_connection_tests_are_queued_and_coalesced(): void
    {
        Queue::fake();
        $actor = User::factory()->admin()->create();
        $settings = app(ManageAssistantSettings::class);
        $settings->save($actor, $this->settings());
        $settings->save($actor, $this->settings(['credential' => null]));

        $stored = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $this->assertSame('fake-inference-key', $stored->credential);
        $this->assertStringNotContainsString('fake-inference-key', (string) DB::table('assistant_settings')->value('credential'));
        $this->assertArrayNotHasKey('credential', $stored->toArray());

        $operation = $settings->queueConnectionTest($actor);
        $this->assertSame('pending', $operation->status);
        $this->assertSame($operation->getKey(), $settings->queueConnectionTest($actor)->getKey());
        $this->assertSame(['revision' => $stored->revision], $operation->input);
        Queue::assertPushedOn('assistant', TestAssistantConnection::class);
        Queue::assertPushed(TestAssistantConnection::class, 1);
    }

    public function test_administrators_can_disable_access_after_the_private_endpoint_is_removed(): void
    {
        $actor = User::factory()->admin()->create();
        $settings = app(ManageAssistantSettings::class);
        $input = $this->settings(['admin_enabled' => true, 'endpoint_address' => '10.12.0.4']);
        $settings->save($actor, $input);
        $record = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $record->forceFill(['enabled' => true])->save();
        $this->assertTrue($record->permits($actor));

        $settings->save($actor, array_replace($input, [
            'admin_enabled' => false, 'endpoint_url' => null, 'endpoint_address' => null, 'credential' => null,
        ]));

        $disabled = $record->fresh();
        $this->assertFalse($disabled->enabled);
        $this->assertFalse($disabled->admin_enabled);
        $this->assertSame($record->revision + 1, $disabled->revision);
        $this->assertNull($disabled->credential);
    }

    public function test_private_connection_probe_uses_a_bounded_sdk_request_and_persists_only_status(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://inference.test/v1/chat/completions' => Http::response([
            'id' => 'test',
            'model' => 'local-model',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ready'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 28, 'completion_tokens' => 1],
        ])]);
        Queue::fake();
        $actor = User::factory()->admin()->create();
        $settings = app(ManageAssistantSettings::class);
        $input = $this->settings([
            'provider' => 'openai', 'model' => 'local-model',
            'endpoint_url' => 'https://inference.test/v1', 'endpoint_address' => '10.12.0.4',
        ]);
        $settings->save($actor, $input);
        $this->assertSame('private', AssistantSetting::query()->findOrFail(AssistantSetting::ID)->provider);

        $operation = $settings->queueConnectionTest($actor);
        app()->call([(new TestAssistantConnection($operation->getKey())), 'handle']);
        app()->call([(new TestAssistantConnection($operation->getKey())), 'handle']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer fake-inference-key')
            && $request['model'] === 'local-model' && $request['max_tokens'] === 128
            && ! isset($request['tools']));
        $this->assertSame('succeeded', $operation->refresh()->status);
        $this->assertSame(['latency_ms'], array_keys($operation->result));

        $settings->save($actor, array_replace($input, ['enabled' => true, 'admin_enabled' => true, 'credential' => null]));
        $this->assertTrue(AssistantSetting::query()->findOrFail(AssistantSetting::ID)->permits($actor));
    }

    public function test_revoked_access_and_expired_configuration_are_rechecked_before_network_access(): void
    {
        Http::fake();
        Queue::fake();
        $actor = User::factory()->admin()->create();
        $settings = app(ManageAssistantSettings::class);
        $settings->save($actor, $this->settings());
        $stale = $settings->queueConnectionTest($actor);
        $settings->save($actor, $this->settings(['model' => 'another-model']));
        $revoked = $settings->queueConnectionTest($actor);
        $actor->update(['disabled_at' => now()]);

        foreach ([$stale, $revoked] as $operation) {
            app()->call([(new TestAssistantConnection($operation->getKey())), 'handle']);
            $this->assertSame('assistant_test_stale', $operation->refresh()->error);
        }
        Http::assertNothingSent();
    }

    public function test_budget_applies_across_provider_reconfiguration(): void
    {
        Queue::fake();
        $actor = User::factory()->admin()->create();
        $settings = app(ManageAssistantSettings::class);
        $settings->save($actor, $this->settings(['daily_tokens' => 1024]));
        $settings->queueConnectionTest($actor);
        $settings->save($actor, $this->settings(['model' => 'another-model', 'daily_tokens' => 1024]));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The daily assistant budget has been reached.');
        $settings->queueConnectionTest($actor);
    }

    public function test_inference_cannot_be_enabled_before_the_saved_configuration_passes(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Save the provider settings and run a successful connection test');
        app(ManageAssistantSettings::class)->save(User::factory()->admin()->create(), $this->settings(['enabled' => true]));
    }

    public function test_private_transport_pins_a_configured_ipv6_address_and_rejects_link_local_addresses(): void
    {
        $url = 'https://model.example.test:8443/v1';
        $this->assertSame('model.example.test:8443:[fd00::7]', AssistantProviderEndpoint::forProvider('private', $url, 'fd00::7')->pin());

        $this->expectException(\RuntimeException::class);
        AssistantProviderEndpoint::forProvider('private', $url, '169.254.169.254');
    }

    public function test_saved_endpoint_does_not_inherit_the_previous_key(): void
    {
        $actor = User::factory()->admin()->create();
        $settings = app(ManageAssistantSettings::class);
        $input = $this->settings();
        $settings->save($actor, $input);
        $previous = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $previous->forceFill(['enabled' => true, 'admin_enabled' => true, 'external_sharing' => true])->save();
        $this->assertTrue($previous->permits($actor));
        $this->assertSame('https://public-inference.example.test/v1', $previous->endpoint()->url);

        $endpoint = AssistantProviderEndpoint::fromUrl('https://inference.example.test:8443/v1/');
        $this->assertSame('https://inference.example.test:8443/v1', $endpoint->url);
        $settings->save($actor, array_replace($input, ['endpoint_url' => $endpoint->url, 'credential' => null]));

        $current = $previous->fresh();
        $this->assertSame($previous->revision + 1, $current->revision);
        $this->assertSame($endpoint->fingerprint(), $current->endpoint_fingerprint);
        $this->assertNull($current->credential);
    }

    public function test_cloud_configuration_requires_an_https_hostname_and_a_bounded_port(): void
    {
        foreach ([
            null,
            '0',
            'http://inference.example.test/v1',
            'https://inference.example.test:65536/v1',
            'https://user@inference.example.test/v1',
            'https://inference.example.test/v1?redirect=elsewhere',
        ] as $invalid) {
            try {
                AssistantProviderEndpoint::fromUrl($invalid);
                $this->fail('Invalid cloud endpoint accepted.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('inference', $exception->getMessage());
            }
        }
    }

    public function test_administrator_can_save_a_public_endpoint_without_deployment_configuration(): void
    {
        $actor = User::factory()->admin()->create();
        $settings = app(ManageAssistantSettings::class);
        $input = $this->settings([
            'endpoint_url' => 'https://inference.example.test:52443/v1/', 'endpoint_address' => '', 'credential' => '',
        ]);
        $settings->save($actor, $input);
        $saved = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $this->assertSame('https://inference.example.test:52443/v1', $saved->endpoint_url);
        $this->assertNull($saved->endpoint_address);
        $this->assertNull($saved->credential);
        $settings->save($actor, array_replace($input, ['credential' => 'fake-inference-key']));
        $saved->refresh();
        $this->assertSame('fake-inference-key', $saved->credential);

        $public = $saved->endpoint();
        $this->assertSame($saved->endpoint_fingerprint, $public->fingerprint());
        $settings->save($actor, $this->settings(['endpoint_url' => 'https://second.example.test/v1', 'credential' => null]));
        $current = $saved->fresh();
        $this->assertSame($saved->revision + 1, $current->revision);
        $this->assertSame('openai', $current->provider);
        $this->assertNull($current->credential);
    }

    private function settings(array $overrides = []): array
    {
        return array_replace([
            'endpoint_url' => 'https://public-inference.example.test/v1',
            'model' => 'cloud-model',
            'credential' => 'fake-inference-key',
            'enabled' => false,
            'admin_enabled' => false,
            'domain_enabled' => false,
            'external_sharing' => false,
            'timeout_seconds' => 15,
            'daily_requests' => 100,
            'daily_user_requests' => 10,
            'daily_tokens' => 100000,
        ], $overrides);
    }
}
