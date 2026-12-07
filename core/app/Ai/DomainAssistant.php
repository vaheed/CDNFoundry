<?php

namespace App\Ai;

use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;

#[MaxSteps(3)]
#[MaxTokens(512)]
final class DomainAssistant extends PlatformAssistant
{
    public function instructions(): string
    {
        return $this->productInstructions().' The caller is a domain user. Discuss live domain state only for the domain selected in the panel.';
    }
}
