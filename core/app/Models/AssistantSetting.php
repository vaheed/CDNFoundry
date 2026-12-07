<?php

namespace App\Models;

use App\Ai\AssistantProviderEndpoint;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class AssistantSetting extends Model
{
    public const ID = 1;

    public $incrementing = false;

    protected $guarded = ['id', 'revision', 'endpoint_fingerprint', 'last_test_operation_id'];

    protected $hidden = ['credential'];

    protected function casts(): array
    {
        return [
            'credential' => 'encrypted',
            'enabled' => 'boolean',
            'admin_enabled' => 'boolean',
            'domain_enabled' => 'boolean',
            'external_sharing' => 'boolean',
            'revision' => 'integer',
            'timeout_seconds' => 'integer',
            'daily_requests' => 'integer',
            'daily_user_requests' => 'integer',
            'daily_tokens' => 'integer',
        ];
    }

    public function permits(User $user): bool
    {
        if (! $this->enabled || $user->isDisabled() || ! ($user->isAdmin() ? $this->admin_enabled : $this->domain_enabled)
            || ($this->provider === 'openai' && ! $this->external_sharing)) {
            return false;
        }

        try {
            return $this->endpoint_fingerprint === $this->endpoint()->fingerprint();
        } catch (RuntimeException) {
            return false;
        }
    }

    public function endpoint(): AssistantProviderEndpoint
    {
        return AssistantProviderEndpoint::forProvider($this->provider, $this->endpoint_url, $this->endpoint_address);
    }
}
