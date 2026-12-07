<?php

namespace App\Enums;

enum AssistantTopic: string
{
    case Documentation = 'documentation';
    case Domain = 'domain';
    case Traffic = 'traffic';
    case Platform = 'platform';

    public function exampleQuestion(): string
    {
        return match ($this) {
            self::Documentation => __('How does managed TLS work?'),
            self::Domain => __('Is my origin healthy?'),
            self::Traffic => __('Why are requests returning 502?'),
            self::Platform => __('Which services are degraded?'),
        };
    }
}
