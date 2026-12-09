<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * An administrator's request that Fleet update a security component. The platform itself is upgraded only from Fleet. The
 * control plane only records the request: Fleet reads it over its
 * own SSH access, verifies, signs and deploys, and reports back what happened.
 *
 * @property array<string, string>|null $hosts
 */
class UpdateRequest extends Model
{
    use HasUuids;

    public const COMPONENTS = [
        'managed_waf' => 'Managed WAF rules and engine',
        'upload_scanner' => 'Upload scanner',
    ];

    /** Unfinished requests; there is at most one per component. */
    public const OPEN = ['requested', 'deploying', 'failed'];

    /** Which status each one may move to. Only the panel and API cancel; only Fleet reports the rest. */
    private const TRANSITIONS = [
        'requested' => ['deploying', 'rejected', 'cancelled'],
        // Reported again while a canary waits to be promoted, with how each host stands.
        'deploying' => ['deploying', 'succeeded', 'failed', 'rolled_back'],
        'failed' => ['deploying', 'rolled_back', 'cancelled'],
        'succeeded' => ['rolled_back'],
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ruleset' => 'array', 'hosts' => 'array'];
    }

    /** Returns null when an unfinished request for the component already exists. */
    public static function open(string $component, ?string $note, User $actor, ?string $ip): ?self
    {
        try {
            return DB::transaction(function () use ($component, $note, $actor, $ip): self {
                $request = self::query()->create(['component' => $component, 'note' => $note, 'requested_by' => $actor->id]);
                AuditLog::record($actor, 'update.requested', $request, ['component' => $component], $ip);

                return $request;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    public function canBecome(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    /**
     * @param  array{release?: ?string, manifest_sha256?: ?string, detail?: ?string, ruleset?: ?array<string, string>, image?: ?string, hosts?: ?array<string, string>}  $report
     */
    public function transition(string $status, array $report, ?User $actor, ?string $ip = null): bool
    {
        return DB::transaction(function () use ($status, $report, $actor, $ip): bool {
            $current = self::query()->lockForUpdate()->findOrFail($this->id);
            if (! $current->canBecome($status)) {
                return false;
            }
            $current->update(['status' => $status, ...array_filter($report, fn (string|array|null $value): bool => $value !== null)]);
            AuditLog::record($actor, 'update.'.$status, $current, ['component' => $current->component, 'release' => $current->release], $ip);
            $this->setRawAttributes($current->getAttributes(), true);

            return true;
        });
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
