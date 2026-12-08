<?php

namespace App\Filament\Admin\Resources\UpdateRequests;

use App\Filament\Admin\Resources\UpdateRequests\Pages\ListUpdateRequests;
use App\Models\UpdateRequest;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class UpdateRequestResource extends Resource
{
    protected static ?string $model = UpdateRequest::class;

    protected static ?string $slug = 'security-updates';

    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-shield-check';

    protected static string|\UnitEnum|null $navigationGroup = 'Operate';

    protected static ?string $navigationLabel = 'Security updates';

    protected static ?string $modelLabel = 'update request';

    protected static ?string $pluralModelLabel = 'Security updates';

    protected static bool $hasTitleCaseModelLabel = false;

    public const STATUSES = [
        'requested' => ['Waiting for Fleet', 'info'],
        'deploying' => ['Deploying', 'warning'],
        'succeeded' => ['Deployed', 'success'],
        'failed' => ['Failed', 'danger'],
        'rejected' => ['Rejected', 'gray'],
        'cancelled' => ['Cancelled', 'gray'],
        'rolled_back' => ['Rolled back', 'warning'],
    ];

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('component')->label('Update')->formatStateUsing(fn (string $state): string => UpdateRequest::COMPONENTS[$state] ?? $state)
                ->description(fn (UpdateRequest $record): ?string => $record->note)->wrap(),
            TextColumn::make('status')->badge()
                ->formatStateUsing(fn (string $state): string => self::STATUSES[$state][0] ?? $state)
                ->color(fn (string $state): string => self::STATUSES[$state][1] ?? 'gray'),
            TextColumn::make('release')->placeholder('Chosen in Fleet')->visibleFrom('md'),
            TextColumn::make('detail')->label('Outcome')->limit(60)->tooltip(fn (UpdateRequest $record): ?string => strlen((string) $record->detail) > 60 ? $record->detail : null)
                ->placeholder(fn (?UpdateRequest $record): string => in_array($record?->status, UpdateRequest::OPEN, true) && $record->status !== 'failed' ? 'None yet' : 'No details')->visibleFrom('md'),
            TextColumn::make('created_at')->label('Requested')->since()->dateTimeTooltip()->visibleFrom('md'),
        ])->defaultSort('created_at', 'desc')
            ->recordActions([
                Action::make('deployment')->label('Deployment')->icon('phosphor-list-checks')->color('gray')->iconButton()
                    ->visible(fn (UpdateRequest $record): bool => $record->release !== null)
                    ->extraAttributes(['data-testid' => 'update-row-deployment'])
                    ->slideOver()->modalWidth('2xl')->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->schema(fn (UpdateRequest $record): array => [
                        TextEntry::make('release')->label('Platform release')->state($record->release),
                        TextEntry::make('image')->state($record->image)->placeholder('Not reported')->copyable()->extraAttributes(['class' => 'cdn-code break-all']),
                        TextEntry::make('manifest')->label('Signed manifest SHA-256')->state($record->manifest_sha256)->placeholder('Not reported')->copyable()->extraAttributes(['class' => 'cdn-code break-all']),
                        TextEntry::make('hosts')->label('Hosts')->listWithLineBreaks()->placeholder('Not reported yet')
                            ->state(collect($record->hosts ?? [])->map(fn (string $result, string $host): string => $host.': '.str_replace('_', ' ', $result))->values()->all()),
                    ]),
                Action::make('cancel')->label(fn (UpdateRequest $record): string => $record->status === 'failed' ? 'Dismiss' : 'Cancel')
                    ->icon('phosphor-x')->color('gray')->iconButton()
                    ->visible(fn (UpdateRequest $record): bool => $record->canBecome('cancelled'))
                    ->requiresConfirmation()
                    ->modalDescription('Fleet will no longer offer this request. Nothing that is already deployed changes.')
                    ->extraAttributes(['data-testid' => 'update-row-cancel'])
                    ->action(function (UpdateRequest $record): void {
                        if ($record->transition('cancelled', [], auth()->user(), request()->ip())) {
                            Notification::make()->success()->title('Update request cancelled')->send();
                        } else {
                            Notification::make()->warning()->title('Fleet is already deploying this request')->send();
                        }
                    }),
            ])
            ->emptyStateIcon('phosphor-shield-check')
            ->emptyStateHeading('No update requests')
            ->emptyStateDescription('Request an update here. An operator reviews it and deploys it with Fleet.')
            ->poll('10s');
    }

    public static function getPages(): array
    {
        return ['index' => ListUpdateRequests::route('/')];
    }
}
