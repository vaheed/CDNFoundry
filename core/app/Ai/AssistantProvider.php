<?php

namespace App\Ai;

use App\Models\AssistantSetting;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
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
}
