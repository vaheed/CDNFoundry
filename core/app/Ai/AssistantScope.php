<?php

namespace App\Ai;

use App\Models\Domain;
use App\Models\User;
use App\Support\Impersonation;
use Illuminate\Support\Facades\Gate;

final readonly class AssistantScope
{
    private function __construct(public int $actorId, public bool $administrator, public ?int $domainId) {}

    public static function forPanelUser(User $actor, ?Domain $domain = null): self
    {
        abort_if($actor->isDisabled() || $actor->currentAccessToken() !== null || Impersonation::impersonatorId() !== null, 403);
        abort_if($domain !== null && Gate::forUser($actor)->denies('view', $domain), 404);

        return new self($actor->id, $actor->isAdmin(), $domain?->id);
    }

    public function actor(): ?User
    {
        $actor = User::query()->find($this->actorId);

        return $actor !== null && ! $actor->isDisabled() && $actor->isAdmin() === $this->administrator ? $actor : null;
    }

    public function domain(): ?Domain
    {
        $actor = $this->actor();
        if ($actor === null || $this->domainId === null) {
            return null;
        }

        $domain = Domain::query()->find($this->domainId);

        return $domain !== null && Gate::forUser($actor)->allows('view', $domain) ? $domain : null;
    }
}
