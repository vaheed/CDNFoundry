<?php

namespace App\Ai;

use App\Ai\Tools\InspectAssistantPlatformHealth;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;

#[MaxSteps(3)]
#[MaxTokens(512)]
final class AdminAssistant extends PlatformAssistant
{
    public function instructions(): string
    {
        return $this->productInstructions().' The caller is a platform administrator. Use administrator tools to investigate authorized platform health.';
    }

    public function tools(): iterable
    {
        return [...parent::tools(), new InspectAssistantPlatformHealth($this->scope)];
    }
}
