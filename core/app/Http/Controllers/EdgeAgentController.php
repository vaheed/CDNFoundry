<?php

namespace App\Http\Controllers;

use App\Actions\CompleteOriginProbe;
use App\Actions\PromoteReadyEdgePlacements;
use App\Actions\RecordSecurityReport;
use App\Jobs\AdvanceFleetRollout;
use App\Jobs\ReconcileAllEdgeDomains;
use App\Jobs\ReconcilePlatformDnsIdentity;
use App\Models\CachePurge;
use App\Models\DnsCluster;
use App\Models\DnsRecord;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\DomainEdgeCell;
use App\Models\DomainEdgePlacement;
use App\Models\Edge;
use App\Models\EdgeArtifact;
use App\Models\EdgePoolEndpoint;
use App\Models\EdgeProbeResult;
use App\Models\EdgeTask;
use App\Models\FleetRolloutEdge;
use App\Models\NameserverAddressProbe;
use App\Models\Operation;
use App\Models\TlsCertificate;
use App\Support\ArtifactSigner;
use App\Support\ChallengeKeys;
use App\Support\ClientReputation;
use App\Support\ControlPlane;
use App\Support\EdgeCertificateAuthority;
use App\Support\EdgeKeyEnvelope;
use App\Support\EdgeRejectionReasons;
use App\Support\LongWindowRateLimits;
use App\Support\OriginHealth;
use App\Support\OriginPolicy;
use App\Support\PlatformSettings;
use App\Support\PowerDnsClient;
use App\Support\RuntimeVersions;
use App\Support\SecurityConfig;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class EdgeAgentController extends Controller
{
    public function gatewayConfig(Request $request): JsonResponse
    {
        /** @var Edge $edge */
        $edge = $request->attributes->get('edge');
        $endpoints = $edge->poolEndpoints()->with('pool')->where('withdrawn', false)
            ->whereHas('pool', fn ($query) => $query->where('enabled', true)->where('withdrawn', false))->orderBy('id')->get();
        $bindings = $endpoints->flatMap(function (EdgePoolEndpoint $endpoint) use ($edge): array {
            $cells = $edge->cells()->where('edge_pool_id', $endpoint->edge_pool_id)->where('drained', false)->orderBy('slot')->get();
            if ($cells->isEmpty()) {
                return [];
            }
            $targets = $cells->map(fn ($cell): array => ['name' => $cell->name, 'http' => '127.0.0.1:'.$cell->http_port, 'https' => '127.0.0.1:'.$cell->https_port])->all();

            return collect([$endpoint->effectiveAddress('ipv4'), $endpoint->effectiveAddress('ipv6')])->filter()->map(fn (string $address): array => ['address' => $address, 'pool' => $endpoint->pool->name, 'cells' => $targets])->all();
        })->values();

        $revision = max(
            (int) $endpoints->max('revision'),
            (int) $endpoints->max('gateway_revision'),
            (int) $edge->active_sequence,
        );

        return response()->json(['data' => ['revision' => $revision, 'bindings' => $bindings]]);
    }

    /** The listeners this PoP should probe from the outside: every other PoP's own addresses. */
    public function probeTargets(Request $request): JsonResponse
    {
        /** @var Edge $edge */
        $edge = $request->attributes->get('edge');
        $targets = EdgePoolEndpoint::query()->with('edge')->where('edge_id', '!=', $edge->id)->where('withdrawn', false)
            ->whereHas('edge', fn ($query) => $query->where('enabled', true)->whereNotNull('registered_at')->whereNull('identity_revoked_at'))
            ->orderBy('id')->limit(256)->get()
            ->flatMap(fn (EdgePoolEndpoint $endpoint): array => collect([$endpoint->ipv4, $endpoint->ipv6])->filter()
                ->map(fn (string $address): array => ['edge_id' => $endpoint->edge_id, 'address' => $address])->all())
            ->unique(fn (array $target): string => $target['edge_id'].'|'.$target['address'])->take(128)->values();

        return response()->json(['data' => ['targets' => $targets, 'ports' => ['http' => 80, 'tls' => 443]]]);
    }

    /** An unchanged probe result is rewritten at most this often, so its age stays honest without a write every round. */
    private const PROBE_REFRESH_SECONDS = 60;

    public function probeResults(Request $request): JsonResponse
    {
        /** @var Edge $edge */
        $edge = $request->attributes->get('edge');
        $data = $request->validate([
            'results' => ['required', 'array', 'max:128'],
            'results.*.edge_id' => ['required', 'uuid'],
            'results.*.address' => ['required', 'ip'],
            'results.*.ok' => ['required', 'boolean'],
            'results.*.detail' => ['nullable', 'string', 'max:120'],
        ]);
        $known = EdgePoolEndpoint::query()->where('edge_id', '!=', $edge->id)->get(['edge_id', 'ipv4', 'ipv6'])
            ->flatMap(fn (EdgePoolEndpoint $endpoint): array => collect([$endpoint->ipv4, $endpoint->ipv6])->filter()->map(fn (string $address): string => $endpoint->edge_id.'|'.$address)->all())
            ->flip();
        // One read of what this observer already reported, one batched write of what changed or went stale, and a publication
        // evaluation only when a result flipped: a round in which nothing changed costs the same number of queries at any fleet size.
        $existing = EdgeProbeResult::query()->where('observer_edge_id', $edge->id)->get(['target_edge_id', 'address', 'ok', 'checked_at'])
            ->keyBy(fn (EdgeProbeResult $row): string => $row->target_edge_id.'|'.$row->address);
        $accepted = 0;
        $rows = [];
        $flipped = false;
        foreach ($data['results'] as $result) {
            $key = $result['edge_id'].'|'.$result['address'];
            if (! $known->has($key)) {
                continue;
            }
            $accepted++;
            $current = $existing->get($key);
            $changed = $current === null || $current->ok !== (bool) $result['ok'];
            if ($changed || $current->checked_at->lt(now()->subSeconds(self::PROBE_REFRESH_SECONDS))) {
                $rows[$key] = ['observer_edge_id' => $edge->id, 'target_edge_id' => $result['edge_id'], 'address' => $result['address'],
                    'ok' => (bool) $result['ok'], 'detail' => $result['detail'] ?? null, 'checked_at' => now()];
            }
            $flipped = $flipped || $changed;
        }
        if ($rows !== []) {
            EdgeProbeResult::query()->upsert(array_values($rows), ['observer_edge_id', 'target_edge_id', 'address'], ['ok', 'detail', 'checked_at']);
        }
        if ($flipped) {
            ReconcilePlatformDnsIdentity::dispatchForProbeChange();
        }

        return response()->json(['data' => ['accepted' => $accepted]]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'edge_id' => ['required', 'uuid'], 'bootstrap_token' => ['required', 'string', 'size:64'],
            'agent_version' => ['required', 'string', 'max:40'], 'certificate_request' => ['required', 'string', 'max:8192'],
        ]);
        $newlyRegistered = false;
        $identity = DB::transaction(function () use ($data, &$newlyRegistered): array {
            $edge = Edge::query()->lockForUpdate()->findOrFail($data['edge_id']);
            $tokenMatches = $edge->bootstrap_token_hash !== null
                && hash_equals($edge->bootstrap_token_hash, hash('sha256', $data['bootstrap_token']));
            abort_unless($tokenMatches, 401, 'The bootstrap token is invalid or already used.');
            // A used token may still be replayed for ten minutes (below); only an unused one expires.
            abort_if($edge->bootstrap_consumed_at === null && $edge->bootstrap_expires_at?->isPast(), 401, 'The bootstrap token has expired. Rotate the identity to get a new one.');
            $csrHash = hash('sha256', $data['certificate_request']);
            if ($edge->bootstrap_consumed_at !== null) {
                $replayable = $edge->bootstrap_consumed_at->gte(now()->subMinutes(10))
                    && hash_equals((string) $edge->identity_csr_hash, $csrHash)
                    && filled($edge->identity_certificate)
                    && filled($edge->identity_certificate_serial)
                    && $edge->identity_certificate_expires_at?->isFuture();
                abort_unless($replayable, 401, 'The bootstrap token is invalid or already used.');

                return [
                    'edge_id' => $edge->id, 'identity_certificate' => $edge->identity_certificate,
                    'identity_certificate_serial' => $edge->identity_certificate_serial,
                    'identity_certificate_expires_at' => $edge->identity_certificate_expires_at->toIso8601String(),
                    'signing_public_key' => ArtifactSigner::publicKey(),
                ];
            }
            try {
                $signed = EdgeCertificateAuthority::sign($data['certificate_request'], $edge->id);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['certificate_request' => $exception->getMessage()]);
            }
            $edge->update([
                'identity_hash' => null, 'identity_csr_hash' => $csrHash,
                'identity_certificate' => $signed['certificate'], 'bootstrap_consumed_at' => now(),
                'identity_certificate_serial' => $signed['serial'],
                'identity_certificate_expires_at' => CarbonImmutable::parse($signed['expires_at']),
                'identity_revoked_at' => null, 'registered_at' => now(), 'agent_version' => $data['agent_version'],
            ]);
            $newlyRegistered = true;

            return [
                'edge_id' => $edge->id, 'identity_certificate' => $signed['certificate'],
                'identity_certificate_serial' => $signed['serial'], 'identity_certificate_expires_at' => $signed['expires_at'],
                'signing_public_key' => ArtifactSigner::publicKey(),
            ];
        });

        if ($newlyRegistered) {
            $operation = Operation::query()->where('type', 'edge.global_reconcile')->whereIn('status', ['pending', 'running'])->first()
                ?? Operation::query()->create(['actor_id' => null, 'type' => 'edge.global_reconcile', 'status' => 'pending', 'input' => ['reason' => 'edge_registered']]);
            ReconcileAllEdgeDomains::dispatch($operation->id)->afterCommit();
        }

        return response()->json(['data' => $identity], 201);
    }

    /**
     * Sign a new identity certificate for an authenticated edge. The current
     * certificate stays valid; the new one becomes current the first time the
     * edge authenticates with it.
     */
    public function renewIdentity(Request $request): JsonResponse
    {
        /** @var Edge $edge */
        $edge = $request->attributes->get('edge');
        $data = $request->validate(['certificate_request' => ['required', 'string', 'max:8192']]);
        $identity = DB::transaction(function () use ($edge, $data): array {
            $locked = Edge::query()->lockForUpdate()->findOrFail($edge->id);
            $csrHash = hash('sha256', $data['certificate_request']);
            if ($locked->pending_identity_certificate !== null && hash_equals((string) $locked->pending_identity_csr_hash, $csrHash)
                && $locked->pending_identity_certificate_expires_at?->isFuture()) {
                return ['identity_certificate' => $locked->pending_identity_certificate, 'identity_certificate_serial' => $locked->pending_identity_certificate_serial,
                    'identity_certificate_expires_at' => $locked->pending_identity_certificate_expires_at->toIso8601String()];
            }
            try {
                $signed = EdgeCertificateAuthority::sign($data['certificate_request'], $locked->id);
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages(['certificate_request' => $exception->getMessage()]);
            }
            $locked->update([
                'pending_identity_certificate' => $signed['certificate'], 'pending_identity_certificate_serial' => $signed['serial'],
                'pending_identity_certificate_expires_at' => CarbonImmutable::parse($signed['expires_at']), 'pending_identity_csr_hash' => $csrHash,
            ]);

            return ['identity_certificate' => $signed['certificate'], 'identity_certificate_serial' => $signed['serial'], 'identity_certificate_expires_at' => $signed['expires_at']];
        });

        return response()->json(['data' => $identity], 201);
    }

    /**
     * @param  array<string, array<int, mixed>>  $rules
     * @return array<int, array<string, mixed>>
     */
    public const MAXIMUM_SECURITY_ENTRIES = 200;

    private function advisoryEntries(mixed $entries, array $rules, int &$dropped): array
    {
        $valid = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_array($entry) && ! Validator::make($entry, $rules)->fails()) {
                $valid[] = Arr::only($entry, array_keys($rules));
            } else {
                $dropped++;
            }
        }

        return $valid;
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $edge = $request->attributes->get('edge');
        $data = $request->validate([
            'agent_version' => ['required', 'string', 'max:40'], 'listener_ready' => ['required', 'boolean'],
            'origin_probe_worker' => ['sometimes', 'required', 'array:ready,ipv4,ipv6'],
            'origin_probe_worker.ready' => ['required_with:origin_probe_worker', 'boolean'],
            'origin_probe_worker.ipv4' => ['required_with:origin_probe_worker', 'boolean'],
            'origin_probe_worker.ipv6' => ['required_with:origin_probe_worker', 'boolean'],
            'runtime_versions' => ['sometimes', 'required', 'array', 'size:4'],
            'runtime_versions.gateway' => ['required_with:runtime_versions', 'string', 'max:255'],
            'runtime_versions.agent' => ['required_with:runtime_versions', 'string', 'max:255'],
            'runtime_versions.normal_cell' => ['required_with:runtime_versions', 'string', 'max:255'],
            'runtime_versions.waf_cell' => ['required_with:runtime_versions', 'string', 'max:255'],
            'active_sequence' => ['required', 'integer', 'min:0'], 'cells' => ['required', 'array', 'max:32'],
            'identity_expires_at' => ['sometimes', 'integer', 'min:0'],
            'control_addresses_checksum' => ['sometimes', 'string', 'size:64'],
            'dns' => ['sometimes', 'array', 'max:8'],
            'dns.cursor' => ['required_with:dns', 'integer', 'min:0'],
            'dns.catalog_serial' => ['sometimes', 'integer', 'min:0'],
            'dns.latest' => ['sometimes', 'integer', 'min:0'],
            'dns.zones' => ['sometimes', 'integer', 'min:0'],
            'dns.pending' => ['sometimes', 'integer', 'min:0'],
            'dns.error' => ['sometimes', 'nullable', 'string', 'max:500'],
            'gateway' => ['sometimes', 'array', 'max:12'],
            'gateway.ready' => ['required_with:gateway', 'boolean'],
            'gateway.active_revision' => ['sometimes', 'integer', 'min:0'],
            'gateway.routes' => ['sometimes', 'integer', 'between:0,200000'],
            'gateway.listeners' => ['sometimes', 'integer', 'between:0,128'],
            'gateway.connections_active' => ['sometimes', 'integer', 'min:0'],
            'gateway.connections_accepted' => ['sometimes', 'integer', 'min:0'],
            'gateway.connections_rejected' => ['sometimes', 'integer', 'min:0'],
            'gateway.errors' => ['sometimes', 'integer', 'min:0'],
            'gateway.candidate_rejections' => ['sometimes', 'integer', 'min:0'],
            'cells.*.name' => ['required', 'regex:/^cell-(0[1-9]|[12][0-9]|3[0-2])$/', 'distinct'], 'cells.*.status' => ['required', 'in:ready,degraded,drained,stopped'],
            'cells.*.capacity' => ['required', 'array', 'max:24'],
            'noisy_domains' => ['sometimes', 'array'], 'passive_origins' => ['sometimes', 'array', 'max:100'],
        ]);
        // Liveness comes from the authenticated request alone. The two event lists are advisory:
        // an entry that fails validation is dropped and counted, never allowed to fail the heartbeat.
        $advisoryDropped = 0;
        // Security entries are bounded, never refused: the agent sends at most 100 of the domains that changed, so the limit is
        // generous headroom. Entries beyond it are counted as dropped, and a heartbeat is never failed for carrying too many.
        $noisy = is_array($request->input('noisy_domains')) ? array_values($request->input('noisy_domains')) : [];
        if (count($noisy) > self::MAXIMUM_SECURITY_ENTRIES) {
            $advisoryDropped += count($noisy) - self::MAXIMUM_SECURITY_ENTRIES;
            $noisy = array_slice($noisy, 0, self::MAXIMUM_SECURITY_ENTRIES);
        }
        $data['noisy_domains'] = $this->advisoryEntries($noisy, [
            'domain_id' => ['required', 'integer'],
            'hostname' => ['nullable', 'string', 'max:253'],
            'reason_code' => ['required', 'string', Rule::in(SecurityConfig::reasonCodes())],
            'count' => ['required', 'integer', 'between:1,2147483647'],
            'occurred_at' => ['required', 'integer', 'min:0'],
            'clients' => ['sometimes', 'integer', 'between:0,1000'],
        ], $advisoryDropped);
        $data['passive_origins'] = $this->advisoryEntries($request->input('passive_origins', []), [
            'domain' => ['required', 'string', 'max:253'],
            'hostname' => ['required', 'string', 'max:253'],
            'failure_count' => ['required', 'integer', 'between:1,2147483647'],
            'last_status' => ['required', 'integer', 'between:0,599'],
            'last_failed_at' => ['required', 'integer', 'min:0'],
        ], $advisoryDropped);
        // Advisory too: a malformed scanner report counts as no report, which the scanner alert then shows.
        $scanner = $this->advisoryEntries(is_array($request->input('upload_scanner')) ? [$request->input('upload_scanner')] : [], [
            'ready' => ['required', 'boolean'],
            'engine' => ['sometimes', 'string', 'max:20'],
            'signatures' => ['sometimes', 'integer', 'min:0'],
            'signatures_at' => ['sometimes', 'integer', 'between:0,4102444800'],
        ], $advisoryDropped)[0] ?? null;
        // Heavy keys of long-window shared rules, by cell. Advisory like the lists above: a malformed entry is skipped.
        $longRate = is_array($request->input('long_rate')) ? array_slice(array_values($request->input('long_rate')), 0, 32 * LongWindowRateLimits::MAXIMUM_REPORTED_KEYS) : [];
        // Clients with the most escalating events, by cell, for domains that opted in. Advisory too; the control plane drops the rest.
        $offenders = is_array($request->input('client_offenders')) ? array_slice(array_values($request->input('client_offenders')), 0, 32 * ClientReputation::MAXIMUM_REPORTED_CLIENTS) : [];
        if ($advisoryDropped > 0) {
            Log::warning('edge heartbeat dropped invalid advisory entries', ['edge_id' => $edge->id, 'dropped' => $advisoryDropped]);
        }
        // The commit report is checked on its own: nested rules would make validation drop every other capacity field.
        $request->validate([
            'cells.*.capacity.ruleset_versions' => ['sometimes', 'array', 'max:4'],
            'cells.*.capacity.ruleset_versions.crs' => ['nullable', 'string', 'regex:/^[a-f0-9]{40}$/'],
            'cells.*.capacity.ruleset_versions.modsecurity' => ['nullable', 'string', 'regex:/^[a-f0-9]{40}$/'],
            'cells.*.capacity.dataset_versions' => ['sometimes', 'array:ip_lists', 'required_array_keys:ip_lists', 'max:1'],
            'cells.*.capacity.dataset_versions.ip_lists' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $knownCells = $edge->cells()->pluck('id', 'name');
        if (isset($data['runtime_versions'])) {
            RuntimeVersions::validate($data['runtime_versions']);
        }
        foreach ($data['cells'] as $index => $cell) {
            if (! $knownCells->has($cell['name'])) {
                throw ValidationException::withMessages(["cells.$index.name" => 'The cell is not assigned to this edge.']);
            }
        }
        // Artifact retention may remove an already acknowledged row. The edge's
        // durable active sequence remains valid evidence, while values beyond
        // both durable acknowledgement and retained issued artifacts are not.
        $latestIssuedSequence = max((int) $edge->active_sequence, (int) $edge->artifacts()->max('sequence'));
        if ($data['active_sequence'] > $latestIssuedSequence) {
            throw ValidationException::withMessages(['active_sequence' => 'The active sequence was not issued to this edge.']);
        }
        $oldCellRouting = $edge->cells()->orderBy('id')->get(['id', 'status', 'drained'])->toJson();
        $wasRoutable = $edge->enabled && ! $edge->drained && $edge->last_heartbeat_at?->gte(now()->subSeconds(app(PlatformSettings::class)->integer('edge_runtime', 'heartbeat_fresh_seconds')))
            && ($edge->capacity['listener_ready'] ?? false);
        foreach ($data['cells'] as $cell) {
            $edge->cells()->where('name', $cell['name'])->limit(1)->update(['status' => $cell['status'], 'capacity' => $cell['capacity']]);
        }
        $reportedNames = collect($data['cells'])->pluck('name');
        $edge->cells()->whereNotIn('name', $reportedNames)->whereNotNull('edge_pool_id')->update(['status' => 'degraded', 'capacity' => null]);
        $edge->cells()->whereNotIn('name', $reportedNames)->whereNull('edge_pool_id')->update(['status' => 'stopped', 'capacity' => null]);
        foreach (collect($longRate)->filter(fn ($entry): bool => is_array($entry) && is_string($entry['cell'] ?? null) && $knownCells->has($entry['cell']))->groupBy('cell') as $cellName => $entries) {
            LongWindowRateLimits::record($edge->id, (string) $cellName, $entries->all());
        }
        foreach (collect($offenders)->filter(fn ($entry): bool => is_array($entry) && is_string($entry['cell'] ?? null) && $knownCells->has($entry['cell']))->groupBy('cell') as $cellName => $entries) {
            ClientReputation::record($edge->id, (string) $cellName, $entries->all());
        }
        $computedReady = $edge->cells()->whereNotNull('edge_pool_id')->where('drained', false)->where('status', 'ready')->exists();
        $listenerReady = $data['listener_ready'] && $computedReady;
        $worker = $data['origin_probe_worker'] ?? null;
        $edge->update([
            'last_heartbeat_at' => now(), 'agent_version' => $data['agent_version'],
            ...(is_array($worker) ? [
                'origin_probe_worker_ready' => (bool) $worker['ready'],
                'origin_probe_ipv4' => (bool) $worker['ready'] && (bool) $worker['ipv4'],
                'origin_probe_ipv6' => (bool) $worker['ready'] && (bool) $worker['ipv6'],
                'origin_probe_reported_at' => now(),
            ] : []),
            ...(isset($data['identity_expires_at']) ? ['reported_identity_expires_at' => CarbonImmutable::createFromTimestamp($data['identity_expires_at'])] : []),
            // Evaluate against the durable row, not the middleware's stale model.
            'active_sequence' => DB::raw('CASE WHEN active_sequence < '.(int) $data['active_sequence'].' THEN '.(int) $data['active_sequence'].' ELSE active_sequence END'),
            'bootstrap_token_hash' => null, 'bootstrap_consumed_at' => null,
            'capacity' => array_merge($edge->capacity ?? [], [
                'listener_ready' => $listenerReady, 'gateway' => $data['gateway'] ?? null,
                // Zone-transfer progress of this node's DNS service: the last change it has pulled.
                ...(isset($data['dns']) ? ['dns' => [...$data['dns'], 'reported_at' => now()->toIso8601String()]] : []),
                'cells' => $data['cells'], 'noisy_domains' => $data['noisy_domains'],
                'advisory_entries_dropped' => $advisoryDropped,
                'control_addresses_checksum' => $data['control_addresses_checksum'] ?? null,
                'upload_scanner' => $scanner,
            ]),
            ...(isset($data['runtime_versions']) ? ['runtime_versions' => $data['runtime_versions'], 'runtime_versions_reported_at' => now()] : []),
        ]);
        $this->clearResolvedRejection($edge, (int) $edge->refresh()->active_sequence);
        $edge->refresh();
        $endpointRoutingChanged = false;
        if (isset($data['gateway'])) {
            $gatewayReady = (bool) ($data['gateway']['ready'] ?? false);
            $gatewayRevision = (int) ($data['gateway']['active_revision'] ?? 0);
            $edge->poolEndpoints()->each(function (EdgePoolEndpoint $endpoint) use (&$endpointRoutingChanged, $gatewayReady, $gatewayRevision): void {
                $previousState = $endpoint->gateway_state;
                $previousRevision = $endpoint->gateway_revision;
                $endpoint->update([
                    'gateway_state' => $gatewayReady && $gatewayRevision >= $endpoint->revision ? 'ready' : 'degraded',
                    'gateway_revision' => max($endpoint->gateway_revision, $gatewayRevision),
                    'gateway_acknowledged_at' => $gatewayReady ? now() : $endpoint->gateway_acknowledged_at,
                    'readiness_reason' => $gatewayReady && $gatewayRevision >= $endpoint->revision ? 'ready' : 'gateway_not_acknowledged',
                ]);
                $endpointRoutingChanged = $endpointRoutingChanged
                    || $previousState !== $endpoint->gateway_state
                    || $previousRevision !== $endpoint->gateway_revision;
            });
        }
        $isRoutable = $edge->enabled && ! $edge->drained && $listenerReady;
        $newCellRouting = $edge->cells()->orderBy('id')->get(['id', 'status', 'drained'])->toJson();
        if ($oldCellRouting !== $newCellRouting) {
            $edge->poolEndpoints()->update([
                'revision' => DB::raw('revision + 1'),
                'gateway_state' => 'pending',
                'readiness_reason' => 'gateway_not_acknowledged',
            ]);
            ReconcilePlatformDnsIdentity::dispatchForRoutingChange();
        } elseif ($wasRoutable !== $isRoutable || $endpointRoutingChanged) {
            // Acknowledging a revision or a brief readiness change only re-renders the zone when the published set changes.
            ReconcilePlatformDnsIdentity::dispatchForProbeChange();
        }
        foreach ($data['passive_origins'] as $failure) {
            DB::transaction(function () use ($failure, $edge): void {
                $record = DnsRecord::query()->where('name', $failure['hostname'])->whereHas('domain', fn ($query) => $query->where('name', $failure['domain'])->where('lifecycle_state', 'active')
                    ->whereHas('edgeCells', fn ($cells) => $cells->where('edge_id', $edge->id)
                        ->where(fn ($assigned) => $assigned->whereNotNull('active_cell_id')->orWhereNotNull('target_cell_id'))))
                    ->where('mode', 'proxied')->lockForUpdate()->first();
                // A failure from before the last origin edit describes the old configuration.
                if ($record === null || $failure['last_failed_at'] < $record->updated_at->getTimestamp()) {
                    return;
                }
                OriginHealth::record($record, 'primary', 'passive', [
                    'status' => 'unhealthy', 'observer' => $edge->id, 'failure_count' => $failure['failure_count'],
                    'http_status' => $failure['last_status'] ?: null, 'at' => now()->toIso8601String(),
                ]);
            });
        }
        foreach ($data['noisy_domains'] as $event) {
            RecordSecurityReport::execute($edge, $event);
        }
        PromoteReadyEdgePlacements::execute();
        $this->completeAcknowledgedTombstones();

        return response()->json(['data' => ['accepted' => true, 'server_time' => now()->toIso8601String()]]);
    }

    /**
     * The platform origin destination policy, one signed document per PoP. The agent sends the
     * checksum it already holds and receives nothing but `unchanged` while the policy is the same.
     */
    public function originPolicy(Request $request): JsonResponse
    {
        $encoded = ArtifactSigner::encode(OriginPolicy::compile());
        $checksum = hash('sha256', $encoded);
        if (hash_equals($checksum, (string) $request->query('checksum', ''))) {
            return response()->json(['unchanged' => true, 'checksum' => $checksum]);
        }
        $expiresAt = now()->addMinutes(5)->timestamp;

        return response()->json([
            'encoded_payload' => base64_encode($encoded), 'checksum' => $checksum, 'signature' => ArtifactSigner::sign($checksum),
            'expires_at' => $expiresAt,
            'delivery_signature' => ArtifactSigner::signDelivery(ArtifactSigner::ORIGIN_POLICY_SCOPE, $checksum, 0, $expiresAt),
        ]);
    }

    /**
     * The ordered control addresses, signed like the origin policy. Adding or removing a standby
     * reaches every PoP through this document, with no change on the PoP.
     */
    public function controlAddresses(Request $request): JsonResponse
    {
        $encoded = ArtifactSigner::encode(ControlPlane::addressDocument());
        $checksum = hash('sha256', $encoded);
        if (hash_equals($checksum, (string) $request->query('checksum', ''))) {
            return response()->json(['unchanged' => true, 'checksum' => $checksum]);
        }
        $expiresAt = now()->addMinutes(5)->timestamp;

        return response()->json([
            'encoded_payload' => base64_encode($encoded), 'checksum' => $checksum, 'signature' => ArtifactSigner::sign($checksum),
            'expires_at' => $expiresAt,
            'delivery_signature' => ArtifactSigner::signDelivery(ArtifactSigner::CONTROL_ADDRESSES_SCOPE, $checksum, 0, $expiresAt),
        ]);
    }

    /**
     * How a DNS node pulls zones: where the primary listens, the catalog to follow, and the transfer
     * key, sealed to this edge's identity key so it is protected beyond the mTLS channel.
     */
    public function dnsTransfer(Request $request): JsonResponse
    {
        /** @var Edge $edge */
        $edge = $request->attributes->get('edge');
        $primary = DnsCluster::query()->where('enabled', true)->whereNotNull('transfer_endpoint')->orderBy('id')->first();
        abort_unless($primary !== null && filled($edge->identity_certificate), 404, 'No DNS primary accepts transfers.');

        return response()->json(['data' => [
            'primary' => $primary->transfer_endpoint, 'primaries' => $this->transferPrimaries($primary->transfer_endpoint),
            'catalog' => PowerDnsClient::CATALOG_ZONE,
            'key_name' => PowerDnsClient::TRANSFER_KEY, 'algorithm' => 'hmac-sha256',
            'secret' => EdgeKeyEnvelope::seal($primary->transferSecret(), $edge->identity_certificate, $edge->id, 'dns-transfer-key'),
        ]]);
    }

    /**
     * Every address a node may pull zones from. With a standby, both control nodes run the same
     * hidden primary data under the same TSIG key, so a node follows whichever one is active.
     *
     * @return list<string>
     */
    private function transferPrimaries(string $endpoint): array
    {
        $port = substr($endpoint, (int) strrpos($endpoint, ':') + 1);
        $nodes = collect(ControlPlane::addresses())->map(fn (string $address): string => str_contains($address, ':') ? "[{$address}]:{$port}" : "{$address}:{$port}");
        $listed = $nodes->contains($endpoint) ? $nodes : $nodes->prepend($endpoint);

        return $listed->unique()->values()->all();
    }

    /** The zones that changed on the primary after the node's cursor, oldest first. */
    public function dnsChanges(Request $request): JsonResponse
    {
        $cursor = max(0, (int) $request->query('cursor', 0));
        $rows = DnsZoneChange::query()->where('id', '>', $cursor)->orderBy('id')->limit(200)->get(['id', 'zone', 'serial', 'deleted']);

        return response()->json([
            'data' => $rows->map(fn (DnsZoneChange $row): array => ['sequence' => $row->id, 'zone' => $row->zone, 'serial' => $row->serial, 'deleted' => $row->deleted]),
            'cursor' => $rows->last()?->id ?? $cursor, 'has_more' => $rows->count() === 200,
            'latest' => (int) DnsZoneChange::query()->max('id'),
        ]);
    }

    public function manifest(Request $request): JsonResponse
    {
        $edge = $request->attributes->get('edge');
        $cursor = max(0, (int) $request->query('cursor', 0));
        $rows = $edge->artifacts()->where('sequence', '>', $cursor)->orderBy('sequence')->limit(500)->get(['sequence', 'kind', 'domain_id', 'revision', 'checksum', 'signature', 'schema_version', 'minimum_agent_version', 'maximum_agent_version']);

        return response()->json(['data' => $rows, 'cursor' => $rows->last()?->sequence ?? $cursor, 'has_more' => $rows->count() === 500, 'key_rotation' => ArtifactSigner::rotation()]);
    }

    public function artifact(Request $request, string $checksum): JsonResponse
    {
        $edge = $request->attributes->get('edge');
        $artifact = $edge->artifacts()->where('checksum', $checksum)->firstOrFail();
        $expiresAt = now()->addMinutes(5)->timestamp;

        return response()->json([
            'data' => ['sequence' => $artifact->sequence, 'kind' => $artifact->kind, 'domain_id' => $artifact->domain_id, 'revision' => $artifact->revision],
            'encoded_payload' => base64_encode(ArtifactSigner::encode($artifact->payload)),
            'expires_at' => $expiresAt,
            'delivery_signature' => ArtifactSigner::signDelivery(ArtifactSigner::artifactScope($artifact->kind, (int) $artifact->domain_id, (int) $artifact->revision), $artifact->checksum, $artifact->sequence, $expiresAt),
        ]);
    }

    public function certificateKey(Request $request, string $certificate): JsonResponse
    {
        /** @var Edge $edge */
        $edge = $request->attributes->get('edge');
        $record = TlsCertificate::query()->whereKey($certificate)->first();
        $assigned = $record !== null && DomainEdgeCell::query()->where('domain_id', $record->domain_id)->where('edge_id', $edge->id)
            ->where(fn ($query) => $query->whereNotNull('active_cell_id')->orWhereNotNull('target_cell_id'))->exists();
        abort_unless($assigned && filled($edge->identity_certificate), 404, 'The certificate key is not available to this edge.');

        return response()->json(['data' => EdgeKeyEnvelope::seal($record->private_key_ciphertext, $edge->identity_certificate, $edge->id, $record->id)]);
    }

    /**
     * The platform's challenge keys, sealed to this edge's identity key. The version lets the agent skip a fetch that changed
     * nothing; the sealed keys carry each key's secret, whether it signs, and when a verifying-only key ends.
     */
    public function challengeKeys(Request $request): JsonResponse
    {
        /** @var Edge $edge */
        $edge = $request->attributes->get('edge');
        abort_unless(filled($edge->identity_certificate), 404, 'This edge cannot receive challenge keys.');
        $delivery = ChallengeKeys::delivery();

        return response()->json(['data' => [
            'version' => $delivery['version'],
            'keys' => EdgeKeyEnvelope::seal(json_encode($delivery['keys'], JSON_THROW_ON_ERROR), $edge->identity_certificate, $edge->id, 'challenge-keys'),
        ]]);
    }

    /** The long-window rate mitigations of the domains this edge serves; the agent gives them to its cells. They name no client value, only a hash. */
    public function rateMitigations(Request $request): JsonResponse
    {
        $edge = $request->attributes->get('edge');

        return response()->json(['data' => LongWindowRateLimits::delivery($edge->id)]);
    }

    public function full(Request $request): JsonResponse
    {
        $edge = $request->attributes->get('edge');
        $latestSequences = EdgeArtifact::query()->where('edge_id', $edge->id)->whereNotNull('domain_id')
            ->selectRaw('MAX(sequence)')->groupBy('domain_id');
        $latest = EdgeArtifact::query()->where('edge_id', $edge->id)->whereIn('sequence', $latestSequences)
            ->orderBy('domain_id')->limit(100001)->get();
        abort_if($latest->count() > 100000, 409, 'The edge snapshot exceeds the configured per-edge domain bound.');
        $payload = [
            'schema_version' => 1,
            'minimum_agent_version' => '2.0.0',
            'maximum_agent_version' => '2.99.0',
            'artifacts' => $latest,
        ];
        $encoded = ArtifactSigner::encode($payload);
        abort_if(strlen($encoded) > 64 * 1024 * 1024, 409, 'The edge snapshot exceeds the 64 MiB activation bound.');
        $compressed = gzencode($encoded, 6, ZLIB_ENCODING_GZIP);
        throw_if($compressed === false, RuntimeException::class, 'Unable to compress the edge snapshot.');
        $checksum = hash('sha256', $compressed);
        $sequence = (int) $latest->max('sequence');
        $expiresAt = now()->addMinutes(5)->timestamp;

        return response()->json(['data' => ['artifact_count' => $latest->count(), 'maximum_domains' => 100000], 'encoding' => 'gzip', 'encoded_snapshot' => base64_encode($compressed), 'checksum' => $checksum, 'signature' => ArtifactSigner::sign($checksum), 'signing_public_key' => ArtifactSigner::publicKey(), 'sequence' => $sequence, 'expires_at' => $expiresAt, 'delivery_signature' => ArtifactSigner::signDelivery(ArtifactSigner::SNAPSHOT_SCOPE, $checksum, $sequence, $expiresAt)]);
    }

    public function applied(Request $request): JsonResponse
    {
        $edge = $request->attributes->get('edge');
        $data = $request->validate(['sequence' => ['required', 'integer', 'min:0']]);
        abort_if($data['sequence'] > 0 && ! $edge->artifacts()->where('sequence', $data['sequence'])->exists(), 422, 'The applied sequence was not issued to this edge.');
        $updated = Edge::query()->whereKey($edge->id)->where('active_sequence', '<=', $data['sequence'])
            ->update(['active_sequence' => $data['sequence']]);
        abort_unless($updated === 1, 409, 'An edge cannot acknowledge a sequence older than its active state.');
        $this->clearResolvedRejection($edge, $data['sequence']);
        PromoteReadyEdgePlacements::execute();
        $this->completeAcknowledgedTombstones();

        return response()->json(['data' => ['accepted' => true]]);
    }

    /** A later cursor for another domain is not proof this domain recovered. */
    private function rejectionResolution(Edge $edge, array $rejection, int $appliedSequence): ?string
    {
        if (! isset($rejection['domain_id'], $rejection['sequence'])) {
            return null;
        }
        if (! Domain::withTrashed()->whereKey($rejection['domain_id'])->exists()) {
            return 'domain_removed';
        }

        return $edge->artifacts()->where('domain_id', $rejection['domain_id'])
            ->where('sequence', '>', $rejection['sequence'])->where('sequence', '<=', $appliedSequence)->exists()
            ? 'superseded' : null;
    }

    private function clearResolvedRejection(Edge $edge, int $appliedSequence): void
    {
        DB::transaction(function () use ($edge, $appliedSequence): void {
            $fresh = Edge::query()->lockForUpdate()->findOrFail($edge->id);
            $capacity = $fresh->capacity ?? [];
            $rejection = $capacity['last_rejection'] ?? null;
            $resolution = is_array($rejection) ? $this->rejectionResolution($fresh, $rejection, $appliedSequence) : null;
            if ($resolution === null) {
                return;
            }
            $capacity['last_resolved_rejection'] = [...$rejection, 'resolution' => $resolution, 'resolved_at' => now()->toIso8601String()];
            unset($capacity['last_rejection']);
            $fresh->update(['capacity' => $capacity]);
        });
    }

    public function rejected(Request $request): JsonResponse
    {
        $edge = $request->attributes->get('edge');
        $data = $request->validate([
            'sequence' => ['required', 'integer', 'min:1'],
            // An unknown reason is stored as reported, never refused: a refusal
            // would hold back every later acknowledgement from the agent.
            'reason' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,63}$/'],
            'details' => ['nullable', 'string', 'max:4000'],
        ]);
        DB::transaction(function () use ($edge, $data): void {
            $edge = Edge::query()->lockForUpdate()->findOrFail($edge->id);
            $artifact = EdgeArtifact::query()->where('edge_id', $edge->id)->where('sequence', $data['sequence'])->firstOrFail();
            $rejection = [...$data, 'domain_id' => $artifact->domain_id,
                'known_reason' => in_array($data['reason'], EdgeRejectionReasons::all(), true),
                'reported_at' => now()->toIso8601String()];
            $resolution = $this->rejectionResolution($edge, $rejection, (int) $edge->active_sequence);
            if ($resolution !== null) {
                $edge->update(['capacity' => [...($edge->capacity ?? []), 'last_resolved_rejection' => [
                    ...$rejection, 'resolution' => $resolution, 'resolved_at' => now()->toIso8601String(),
                ]]]);

                return;
            }
            $edge->update(['capacity' => [...($edge->capacity ?? []), 'last_rejection' => $rejection]]);
            if ($artifact->domain_id !== null) {
                $message = $data['reason'].(filled($data['details'] ?? null) ? ': '.$data['details'] : '');
                DomainEdgePlacement::query()->where('domain_id', $artifact->domain_id)
                    ->where('desired_revision', $artifact->revision)->whereNotNull('target_pool_id')
                    ->update(['state' => 'failed', 'last_error' => mb_substr($message, 0, 4000)]);
                DomainEdgeCell::query()->where('domain_id', $artifact->domain_id)->where('edge_id', $edge->id)
                    ->where('desired_revision', $artifact->revision)->whereNotNull('target_cell_id')
                    ->update(['state' => 'failed', 'last_error' => mb_substr($message, 0, 4000)]);
                if (Domain::query()->whereKey($artifact->domain_id)->where('revision', $artifact->revision)->exists()) {
                    Operation::query()->where('type', 'edge.domain_reconcile')->whereIn('status', ['pending', 'running'])
                        ->where('input->domain_id', $artifact->domain_id)
                        ->update(['status' => 'failed', 'error' => mb_substr($message, 0, 4000), 'finished_at' => now()]);
                }
            }

        });

        return response()->json(['data' => ['accepted' => true]]);
    }

    public function tasks(Request $request): JsonResponse
    {
        $edge = $request->attributes->get('edge');

        $tasks = $edge->tasks()->where('status', 'pending')
            ->where(fn ($query) => $query->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('created_at')->limit(100)->get()->filter(function (EdgeTask $task) use ($edge): bool {
                if ($task->type !== 'origin_test') {
                    return true;
                }

                return DB::transaction(function () use ($task, $edge): bool {
                    Operation::query()->lockForUpdate()->find($task->payload['operation_id'] ?? null);
                    $current = $edge->tasks()->lockForUpdate()->find($task->id);
                    if ($current === null || $current->status !== 'pending' || $current->available_at?->isFuture()) {
                        return false;
                    }
                    $expiresAt = min((int) ($current->payload['probe_expires_at'] ?? 0), now()->addMinute()->timestamp);
                    if ($current->available_at === null && $expiresAt > now()->timestamp && $current->currentOriginRecord() !== null) {
                        $encoded = ArtifactSigner::encode(['id' => $current->id, 'edge_id' => $edge->id, 'type' => 'origin_test', 'payload' => $current->payload]);
                        $checksum = hash('sha256', $encoded);
                        // The same task is never issued twice. An unanswered lease expires into
                        // a worker failure; confirmation uses a fresh task on another worker.
                        $current->update(['available_at' => now()->setTimestamp($expiresAt)]);
                        $task->setAttribute('probe_lease', [
                            'encoded_payload' => base64_encode($encoded), 'checksum' => $checksum,
                            'signature' => ArtifactSigner::sign($checksum), 'expires_at' => $expiresAt,
                            'delivery_signature' => ArtifactSigner::signDelivery('origin-probe:'.$edge->id.':'.$task->id, $checksum, 0, $expiresAt),
                        ]);

                        return true;
                    }
                    $cancel = Request::create('/edge/v1/tasks/'.$task->id.'/result', 'POST', [
                        'status' => 'failed', 'result' => ['status' => 'unhealthy', 'failure_reason' => $current->available_at !== null ? 'worker_unavailable' : 'task_cancelled'],
                    ]);
                    $this->applyTaskResult($cancel, $edge, $current);

                    return false;
                }, 3);
            })->values();

        return response()->json(['data' => $tasks]);
    }

    public function taskResult(Request $request, string $task): JsonResponse
    {
        $edge = $request->attributes->get('edge');

        return DB::transaction(function () use ($request, $task, $edge): JsonResponse {
            $row = $edge->tasks()->findOrFail($task);
            // Serialize sibling receipts before taking a task lock so their
            // aggregate observes all preceding committed results.
            if (in_array($row->type, ['origin_test', 'emergency_mode'], true) && isset($row->payload['operation_id'])) {
                Operation::query()->lockForUpdate()->find($row->payload['operation_id']);
            } elseif ($row->type === 'cache_purge' && $row->cache_purge_id !== null) {
                CachePurge::query()->lockForUpdate()->find($row->cache_purge_id);
            }
            $row = $edge->tasks()->lockForUpdate()->findOrFail($task);

            return $this->applyTaskResult($request, $edge, $row);
        }, 3);
    }

    private function applyTaskResult(Request $request, Edge $edge, EdgeTask $row): JsonResponse
    {
        if (in_array($row->status, ['succeeded', 'failed'], true)
            || ($row->type === 'cache_purge' && $row->attempts > 0 && $row->available_at?->isFuture())) {
            return response()->json(['data' => ['accepted' => true, 'replayed' => true]]);
        }
        $rules = ['status' => ['required', 'in:succeeded,failed'], 'result' => ['required', 'array', 'max:30']];
        $rules += $row->type === 'origin_test' ? [
            'result.status' => ['required', 'in:healthy,unhealthy'], 'result.latency_ms' => ['nullable', 'integer', 'between:0,60000'],
            'result.resolved_address' => ['nullable', 'ip'], 'result.tls_result' => ['nullable'],
            'result.http_status' => ['nullable', 'integer', 'between:100,599'],
            'result.failure_reason' => ['nullable', 'in:dns_resolution_failed,blocked_destination,connect_timeout,connect_failed,tls_verification_failed,tls_handshake_failed,response_timeout,invalid_response,http_status_unhealthy,task_cancelled,task_expired,task_replayed,worker_unavailable,worker_busy'],
        ] : [
            'result.status' => ['required', 'in:completed,failed'],
            'result.failure_reason' => ['nullable', 'string', 'max:100'],
        ];
        $data = $request->validate($rules);
        if ($row->type === 'origin_test' && $row->available_at?->isPast()) {
            $data = ['status' => 'failed', 'result' => ['status' => 'unhealthy', 'failure_reason' => 'worker_unavailable']];
        }
        $result = array_merge($data['result'], [
            'edge_id' => $edge->id,
            ...($row->type === 'origin_test' ? ['origin_role' => $row->payload['origin_role'] ?? 'primary'] : []),
            'reported_at' => now()->toIso8601String(),
        ]);
        $attempts = $row->attempts + 1;
        $retryPurge = $row->type === 'cache_purge' && $data['status'] === 'failed' && $attempts < 5;
        $row->update([
            'status' => $retryPurge ? 'pending' : $data['status'], 'attempts' => $attempts, 'result' => $result,
            'last_error' => $data['status'] === 'failed' ? ($data['result']['failure_reason'] ?? 'edge_purge_failed') : null,
            'available_at' => $retryPurge ? now()->addSeconds(min(300, 5 * (2 ** ($attempts - 1)))) : null,
            'finished_at' => $retryPurge ? null : now(),
        ]);
        if ($row->type === 'dns_probe') {
            NameserverAddressProbe::recordResult($row->refresh());
        }
        if (str_starts_with($row->type, 'cell_') && isset($row->payload['cell_id'])) {
            $cell = $edge->cells()->whereKey($row->payload['cell_id'])->first();
            if ($cell !== null && $data['status'] === 'succeeded') {
                $action = substr($row->type, 5);
                $cell->update(match ($action) {
                    'drain' => ['status' => 'drained', 'drained' => true],
                    'undrain' => ['status' => $cell->edge_pool_id === null ? 'unassigned' : 'assigned', 'drained' => false],
                    default => [],
                });
            }
            if (isset($row->payload['operation_id'])) {
                Operation::query()->whereKey($row->payload['operation_id'])->update([
                    'status' => $data['status'], 'error' => $data['status'] === 'failed' ? ($data['result']['failure_reason'] ?? 'cell_task_failed') : null,
                    'finished_at' => now(),
                ]);
            }
        }
        if ($row->type === 'origin_test' && isset($row->payload['record_id'])) {
            CompleteOriginProbe::apply($row->refresh());
        }
        if ($row->type === 'cache_purge' && $row->cache_purge_id !== null) {
            $purge = CachePurge::query()->find($row->cache_purge_id);
            if ($purge !== null) {
                $tasks = $purge->tasks()->get();
                $terminal = $tasks->isNotEmpty() && $tasks->every(fn (EdgeTask $task): bool => in_array($task->status, ['succeeded', 'failed'], true));
                $purge->update(['status' => $terminal ? ($tasks->contains('status', 'failed') ? 'failed' : 'succeeded') : 'running']);
            }
        }
        if ($row->type === 'emergency_mode' && isset($row->payload['operation_id'])) {
            $operation = Operation::query()->find($row->payload['operation_id']);
            if ($operation !== null) {
                $tasks = EdgeTask::query()->where('type', 'emergency_mode')->where('payload->operation_id', $operation->id)->get();
                $completed = $tasks->whereIn('status', ['succeeded', 'failed']);
                $terminal = $tasks->isNotEmpty() && $completed->count() === $tasks->count();
                $operation->update([
                    'status' => $terminal ? ($tasks->contains('status', 'failed') ? 'failed' : 'succeeded') : 'running',
                    'result' => ['tasks' => $tasks->count(), 'completed' => $completed->count()],
                    'error' => $terminal && $tasks->contains('status', 'failed') ? 'One or more emergency-mode deliveries failed.' : null,
                    'finished_at' => $terminal ? now() : null,
                ]);
            }
        }
        if ($row->type === 'runtime_upgrade' && isset($row->payload['rollout_edge_id'])) {
            $rolloutEdge = FleetRolloutEdge::query()->with('rollout')->find($row->payload['rollout_edge_id']);
            if ($rolloutEdge !== null) {
                $succeeded = $data['status'] === 'succeeded'
                    && $edge->runtime_versions === ($row->payload['versions'] ?? null)
                    && ($edge->capacity['listener_ready'] ?? false);
                $rolloutEdge->update([
                    'status' => $succeeded ? 'succeeded' : 'failed',
                    'failure_reason' => $succeeded ? null : ($data['result']['failure_reason'] ?? 'runtime_version_or_readiness_mismatch'),
                    'finished_at' => now(),
                ]);
                if ($succeeded) {
                    $edge->update(['desired_runtime_versions' => null]);
                }
                AdvanceFleetRollout::dispatch($rolloutEdge->fleet_rollout_id)->afterCommit();
            }
        }

        return response()->json(['data' => ['accepted' => true]]);
    }

    private function completeAcknowledgedTombstones(): void
    {
        Operation::query()->where('type', 'edge.domain_reconcile')->where('status', 'running')
            ->where('result->awaiting_acknowledgements', true)->orderBy('created_at')->limit(100)->get()
            ->each(function (Operation $operation): void {
                $domainId = (int) ($operation->input['domain_id'] ?? 0);
                $revision = (int) ($operation->result['revision'] ?? 0);
                if ($domainId < 1 || $revision < 1 || DomainEdgePlacement::query()->where('domain_id', $domainId)->exists()) {
                    return;
                }
                $edges = Edge::query()->where('enabled', true)->whereNull('identity_revoked_at')->get();
                $acknowledged = $edges->every(function (Edge $edge) use ($domainId, $revision): bool {
                    $artifact = EdgeArtifact::query()->where('edge_id', $edge->id)->where('domain_id', $domainId)
                        ->where('revision', $revision)->where('kind', 'tombstone')->first();

                    return $artifact !== null && $edge->active_sequence >= $artifact->sequence;
                });
                if (! $acknowledged) {
                    return;
                }
                $operation->update([
                    'status' => 'succeeded',
                    'result' => [...$operation->result, 'awaiting_acknowledgements' => false],
                    'error' => null, 'finished_at' => now(),
                ]);
                Domain::query()->whereKey($domainId)->update(['active_edge_revision' => $revision]);
            });
    }
}
