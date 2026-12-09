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

    /**
     * Questions offered as one-tap starters. Each names a subject its own topic accepts, so none is refused by the
     * content guard.
     *
     * @return list<string>
     */
    public function suggestions(): array
    {
        return match ($this) {
            self::Documentation => [$this->exampleQuestion(), __('How do I purge the cache?'), __('What does a DNS-only record do?')],
            self::Domain => [$this->exampleQuestion(), __('When does the TLS certificate expire?'), __('Is the cache enabled for this domain?')],
            self::Traffic => [$this->exampleQuestion(), __('How much traffic did this domain serve?'), __('Which status codes did the domain return?')],
            self::Platform => [$this->exampleQuestion(), __('Is there an incident on the platform?'), __('Is edge capacity under pressure?')],
        };
    }
}
