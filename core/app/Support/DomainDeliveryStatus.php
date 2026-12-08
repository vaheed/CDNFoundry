<?php

namespace App\Support;

use App\Enums\DomainLifecycleState;
use App\Models\DnsCluster;
use App\Models\DnsDeployment;
use App\Models\Domain;
use App\Models\DomainEdgePlacement;
use App\Models\Edge;
use App\Models\EdgeArtifact;
use App\Models\EdgeRevision;
use App\Models\Operation;
use App\Models\TlsCertificate;
use App\Models\TlsOrder;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Says whether a domain's latest change is live, from state other work already records: revisions, operations,
 * DNS deployments, edge acknowledgements and certificates. It only reads.
 *
 * A revision number alone proves nothing, because some changes reach only DNS or only the edges. DNS is current when
 * the served zone equals the desired zone, and the edges are current when no edge work is open or unacknowledged.
 */
final class DomainDeliveryStatus
{
    public const LISTED_EDGES = 50;

    private const OPEN_ORDER_STATES = ['pending', 'creating', 'publishing', 'validating', 'finalizing'];

    /**
     * @param  bool  $internal  Administrators also receive edge and cluster names and raw errors.
     * @return array<string, mixed>
     */
    public static function for(Domain $domain, bool $internal): array
    {
        $domain = $domain->fresh() ?? $domain;
        $lifecycle = $domain->lifecycle_state;
        $skipped = ['state' => 'not_required'];
        $dns = $edge = $certificate = $skipped;

        if ($lifecycle === DomainLifecycleState::Active) {
            $dns = self::dns($domain);
            $edge = self::edge($domain);
            $certificate = self::certificate($domain);
        } elseif ($lifecycle !== DomainLifecycleState::PendingVerification) {
            // A disabled or deleted domain keeps its last valid zone on purpose; only the edges receive the change.
            $edge = self::edge($domain);
        }

        $steps = ['dns' => $dns, 'edge' => $edge, 'certificate' => $certificate];
        $failing = collect($steps)->search(fn (array $step): bool => $step['state'] === 'failed');
        $waiting = collect($steps)->search(fn (array $step): bool => $step['state'] === 'pending');
        $state = match (true) {
            $failing !== false => 'failed',
            $waiting !== false => 'pending',
            $lifecycle === DomainLifecycleState::Disabled => 'disabled',
            $lifecycle === DomainLifecycleState::Deprovisioning => 'deprovisioning',
            $lifecycle === DomainLifecycleState::PendingVerification => $domain->isVerified() ? 'waiting_for_activation' : 'waiting_for_verification',
            default => 'live',
        };

        return [
            'domain_id' => $domain->id,
            'state' => $state,
            'desired_revision' => $domain->revision,
            'applied_revision' => self::appliedRevision($domain, $state, $dns, $edge),
            'revision_changed_at' => self::iso($domain->revision_changed_at),
            'failing_step' => $failing === false ? null : $failing,
            'next_action' => self::nextAction($state, $failing ?: ($waiting ?: null), $steps, $internal),
            'dns' => self::visible($dns, ['state', 'applied_revision', 'targets', 'current_targets', 'reason'], ['errors'], $internal),
            'edge' => self::visible($edge, ['state', 'applied_revision', 'edges', 'pending_edges', 'reason'], ['error', 'waiting'], $internal),
            'certificate' => self::visible($certificate, ['state', 'mode', 'expires_at', 'renewal_failing', 'reason'], ['error'], $internal),
        ];
    }

    /** The explicit field list for each step: names and raw errors never reach a domain user. */
    private static function visible(array $step, array $fields, array $internalFields, bool $internal): array
    {
        $shown = [];
        foreach ($internal ? [...$fields, ...$internalFields] : $fields as $field) {
            $shown[$field] = $step[$field] ?? null;
        }

        return $shown;
    }

    private static function appliedRevision(Domain $domain, string $state, array $dns, array $edge): ?int
    {
        if ($state === 'live') {
            return $domain->revision;
        }
        $applied = [];
        foreach ([$dns, $edge] as $step) {
            if ($step['state'] !== 'not_required') {
                $applied[] = $step['applied_revision'] ?? null;
            }
        }

        return $applied === [] || in_array(null, $applied, true) ? null : (int) min($applied);
    }

    private static function dns(Domain $domain): array
    {
        $clusters = DnsCluster::query()->where('enabled', true)->orderBy('id')->get(['id', 'name']);
        if ($clusters->isEmpty()) {
            return ['state' => 'failed', 'reason' => 'no_dns_cluster', 'targets' => 0, 'current_targets' => 0,
                'errors' => [['cluster' => null, 'message' => 'No DNS cluster is enabled.']]];
        }
        $deployments = DnsDeployment::query()->where('domain_id', $domain->id)->whereIn('dns_cluster_id', $clusters->modelKeys())
            ->get()->keyBy('dns_cluster_id');
        $desired = null;
        $renderError = null;
        $behind = $failed = $errors = [];
        foreach ($clusters as $cluster) {
            $deployment = $deployments->get($cluster->id);
            if ($deployment?->status === 'failed') {
                $failed[] = $deployment;
                $behind[] = $deployment;
                $errors[] = ['cluster' => $cluster->name, 'message' => (string) $deployment->last_error];

                continue;
            }
            if ($deployment?->status === 'succeeded' && $deployment->deployed_revision >= $domain->revision) {
                continue;
            }
            // Edge-only changes raise the revision without a zone change, so compare what is served.
            if ($desired === null && $renderError === null) {
                try {
                    $desired = self::zoneContent(PowerDnsZone::render($domain));
                } catch (Throwable $exception) {
                    $renderError = mb_substr($exception->getMessage(), 0, 500);
                }
            }
            if ($renderError !== null || $deployment === null || self::zoneContent($deployment->active_rrsets ?? []) != $desired) {
                $behind[] = $deployment;
            }
        }
        $operation = $behind === [] ? null : self::latestOperation($domain, 'dns.zone_reconcile');
        if ($renderError !== null) {
            $errors[] = ['cluster' => null, 'message' => $renderError];
        } elseif ($errors === [] && $operation?->status === 'failed') {
            $errors[] = ['cluster' => null, 'message' => (string) $operation->error];
        }
        $isFailed = $failed !== [] || $renderError !== null || $operation?->status === 'failed';
        $revisions = array_map(fn (?DnsDeployment $deployment): int => (int) $deployment?->deployed_revision, $behind);

        return [
            'state' => $isFailed ? 'failed' : ($behind === [] ? 'live' : 'pending'),
            'reason' => ! $isFailed ? null : (collect($failed)->contains('failure_class', 'customer_content') ? 'records_rejected' : 'publish_failed'),
            'applied_revision' => $behind === [] ? $domain->revision : (min($revisions) ?: null),
            'targets' => $clusters->count(),
            'current_targets' => $clusters->count() - count($behind),
            'errors' => $errors,
        ];
    }

    /** The zone without its SOA serial, which follows the revision even when nothing else changed. */
    private static function zoneContent(array $rrsets): array
    {
        return array_map(function (array $rrset): array {
            if (($rrset['type'] ?? null) === 'SOA') {
                foreach ($rrset['records'] as &$record) {
                    $fields = explode(' ', (string) $record['content']);
                    unset($fields[2]);
                    $record['content'] = implode(' ', $fields);
                }
            }

            return $rrset;
        }, $rrsets);
    }

    private static function edge(Domain $domain): array
    {
        $latest = EdgeArtifact::query()->where('domain_id', $domain->id)->selectRaw('edge_id, MAX(sequence) AS latest_sequence')
            ->groupBy('edge_id')->pluck('latest_sequence', 'edge_id');
        $placement = DomainEdgePlacement::query()->where('domain_id', $domain->id)->first();
        $proxied = $domain->dnsRecords()->where('mode', 'proxied')->exists();
        $operation = self::latestOperation($domain, 'edge.domain_reconcile');
        $open = in_array($operation?->status, ['pending', 'running'], true);
        if (! $proxied && $latest->isEmpty() && $placement === null && ! $open) {
            return ['state' => 'not_required'];
        }
        $edges = Edge::query()->whereIn('id', $latest->keys())->where('enabled', true)->whereNull('identity_revoked_at')
            ->orderBy('name')->get();
        $behind = $edges->filter(fn (Edge $edge): bool => $edge->active_sequence < (int) $latest[$edge->id])->values();
        $rejected = $behind->filter(fn (Edge $edge): bool => (int) ($edge->capacity['last_rejection']['domain_id'] ?? 0) === $domain->id);
        $published = EdgeRevision::query()->where('domain_id', $domain->id)->latest('revision')->first(['revision', 'created_at']);
        // A failed attempt stops counting once a later configuration was compiled.
        $compileFailed = $operation?->status === 'failed'
            && ($published === null || $published->created_at <= $operation->finished_at)
            && (int) $domain->active_edge_revision < $domain->revision;
        $placementFailed = $placement?->state === 'failed' && ! $open;
        $isFailed = $placementFailed || $rejected->isNotEmpty() || $compileFailed;
        $isPending = $open || $behind->isNotEmpty()
            || in_array($placement?->state, ['deploying', 'draining'], true)
            || ($proxied && ($placement === null || $published === null));
        $state = $isFailed ? 'failed' : ($isPending ? 'pending' : 'live');
        $error = null;
        if ($isFailed) {
            $rejection = $rejected->first()?->capacity['last_rejection'] ?? null;
            $error = $placement->last_error
                ?? ($compileFailed ? $operation->error : null)
                ?? ($rejection === null ? null : trim($rejection['reason'].': '.($rejection['details'] ?? ''), ': '));
        }

        return [
            'state' => $state,
            'reason' => ! $isFailed ? null : ($placementFailed || $rejected->isNotEmpty() ? 'edge_rejected' : 'deployment_failed'),
            'applied_revision' => $state === 'live' ? $domain->revision : $domain->active_edge_revision,
            'edges' => $edges->count(),
            'pending_edges' => $behind->count(),
            'error' => $error,
            'waiting' => $behind->take(self::LISTED_EDGES)->map(fn (Edge $edge): array => [
                'edge_id' => $edge->id,
                'name' => $edge->name,
                'last_heartbeat_at' => self::iso($edge->last_heartbeat_at),
                'reporting' => $edge->controlLinkFresh(),
                'rejected' => $rejected->contains('id', $edge->id),
            ])->all(),
        ];
    }

    private static function certificate(Domain $domain): array
    {
        $mode = $domain->tls_mode;
        $hosts = $domain->dnsRecords()->where('mode', 'proxied')->distinct()->orderBy('name')->pluck('name');
        if ($mode === 'disabled' || $hosts->isEmpty()) {
            return ['state' => 'not_required', 'mode' => $mode];
        }
        if ($mode === 'custom') {
            $certificate = $domain->active_tls_certificate_id === null ? null : TlsCertificate::query()->find($domain->active_tls_certificate_id);
            $reason = match (true) {
                $certificate === null || $certificate->kind !== 'custom' => 'certificate_missing',
                $certificate->expires_at->isPast() => 'certificate_expired',
                ! $hosts->every(fn (string $host): bool => ManagedCertificateNames::coveredBy($host, $certificate->names)) => 'hostname_not_covered',
                default => null,
            };

            return ['state' => $reason === null ? 'active' : 'failed', 'mode' => $mode, 'reason' => $reason,
                'expires_at' => self::iso($certificate?->expires_at), 'renewal_failing' => false];
        }
        $certificates = TlsCertificate::query()->where('domain_id', $domain->id)->where('kind', 'managed')->where('status', 'active')
            ->where('expires_at', '>', now())->orderByDesc('expires_at')->limit(100)->get(['id', 'names', 'expires_at']);
        $expires = $uncovered = $covered = [];
        foreach (ManagedCertificateNames::requiredSets($domain) as $names) {
            $hash = hash('sha256', implode("\0", $names));
            $certificate = $certificates->first(fn ($candidate): bool => collect($names)->every(fn (string $name): bool => ManagedCertificateNames::coveredBy($name, $candidate->names)));
            if ($certificate === null) {
                $uncovered[] = $hash;
            } else {
                $covered[] = $hash;
                $expires[] = $certificate->expires_at;
            }
        }
        $orders = TlsOrder::query()->where('domain_id', $domain->id)->whereIn('names_hash', [...$uncovered, ...$covered])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()->toBase()->unique('names_hash')->keyBy('names_hash');
        $latest = $orders->only($uncovered);
        $failed = $latest->firstWhere('status', 'failed');
        $renewal = $orders->only($covered)->firstWhere('status', 'failed');
        $state = $uncovered === [] ? 'active' : ($failed !== null ? 'failed' : 'pending');
        $reason = match (true) {
            $failed !== null => $failed->getAttribute('failure_class') === 'customer' ? 'authority_refused' : 'issuance_failed',
            $state === 'pending' => $latest->whereIn('status', self::OPEN_ORDER_STATES)->isNotEmpty() ? 'issuing' : 'not_yet_ordered',
            default => null,
        };

        return [
            'state' => $state,
            'mode' => $mode,
            'reason' => $reason,
            'expires_at' => $uncovered === [] ? self::iso(collect($expires)->min()) : null,
            'renewal_failing' => $renewal !== null,
            'error' => ($failed ?? $latest->first(fn (TlsOrder $order): bool => filled($order->getAttribute('last_error'))) ?? $renewal)?->getAttribute('last_error'),
        ];
    }

    /** @return array{code: string, message: string}|null */
    private static function nextAction(string $state, ?string $step, array $steps, bool $internal): ?array
    {
        $action = fn (string $code, string $message): array => ['code' => $code, 'message' => $message];
        $contact = fn (string $what): array => $action('contact_administrator', $what.' The last working version stays in service. Contact your administrator if this continues.');
        $reason = $step === null ? null : ($steps[$step]['reason'] ?? null);

        if ($state === 'failed') {
            return match (true) {
                $reason === 'records_rejected' => $action('review_dns_records', 'DNS refused a record value. Correct your latest DNS record changes.'),
                $reason === 'no_dns_cluster' => $internal ? $action('enable_dns_cluster', 'Enable a DNS cluster.') : $contact('DNS publishing is unavailable.'),
                $step === 'dns' => $internal ? $action('reconcile_dns', 'Fix the DNS cluster, then choose Reconcile.') : $contact('Your DNS zone could not be published.'),
                $step === 'edge' => $internal ? $action('retry_deployment', 'Fix the reported cause, then retry the failed operation in Operations.') : $contact('The edges could not apply the latest configuration.'),
                in_array($reason, ['certificate_missing', 'certificate_expired', 'hostname_not_covered'], true) => $action('upload_certificate', 'Upload a valid certificate that covers every proxied hostname, or switch TLS to managed.'),
                $reason === 'authority_refused' => $action('allow_certificate_authority', 'The certificate authority refused the name. Check your CAA records, then renew the certificate.'),
                default => $internal ? $action('renew_certificate', 'Fix the reported cause, then renew the certificate.') : $contact('A certificate could not be issued.'),
            };
        }
        if ($state === 'pending') {
            $waiting = collect($steps['edge']['waiting'] ?? []);

            return match (true) {
                $internal && $step === 'edge' && $waiting->contains('reporting', false) => $action('check_edges', 'Check the edges that stopped reporting.'),
                $internal && $step === 'edge' && ($steps['edge']['edges'] ?? 0) === 0 => $action('check_edges', 'No edge has received this domain yet. Check that an edge and its pool are ready.'),
                default => $action('wait', 'No action needed while the change spreads.'),
            };
        }

        return match ($state) {
            'waiting_for_verification' => $action('verify_nameservers', 'Set the assigned nameservers at your registrar, then verify.'),
            'waiting_for_activation', 'disabled' => $action('activate_domain', 'Activate the domain to serve it.'),
            default => null,
        };
    }

    private static function latestOperation(Domain $domain, string $type): ?Operation
    {
        // An unfinished operation wins over any finished one: it is the current attempt.
        return Operation::query()->where('domain_id', $domain->id)->where('type', $type)
            ->orderByRaw("CASE WHEN status IN ('pending', 'running') THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    private static function iso(mixed $time): ?string
    {
        return $time instanceof CarbonInterface ? $time->toIso8601String() : null;
    }
}
