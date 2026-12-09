<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\DnsClusters\DnsClusterResource;
use App\Filament\Admin\Resources\Edges\EdgeResource;
use App\Filament\Admin\Resources\Operations\OperationResource;
use App\Filament\Admin\Resources\Users\UserResource;
use App\Filament\Admin\Widgets\ActiveConditionsWidget;
use App\Filament\Admin\Widgets\CacheEfficiencyWidget;
use App\Filament\Admin\Widgets\DataFreshnessWidget;
use App\Filament\Admin\Widgets\DnsHealthWidget;
use App\Filament\Admin\Widgets\EdgeHealthTable;
use App\Filament\Admin\Widgets\ErrorLatencyChart;
use App\Filament\Admin\Widgets\OperationsTimelineWidget;
use App\Filament\Admin\Widgets\OpsKpiOverview;
use App\Filament\Admin\Widgets\PlatformInventoryWidget;
use App\Filament\Admin\Widgets\QueueHealthWidget;
use App\Filament\Admin\Widgets\ServiceStatusBanner;
use App\Filament\Admin\Widgets\TrafficOverviewChart;
use App\Filament\Domain\Resources\Domains\DomainResource;
use App\Models\AuditLog;
use App\Models\DnsCluster;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\Operation;
use App\Models\User;
use App\Support\FilamentHelp;
use App\Support\SystemHealth;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Support\Collection;
use Throwable;

class AdminDashboard extends Dashboard
{
    use HasFiltersForm;

    protected static ?string $title = 'Overview';

    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-squares-four';

    protected static ?string $navigationLabel = 'Overview';

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getSubheading(): ?string
    {
        return null;
    }

    public function persistsFiltersInSession(): bool
    {
        return false;
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()
                ->compact()
                ->columnSpanFull()
                ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                ->schema([
                    Select::make('range')->label('Time range')->options([
                        '1h' => 'Last hour',
                        '6h' => 'Last 6 hours',
                        '24h' => 'Last 24 hours',
                        '7d' => 'Last 7 days',
                    ])->default('24h')->required()->native(false),
                    Select::make('domain_id')->label('Domain')->placeholder('All domains')->searchable()->native(false)
                        ->getSearchResultsUsing(fn (string $search): array => Domain::query()->verified()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                        ->getOptionLabelUsing(fn (mixed $value): ?string => Domain::query()->find($value)?->name),
                    Select::make('edge_id')->label('Edge')->placeholder('All edges')->searchable()->native(false)
                        ->getSearchResultsUsing(fn (string $search): array => Edge::query()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                        ->getOptionLabelUsing(fn (mixed $value): ?string => Edge::query()->find($value)?->name),
                    Toggle::make('compare')->label(FilamentHelp::label('Compare previous period', 'Shows each number beside the same length of time just before the chosen range, and a dashed line on the charts.'))->default(true)->inline(false),
                ]),
        ]);
    }

    /** @return array<class-string<Widget>|WidgetConfiguration> */
    public function getWidgets(): array
    {
        return [
            ServiceStatusBanner::class,
            OpsKpiOverview::class,
            PlatformInventoryWidget::class,
            TrafficOverviewChart::class,
            ErrorLatencyChart::class,
            ActiveConditionsWidget::class,
            OperationsTimelineWidget::class,
            EdgeHealthTable::class,
            DataFreshnessWidget::class,
            CacheEfficiencyWidget::class,
            DnsHealthWidget::class,
            QueueHealthWidget::class,
        ];
    }

    public function getColumns(): int|array
    {
        return ['default' => 1, 'xl' => 12];
    }

    public function getSummaryProperty(): array
    {
        $domainState = Domain::query()->selectRaw("COUNT(*) AS total, SUM(CASE WHEN lifecycle_state = 'active' THEN 1 ELSE 0 END) AS active")->firstOrFail();
        $userState = User::query()->selectRaw('COUNT(*) AS total, SUM(CASE WHEN disabled_at IS NULL THEN 1 ELSE 0 END) AS active')->firstOrFail();
        $clusterState = DnsCluster::query()->selectRaw("SUM(CASE WHEN enabled = true THEN 1 ELSE 0 END) AS enabled_count, SUM(CASE WHEN enabled = true AND last_health_status = 'healthy' THEN 1 ELSE 0 END) AS healthy_count")->firstOrFail();
        $edgeState = Edge::query()->selectRaw('SUM(CASE WHEN enabled = true THEN 1 ELSE 0 END) AS enabled_count, SUM(CASE WHEN enabled = true AND drained = false AND last_heartbeat_at IS NOT NULL THEN 1 ELSE 0 END) AS ready_count')->firstOrFail();
        $operationState = Operation::query()->selectRaw("SUM(CASE WHEN status IN ('pending', 'running') THEN 1 ELSE 0 END) AS pending")->firstOrFail();
        $domains = (int) $domainState->total;
        $activeDomains = (int) $domainState->active;
        $users = (int) $userState->total;
        $activeUsers = (int) $userState->active;
        $clusters = (int) $clusterState->enabled_count;
        $healthyClusters = (int) $clusterState->healthy_count;
        $edges = (int) $edgeState->enabled_count;
        $readyEdges = (int) $edgeState->ready_count;
        $pendingOperations = (int) $operationState->pending;
        $failedOperations = Operation::query()->unresolvedFailures()->count();

        return [
            ['label' => 'Domains', 'value' => $domains, 'description' => "{$activeDomains} active", 'tone' => $domains === 0 ? 'neutral' : 'primary', 'url' => DomainResource::getUrl()],
            ['label' => 'Users', 'value' => $users, 'description' => "{$activeUsers} active accounts", 'tone' => 'neutral', 'url' => UserResource::getUrl()],
            ['label' => 'DNS clusters', 'value' => $clusters, 'description' => "{$healthyClusters} healthy and enabled", 'tone' => $clusters > 0 && $healthyClusters === $clusters ? 'success' : 'warning', 'url' => DnsClusterResource::getUrl()],
            ['label' => 'Serving edges', 'value' => $readyEdges, 'description' => "{$edges} enabled", 'tone' => $edges > 0 && $readyEdges === $edges ? 'success' : 'warning', 'url' => EdgeResource::getUrl()],
            ['label' => 'Work in progress', 'value' => $pendingOperations, 'description' => 'Pending or running operations', 'tone' => $pendingOperations > 0 ? 'warning' : 'success', 'url' => OperationResource::getUrl()],
            ['label' => 'Failed operations', 'value' => $failedOperations, 'description' => $failedOperations > 0 ? 'Operator review required' : 'No unresolved failures', 'tone' => $failedOperations > 0 ? 'danger' : 'success', 'url' => $failedOperations > 0 ? OperationResource::failedUrl() : OperationResource::getUrl()],
        ];
    }

    public function getRecentAuditsProperty(): Collection
    {
        return AuditLog::query()->with('actor')->latest('id')->limit(8)->get();
    }

    public function getQueueStateProperty(): array
    {
        $lanes = [
            'interactive' => 'Interactive',
            'dns' => 'DNS publication',
            'edge' => 'Edge deployment',
            'verification' => 'Verification',
            'tls' => 'Certificates',
            'purge' => 'Purge',
            'bulk_maintenance' => 'Bulk maintenance',
        ];

        $queues = app(SystemHealth::class)->queues();

        return collect($lanes)->map(function (string $label, string $queue) use ($queues): array {
            $state = $queues[$queue];

            return [
                'key' => $queue,
                'label' => $label,
                ...$state,
                'oldest' => $this->queueAge($state['oldest_job_age_seconds'], $state['depth']),
                'tone' => match ($state['status']) {
                    'healthy' => $state['depth'] > 0 ? 'warning' : 'success',
                    'degraded' => 'warning',
                    default => 'danger',
                },
            ];
        })->values()->all();
    }

    public function getQuickLinksProperty(): array
    {
        return [
            ['label' => 'Platform settings', 'icon' => 'phosphor-sliders-horizontal', 'url' => PlatformSettings::getUrl()],
            ['label' => 'System DNS identity', 'icon' => 'phosphor-globe', 'url' => SystemDnsIdentity::getUrl()],
            ['label' => 'Operations', 'icon' => 'phosphor-arrows-clockwise', 'url' => OperationResource::getUrl()],
        ];
    }

    public function getComponentStateProperty(): array
    {
        try {
            return collect(app(SystemHealth::class)->components())->map(fn (array $state, string $name): array => [
                'key' => $name,
                'name' => str($name)->replace('_', ' ')->headline()->toString(),
                ...$state,
                'summary' => $this->healthDetails($state['details'] ?? []),
                'guidance' => $this->healthGuidance($name),
            ])->values()->all();
        } catch (Throwable) {
            return [[
                'key' => 'operational_health', 'name' => 'Operational health', 'status' => 'unavailable',
                'checked_at' => now()->toIso8601String(), 'details' => [], 'summary' => 'Health checks could not be loaded.',
                'guidance' => 'Check the control application logs and database connectivity.',
            ]];
        }
    }

    private function healthDetails(array $details): string
    {
        if ($details === []) {
            return 'No additional details reported.';
        }

        return collect($details)->map(function (mixed $value, string $key): string {
            $label = str($key)->replace('_', ' ')->headline();
            $formatted = match (true) {
                is_bool($value) => $value ? 'yes' : 'no',
                is_array($value) => $value === [] ? 'none' : implode(', ', array_map('strval', $value)),
                $value === null => 'not available',
                is_float($value) => number_format($value, 2),
                is_int($value) => number_format($value),
                default => (string) $value,
            };

            return "{$label}: {$formatted}";
        })->implode(' · ');
    }

    private function healthGuidance(string $component): string
    {
        return match ($component) {
            'control_database' => 'Check PostgreSQL health, credentials, and the private control network.',
            'queue_backend' => 'Check Valkey health and control-plane connectivity.',
            'queue_workers' => 'Start or restart Horizon and confirm every bounded queue lane has a running supervisor.',
            'scheduler' => 'Confirm the scheduler container is running every minute and can write its cache heartbeat.',
            'clickhouse' => 'Check ClickHouse health and follow the telemetry outage runbook.',
            'vector' => 'Check Vector health, sources, disk buffers, and ClickHouse delivery.',
            'prometheus' => 'Start the Prometheus container and check its disk. While it is down no metric is collected and no alert can fire.',
            'loki' => 'Start the Loki container and check its disk. Operational logs are not stored while it is down.',
            'host_clock' => 'Check Prometheus node time metrics and synchronize hosts with NTP.',
            'alert_receiver' => 'Alertmanager is down or has no receiver, so alerts reach nobody. Start Alertmanager, re-apply the telemetry configuration with Fleet, and add a channel under Notifications.',
            'mmdb' => 'Run the MMDB updater and verify the database file is readable and current.',
            'edges', 'edge_control', 'edge_listeners', 'edge_cells', 'service_pools' => 'Open Edge network, inspect the named edge/pool, then verify heartbeat, gateway, and assigned cell readiness.',
            'edge_configuration', 'edge_placements' => 'Inspect failed operations and deployment rejections, then reconcile only the affected domain or edge.',
            'edge_capacity' => 'Add capacity or drain/move workloads from cells at or above 80% of a reported limit.',
            'emergency_modes' => 'Review active emergency controls and intentionally withdrawn pools; remove them only after the incident is resolved.',
            'authoritative_dns', 'dns_deployments' => 'Check DNS cluster health and failed/pending deployments while preserving the previous valid zone.',
            'tls' => 'Review failed orders and certificates inside the expiry alert window.',
            'runtime_tasks', 'purges' => 'Review failed edge tasks or purges and retry after correcting the bounded failure reason.',
            'usage' => 'Check the scheduler, usage finalizer, bulk-maintenance queue, and ClickHouse availability.',
            'operations' => 'Open Operations, inspect failed rows, and retry only after correcting their stable failure reason.',
            'control_ha' => 'A single control node is supported (ha: none). With a standby, open the control-plane high availability runbook and run `cdnfoundry-fleet control check`.',
            'backups' => 'Run and verify a current backup, including keys and externally stored TLS material.',
            default => 'Inspect the component details and the corresponding operations runbook.',
        };
    }

    private function queueAge(?int $seconds, ?int $depth): string
    {
        if ($depth === null) {
            return 'Age unavailable';
        }
        if ($depth === 0) {
            return 'No queued jobs';
        }

        if ($seconds === null) {
            return 'Oldest age unavailable';
        }

        return match (true) {
            $seconds < 60 => "Oldest {$seconds}s",
            $seconds < 3600 => 'Oldest '.intdiv($seconds, 60).'m',
            default => 'Oldest '.intdiv($seconds, 3600).'h',
        };
    }
}
