<?php

namespace App\Ai;

use App\Jobs\TestAssistantConnection;
use App\Models\AssistantSetting;
use App\Models\AuditLog;
use App\Models\Operation;
use App\Models\User;
use App\Support\Impersonation;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class ManageAssistantSettings
{
    public const CONNECTION_TEST = AssistantBudget::CONNECTION_TEST;

    public static function authorize(?User $actor): void
    {
        abort_unless($actor?->isAdmin() && ! $actor->isDisabled() && Impersonation::impersonatorId() === null, 403);
    }

    public function save(User $actor, array $input): void
    {
        self::authorize($actor);
        $data = Validator::make($input, [
            'endpoint_url' => ['sometimes', 'nullable', 'string', 'max:255'],
            'endpoint_address' => ['sometimes', 'nullable', 'bail', 'ip', 'max:45',
                function (string $attribute, string $address, Closure $fail): void {
                    if (! AssistantProviderEndpoint::allowsPrivateAddress($address)) {
                        $fail(__('Enter a private IPv4 or IPv6 address.'));
                    }
                },
            ],
            'model' => ['nullable', 'string', 'max:128', 'regex:~\\A[a-zA-Z0-9][a-zA-Z0-9_./:-]*\\z~D'],
            'credential' => ['nullable', 'string', 'max:4096', 'regex:/\\A[!-~]+\\z/D'],
            'enabled' => ['required', 'boolean'],
            'admin_enabled' => ['required', 'boolean'],
            'domain_enabled' => ['required', 'boolean'],
            'external_sharing' => ['required', 'boolean'],
            'timeout_seconds' => ['required', 'integer', 'between:3,30'],
            'daily_requests' => ['required', 'integer', 'between:1,10000'],
            'daily_user_requests' => ['required', 'integer', 'min:1', 'lte:daily_requests'],
            'daily_tokens' => ['required', 'integer', 'between:1024,10000000'],
        ])->validate();

        DB::transaction(function () use ($actor, $data): void {
            $setting = AssistantSetting::query()->lockForUpdate()->findOrFail(AssistantSetting::ID);
            $replacementCredential = $data['credential'] ?? null;
            $replacementCredential = $replacementCredential === '' ? null : $replacementCredential;
            unset($data['credential']);
            foreach (['endpoint_url', 'endpoint_address'] as $field) {
                if (($data[$field] ?? null) === '') {
                    $data[$field] = null;
                }
            }
            $setting->fill($data);
            if ($setting->endpoint_url !== null) {
                try {
                    $endpoint = AssistantProviderEndpoint::fromUrl($setting->endpoint_url, $setting->endpoint_address);
                } catch (RuntimeException) {
                    throw ValidationException::withMessages(['endpoint_url' => __('Enter an HTTPS endpoint URL including the API base path.')]);
                }
                $setting->endpoint_url = $endpoint->url;
                $setting->provider = $endpoint->storageMode();
                $fingerprint = $endpoint->fingerprint();
            } else {
                if ($setting->enabled || $setting->endpoint_address !== null || $replacementCredential !== null
                    || ($setting->isDirty('model') && $setting->model !== null)) {
                    throw ValidationException::withMessages(['endpoint_url' => __('Enter an HTTPS endpoint URL including the API base path.')]);
                }
                $fingerprint = $setting->isDirty('endpoint_url') ? null : $setting->endpoint_fingerprint;
            }
            $sameEndpoint = $setting->endpoint_fingerprint === $fingerprint;
            $credentialChanged = $replacementCredential !== null && (! $sameEndpoint || $replacementCredential !== $setting->credential);
            $configurationChanged = $setting->isDirty(['provider', 'model', 'timeout_seconds'])
                || ! $sameEndpoint || $credentialChanged;

            if ($setting->enabled && ($configurationChanged || ($setting->isDirty('enabled') && ! $this->hasPassingTest($setting)))) {
                throw ValidationException::withMessages(['enabled' => __('Save the provider settings and run a successful connection test before enabling the assistant.')]);
            }
            if ($setting->enabled && $setting->provider === 'openai' && ! $setting->external_sharing) {
                throw ValidationException::withMessages(['external_sharing' => __('Allow external data sharing before enabling the cloud provider.')]);
            }
            if ($configurationChanged) {
                if ($replacementCredential !== null || ! $sameEndpoint) {
                    $setting->credential = $replacementCredential;
                }
                $setting->endpoint_fingerprint = $fingerprint;
                $setting->revision++;
                $setting->last_test_operation_id = null;
            }
            if ($setting->isDirty()) {
                $setting->save();
                AuditLog::record($actor, 'assistant.settings_updated', $setting, ['revision' => $setting->revision], request()->ip());
            }
        });
    }

    public function queueConnectionTest(User $actor): Operation
    {
        self::authorize($actor);

        [$operation, $dispatch] = DB::transaction(function () use ($actor): array {
            $setting = AssistantSetting::query()->lockForUpdate()->findOrFail(AssistantSetting::ID);
            if (! $setting->model || ($setting->provider === 'openai' && ! $setting->credential)) {
                throw ValidationException::withMessages(['model' => __('Save a model and the required credential before testing the provider.')]);
            }
            try {
                $endpoint = $setting->endpoint();
            } catch (RuntimeException) {
                throw ValidationException::withMessages(['endpoint_url' => __('Save an HTTPS endpoint URL before testing the connection.')]);
            }
            if ($setting->endpoint_fingerprint !== $endpoint->fingerprint()) {
                throw ValidationException::withMessages(['endpoint_url' => __('Save the endpoint settings before testing the connection.')]);
            }

            $last = Operation::query()->find($setting->last_test_operation_id);
            if ($last && in_array($last->status, ['pending', 'running'], true)) {
                if ($last->created_at?->gt(now()->subMinutes(2))) {
                    return [$last, false];
                }
                $last->update(['status' => 'failed', 'error' => 'assistant_test_expired', 'finished_at' => now()]);
            }

            if (! AssistantBudget::allows($setting, $actor->id, AssistantBudget::TEST_TOKENS)) {
                throw ValidationException::withMessages(['model' => __('The daily assistant budget has been reached.')]);
            }

            $operation = Operation::query()->create([
                'type' => self::CONNECTION_TEST,
                'status' => 'pending',
                'actor_id' => $actor->getKey(),
                'input' => ['revision' => $setting->revision],
            ]);
            $setting->last_test_operation_id = $operation->getKey();
            $setting->save();
            AuditLog::record($actor, 'assistant.connection_test_queued', $operation, ['revision' => $setting->revision], request()->ip());

            return [$operation, true];
        });

        if ($dispatch) {
            try {
                TestAssistantConnection::dispatch((string) $operation->getKey());
            } catch (Throwable) {
                Operation::query()->whereKey($operation->getKey())->where('status', 'pending')->update([
                    'status' => 'failed', 'error' => 'assistant_queue_unavailable', 'finished_at' => now(),
                ]);
                $operation->refresh();
            }
        }

        return $operation;
    }

    private function hasPassingTest(AssistantSetting $setting): bool
    {
        $test = Operation::query()->find($setting->last_test_operation_id);

        return $test?->status === 'succeeded' && ($test->input['revision'] ?? null) === $setting->revision;
    }
}
