<?php

namespace App\Support;

use App\Models\Backup;
use App\Models\CachePurge;
use App\Models\DnsCluster;
use App\Models\DnsDeployment;
use App\Models\Domain;
use App\Models\DomainEdgePlacement;
use App\Models\Edge;
use App\Models\EdgeCell;
use App\Models\EdgePool;
use App\Models\EdgeTask;
use App\Models\EmergencyMode;
use App\Models\FleetRollout;
use App\Models\Operation;
use App\Models\TlsCertificate;
use App\Models\TlsOrder;
use App\Models\UsageRollup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

final class SystemHealth
{
    public const QUEUES = ['interactive', 'dns', 'edge', 'verification', 'tls', 'purge', 'bulk_maintenance', 'log_exports', 'assistant', 'notifications', 'log-push'];

    public const PUBLIC_CACHE_KEY = 'service_health:public_snapshot';

    public const ASSISTANT_CACHE_KEY = 'service_health:assistant_snapshot';

    public const PUBLIC_FRESH_SECONDS = 150;

    private const PUBLIC_GROUPS = [
        'dns' => ['label' => 'DNS', 'description' => 'Authoritative service and zone delivery', 'checks' => ['authoritative_dns' => 'Nameservers', 'dns_deployments' => 'Zone changes']],
        'edge' => ['label' => 'Edge delivery', 'description' => 'Serving capacity and configuration', 'checks' => ['edges' => 'Edge nodes', 'edge_control' => 'Control link', 'edge_listeners' => 'Listeners', 'edge_cells' => 'Serving cells', 'service_pools' => 'Service pools', 'edge_configuration' => 'Configuration', 'edge_placements' => 'Placement', 'edge_capacity' => 'Capacity']],
        'tls' => ['label' => 'TLS', 'description' => 'Certificate issuance and renewal', 'checks' => ['tls' => 'Certificates']],
        'cache' => ['label' => 'Cache and origin', 'description' => 'Purge and runtime task delivery', 'checks' => ['purges' => 'Cache purges', 'runtime_tasks' => 'Runtime tasks']],
        'security' => ['label' => 'Security', 'description' => 'Emergency controls and IP intelligence', 'checks' => ['emergency_modes' => 'Emergency modes', 'mmdb' => 'GeoIP data']],
        'telemetry' => ['label' => 'Telemetry', 'description' => 'Collection and usage processing', 'checks' => ['vector' => 'Event collection', 'clickhouse' => 'Analytics storage', 'usage' => 'Usage rollups', 'prometheus' => 'Metrics and alert rules', 'alert_receiver' => 'Alert delivery', 'loki' => 'Operational logs']],
        'control' => ['label' => 'Control plane', 'description' => 'Database, jobs, scheduling, and recovery', 'checks' => ['control_database' => 'Database', 'control_ha' => 'Standby node', 'queue_backend' => 'Queue backend', 'queue_workers' => 'Workers', 'scheduler' => 'Scheduler', 'host_clock' => 'Clock', 'operations' => 'Operations', 'fleet_rollouts' => 'Fleet rollouts', 'backups' => 'Backups']],
    ];

    public function publicSnapshot(array $components, array $queues): array
    {
        $groups = [];
        foreach (self::PUBLIC_GROUPS as $key => $group) {
            $checks = [];
            foreach ($group['checks'] as $component => $label) {
                $checks[] = ['name' => $label, 'status' => $this->publicState($components[$component]['status'] ?? null)];
            }
            if ($key === 'control') {
                foreach (self::QUEUES as $queue) {
                    $checks[] = ['name' => str($queue)->replace('_', ' ')->headline().' queue', 'status' => $this->publicState($queues[$queue]['status'] ?? null)];
                }
            }
            $groups[] = [
                'key' => $key,
                'label' => $group['label'],
                'description' => $group['description'],
                'status' => $this->aggregatePublicState(array_column($checks, 'status')),
                'checks' => $checks,
            ];
        }

        return [
            'status' => $this->aggregatePublicState(array_column($groups, 'status')),
            'checked_at' => now()->toIso8601String(),
            'groups' => $groups,
        ];
    }

    /**
     * The administrator assistant can use operational totals without importing diagnostic strings,
     * queue payloads, or resource identifiers from the ordinary health responses.
     */
    public function assistantSnapshot(array $components, string $observedAt): array
    {
        $fields = [
            'edges' => ['enabled', 'stale', 'stale_not_serving'],
            'edge_cells' => ['assigned', 'unhealthy'],
            'edge_capacity' => ['pressured_cells', 'scanned_cells', 'scan_truncated'],
            'service_pools' => ['enabled', 'unavailable'],
            'edge_configuration' => ['stale_edges', 'rejected_candidates'],
            'edge_placements' => ['failed', 'drifted'],
            'authoritative_dns' => ['enabled_clusters', 'unhealthy_clusters', 'drifted_deployments'],
            'tls' => ['expiring_certificates', 'failed_orders'],
            'runtime_tasks' => ['failed_purges', 'failed_edge_tasks'],
            'fleet_rollouts' => ['active', 'paused', 'failed'],
            'operations' => ['failed'],
        ];
        $details = [];
        foreach ($fields as $component => $allowed) {
            $counts = array_intersect_key($components[$component]['details'] ?? [], array_flip($allowed));
            $details[$component] = array_filter($counts, fn (mixed $value): bool => is_int($value) || is_bool($value));
        }

        $capacity = $components['edge_capacity']['details'] ?? [];
        $pressuredEdges = array_filter($capacity['pressured_edges'] ?? [],
            fn (mixed $count, string|int $edge): bool => Str::isUuid($edge) && is_int($count) && $count > 0,
            ARRAY_FILTER_USE_BOTH);

        return [
            'observed_at' => $observedAt,
            'counts' => array_filter($details),
            'pressured_edges' => array_slice($pressuredEdges, 0, 20, true),
            'pressured_edges_truncated' => ($capacity['pressured_edges_truncated'] ?? false) === true,
            'backups' => $this->publicState($components['backups']['status'] ?? null),
        ];
    }

    private function publicState(?string $status): string
    {
        return match ($status) {
            'healthy' => 'operational',
            'degraded' => 'degraded',
            'unavailable' => 'outage',
            default => 'unknown',
        };
    }

    private function aggregatePublicState(array $statuses): string
    {
        foreach (['outage', 'degraded', 'unknown'] as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }

        return 'operational';
    }

    public function components(): array
    {
        $components = [];
        $components['control_database'] = $this->probe(fn () => DB::select('select 1'));
        $components['queue_backend'] = $this->probe(fn () => Redis::connection()->command('ping'));
        $components['queue_workers'] = $this->horizon();
        $heartbeat = Cache::get('operations:scheduler_heartbeat');
        $schedulerStale = $heartbeat === null || now()->diffInSeconds($heartbeat) > app(PlatformSettings::class)->integer('operations', 'scheduler_stale_seconds');
        $components['scheduler'] = $this->state($schedulerStale ? 'degraded' : 'healthy', ['last_heartbeat_at' => $heartbeat]);
        $components['clickhouse'] = $this->probe(fn () => Http::connectTimeout(1)->timeout(2)->get(config('services.clickhouse.url').'/ping')->throw());
        $components['vector'] = $this->probe(fn () => Http::connectTimeout(1)->timeout(2)->get(config('services.vector.metrics_url'))->throw());
        // With Prometheus down no alert can fire, so it is checked here, where it does not depend on itself.
        $components['prometheus'] = $this->probe(fn () => Http::connectTimeout(1)->timeout(2)->get(config('services.prometheus.url').'/-/ready')->throw());
        $components['loki'] = $this->probe(fn () => Http::connectTimeout(1)->timeout(2)->get(config('services.loki.url').'/ready')->throw());
        $components['host_clock'] = $this->clock();
        $components['alert_receiver'] = $this->alertReceiver();
        $components['control_ha'] = $this->controlHighAvailability();
        $components['mmdb'] = $this->mmdb();

        $heartbeatSeconds = app(PlatformSettings::class)->integer('edge_runtime', 'heartbeat_fresh_seconds');
        $enabledEdges = Edge::query()->where('enabled', true)->count();
        $staleEdgeRows = Edge::query()->where('enabled', true)->where(fn ($query) => $query->whereNull('last_heartbeat_at')->orWhere('last_heartbeat_at', '<', now()->subSeconds($heartbeatSeconds)))->get();
        $staleEdges = $staleEdgeRows->count();
        // An edge the control plane has not heard from but that other PoPs still reach is serving; only the control link is down.
        $staleAndNotServing = $staleEdgeRows->filter(fn (Edge $edge): bool => $edge->servingByProbes() !== true)->count();
        $components['edges'] = $this->state($enabledEdges === 0 || $staleAndNotServing > 0 ? 'degraded' : 'healthy', ['enabled' => $enabledEdges, 'stale' => $staleEdges, 'stale_not_serving' => $staleAndNotServing]);
        $components['edge_control'] = $this->state($staleEdges > 0 ? 'degraded' : 'healthy', ['stale' => $staleEdges]);
        $listenerFailures = Edge::query()->where('enabled', true)->where('drained', false)
            ->where(fn ($query) => $query->whereNull('capacity->listener_ready')->orWhere('capacity->listener_ready', '!=', true))->count();
        $components['edge_listeners'] = $this->state($listenerFailures > 0 ? 'degraded' : 'healthy', ['not_ready' => $listenerFailures]);

        $enabledCells = EdgeCell::query()->whereHas('edge', fn ($query) => $query->where('enabled', true))->count();
        $unhealthyCells = EdgeCell::query()->whereHas('edge', fn ($query) => $query->where('enabled', true))
            ->whereNotIn('status', ['ready', 'drained'])->count();
        $components['edge_cells'] = $this->state($enabledCells === 0 || $unhealthyCells > 0 ? 'degraded' : 'healthy', ['assigned' => $enabledCells, 'unhealthy' => $unhealthyCells]);

        $enabledPools = EdgePool::query()->where('enabled', true)->where('withdrawn', false)->count();
        $unavailablePools = EdgePool::query()->where('enabled', true)->where('withdrawn', false)
            ->whereDoesntHave('cells', fn ($query) => $query->where('drained', false)->where('status', 'ready')
                ->whereHas('edge', fn ($edge) => $edge->readyForTraffic()))->count();
        $components['service_pools'] = $this->state($enabledPools === 0 || $unavailablePools > 0 ? 'degraded' : 'healthy', ['enabled' => $enabledPools, 'unavailable' => $unavailablePools]);

        $latestArtifacts = DB::table('edge_artifacts')->selectRaw('edge_id, max(sequence) as latest_sequence')->groupBy('edge_id');
        $configurationDrift = Edge::query()->where('edges.enabled', true)->joinSub($latestArtifacts, 'latest_edge_artifacts', fn ($join) => $join->on('edges.id', '=', 'latest_edge_artifacts.edge_id'))
            ->whereColumn('edges.active_sequence', '<', 'latest_edge_artifacts.latest_sequence')->count();
        $deploymentRejections = Edge::query()->where('enabled', true)->whereNotNull('capacity->last_rejection')->count();
        $components['edge_configuration'] = $this->state(($configurationDrift + $deploymentRejections) > 0 ? 'degraded' : 'healthy', ['stale_edges' => $configurationDrift, 'rejected_candidates' => $deploymentRejections]);

        $failedPlacements = DomainEdgePlacement::query()->where('state', 'failed')->count();
        $placementDrift = DomainEdgePlacement::query()->where('state', 'active')->join('domains', 'domains.id', '=', 'domain_edge_placements.domain_id')
            ->where(fn ($query) => $query->whereNull('domains.active_edge_revision')->orWhereColumn('domains.active_edge_revision', '<', 'domain_edge_placements.desired_revision'))->count();
        $components['edge_placements'] = $this->state(($failedPlacements + $placementDrift) > 0 ? 'degraded' : 'healthy', ['failed' => $failedPlacements, 'drifted' => $placementDrift]);
        $components['edge_capacity'] = $this->edgeCapacity();
        $pausedRollouts = FleetRollout::query()->where('status', 'paused')->count();
        $failedRollouts = FleetRollout::query()->where('status', 'failed')->count();
        $activeRollouts = FleetRollout::query()->whereIn('status', ['pending', 'running', 'rolling_back'])->count();
        $components['fleet_rollouts'] = $this->state(
            ($pausedRollouts + $failedRollouts) > 0 ? 'degraded' : 'healthy',
            ['active' => $activeRollouts, 'paused' => $pausedRollouts, 'failed' => $failedRollouts],
        );

        $activeEmergencyModes = EmergencyMode::query()->where('active', true)->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();
        $withdrawnPools = EdgePool::query()->where('enabled', true)->where('withdrawn', true)->count();
        $components['emergency_modes'] = $this->state(($activeEmergencyModes + $withdrawnPools) > 0 ? 'degraded' : 'healthy', ['active' => $activeEmergencyModes, 'withdrawn_pools' => $withdrawnPools]);

        $enabledClusters = DnsCluster::query()->where('enabled', true)->count();
        $badClusters = DnsCluster::query()->where('enabled', true)->where(fn ($query) => $query->where('last_health_status', '!=', 'healthy')->orWhereNull('last_health_at'))->count();
        $dnsDrift = DnsDeployment::query()->drifted()->count();
        $customerRejected = DnsDeployment::query()->customerRejected()->count();
        $components['authoritative_dns'] = $this->state($enabledClusters === 0 ? 'degraded' : (($badClusters + $dnsDrift) > 0 ? 'degraded' : 'healthy'), ['enabled_clusters' => $enabledClusters, 'unhealthy_clusters' => $badClusters, 'drifted_deployments' => $dnsDrift]);
        $components['dns_deployments'] = $this->state($dnsDrift > 0 ? 'degraded' : 'healthy', ['drifted' => $dnsDrift, 'customer_rejected' => $customerRejected]);

        $expiring = TlsCertificate::query()->where('status', 'active')->where('expires_at', '<=', now()->addDays((int) config('services.acme.expiry_alert_days')))->count();
        $failedOrders = TlsOrder::query()->platformFailed()->count();
        $components['tls'] = $this->state(($expiring + $failedOrders) > 0 ? 'degraded' : 'healthy', ['expiring_certificates' => $expiring, 'failed_orders' => $failedOrders, 'customer_failed_orders' => TlsOrder::query()->customerFailed()->count()]);

        $failedPurges = CachePurge::query()->where('status', 'failed')->count();
        // A failed origin test says the customer's origin did not answer; it says nothing about the edge that ran it.
        $failedTasks = EdgeTask::query()->where('status', 'failed')->where('type', '!=', 'origin_test')->count();
        $components['runtime_tasks'] = $this->state(($failedPurges + $failedTasks) > 0 ? 'degraded' : 'healthy', ['failed_purges' => $failedPurges, 'failed_edge_tasks' => $failedTasks, 'customer_failed_origin_tests' => $this->failedOriginTests()]);
        $pendingPurges = CachePurge::query()->whereIn('status', ['pending', 'running'])->count();
        $components['purges'] = $this->state($failedPurges > 0 ? 'degraded' : 'healthy', ['failed' => $failedPurges, 'pending' => $pendingPurges]);

        if (UsageDatabase::reachable()) {
            $usageLag = UsageRollup::query()->where('status', 'finalized')->max('interval_end');
            $components['usage'] = $this->state($usageLag === null || now()->diffInHours($usageLag) > 3 ? 'degraded' : 'healthy', ['last_finalized_interval' => $usageLag]);
        } else {
            // Usage on a dedicated database is reporting, not serving: it is degraded and never takes the platform down.
            $components['usage'] = $this->state('degraded', ['last_finalized_interval' => null, 'reason' => 'usage_database_unreachable']);
        }
        // An origin test operation that failed before any edge task existed (no fresh compatible worker) says the same thing an
        // origin test failure always says: the customer's origin or its reachability, not the platform. It is counted in
        // failedOriginTests() instead, so it never reaches this platform-wide signal.
        $components['operations'] = $this->state(
            Operation::query()->unresolvedFailures()->where('type', '!=', 'edge.origin_test')->exists() ? 'degraded' : 'healthy',
            ['failed' => Operation::query()->unresolvedFailures()->where('type', '!=', 'edge.origin_test')->count()],
        );
        $lastBackup = Backup::query()->where('status', 'succeeded')->whereNotNull('verified_at')->max('verified_at');
        $backupStale = $lastBackup === null || now()->diffInHours($lastBackup) > app(PlatformSettings::class)->integer('operations', 'backup_stale_hours');
        // The newest weekly integrity check decides too: a repository that fails `restic check` cannot be trusted to restore.
        $lastCheck = Operation::query()->where('type', 'backup.check')->whereIn('status', ['succeeded', 'failed'])->latest('finished_at')->value('status');
        $components['backups'] = $this->state($backupStale || $lastCheck === 'failed' ? 'degraded' : 'healthy', ['last_verified_at' => $lastBackup, 'last_integrity_check' => $lastCheck]);

        return $components;
    }

    /** Origin tests that failed in the last day; customer health, not a fault of the edges that ran them. */
    private function failedOriginTests(): int
    {
        $taskFailures = EdgeTask::query()->where('status', 'failed')->where('type', 'origin_test')->where('finished_at', '>=', now()->subDay())->count();
        // An origin test operation can fail before any edge task exists (no fresh compatible worker, no approved address
        // family, or the probe budget used up): still the customer's origin health, counted once here rather than above.
        $failedOperationIds = Operation::query()->where('type', 'edge.origin_test')->where('status', 'failed')
            ->where('finished_at', '>=', now()->subDay())->pluck('id');
        if ($failedOperationIds->isEmpty()) {
            return $taskFailures;
        }
        $dispatchedOperationIds = EdgeTask::query()->where('type', 'origin_test')
            ->whereIn('payload->operation_id', $failedOperationIds)->get(['payload'])
            ->map(fn (EdgeTask $task) => $task->payload['operation_id'] ?? null);

        return $taskFailures + $failedOperationIds->diff($dispatchedOperationIds)->count();
    }

    /**
     * Conditions of individual customers' domains, apart from the platform's own health. They are counted for
     * administrators and shown to each domain's users, and they never change a platform status or the public page.
     * A condition counted here that belongs to the platform is a classification bug, so the classes are defined by
     * cause where each failure is recorded.
     *
     * @return array<string, int>
     */
    public function customerHealth(): array
    {
        return [
            'domains_pending_delegation' => Domain::query()->whereNull('nameservers_verified_at')->whereNull('delegation_lost_at')->count(),
            'domains_lost_delegation' => Domain::query()->whereNotNull('delegation_lost_at')->count(),
            'dns_content_rejected' => DnsDeployment::query()->customerRejected()->count(),
            'tls_orders_failed' => TlsOrder::query()->customerFailed()->count(),
            'origin_tests_failed' => $this->failedOriginTests(),
        ];
    }

    /**
     * The one vocabulary for what a component answers: whether visitors are served, whether the platform can be
     * managed, whether it can be observed, and whether a customer's own configuration is sound. An analytics
     * outage is an observability fault and never reports serving as down. A component absent from the map is
     * reported as `management` rather than guessed.
     */
    public const DIMENSIONS = [
        'serving' => ['authoritative_dns', 'edges', 'edge_listeners', 'edge_cells', 'service_pools', 'edge_capacity', 'edge_placements', 'edge_configuration'],
        'management' => ['control_database', 'queue_backend', 'queue_workers', 'scheduler', 'host_clock', 'control_ha', 'operations', 'fleet_rollouts', 'backups', 'edge_control', 'dns_deployments', 'tls', 'purges', 'runtime_tasks', 'emergency_modes', 'mmdb'],
        'observability' => ['clickhouse', 'vector', 'prometheus', 'loki', 'alert_receiver', 'usage'],
    ];

    /**
     * @param  array<string, array<string, mixed>>  $components  output of components()
     * @return array<string, array{status: string, components: list<string>}>
     */
    public function dimensions(array $components): array
    {
        $result = [];
        foreach (self::DIMENSIONS as $dimension => $names) {
            $present = array_values(array_filter($names, fn (string $name): bool => isset($components[$name])));
            $statuses = array_map(fn (string $name): string => (string) ($components[$name]['status'] ?? 'unknown'), $present);
            $result[$dimension] = [
                'status' => $present === [] ? 'insufficient_evidence' : (in_array('unavailable', $statuses, true) ? 'unavailable' : (in_array('degraded', $statuses, true) ? 'degraded' : (in_array('unknown', $statuses, true) ? 'insufficient_evidence' : 'healthy'))),
                'components' => $present,
            ];
        }

        return $result;
    }

    public function queues(): array
    {
        return collect(self::QUEUES)->mapWithKeys(function (string $queue): array {
            try {
                $redis = Redis::connection();
                $ready = (int) $redis->llen("queues:{$queue}");
                $reserved = (int) $redis->zcard("queues:{$queue}:reserved");
                $delayed = (int) $redis->zcard("queues:{$queue}:delayed");
                $depth = $ready + $reserved + $delayed;
                $payload = $ready > 0 ? json_decode((string) $redis->lindex("queues:{$queue}", 0), true) : null;
                $pushedAt = is_array($payload) ? ($payload['pushedAt'] ?? $payload['pushed_at'] ?? null) : null;
                // Reserved and delayed jobs are not waiting for a worker, so a lane without a ready job has no waiting age.
                $oldestAge = $ready === 0 ? 0 : (is_numeric($pushedAt) ? max(0, (int) floor(microtime(true) - $pushedAt)) : null);

                return [$queue => [
                    'status' => $depth > 1000 || ($oldestAge !== null && $oldestAge > 900) ? 'degraded' : 'healthy',
                    'depth' => $depth,
                    'ready' => $ready,
                    'reserved' => $reserved,
                    'delayed' => $delayed,
                    'oldest_job_age_seconds' => $oldestAge,
                ]];
            } catch (Throwable) {
                return [$queue => [
                    'status' => 'unavailable',
                    'depth' => null,
                    'ready' => null,
                    'reserved' => null,
                    'delayed' => null,
                    'oldest_job_age_seconds' => null,
                ]];
            }
        })->all();
    }

    public function overall(array $components): string
    {
        if (collect(['control_database', 'queue_backend'])->contains(fn (string $name) => ($components[$name]['status'] ?? 'unavailable') === 'unavailable')) {
            return 'unavailable';
        }

        return collect($components)->contains(fn (array $component) => $component['status'] !== 'healthy') ? 'degraded' : 'healthy';
    }

    private function probe(callable $probe): array
    {
        $started = hrtime(true);
        try {
            $probe();

            return $this->state('healthy', ['latency_ms' => round((hrtime(true) - $started) / 1_000_000, 2)]);
        } catch (Throwable $exception) {
            return $this->state('unavailable', ['latency_ms' => round((hrtime(true) - $started) / 1_000_000, 2), 'error_code' => class_basename($exception)]);
        }
    }

    /** A single node is a supported setup: `ha: none` is a warning shown in the details, not a failure. */
    private function controlHighAvailability(): array
    {
        try {
            $status = ControlPlane::status();
        } catch (Throwable $exception) {
            return $this->state('unavailable', ['error_code' => class_basename($exception)]);
        }

        return $this->state($status['ha'] === 'degraded' ? 'degraded' : 'healthy', [
            'ha' => $status['ha'], 'warning' => $status['ha'] === 'none', 'reasons' => $status['reasons'], 'epoch' => $status['epoch'],
            'replication_lag_seconds' => $status['replication_lag_seconds'], 'edges_missing_addresses' => $status['edges_missing_addresses'],
        ]);
    }

    private function clock(): array
    {
        try {
            $response = Http::connectTimeout(1)->timeout(2)->get(config('services.prometheus.url').'/api/v1/query', ['query' => 'node_timex_offset_seconds'])->throw()->json();
            $rows = data_get($response, 'data.result', []);
            if (! is_array($rows) || $rows === []) {
                return $this->state('degraded', ['error_code' => 'clock_metric_missing']);
            }
            $offset = collect($rows)->map(fn (array $row): float => abs((float) data_get($row, 'value.1', 0)))->max();
            $limit = app(PlatformSettings::class)->integer('operations', 'clock_drift_warning_seconds');

            return $this->state($offset > $limit ? 'degraded' : 'healthy', ['maximum_offset_seconds' => $offset, 'warning_seconds' => $limit, 'sources' => count($rows)]);
        } catch (Throwable $exception) {
            return $this->state('unavailable', ['error_code' => class_basename($exception)]);
        }
    }

    private function horizon(): array
    {
        try {
            $masters = app(MasterSupervisorRepository::class)->all();
            $running = collect($masters)->where('status', 'running')->count();

            return $this->state($running > 0 && $running === count($masters) ? 'healthy' : 'degraded', [
                'running_masters' => $running,
                'known_masters' => count($masters),
            ]);
        } catch (Throwable $exception) {
            return $this->state('unavailable', ['error_code' => class_basename($exception)]);
        }
    }

    private function mmdb(): array
    {
        $path = (string) config('services.geoip.database');
        $maximumAgeHours = (int) config('services.geoip.stale_hours', 48);
        clearstatcache(true, $path);
        if (! is_file($path) || ! is_readable($path) || filesize($path) === 0) {
            return $this->state('unavailable', ['error_code' => 'mmdb_missing']);
        }
        $modified = filemtime($path);
        if ($modified === false) {
            return $this->state('unavailable', ['error_code' => 'mmdb_stat_failed']);
        }
        $ageHours = max(0, (now()->timestamp - $modified) / 3600);

        return $this->state($ageHours > $maximumAgeHours ? 'degraded' : 'healthy', [
            'updated_at' => date(DATE_ATOM, $modified),
            'age_hours' => round($ageHours, 2),
            'stale_after_hours' => $maximumAgeHours,
        ]);
    }

    private function edgeCapacity(): array
    {
        $cells = EdgeCell::query()->whereHas('edge', fn ($query) => $query->where('enabled', true))
            ->orderBy('id')->limit(1001)->get(['edge_id', 'capacity']);
        $truncated = $cells->count() > 1000;
        $pressured = $cells->take(1000)->filter(function (EdgeCell $cell): bool {
            $capacity = $cell->capacity ?? [];
            foreach ([
                ['memory_usage', 'memory_limit'],
                ['cache_usage', 'cache_limit'],
                ['temporary_storage_usage', 'temporary_storage_limit'],
                ['active_connections', 'connection_limit'],
            ] as [$usedKey, $limitKey]) {
                $used = data_get($capacity, $usedKey);
                $limit = data_get($capacity, $limitKey);
                if (is_numeric($used) && is_numeric($limit) && (float) $limit > 0 && ((float) $used / (float) $limit) >= 0.8) {
                    return true;
                }
            }

            return false;
        });
        $edges = $pressured->countBy('edge_id')->sortKeys()->sortDesc();

        return $this->state($truncated || $pressured->isNotEmpty() ? 'degraded' : 'healthy', [
            'pressured_cells' => $pressured->count(),
            'pressured_edges' => $edges->take(20)->all(),
            'pressured_edges_truncated' => $truncated || $edges->count() > 20,
            'scanned_cells' => min(1000, $cells->count()),
            'scan_truncated' => $truncated,
        ]);
    }

    /** Alerts that fire into a configuration with no receiver reach nobody; that is a failed check, not a quiet success. */
    private function alertReceiver(): array
    {
        try {
            $configuration = (string) data_get(Http::connectTimeout(1)->timeout(2)->get(config('services.alertmanager.url').'/api/v2/status')->throw()->json(), 'config.original', '');
        } catch (Throwable $exception) {
            return $this->state('unavailable', ['error_code' => class_basename($exception)]);
        }
        $configured = str_contains($configuration, 'webhook_configs') || str_contains($configuration, 'email_configs');

        return $this->state($configured ? 'healthy' : 'degraded', ['receiver_configured' => $configured] + ($configured ? [] : ['error_code' => 'alerts_have_no_receiver']));
    }

    private function state(string $status, array $details): array
    {
        return ['status' => $status, 'checked_at' => now()->toIso8601String(), 'details' => $details];
    }
}
