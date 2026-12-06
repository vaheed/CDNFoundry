<?php

namespace App\Jobs;

use App\Ai\AssistantProvider;
use App\Ai\AssistantProviderEndpoint;
use App\Ai\ManageAssistantSettings;
use App\Models\AssistantSetting;
use App\Models\Operation;
use App\Models\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\Message;
use Throwable;

class TestAssistantConnection implements ShouldQueue
{
    use Queueable;

    public int $timeout = 40;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $operationId)
    {
        $this->onConnection('redis');
        $this->onQueue('assistant');
    }

    public function handle(Dispatcher $events): void
    {
        $setting = DB::transaction(function (): ?AssistantSetting {
            $setting = AssistantSetting::query()->lockForUpdate()->find(AssistantSetting::ID);
            $operation = Operation::query()->where('type', ManageAssistantSettings::CONNECTION_TEST)
                ->lockForUpdate()->find($this->operationId);
            if ($operation?->status !== 'pending') {
                return null;
            }

            $actor = $operation->actor;
            if (! $setting || $setting->last_test_operation_id !== $this->operationId
                || $setting->revision !== ($operation->input['revision'] ?? null)
                || ! $operation->created_at?->gt(now()->subMinutes(2))
                || ! $actor instanceof User || ! $actor->isAdmin() || $actor->isDisabled()) {
                $operation->update(['status' => 'failed', 'error' => 'assistant_test_stale', 'finished_at' => now()]);

                return null;
            }

            $operation->update(['status' => 'running', 'started_at' => now()]);

            return $setting;
        });

        if ($setting === null) {
            return;
        }

        $started = hrtime(true);
        $error = null;
        try {
            $endpoint = AssistantProviderEndpoint::forProvider($setting->provider);
            if ($setting->endpoint_fingerprint !== $endpoint->fingerprint() || $setting->model === null) {
                $this->finish('assistant_test_stale');

                return;
            }

            $provider = new AssistantProvider($setting, $endpoint, $events);
            $options = $endpoint->usesOpenAiCompletionLimit()
                ? new TextGenerationOptions(providerOptions: ['max_completion_tokens' => 128])
                : new TextGenerationOptions(maxTokens: 128);
            $response = $provider->textGateway()->generateTextStep(
                $provider, $setting->model, 'This is a CDNFoundry inference connection test.',
                [new Message('user', 'Reply with exactly: ready')], [], null,
                $options, $setting->timeout_seconds, new StepContext(isFinalStep: true),
            );
            if (strtolower(trim($response->text)) !== 'ready' || $response->toolCalls !== []) {
                $error = 'assistant_unexpected_response';
            }
        } catch (Throwable) {
            // Provider exceptions can contain response bodies and request details.
            $error = 'assistant_provider_unavailable';
        }

        $this->finish($error, (int) round((hrtime(true) - $started) / 1000000));
    }

    public function failed(?Throwable $exception): void
    {
        $this->finish('assistant_test_interrupted', pending: true);
    }

    private function finish(?string $error, ?int $latencyMs = null, bool $pending = false): void
    {
        Operation::query()->whereKey($this->operationId)->where('type', ManageAssistantSettings::CONNECTION_TEST)
            ->whereIn('status', $pending ? ['pending', 'running'] : ['running'])
            ->update([
                'status' => $error === null ? 'succeeded' : 'failed',
                'error' => $error,
                'result' => $latencyMs === null ? null : json_encode(['latency_ms' => $latencyMs], JSON_THROW_ON_ERROR),
                'finished_at' => now(),
            ]);
    }
}
