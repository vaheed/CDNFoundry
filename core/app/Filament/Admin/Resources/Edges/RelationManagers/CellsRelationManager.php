<?php

namespace App\Filament\Admin\Resources\Edges\RelationManagers;

use App\Jobs\ReconcileAllEdgeDomains;
use App\Jobs\ReconcilePlatformDnsIdentity;
use App\Models\AuditLog;
use App\Models\DomainEdgeCell;
use App\Models\EdgeCell;
use App\Models\EdgePool;
use App\Models\EdgeTask;
use App\Models\Operation;
use App\Support\FilamentHelp;
use App\Support\PlatformSettings;
use App\Support\RulesetPins;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CellsRelationManager extends RelationManager
{
    protected static string $relationship = 'cells';

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return number_format($ownerRecord->cells()->count());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('edge_pool_id')->label(FilamentHelp::label('Service pool assignment', 'Use the cell row actions to assign or unassign its service pool.'))->relationship('pool', 'name')
                ->placeholder('Unassigned')->disabled()->dehydrated(false),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->poll('5s')
            ->description(fn (): ?string => $this->edgeReadinessDescription())
            ->columns([
                TextColumn::make('name')->label('Cell')->searchable()->weight('medium')
                    ->description(fn (EdgeCell $record): string => 'Slot '.$record->slot),
                TextColumn::make('pool.name')->label('Pool')->placeholder('Unassigned'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state, EdgeCell $record): string => $record->drained ? 'Drained' : ucfirst($state))
                    ->color(fn (string $state, EdgeCell $record): string => match (true) {
                        $record->drained => 'gray',
                        $state === 'ready' => 'success',
                        $state === 'failed' => 'danger',
                        $state === 'degraded' => 'warning',
                        default => 'info',
                    }),
                TextColumn::make('capacity.ruleset_versions')->label(FilamentHelp::label('Rule set', 'The WAF engine and rule set commits this cell runs, compared with the versions pinned by this release. A different or unreported cell needs its image updated.'))->badge()
                    ->state(fn (EdgeCell $record): string => RulesetPins::state(data_get($record->capacity, 'ruleset_versions')))
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        RulesetPins::MATCHING => 'Pinned',
                        RulesetPins::DIFFERENT => 'Different',
                        default => 'Not reported',
                    })->color(fn (string $state): string => match ($state) {
                        RulesetPins::MATCHING => 'success',
                        RulesetPins::DIFFERENT => 'danger',
                        default => 'gray',
                    })->tooltip(fn (EdgeCell $record): ?string => is_array(data_get($record->capacity, 'ruleset_versions'))
                        ? 'CRS '.substr((string) data_get($record->capacity, 'ruleset_versions.crs'), 0, 12).', ModSecurity '.substr((string) data_get($record->capacity, 'ruleset_versions.modsecurity'), 0, 12) : null),
                TextColumn::make('ip_list_version')->label(FilamentHelp::label('IP lists', 'Last reported fingerprint of the active named lists assigned to this cell. Different assignments can have different fingerprints. Hover for the full SHA-256 value.'))
                    ->state(fn (EdgeCell $record): ?string => $record->ipListVersion())
                    ->formatStateUsing(fn (string $state): string => substr($state, 0, 12))
                    ->placeholder('Not reported')->extraAttributes(['class' => 'cdn-code'])
                    ->extraCellAttributes(['data-testid' => 'cell-ip-list-version'])
                    ->tooltip(fn (EdgeCell $record): ?string => $record->ipListVersion()),
                TextColumn::make('capacity.assigned_domain_count')->label('Domains')->alignEnd()->placeholder('Not reported'),
                TextColumn::make('capacity.active_connections')->label('Connections')->alignEnd()->placeholder('Not reported'),
                TextColumn::make('capacity.cpu_usage')->label('CPU')->alignEnd()->placeholder('Not reported')
                    ->formatStateUsing(fn (mixed $state): string => is_numeric($state) ? number_format(max(0, (float) $state), 1).'%' : 'Not reported'),
                TextColumn::make('capacity.memory_usage')->label('Memory')->alignEnd()->placeholder('Not reported')
                    ->formatStateUsing(fn (mixed $state, EdgeCell $record): string => self::formatBytes($state).' of '.self::formatBytes(data_get($record->capacity, 'memory_limit', data_get($record->resource_limits, 'memory_bytes')))),
                TextColumn::make('capacity.cache_usage')->label('Cache')->alignEnd()->placeholder('Not reported')
                    ->formatStateUsing(fn (mixed $state, EdgeCell $record): string => self::formatBytes($state).' of '.self::formatBytes(data_get($record->capacity, 'cache_limit', data_get($record->resource_limits, 'cache_bytes'))))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('capacity.temporary_storage_usage')->label('Temporary storage')->alignEnd()->placeholder('Not reported')
                    ->formatStateUsing(fn (mixed $state, EdgeCell $record): string => self::formatBytes($state).' of '.self::formatBytes(data_get($record->capacity, 'temporary_storage_limit', data_get($record->resource_limits, 'temporary_bytes'))))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('capacity.active_revision')->label('Runtime')->placeholder('Not reported')
                    ->formatStateUsing(fn (mixed $state, EdgeCell $record): string => '#'.$state.(filled(data_get($record->capacity, 'openresty_version')) ? ', OpenResty '.data_get($record->capacity, 'openresty_version') : ''))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('http_port')->label('Ports')
                    ->formatStateUsing(fn (mixed $state, EdgeCell $record): string => "HTTP {$record->http_port}, HTTPS {$record->https_port}, status {$record->status_port}")
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('runtime_path')->label('Runtime path')->toggleable(isToggledHiddenByDefault: true),
            ])->recordActions([
                ActionGroup::make([
                    Action::make('assignPool')->label('Assign service pool')->icon('phosphor-link')
                        ->visible(fn (EdgeCell $record): bool => $record->edge_pool_id === null)
                        ->schema([
                            Select::make('edge_pool_id')->label('Service pool')
                                ->options(fn (): array => EdgePool::query()->where('withdrawn', false)->orderBy('name')->pluck('name', 'id')->all())
                                ->required()->searchable()->preload(),
                        ])->action(function (EdgeCell $record, array $data): void {
                            [$cell, $pool, $operation] = DB::transaction(function () use ($data, $record): array {
                                $cell = EdgeCell::query()->lockForUpdate()->findOrFail($record->id);
                                abort_if($cell->edge_pool_id !== null, 409, 'The cell has already been assigned to a service pool.');
                                abort_if($cell->drained, 409, 'A drained cell cannot participate in a service pool.');
                                $pool = EdgePool::query()->whereKey($data['edge_pool_id'])->where('withdrawn', false)->lockForUpdate()->firstOrFail();
                                $cell->update(['edge_pool_id' => $pool->id, 'status' => 'assigned']);
                                if ($pool->isSimpleAnycast()) {
                                    $endpoint = $pool->endpoints()->firstOrCreate(['edge_id' => $cell->edge_id], [
                                        'revision' => 1, 'gateway_state' => 'pending', 'readiness_reason' => 'gateway_not_acknowledged',
                                    ]);
                                    if ($endpoint->wasRecentlyCreated) {
                                        AuditLog::record(auth()->user(), 'edge.pool_endpoint_created', $endpoint, [
                                            'edge_id' => $cell->edge_id, 'pool_id' => $pool->id, 'source' => 'cell_assignment',
                                        ], request()->ip());
                                    }
                                }
                                $pool->update(['revision' => $pool->revision + 1]);
                                $operation = Operation::query()->create([
                                    'actor_id' => auth()->id(), 'type' => 'edge.global_reconcile', 'status' => 'pending',
                                    'input' => ['pool_id' => $pool->id, 'cell_id' => $cell->id],
                                ]);
                                AuditLog::record(auth()->user(), 'edge.pool_cell_assigned', $cell, [
                                    'pool_id' => $pool->id, 'operation_id' => $operation->id,
                                ], request()->ip());

                                return [$cell, $pool, $operation];
                            });
                            ReconcileAllEdgeDomains::dispatch($operation->id)->afterCommit();
                            ReconcilePlatformDnsIdentity::dispatchForRoutingChange();
                            Notification::make()->success()->title('Cell assigned to service pool')
                                ->body($pool->isSimpleAnycast()
                                    ? "{$cell->name} and its edge participation now inherit {$pool->name}'s Anycast pair. Operation {$operation->id} is reconciling runtime state."
                                    : "Operation {$operation->id} is reconciling {$pool->name}; configure its Geo-Unicast endpoint on this edge.")->send();
                        }),
                    Action::make('unassignPool')->label('Unassign service pool')->icon('phosphor-link-break')->color('warning')->requiresConfirmation()
                        ->visible(fn (EdgeCell $record): bool => $record->edge_pool_id !== null)
                        ->action(function (EdgeCell $record): void {
                            [$cell, $pool] = DB::transaction(function () use ($record): array {
                                $cell = EdgeCell::query()->lockForUpdate()->findOrFail($record->id);
                                $pool = EdgePool::query()->lockForUpdate()->findOrFail($cell->edge_pool_id);
                                abort_if(DomainEdgeCell::query()->where(fn ($query) => $query->where('active_cell_id', $cell->id)->orWhere('target_cell_id', $cell->id))->exists(), 409, 'Move all domain placements away from this cell before unassigning it.');
                                abort_if($pool->enabled && $pool->cells()->where('edge_id', $cell->edge_id)->where('id', '!=', $cell->id)->count() < $pool->minimum_ready_cells, 409, 'Disable the pool before removing a cell required by its minimum-ready policy.');

                                $cell->update(['edge_pool_id' => null, 'status' => 'unassigned']);
                                if ($pool->isSimpleAnycast() && ! $pool->cells()->where('edge_id', $cell->edge_id)->exists()) {
                                    $endpoint = $pool->endpoints()->where('edge_id', $cell->edge_id)->first();
                                    if ($endpoint !== null) {
                                        AuditLog::record(auth()->user(), 'edge.pool_endpoint_deleted', $endpoint, ['source' => 'last_cell_unassigned'], request()->ip());
                                        $endpoint->delete();
                                    }
                                }
                                $pool->update(['revision' => $pool->revision + 1]);
                                AuditLog::record(auth()->user(), 'edge.pool_cell_unassigned', $cell, ['pool_id' => $pool->id], request()->ip());

                                return [$cell, $pool];
                            });
                            ReconcilePlatformDnsIdentity::dispatchForRoutingChange();
                            Notification::make()->success()->title('Service pool unassigned')
                                ->body("{$cell->name} is now free. You can delete {$pool->name} after unassigning its remaining cells and removing active domain placements.")->send();
                        }),
                    Action::make('drain')->icon('phosphor-pause-circle')->requiresConfirmation()->visible(fn (EdgeCell $record): bool => ! $record->drained)->action(fn (EdgeCell $record) => self::queue($record, 'drain')),
                    Action::make('undrain')->icon('phosphor-play-circle')->visible(fn (EdgeCell $record): bool => $record->drained)->action(fn (EdgeCell $record) => self::queue($record, 'undrain')),
                    Action::make('restart')->icon('phosphor-arrows-counter-clockwise')->color('warning')->requiresConfirmation()->action(fn (EdgeCell $record) => self::queue($record, 'restart')),
                ])->label('Cell actions')->icon('phosphor-dots-three'),
            ]);
    }

    private static function queue(EdgeCell $cell, string $action): void
    {
        if ($action !== 'restart') {
            $cell->update(['drained' => $action === 'drain', ...($action === 'undrain' ? ['status' => $cell->edge_pool_id === null ? 'unassigned' : 'assigned'] : [])]);
        }
        $task = EdgeTask::query()->where('edge_id', $cell->edge_id)->where('type', 'cell_'.$action)
            ->where('status', 'pending')->where('payload->cell_id', $cell->id)->first() ?? EdgeTask::query()->create([
                'id' => (string) Str::uuid(), 'edge_id' => $cell->edge_id, 'type' => 'cell_'.$action,
                'status' => 'pending', 'payload' => ['cell_id' => $cell->id, 'cell_name' => $cell->name],
            ]);
        AuditLog::record(auth()->user(), 'edge.cell_'.$action, $cell, ['task_id' => $task->id], request()->ip());
        if ($action !== 'restart') {
            ReconcilePlatformDnsIdentity::dispatchForRoutingChange();
        }
        $edge = $cell->edge;
        $freshSeconds = app(PlatformSettings::class)->integer('edge_runtime', 'heartbeat_fresh_seconds');
        $connected = $edge->registered_at !== null && $edge->last_heartbeat_at?->gte(now()->subSeconds($freshSeconds));
        Notification::make()
            ->title($connected ? 'Cell action queued' : 'Desired cell action saved')
            ->body($connected
                ? "Task {$task->id} is ready for the edge agent."
                : "Task {$task->id} remains pending until the edge enrolls and sends a fresh heartbeat.")
            ->color($connected ? 'info' : 'warning')
            ->send();
    }

    private function edgeReadinessDescription(): ?string
    {
        $edge = $this->getOwnerRecord();
        if ($edge->registered_at === null) {
            return 'Awaiting agent enrollment. Address edits are saved as desired state; runtime capacity appears after the first heartbeat.';
        }
        if ($edge->last_heartbeat_at === null) {
            return 'Agent identity is enrolled, but no heartbeat has arrived. Runtime capacity is not available yet.';
        }
        $freshSeconds = app(PlatformSettings::class)->integer('edge_runtime', 'heartbeat_fresh_seconds');
        if ($edge->last_heartbeat_at->lt(now()->subSeconds($freshSeconds))) {
            return 'The last agent heartbeat is stale. Desired changes remain saved and tasks wait for reconnection.';
        }

        return null;
    }

    private static function formatBytes(mixed $bytes): string
    {
        if (! is_numeric($bytes)) {
            return 'Not reported';
        }

        $value = max(0, (float) $bytes);
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? number_format($value, 0) : number_format($value, $value < 10 ? 2 : 1)).' '.$units[$unit];
    }
}
