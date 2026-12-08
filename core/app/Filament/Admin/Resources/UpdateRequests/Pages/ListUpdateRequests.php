<?php

namespace App\Filament\Admin\Resources\UpdateRequests\Pages;

use App\Filament\Admin\Resources\UpdateRequests\UpdateRequestResource;
use App\Models\UpdateRequest;
use App\Support\FilamentHelp;
use App\Support\InstalledSecurityVersions;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Illuminate\Support\HtmlString;

class ListUpdateRequests extends ListRecords
{
    protected static string $resource = UpdateRequestResource::class;

    public function getSubheading(): string
    {
        return 'What the fleet runs, and updates you have asked an operator to deploy.';
    }

    public function content(Schema $schema): Schema
    {
        $installed = InstalledSecurityVersions::summary();
        $cells = $installed['managed_waf']['cells'];
        $scanner = $installed['upload_scanner'];
        $signatures = $scanner['oldest_signatures_at'] === null ? null : CarbonImmutable::parse($scanner['oldest_signatures_at']);
        $upstream = InstalledSecurityVersions::upstream($installed);
        $compatibility = InstalledSecurityVersions::compatibility($installed);
        $engine = $compatibility['upload_scanner']['minimum_engine'];

        return $schema->components([
            Section::make('Running now')->columns(['default' => 1, 'md' => 2, 'xl' => 4])->schema([
                TextEntry::make('platform')->label('Platform release')->state('v'.$installed['platform']),
                TextEntry::make('ruleset')->label('Managed WAF rules')->state(str_replace('owasp-crs/', 'OWASP CRS ', $installed['managed_waf']['ruleset']))
                    ->helperText(match (true) {
                        array_sum($cells) === 0 => 'No cell is assigned to a pool',
                        $cells['different'] > 0 => $cells['different'].' of '.array_sum($cells).' cells run other rules',
                        $cells['unreported'] > 0 => $cells['unreported'].' of '.array_sum($cells).' cells have not reported',
                        default => 'All '.array_sum($cells).' cells match',
                    }),
                TextEntry::make('scanner')->label('Upload scanner')->state($scanner['versions'] === [] ? null : 'ClamAV '.implode(', ', $scanner['versions']))
                    ->placeholder($scanner['edges'] === 0 ? 'Not offered' : 'Not reported')
                    ->helperText($scanner['edges'] === 0 ? null : $scanner['ready'].' of '.$scanner['edges'].' edges ready'),
                TextEntry::make('signatures')->label('Oldest virus signatures')->state($signatures)->since()->dateTimeTooltip()->placeholder('Not reported'),
            ]),
            Section::make('Newest upstream releases')
                ->description($upstream === [] ? 'Not checked yet. An operator runs cdnfoundry-fleet updates check.' : 'Checked by Fleet '.CarbonImmutable::parse(max(array_column($upstream, 'checked_at')))->diffForHumans().'.')
                ->columns(['default' => 1, 'md' => 3])->schema(array_map(fn (array $release): TextEntry => TextEntry::make($release['name'])->label($release['label'])
                ->state($release['version'])->url($release['source_url'], shouldOpenInNewTab: true)->icon('phosphor-arrow-square-out')->iconPosition(IconPosition::After)
                ->helperText(new HtmlString(e(match ($release['current']) {
                    true => 'The fleet runs this release',
                    false => 'Not what the fleet runs',
                    null => 'Cannot compare with the fleet',
                }.', published '.CarbonImmutable::parse($release['released_at'])->isoFormat('D MMM YYYY')).self::reference($release['reference']))), $upstream)),
            Section::make('What an update must match')->description('Each host checks this before it replaces a container, and stops the update otherwise.')
                ->columns(['default' => 1, 'md' => 2])->schema([
                    TextEntry::make('waf_compatibility')->label('Managed WAF')->listWithLineBreaks()->state([
                        'Built for platform v'.$compatibility['managed_waf']['platform'],
                        'Rules and engine no older than the ones running',
                        'Keeps all '.$compatibility['managed_waf']['tunable_rules'].' tunable rules and loads the cell configuration',
                    ]),
                    TextEntry::make('scanner_compatibility')->label('Upload scanner')->listWithLineBreaks()->state([
                        $engine === null ? 'An engine no older than the one running' : 'ClamAV '.$engine.' or newer',
                    ]),
                ]),
            EmbeddedTable::make(),
        ]);
    }

    /** The start of the upstream commit or image digest, in code type; the API gives it whole. */
    private static function reference(?string $reference): string
    {
        if ($reference === null) {
            return '';
        }
        [$label, $short] = str_starts_with($reference, 'sha256:') ? ['image', substr($reference, 0, 19)] : ['commit', substr($reference, 0, 12)];

        return ', '.$label.' <span class="cdn-code">'.e($short).'</span>';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('requestUpdate')->label('Request update')->icon('phosphor-plus')
                ->extraAttributes(['data-testid' => 'update-create-button'])
                ->modalDescription('This records the request. An operator reviews and deploys it with Fleet.')
                ->modalWidth('lg')
                ->modalSubmitActionLabel('Request update')
                ->schema([
                    Select::make('component')->label(FilamentHelp::label('Update', 'The security component to update. The platform itself is upgraded with Fleet.'))->options(UpdateRequest::COMPONENTS)->required()->default('managed_waf')->selectablePlaceholder(false),
                    TextInput::make('note')->label(FilamentHelp::label('Note for the operator', 'Shown in Fleet when the operator reviews the request.'))->maxLength(500)->placeholder('Rule update announced upstream'),
                ])
                ->action(function (array $data, Action $action): void {
                    if (UpdateRequest::open($data['component'], $data['note'] ?? null, auth()->user(), request()->ip()) === null) {
                        Notification::make()->warning()->title('This component already has an unfinished request')->send();
                        $action->halt();
                    }
                    Notification::make()->success()->title('Update requested')->body('Run cdnfoundry-fleet updates to deploy it.')->send();
                }),
        ];
    }
}
