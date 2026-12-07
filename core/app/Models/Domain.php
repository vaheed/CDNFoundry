<?php

namespace App\Models;

use App\Enums\DomainLifecycleState;
use App\Enums\UserType;
use App\Support\DomainName;
use App\Support\DomainNameserverVerification;
use App\Support\NameserverPairs;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Detection settings added after the schema snapshot that static analysis reads; each is a validated typed array or null.
 *
 * @property CarbonImmutable|null $incident_expires_at
 * @property list<string>|null $incident_bypass_prefixes
 * @property list<string>|null $incident_bypass_methods
 * @property-read int|null $failing_destinations_count
 * @property-read int|null $new_scripts_count
 * @property array{threshold: int, period_minutes: int}|null $security_alert
 * @property array{login_paths: list<array<string, mixed>>}|null $credential_check
 * @property array{kinds: list<string>}|null $sensitive_data_check
 * @property array{endpoints: list<string>, prompt_field: string}|null $ai_protection
 * @property array{paths: list<string>, issuer: string|null, audience: string|null, leeway_seconds: int, keys: list<array{kid: string|null, alg: string, pem: string, expires_at: string|null}>}|null $jwt_validation
 * @property array{title: string, base_path: string, maximum_body_bytes: int, operations: list<array<string, mixed>>}|null $api_schema
 * @property array{maximum_reports_per_minute: int, baseline_minutes: int, enabled_at: string}|null $client_security
 * @property bool $reputation_sharing
 * @property CarbonImmutable|null $registration_expires_at
 */
#[Fillable(['name', 'display_name', 'lifecycle_state', 'revision', 'nameservers_verified_at', 'nameservers_verified_by', 'disabled_at', 'deprovision_after', 'proxy_settings', 'active_edge_revision', 'cache_settings', 'cache_epoch', 'cache_development_mode_until', 'tls_mode', 'active_tls_certificate_id', 'security_settings', 'security_state', 'automatic_security_state', 'security_overlay_sequence', 'security_state_changed_at', 'waf_profile', 'waf_tuning', 'security_alert', 'credential_check', 'sensitive_data_check', 'ai_protection', 'api_schema', 'jwt_validation', 'client_security', 'delegation_token', 'delegation_nameservers', 'claim_expires_at'])]
class Domain extends Model
{
    use SoftDeletes;

    public function resolveRouteBinding($value, $field = null)
    {
        $domain = parent::resolveRouteBinding($value, $field);

        // Bind before idempotency replay as well as controller execution. A domain the caller
        // may not view is indistinguishable from one that does not exist, so ids cannot be probed.
        return $domain !== null && Gate::allows('view', $domain) ? $domain : null;
    }

    /** Serialize creation and finalization for a canonical name, including absent rows. */
    public static function lockCanonicalName(string $name): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Canonical domain locking requires a transaction.');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(1128549958, hashtext(?))', [$name]);
        }
    }

    public static function createPendingFor(User $actor, string $submittedName, ?string $ipAddress = null): self
    {
        abort_if($actor->isDisabled(), 403);
        try {
            $name = DomainName::normalize($submittedName);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['name' => $exception->getMessage()]);
        }

        return DB::transaction(function () use ($actor, $name, $submittedName, $ipAddress): self {
            self::lockCanonicalName($name);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_if($actor->isDisabled(), 403);
            if (! $actor->isAdmin() && $actor->domains()->whereNull('nameservers_verified_at')->count() >= 20) {
                throw ValidationException::withMessages(['name' => 'At most 20 unverified domain claims may be pending for one user.']);
            }
            $platform = PlatformDnsSetting::query()->find(1)?->platform_domain;
            $control = parse_url((string) config('app.url'), PHP_URL_HOST);
            $management = is_string($control) && str_starts_with($control, 'control.') ? substr($control, 8) : $control;
            foreach (array_filter([$platform, $management]) as $protected) {
                $protected = strtolower(rtrim($protected, '.'));
                if ($name === $protected || str_ends_with($name, '.'.$protected) || str_ends_with($protected, '.'.$name)) {
                    throw ValidationException::withMessages(['name' => 'Platform and management namespaces cannot be claimed as customer zones.']);
                }
            }
            // Another owner or claim does not block this claim: ownership is decided by who can
            // delegate the name to the pair this claim is given, never by who asked first.
            if ($actor->domains()->where('domains.name', $name)->where(fn ($live) => $live->where('domains.lifecycle_state', '!=', DomainLifecycleState::Deprovisioning->value)->orWhereNotNull('domains.nameservers_verified_at')
                ->orWhereNotExists(fn ($held) => $held->from('domains as holder')->whereColumn('holder.name', 'domains.name')->whereNull('holder.deleted_at')->whereIn('holder.lifecycle_state', [DomainLifecycleState::Active->value, DomainLifecycleState::Disabled->value])->selectRaw('1')))->exists() || ($actor->isAdmin() && self::query()->where('name', $name)->exists())) {
                throw ValidationException::withMessages(['name' => 'You already manage or have claimed this domain.']);
            }
            if (DomainNameTombstone::query()->where('name', $name)->first()?->reclaim_after?->isFuture()) {
                throw ValidationException::withMessages(['name' => 'The domain is still in its post-deprovisioning reclaim cooldown.']);
            }
            $domain = self::query()->create([
                'name' => $name, 'display_name' => trim($submittedName),
                'lifecycle_state' => DomainLifecycleState::PendingVerification, 'revision' => 1,
                'delegation_token' => bin2hex(random_bytes(16)), 'claim_expires_at' => now()->addDays(7),
            ]);
            if (! $actor->isAdmin()) {
                $domain->users()->attach($actor->getKey());
            }
            AuditLog::record($actor, 'domain.created', $domain, ['name' => $domain->name], $ipAddress);
            app(DomainNameserverVerification::class)->queue($domain, $actor, $ipAddress, automatic: true);

            return $domain;
        });
    }

    /**
     * The nameserver pair this domain is delegated to. A claim is assigned a pair when it
     * is first verified; a verified domain that has none falls back to the first pair.
     *
     * @return list<string>
     */
    public function assignedNameservers(): array
    {
        return $this->delegation_nameservers ?? [];
    }

    /**
     * Domains whose owner proved the delegation. Several users may hold a pending claim on one name, so a picker that lists
     * pending claims shows the same name more than once and cannot say which is the real one: pickers list verified domains.
     *
     * @param  Builder<Domain>  $query
     */
    public function scopeVerified(Builder $query): void
    {
        $query->whereNotNull($query->qualifyColumn('nameservers_verified_at'));
    }

    /** Whether the owner proved the delegation. Until then only DNS records can be edited and nothing reaches an edge. */
    public function isVerified(): bool
    {
        return $this->nameservers_verified_at !== null;
    }

    /**
     * A pending claim that must not publish a zone: the name is already held by another domain, or
     * an older pending claim owns the delegation zone. Verification only needs the parent delegation.
     */
    public function isSecondaryClaim(): bool
    {
        if ($this->lifecycle_state !== DomainLifecycleState::PendingVerification) {
            return false;
        }

        return self::query()->where('name', $this->name)->whereKeyNot($this->getKey())
            ->where(fn ($query) => $query->whereIn('lifecycle_state', [DomainLifecycleState::Active->value, DomainLifecycleState::Disabled->value])
                ->orWhere(fn ($pending) => $pending->where('lifecycle_state', DomainLifecycleState::PendingVerification->value)->where('id', '<', $this->getKey())))
            ->exists();
    }

    /** Whole days until a moment, rounded up so "in 12 days" stays 12 for the whole of that day, and negative once past. */
    public static function daysUntil(CarbonImmutable $moment): int
    {
        $seconds = $moment->getTimestamp() - now()->getTimestamp();

        return $seconds >= 0 ? (int) ceil($seconds / 86400) : -(int) ceil(abs($seconds) / 86400);
    }

    /**
     * The registration expiry as a short label and a tone: danger within a week or after expiry, warning inside
     * the configured window, neutral otherwise. Null until the registry has been read.
     *
     * @return array{label: string, tone: string, days: int}|null
     */
    public function registrationExpiry(): ?array
    {
        $stored = $this->getAttribute('registration_expires_at');
        if ($stored === null) {
            return null;
        }
        $expires = CarbonImmutable::parse($stored);
        $warning = app(PlatformSettings::class)->integer('domain_monitoring', 'registration_warning_days');
        $days = self::daysUntil($expires);

        return [
            'days' => $days,
            'tone' => match (true) {
                $days <= 7 => 'danger',
                $days <= $warning => 'warning',
                default => 'neutral',
            },
            'label' => match (true) {
                $days < 0 => 'Expired '.abs($days).' '.Str::plural('day', abs($days)).' ago',
                $days === 0 => 'Expires today',
                $days <= 90 => 'In '.$days.' '.Str::plural('day', $days),
                default => $expires->format('M j, Y'),
            },
        ];
    }

    /** owner, awaiting_assignment, pending_delegation, expired, or superseded: what an applicant is waiting on. */
    public function claimStatus(): string
    {
        return match (true) {
            $this->nameservers_verified_at !== null => 'owner',
            $this->lifecycle_state === DomainLifecycleState::Deprovisioning => 'superseded',
            $this->claim_expires_at?->isPast() === true => 'expired',
            $this->delegation_nameservers === null => 'awaiting_assignment',
            default => 'pending_delegation',
        };
    }

    /** Pairs reserved by the other live claims on this name. @return list<list<string>> */
    public function competingPairs(): array
    {
        return self::query()->where('name', $this->name)->whereKeyNot($this->getKey())
            ->where('lifecycle_state', '!=', DomainLifecycleState::Deprovisioning->value)
            ->whereNotNull('delegation_nameservers')->pluck('delegation_nameservers')
            ->map(fn ($pair): array => collect($pair)->sort()->values()->all())->all();
    }

    /**
     * Reserve a pair for this claim: one that the parent does not publish now and no other live
     * claim on the name holds. Runs under the canonical-name lock; the unique index backs it.
     * Returns false, assigning nothing, when no deployed pair is available.
     *
     * @param  list<string>  $currentDelegation
     */
    public function reserveNameserverPair(array $currentDelegation): bool
    {
        self::lockCanonicalName($this->name);
        $locked = self::query()->lockForUpdate()->findOrFail($this->getKey());
        if ($locked->delegation_nameservers !== null) {
            return true;
        }
        $pair = NameserverPairs::choose($locked->name, $locked->competingPairs(), $currentDelegation);
        if ($pair === null) {
            return false;
        }
        $locked->forceFill([
            'delegation_nameservers' => $pair,
            'claim_expires_at' => $locked->claim_expires_at ?? now()->addDays(7),
        ])->save();
        $this->setRawAttributes($locked->getAttributes(), true);

        return true;
    }

    public function hasManagedAncestor(): bool
    {
        $labels = explode('.', $this->name);
        $ancestors = [];
        while (count($labels) > 1) {
            array_shift($labels);
            $ancestors[] = implode('.', $labels);
        }

        return self::query()->whereIn('name', $ancestors)->exists();
    }

    /**
     * The name shown wherever a domain is mentioned in a log, an operation list, a message or a storage path. Removed domains keep their name.
     * Never show or store the numeric key for people: it is internal.
     */
    public static function nameFor(int|string|null $id): ?string
    {
        if ($id === null || $id === '' || ! is_numeric($id)) {
            return null;
        }

        return self::withTrashed()->whereKey((int) $id)->value('name');
    }

    public function logPushDestinations(): HasMany
    {
        return $this->hasMany(LogPushDestination::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('created_at');
    }

    /** @return array{0: User, 1: bool} */
    public function assignActiveUser(User $actor, int $userId, ?string $ipAddress = null): array
    {
        return DB::transaction(function () use ($actor, $userId, $ipAddress): array {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($actor->isAdmin() && ! $actor->isDisabled(), 403);
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            if ($user->type !== UserType::User || $user->isDisabled()) {
                throw ValidationException::withMessages(['user_id' => 'Only active domain users may be assigned.']);
            }
            $attached = $this->users()->syncWithoutDetaching([$user->id]);
            $created = $attached['attached'] !== [];
            if ($created) {
                AuditLog::record($actor, 'domain.user_assigned', $this, ['user_id' => $user->id], $ipAddress);
            }

            return [$user, $created];
        });
    }

    public function dnsRecords(): HasMany
    {
        return $this->hasMany(DnsRecord::class);
    }

    public function dnsDeployments(): HasMany
    {
        return $this->hasMany(DnsDeployment::class);
    }

    /**
     * The edges that serve or are being prepared to serve this domain.
     *
     * @return list<string>
     */
    public function placementEdgeIds(): array
    {
        return DB::table('domain_edge_cells')->where('domain_id', $this->getKey())->pluck('edge_id')->unique()->values()->all();
    }

    public function edgePlacement(): HasOne
    {
        return $this->hasOne(DomainEdgePlacement::class);
    }

    public function edgeCells(): HasMany
    {
        return $this->hasMany(DomainEdgeCell::class);
    }

    /** @return HasMany<TlsCertificate, $this> */
    public function tlsCertificates(): HasMany
    {
        return $this->hasMany(TlsCertificate::class);
    }

    public function tlsOrders(): HasMany
    {
        return $this->hasMany(TlsOrder::class);
    }

    public function latestTlsOrder(): HasOne
    {
        return $this->hasOne(TlsOrder::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function clientScriptSightings(): HasMany
    {
        return $this->hasMany(ClientScriptSighting::class);
    }

    /** @return HasMany<IpList, $this> */
    public function ipLists(): HasMany
    {
        return $this->hasMany(IpList::class);
    }

    public function securityRules(): HasMany
    {
        return $this->hasMany(SecurityRule::class);
    }

    /** @return HasMany<RequestRule, $this> */
    public function requestRules(): HasMany
    {
        return $this->hasMany(RequestRule::class);
    }

    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'subject');
    }

    /** The stricter of the operator's state and the state automation set from edge reports. */
    public function effectiveSecurityState(): string
    {
        $rank = ['normal' => 0, 'recovering' => 1, 'suspected' => 2, 'restricted' => 3, 'quarantined' => 4];

        return ($rank[$this->automatic_security_state] ?? 0) > ($rank[$this->security_state] ?? 0)
            ? $this->automatic_security_state : $this->security_state;
    }

    public function securityEvents(): HasMany
    {
        return $this->hasMany(SecurityEvent::class);
    }

    public function wafExclusions(): HasMany
    {
        return $this->hasMany(WafExclusion::class);
    }

    public function usageRollups(): HasMany
    {
        return $this->hasMany(UsageRollup::class);
    }

    /** @return BelongsTo<TlsCertificate, $this> */
    public function activeTlsCertificate(): BelongsTo
    {
        return $this->belongsTo(TlsCertificate::class, 'active_tls_certificate_id');
    }

    protected function casts(): array
    {
        return [
            'incident_started_at' => 'immutable_datetime', 'incident_expires_at' => 'immutable_datetime', 'incident_bypass_prefixes' => 'array', 'incident_bypass_methods' => 'array',
            'delegation_nameservers' => 'array',
            'claim_expires_at' => 'immutable_datetime',
            'lifecycle_state' => DomainLifecycleState::class,
            'nameservers_verified_at' => 'immutable_datetime',
            'ns_check_next_at' => 'immutable_datetime',
            'ns_checked_at' => 'immutable_datetime',
            'ns_observed' => 'array',
            'delegation_lost_at' => 'immutable_datetime',
            'registration_expires_at' => 'immutable_datetime',
            'registration_checked_at' => 'immutable_datetime',
            'registration_next_check_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'deprovision_after' => 'immutable_datetime',
            'proxy_settings' => 'array',
            'cache_settings' => 'array',
            'cache_development_mode_until' => 'immutable_datetime',
            'security_settings' => 'array', 'waf_tuning' => 'array', 'security_alert' => 'array', 'credential_check' => 'array', 'sensitive_data_check' => 'array', 'ai_protection' => 'array', 'api_schema' => 'array', 'jwt_validation' => 'array', 'client_security' => 'array', 'reputation_sharing' => 'boolean',
            'security_state_changed_at' => 'immutable_datetime',
            'active_edge_revision' => 'integer',
            'revision_changed_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Domain $domain): void {
            if (! $domain->exists || $domain->isDirty('revision')) {
                $domain->revision_changed_at = now();
            }
        });
    }
}
