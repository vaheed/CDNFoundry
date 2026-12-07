<?php

namespace App\Ai;

use App\Actions\DispatchCachePurge;
use App\Enums\DomainLifecycleState;
use App\Models\AssistantSetting;
use App\Models\CachePurge;
use App\Models\Domain;
use App\Models\Operation;
use App\Models\User;
use App\Support\DomainSecurityRules;
use App\Support\SecurityRuleData;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use JsonException;

final class AssistantDomainChanges
{
    /** @return array{token: string, from: int, to: int} */
    public function previewPurge(User $actor, Domain $domain): array
    {
        $setting = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $this->authorize($actor, $domain, $setting);

        return [
            'token' => $this->seal($actor, $domain, $setting, 'cache.purge_all'),
            'from' => $domain->cache_epoch,
            'to' => $domain->cache_epoch + 1,
        ];
    }

    public function confirmPurge(User $actor, Domain $domain, string $token, ?string $ipAddress): CachePurge
    {
        $proposal = $this->open($token, 'cache.purge_all');

        return DB::transaction(function () use ($actor, $domain, $proposal, $ipAddress): CachePurge {
            $current = $this->lockConfirmedDomain($actor, $domain, $proposal);

            return DispatchCachePurge::execute($current, 'all', [], $actor, $ipAddress);
        });
    }

    /** @return array{token: string, prefix: string, position: int} */
    public function previewMonitorRule(User $actor, Domain $domain, string $prefix): array
    {
        $setting = AssistantSetting::query()->findOrFail(AssistantSetting::ID);
        $this->authorize($actor, $domain, $setting);
        $rule = SecurityRuleData::validate($this->monitorRule($prefix));
        SecurityRuleData::assertFieldsAvailable($domain, $rule['conditions']);
        if ($domain->securityRules()->where('fingerprint', $rule['fingerprint'])->exists()) {
            throw ValidationException::withMessages(['prefix' => __('This domain already monitors that path prefix.')]);
        }

        return [
            'token' => $this->seal($actor, $domain, $setting, 'security.monitor_path', $prefix),
            'prefix' => $prefix,
            'position' => $domain->securityRules()->where('enabled', true)->where('priority', '<=', $rule['priority'])->count() + 1,
        ];
    }

    public function confirmMonitorRule(User $actor, Domain $domain, string $token, ?string $ipAddress): Operation
    {
        $proposal = $this->open($token, 'security.monitor_path');

        return DB::transaction(function () use ($actor, $domain, $proposal, $ipAddress): Operation {
            $current = $this->lockConfirmedDomain($actor, $domain, $proposal);
            DomainSecurityRules::create($current, $this->monitorRule($proposal['prefix']), $actor, $ipAddress);

            return Operation::query()->where('type', 'edge.domain_reconcile')->where('domain_id', $current->id)
                ->whereIn('status', ['pending', 'running'])->firstOrFail();
        });
    }

    private function monitorRule(string $prefix): array
    {
        if (strlen($prefix) > 120 || preg_match('~\A/[a-zA-Z0-9._/-]+\z~D', $prefix) !== 1) {
            throw ValidationException::withMessages(['prefix' => __('Enter a path prefix such as /account/.')]);
        }

        return [
            'name' => 'Monitor path traffic', 'action' => 'log', 'priority' => 100,
            'conditions' => [['field' => 'path', 'operator' => 'starts_with', 'value' => $prefix]],
        ];
    }

    private function seal(User $actor, Domain $domain, AssistantSetting $setting, string $action, string $prefix = ''): string
    {
        return Crypt::encryptString(json_encode(
            $this->proposal($actor, $domain, $setting, $action, $prefix, now()->addMinutes(5)->timestamp),
            JSON_THROW_ON_ERROR,
        ));
    }

    /** @return array{action: string, actor: int, administrator: bool, domain: int, revision: int, epoch: int, settings: int, prefix: string, expires: int} */
    private function open(string $token, string $action): array
    {
        abort_if(strlen($token) > 1536, 422);
        try {
            $proposal = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            abort(422);
        }
        abort_unless(
            is_array($proposal) && ($proposal['action'] ?? null) === $action && is_string($proposal['prefix'] ?? null)
                && is_int($proposal['expires'] ?? null), 422,
        );
        abort_unless($proposal['expires'] > now()->timestamp, 409);

        return $proposal;
    }

    /** @param  array{action: string, actor: int, administrator: bool, domain: int, revision: int, epoch: int, settings: int, prefix: string, expires: int}  $proposal */
    private function lockConfirmedDomain(User $actor, Domain $domain, array $proposal): Domain
    {
        $setting = AssistantSetting::query()->lockForUpdate()->findOrFail(AssistantSetting::ID);
        $current = Domain::query()->lockForUpdate()->findOrFail($domain->id);
        $this->authorize($actor, $current, $setting);
        abort_unless(
            $proposal === $this->proposal($actor, $current, $setting, $proposal['action'], $proposal['prefix'], $proposal['expires'])
                && $proposal['expires'] > now()->timestamp, 409,
        );

        return $current;
    }

    private function authorize(User $actor, Domain $domain, AssistantSetting $setting): void
    {
        $scope = AssistantScope::forPanelUser($actor, $domain);
        $current = $scope->actor();
        abort_unless($current !== null && $setting->permits($current) && Gate::forUser($current)->allows('update', $domain), 403);
        abort_unless($domain->isVerified() && $domain->lifecycle_state === DomainLifecycleState::Active, 409);
    }

    /** @return array{action: string, actor: int, administrator: bool, domain: int, revision: int, epoch: int, settings: int, prefix: string, expires: int} */
    private function proposal(User $actor, Domain $domain, AssistantSetting $setting, string $action, string $prefix, int $expires): array
    {
        return [
            'action' => $action, 'actor' => $actor->id, 'administrator' => $actor->isAdmin(),
            'domain' => $domain->id, 'revision' => $domain->revision, 'epoch' => $domain->cache_epoch,
            'settings' => $setting->revision, 'prefix' => $prefix, 'expires' => $expires,
        ];
    }
}
