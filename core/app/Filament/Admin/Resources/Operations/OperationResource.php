<?php

namespace App\Filament\Admin\Resources\Operations;

use App\Filament\Admin\Resources\Operations\Pages\ListOperations;
use App\Jobs\ApplyPlatformDnsSettings;
use App\Jobs\DispatchOriginTest;
use App\Jobs\ImportDnsZone;
use App\Jobs\ReconcileAllDnsZones;
use App\Jobs\ReconcileAllEdgeDomains;
use App\Jobs\ReconcileDnsZone;
use App\Jobs\ReconcileEdgeDomain;
use App\Jobs\TestDnsCluster;
use App\Jobs\VerifyDomainNameservers;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\Operation;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class OperationResource extends Resource
{
    private const TYPES = [
        'platform_dns_identity.update' => 'Platform DNS identity update',
        'domain.nameservers_verify' => 'Domain nameserver verification',
        'dns.zone_reconcile' => 'DNS zone reconciliation',
        'dns.zone_import' => 'DNS zone import',
        'dns.cluster_test' => 'DNS cluster test',
        'dns.global_reconcile' => 'Global DNS reconciliation',
        'edge.domain_reconcile' => 'Edge domain deployment',
        'edge.origin_test' => 'Edge origin test',
        'edge.global_reconcile' => 'Global edge reconciliation',
        'tls.managed_certificate' => 'Managed certificate',
    ];

    private const RETRYABLE = [
        'platform_dns_identity.update', 'domain.nameservers_verify', 'dns.zone_reconcile', 'dns.zone_import', 'dns.cluster_test',
        'dns.global_reconcile', 'edge.domain_reconcile', 'edge.origin_test', 'edge.global_reconcile',
    ];

    protected static ?string $model = Operation::class;

    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-arrows-clockwise';

    protected static string|\UnitEnum|null $navigationGroup = 'Operate';

    protected static ?int $navigationSort = 10;

    /** Mark failed operations as reviewed so they stop raising health alarms; the history stays. */
    public static function acknowledge(iterable $operations): int
    {
        $count = 0;
        foreach ($operations as $operation) {
            if ($operation->status !== 'failed' || $operation->acknowledged_at !== null) {
                continue;
            }
            $operation->update(['acknowledged_at' => now(), 'acknowledged_by' => auth()->id()]);
            AuditLog::record(auth()->user(), 'operation.failure_acknowledged', $operation, [], request()->ip());
            $count++;
        }

        return $count;
    }

    public static function failedUrl(): string
    {
        return static::getUrl(parameters: [
            'filters' => ['unresolved' => ['isActive' => true]],
        ], panel: 'admin');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('Operation ID')->copyable()
                    ->copyableState(fn (Operation $record): string => $record->id)
                    ->copyMessage('Full operation ID copied')
                    ->searchable()->limit(12)->tooltip(fn (Operation $record): string => $record->id),
                TextColumn::make('type')->formatStateUsing(fn (string $state): string => self::TYPES[$state] ?? $state)->searchable()->sortable(),
                TextColumn::make('domain')->label('Domain')->placeholder('Platform')
                    ->state(fn (Operation $record): ?string => filled($record->input['domain_id'] ?? null) ? (Domain::nameFor($record->input['domain_id']) ?? 'Removed domain') : null),
                TextColumn::make('status')->badge()->sortable()->formatStateUsing(fn ($state): string => ucfirst(str_replace('_', ' ', $state instanceof \BackedEnum ? $state->value : (string) $state)))->color(fn (string $state): string => match ($state) {
                    'succeeded' => 'success',
                    'failed' => 'danger',
                    'running' => 'info',
                    default => 'gray',
                }),
                TextColumn::make('actor.email')->label('Requested by')->placeholder('System')->searchable()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('attempts')->numeric()->sortable()->alignEnd()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('acknowledged_at')->label('Acknowledged')->since()->placeholder('Not acknowledged')->toggleable(),
                TextColumn::make('error')->searchable()->limit(40)->tooltip(fn (Operation $record): ?string => strlen((string) $record->error) > 40 ? $record->error : null),
                TextColumn::make('created_at')->label('Requested')->dateTime()->since()->sortable(),
                TextColumn::make('started_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('finished_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('duration')->state(function (Operation $record): string {
                    if ($record->started_at === null) {
                        return 'Not started';
                    }

                    return $record->started_at->diffForHumans($record->finished_at ?? now(), true);
                })->toggleable(),
            ])
            ->filters([
                Filter::make('unresolved')->label('Unresolved failures')->toggle()
                    ->query(fn (Builder $query): Builder => $query->scopes(['unresolvedFailures'])),
                SelectFilter::make('status')->multiple()->options([
                    'pending' => 'Pending',
                    'running' => 'Running',
                    'succeeded' => 'Succeeded',
                    'failed' => 'Failed',
                ]),
                SelectFilter::make('type')->multiple()->options(self::TYPES),
                SelectFilter::make('actor')->relationship('actor', 'email')->searchable()->preload(),
            ])
            ->recordActions([
                Action::make('acknowledge')->icon('phosphor-check')
                    ->tooltip('Mark this failure as reviewed. It stops counting as degraded health; the record stays.')
                    ->visible(fn (Operation $record): bool => $record->status === 'failed' && $record->acknowledged_at === null)
                    ->requiresConfirmation()
                    ->action(function (Operation $record): void {
                        self::acknowledge([$record]);
                        Notification::make()->success()->title('Failure acknowledged')->send();
                    }),
                Action::make('retry')->icon('phosphor-arrow-clockwise')
                    ->visible(fn (Operation $record): bool => $record->status === 'failed'
                        && in_array($record->type, self::RETRYABLE, true) && ! $record->targetsRemovedDomain())
                    ->requiresConfirmation()
                    ->action(function (Operation $record): void {
                        abort_unless(in_array($record->type, self::RETRYABLE, true), 422, 'Unsupported operation type.');
                        $record->update(['status' => 'pending', 'error' => null, 'finished_at' => null, 'acknowledged_at' => null, 'acknowledged_by' => null]);
                        AuditLog::record(auth()->user(), 'operation.retry_requested', $record, [], request()->ip());
                        match ($record->type) {
                            'platform_dns_identity.update' => ApplyPlatformDnsSettings::dispatch($record->getKey()),
                            'domain.nameservers_verify' => VerifyDomainNameservers::dispatch((int) $record->input['domain_id']),
                            'dns.zone_reconcile' => ReconcileDnsZone::dispatch((int) $record->input['domain_id']),
                            'dns.zone_import' => ImportDnsZone::dispatch($record->getKey()),
                            'dns.cluster_test' => TestDnsCluster::dispatch($record->getKey()),
                            'dns.global_reconcile' => ReconcileAllDnsZones::dispatch($record->getKey()),
                            'edge.domain_reconcile' => ReconcileEdgeDomain::dispatch((int) $record->input['domain_id']),
                            'edge.origin_test' => DispatchOriginTest::dispatch($record->getKey()),
                            'edge.global_reconcile' => ReconcileAllEdgeDomains::dispatch($record->getKey()),
                        };
                        Notification::make()->success()->title('Operation queued for retry')->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('acknowledge')->label('Acknowledge failures')->icon('phosphor-check')->requiresConfirmation()
                        ->action(function (Collection $records): void {
                            Notification::make()->success()->title(self::acknowledge($records).' failure(s) acknowledged')->send();
                        })->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->poll('10s')
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return ['index' => ListOperations::route('/')];
    }
}
