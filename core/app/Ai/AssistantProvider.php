<?php

namespace App\Ai;

use App\Models\AssistantSetting;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Providers\OpenAiCompatibleProvider;

final class AssistantProvider extends OpenAiCompatibleProvider
{
    public function __construct(AssistantSetting $setting, private readonly AssistantProviderEndpoint $endpoint, Dispatcher $events)
    {
        parent::__construct([
            'name' => 'cdnfoundry-assistant',
            'driver' => 'openai-compatible',
            'key' => $setting->credential,
            'url' => $endpoint->url,
        ], $events);
    }

    public function textGateway(): StepTextGateway
    {
        return $this->textGateway ??= new AssistantGateway($this->events, $this->endpoint);
    }

    public function textOptions(string $model, int $maxTokens): TextGenerationOptions
    {
        if ($this->endpoint->usesOpenAiCompletionLimit()) {
            return new TextGenerationOptions(providerOptions: ['max_completion_tokens' => $maxTokens]);
        }

        $options = preg_match('~(?:^|/)gemma-?4(?:[-:._]|$)~i', $model)
            ? ['chat_template_kwargs' => ['enable_thinking' => false]] : null;

        return new TextGenerationOptions(maxTokens: $maxTokens, providerOptions: $options);
    }
}
