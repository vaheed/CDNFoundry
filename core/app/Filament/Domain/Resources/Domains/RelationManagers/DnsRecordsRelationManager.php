<?php

namespace App\Filament\Domain\Resources\Domains\RelationManagers;

use App\Enums\DomainLifecycleState;
use App\Filament\Domain\Resources\Domains\RelationManagers\Concerns\SyncsDomainPage;
use App\Jobs\EnsureManagedCertificates;
use App\Jobs\ReconcileDnsZone;
use App\Jobs\ReconcileEdgeDomain;
use App\Models\AuditLog;
use App\Models\DnsCluster;
use App\Models\DnsRecord;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\Operation;
use App\Models\PlatformDnsSetting;
use App\Support\DnsRecordData;
use App\Support\DnsZoneValidator;
use App\Support\EdgeRoutingCompiler;
use App\Support\FilamentHelp;
use App\Support\GeoDnsConfig;
use App\Support\GeoIpClassifier;
use App\Support\GeoVocabulary;
use App\Support\OriginHealth;
use App\Support\OriginMonitoring;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DnsRecordsRelationManager extends RelationManager
{
    use SyncsDomainPage;

    protected static string $relationship = 'dnsRecords';

    protected static ?string $modelLabel = 'DNS record';

    /** Example values shown as placeholders, one per record type. */
    private const CONTENT_EXAMPLES = [
        'A' => '192.0.2.10',
        'AAAA' => '2001:db8::10',
        'CNAME' => 'target.example.net.',
        'MX' => 'mail.example.net.',
        'TXT' => 'v=spf1 include:example.net ~all',
        'NS' => 'ns1.example.net.',
        'CAA' => '0 issue "letsencrypt.org"',
        'SRV' => 'sip.example.net.',
        'PTR' => 'host.example.net.',
    ];

    /** What the value field expects, one line per record type. */
    private const CONTENT_HELP = [
        'A' => 'One IPv4 address.',
        'AAAA' => 'One IPv6 address.',
        'CNAME' => 'The hostname this name points to. End it with a dot for a fully qualified name.',
        'MX' => 'The mail server hostname. Set its priority below; lower numbers are tried first.',
        'TXT' => 'Free text up to 4096 characters, for example SPF, DKIM, or a verification code.',
        'NS' => 'The nameserver hostname for a delegated subdomain.',
        'CAA' => 'Flags, tag, and value: which certificate authority may issue for this name.',
        'SRV' => 'The target hostname. Set priority, weight, and port below.',
        'PTR' => 'The hostname for this reverse address.',
    ];

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return number_format($ownerRecord->dnsRecords()->count());
    }

    protected static ?string $title = 'DNS records';

    private bool $desiredRoutingTargetResolved = false;

    private ?string $desiredRoutingTarget = null;

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                Select::make('type')->options(function (): array {
                    $types = collect(DnsRecordData::TYPES)
                        ->reject(fn (string $type): bool => $type === 'NS' && auth()->user()?->isAdmin() !== true)
                        ->reject(fn (string $type): bool => $type === 'PTR' && ! str_ends_with($this->getOwnerRecord()->name, '.in-addr.arpa') && ! str_ends_with($this->getOwnerRecord()->name, '.ip6.arpa'));

                    return $types->mapWithKeys(fn (string $type): array => [$type => $type])->all();
                })->required()->live()->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                    if (! in_array($state, ['A', 'AAAA', 'CNAME'], true) && $get('mode') === 'proxied') {
                        $set('mode', 'dns_only');
                    }
                }),
                Select::make('mode')
                    ->label(FilamentHelp::label('Mode', 'Geo-DNS answers directly. Proxied records send traffic through the domain\'s assigned service pool: the apex publishes managed A/AAAA answers, while subdomains publish a pool-specific CNAME.'))
                    ->options(function (Get $get): array {
                        $options = ['dns_only' => 'DNS only'];
                        if (! ($this->getOwnerRecord() instanceof Domain && $this->getOwnerRecord()->isVerified())) {
                            return $options;
                        }
                        if (in_array($get('type'), GeoDnsConfig::SUPPORTED_TYPES, true)) {
                            $options['geo_dns'] = 'Geo-DNS';
                        }
                        if (in_array($get('type'), ['A', 'AAAA', 'CNAME'], true)) {
                            $options['proxied'] = 'Proxied';
                        }

                        return $options;
                    })
                    ->default('dns_only')->required()->live()
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                        if ($state !== 'proxied') {
                            return;
                        }
                        $hostname = $this->ownerHostname((string) $get('name'));
                        if (blank($get('origin.host_header'))) {
                            $set('origin.host_header', $hostname);
                        }
                        if (blank($get('origin.sni'))) {
                            $set('origin.sni', $hostname);
                        }
                    }),
            ]),
            TextInput::make('name')
                ->label('Name')->placeholder('@ or www')
                ->helperText(fn (Get $get): ?string => $this->recordNameHelp($get))
                ->required()->default('@')->maxLength(253)->live(onBlur: true)
                ->afterStateUpdated(function (?string $state, ?string $old, Get $get, Set $set): void {
                    $hostname = $this->ownerHostname((string) $state);
                    $oldHostname = $this->ownerHostname((string) $old);
                    if (blank($get('origin.host_header')) || $get('origin.host_header') === $oldHostname) {
                        $set('origin.host_header', $hostname);
                    }
                    if (blank($get('origin.sni')) || $get('origin.sni') === $oldHostname) {
                        $set('origin.sni', $hostname);
                    }
                }),
            TextInput::make('content')->label('Value')->required(fn ($get): bool => $get('mode') === 'dns_only')->maxLength(4096)
                ->placeholder(fn (Get $get): string => self::CONTENT_EXAMPLES[$get('type')] ?? '')
                ->helperText(fn (Get $get): ?string => self::CONTENT_HELP[$get('type')] ?? null)
                ->visible(fn ($get): bool => $get('mode') === 'dns_only'),
            Grid::make(['default' => 2, 'sm' => 4])->schema([
                TextInput::make('ttl')->label('TTL (seconds)')->numeric()->required()->default(300)->minValue(30)->maxValue(2147483647),
                TextInput::make('priority')->numeric()->default(0)->minValue(0)->maxValue(65535)->visible(fn ($get): bool => in_array($get('type'), ['MX', 'SRV'], true)),
                TextInput::make('weight')->numeric()->default(0)->minValue(0)->maxValue(65535)->visible(fn ($get): bool => $get('type') === 'SRV'),
                TextInput::make('port')->numeric()->default(0)->minValue(0)->maxValue(65535)->visible(fn ($get): bool => $get('type') === 'SRV'),
            ]),
            Section::make('Geo-DNS routing')->compact()->visible(fn ($get): bool => $get('mode') === 'geo_dns')->schema([
                TagsInput::make('geo_default')->label('Default answers')
                    ->placeholder(fn (Get $get): string => 'Add an answer such as '.(self::CONTENT_EXAMPLES[$get('type')] ?? 'a value').', then press Enter')
                    ->helperText('Answers for visitors that no country or continent override matches.')
                    ->visible(fn ($get): bool => $get('mode') === 'geo_dns')
                    ->required(fn ($get): bool => $get('mode') === 'geo_dns')
                    ->nestedRecursiveRules(['string', 'max:4096']),
                Repeater::make('geo_countries')->label('Country overrides')->maxItems(GeoDnsConfig::MAX_COUNTRIES)
                    ->visible(fn ($get): bool => $get('mode') === 'geo_dns')->schema([
                        Select::make('code')->label('Country')->options(GeoVocabulary::countryOptions())->searchable()->required()->placeholder('Search by name or code')->extraInputAttributes(['aria-label' => 'Country']),
                        TagsInput::make('targets')->label('Answers')->placeholder('Add an answer, then press Enter')->extraInputAttributes(['aria-label' => 'Answers'])->required()->nestedRecursiveRules(['string', 'max:4096']),
                    ])->table([
                        TableColumn::make('Country'),
                        TableColumn::make('Answers'),
                    ])->compact()->addActionLabel('Add country override'),
                Repeater::make('geo_continents')->label(FilamentHelp::label('Continent overrides', 'Country overrides win over continent overrides. Each answer set is limited to 8 type-valid values.'))->maxItems(GeoDnsConfig::MAX_CONTINENTS)
                    ->visible(fn ($get): bool => $get('mode') === 'geo_dns')->schema([
                        Select::make('code')->label('Continent')->options(GeoVocabulary::continentOptions())->required()->placeholder('Choose a continent')->extraInputAttributes(['aria-label' => 'Continent']),
                        TagsInput::make('targets')->label('Answers')->placeholder('Add an answer, then press Enter')->extraInputAttributes(['aria-label' => 'Answers'])->required()->nestedRecursiveRules(['string', 'max:4096']),
                    ])->table([
                        TableColumn::make('Continent'),
                        TableColumn::make('Answers'),
                    ])->compact()->addActionLabel('Add continent override'),
            ]),
            Section::make('Origin')->compact()->visible(fn ($get): bool => $get('mode') === 'proxied')->schema([
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    TextInput::make('origin.host')->label('Origin server')->placeholder('origin.example.com or 203.0.113.20')
                        ->helperText('The server that holds your site. For shared hosting, use its hostname or dedicated IP. Never an address that points back to this CDN.')->required(fn ($get): bool => $get('mode') === 'proxied')->visible(fn ($get): bool => $get('mode') === 'proxied'),
                    Select::make('origin.scheme')->options(['https' => 'HTTPS', 'http' => 'HTTP'])->default('https')->live()->required(fn ($get): bool => $get('mode') === 'proxied')->visible(fn ($get): bool => $get('mode') === 'proxied')
                        ->afterStateUpdated(function (?string $state, Get $get, Set $set): void {
                            if ($state === 'https') {
                                $set('origin.port', 443);
                                $set('origin.verify_tls', false);
                                if (blank($get('origin.sni'))) {
                                    $set('origin.sni', $this->ownerHostname((string) $get('name')));
                                }
                            } elseif ($state === 'http') {
                                $set('origin.port', 80);
                                $set('origin.verify_tls', false);
                                $set('origin.sni', null);
                            }
                        }),
                    TextInput::make('origin.port')->label(FilamentHelp::label('Origin port', 'Managed by the scheme: HTTP uses 80 and HTTPS uses 443. Advanced custom ports remain available through the API.'))->numeric()->default(443)->disabled()->dehydrated()
                        ->required(fn ($get): bool => $get('mode') === 'proxied')->visible(fn ($get): bool => $get('mode') === 'proxied'),
                    TextInput::make('origin.host_header')->label('Host header')->placeholder('www.example.com')->helperText('The site name the origin expects. Usually the record name.')->required(fn ($get): bool => $get('mode') === 'proxied')->visible(fn ($get): bool => $get('mode') === 'proxied'),
                    TextInput::make('origin.sni')->label('TLS server name (SNI)')->placeholder('www.example.com')->required(fn ($get): bool => $get('mode') === 'proxied' && $get('origin.scheme') === 'https' && (bool) $get('origin.verify_tls'))
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && $get('origin.scheme') === 'https'),
                ]),
                Toggle::make('origin.verify_tls')->label('Verify origin TLS')->default(false)
                    ->helperText('Off by default. Without verification the connection is encrypted but the origin is not authenticated, so a network attacker between the edge and your server can impersonate or intercept it. Turn it on when the origin has a trusted certificate for the server name below.')
                    ->visible(fn ($get): bool => $get('mode') === 'proxied' && $get('origin.scheme') === 'https'),
                Toggle::make('origin.websocket')->label('Allow WebSocket upgrade')->default(false)->visible(fn ($get): bool => $get('mode') === 'proxied'),
                Grid::make(['default' => 1, 'sm' => 3])->schema([
                    TextInput::make('origin.connect_timeout_ms')->label('Connect timeout (ms)')->numeric()->default(2000)->minValue(100)->maxValue(10000)->visible(fn ($get): bool => $get('mode') === 'proxied'),
                    TextInput::make('origin.response_timeout_ms')->label('Response timeout (ms)')->numeric()->default(30000)->minValue(500)->maxValue(60000)->visible(fn ($get): bool => $get('mode') === 'proxied'),
                    TextInput::make('origin.retry_count')->label('Retries')->numeric()->default(1)->minValue(0)->maxValue(2)->visible(fn ($get): bool => $get('mode') === 'proxied'),
                ]),
            ]),
            Section::make('Health check')->compact()->collapsed()->visible(fn ($get): bool => $get('mode') === 'proxied')->schema([
                Toggle::make('origin.health_check.enabled')->label('Enable scheduled origin health check')->default(false)->visible(fn ($get): bool => $get('mode') === 'proxied'),
                TextInput::make('origin.health_check.path')->label('Health-check path')->placeholder('/healthz')->default('/')->maxLength(1024)->visible(fn ($get): bool => $get('mode') === 'proxied' && $get('origin.health_check.enabled')),
                TextInput::make('origin.health_check.interval_seconds')->label('Health-check interval (seconds)')->numeric()->default(600)->minValue(60)->maxValue(86400)->visible(fn ($get): bool => $get('mode') === 'proxied' && $get('origin.health_check.enabled')),
            ]),
            Section::make('Backup origin')->compact()->collapsed()->visible(fn ($get): bool => $get('mode') === 'proxied')->schema([
                Toggle::make('origin.backup_enabled')->label('Enable backup origin')->default(false)->live()->visible(fn ($get): bool => $get('mode') === 'proxied'),
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    TextInput::make('origin.backup.host')->label('Backup server hostname or IP')->required(fn ($get): bool => (bool) $get('origin.backup_enabled'))
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                    Select::make('origin.backup.scheme')->label('Backup scheme')->options(['https' => 'HTTPS', 'http' => 'HTTP'])->default('https')->live()
                        ->required(fn ($get): bool => (bool) $get('origin.backup_enabled'))->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled'))
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            $set('origin.backup.port', $state === 'http' ? 80 : 443);
                            $set('origin.backup.verify_tls', false);
                            if ($state === 'http') {
                                $set('origin.backup.sni', null);
                            }
                        }),
                    TextInput::make('origin.backup.port')->label('Backup port')->numeric()->default(443)->disabled()->dehydrated()
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                    TextInput::make('origin.backup.host_header')->label('Backup Host header')->required(fn ($get): bool => (bool) $get('origin.backup_enabled'))
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                    TextInput::make('origin.backup.sni')->label('Backup TLS SNI')
                        ->required(fn ($get): bool => (bool) $get('origin.backup_enabled') && $get('origin.backup.scheme') === 'https' && (bool) $get('origin.backup.verify_tls'))
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled') && $get('origin.backup.scheme') === 'https'),
                    Toggle::make('origin.backup.verify_tls')->label('Verify backup TLS')->default(false)
                        ->helperText('Off by default: encrypted, but the backup origin is not authenticated.')
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled') && $get('origin.backup.scheme') === 'https'),
                    TextInput::make('origin.backup.connect_timeout_ms')->label('Backup connect timeout (ms)')->numeric()->default(2000)->minValue(100)->maxValue(10000)
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                    TextInput::make('origin.backup.response_timeout_ms')->label('Backup response timeout (ms)')->numeric()->default(30000)->minValue(500)->maxValue(60000)
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                    TextInput::make('origin.failover.failure_threshold')->label('Failures before failover')->numeric()->default(3)->minValue(1)->maxValue(20)
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                    TextInput::make('origin.failover.recovery_threshold')->label('Successes before failback')->numeric()->default(2)->minValue(1)->maxValue(20)
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                    TextInput::make('origin.failover.hold_down_seconds')->label('Minimum backup hold-down (seconds)')->numeric()->default(30)->minValue(5)->maxValue(3600)
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                    TextInput::make('origin.failover.failback_delay_seconds')->label('Primary failback delay (seconds)')->numeric()->default(60)->minValue(5)->maxValue(86400)
                        ->visible(fn ($get): bool => $get('mode') === 'proxied' && (bool) $get('origin.backup_enabled')),
                ]),
            ]),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('type')->badge()->color('gray')->sortable(),
            TextColumn::make('name')->searchable()->sortable()
                ->formatStateUsing(fn (string $state): string => $this->relativeName($state))
                ->limit(40)->tooltip(fn (TextColumn $column): ?string => strlen((string) $column->getRecord()->name) > 40 ? $column->getRecord()->name : null),
            TextColumn::make('content')->limit(48)->searchable()
                ->tooltip(fn (TextColumn $column): ?string => strlen((string) $column->getRecord()->content) > 48 ? $column->getRecord()->content : null),
            TextColumn::make('ttl')->label('TTL')->sortable()->alignEnd(),
            TextColumn::make('mode')->label('Proxy status')
                ->formatStateUsing(fn (string $state): string => match ($state) {
                    'proxied' => 'Proxied',
                    'geo_dns' => 'Geo DNS',
                    default => 'DNS only',
                })
                ->badge()
                ->color(fn (string $state): string => $state === 'proxied' ? 'info' : 'gray'),
            TextColumn::make('origin_health.status')->label('Origin')
                ->extraAttributes(['data-testid' => 'origin-health-open'])
                ->action(Action::make('originHealth')->label('Origin health')
                    ->visible(fn (DnsRecord $record): bool => $record->mode === 'proxied')
                    ->authorize(fn (DnsRecord $record): bool => auth()->user()?->can('view', $record->domain) === true)
                    ->slideOver()->modalWidth(Width::TwoExtraLarge)->modalHeading('Origin health')
                    ->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->modalContent(fn (DnsRecord $record) => view('filament.domain.origin-health', ['health' => OriginHealth::summarize($record)])))
                ->state(fn (DnsRecord $record): ?string => $record->mode === 'proxied' ? OriginHealth::summarize($record)['state'] : null)
                ->badge()->formatStateUsing(fn ($state): string => $state === 'disabled' ? 'Health check disabled' : ucfirst((string) ($state instanceof \BackedEnum ? $state->value : $state)))
                ->color(fn (?string $state): string => match ($state) {
                    'healthy' => 'success',
                    'unhealthy' => 'danger',
                    'degraded' => 'warning',
                    default => 'gray',
                }),
            TextColumn::make('desired_route')->label('DNS route')
                ->state(fn (DnsRecord $record): ?string => $this->desiredRoute($record))
                ->placeholder('Direct DNS answer')->wrap()
                ->toggleable(isToggledHiddenByDefault: true),
        ])->headerActions([
            CreateAction::make()->label('Add record')->createAnother(false)->slideOver()->modalWidth(Width::TwoExtraLarge)->using(function (array $data): DnsRecord {
                return $this->createRecord($data);
            }),
        ])->recordActions([
            EditAction::make()->iconButton()->slideOver()->modalWidth(Width::TwoExtraLarge)->mutateRecordDataUsing(fn (array $data, DnsRecord $record): array => $this->hydrateOriginForm($this->hydrateGeoForm($data, $record), $record))
                ->visible(fn (DnsRecord $record): bool => $record->type !== 'NS' || auth()->user()?->isAdmin() === true)->using(function (DnsRecord $record, array $data): DnsRecord {
                    return $this->updateRecord($record, $data);
                }),
            Action::make('testOrigin')->label('Test origin')->icon('phosphor-pulse')
                ->visible(fn (DnsRecord $record): bool => $record->mode === 'proxied')
                ->disabled(fn (): bool => $this->originTestingUnavailableReason() !== null)
                ->tooltip(fn (): ?string => $this->originTestingUnavailableReason())
                ->action(function (DnsRecord $record): void {
                    $operation = $record->requestOriginTest(auth()->user());
                    Notification::make()->info()->title('Origin test queued')->body("Operation {$operation->id} will run on qualified edges.")->send();
                }),
            Action::make('testBackupOrigin')->label('Test backup')->icon('phosphor-pulse')
                ->visible(fn (DnsRecord $record): bool => $record->mode === 'proxied' && is_array($record->origin['backup'] ?? null))
                ->disabled(fn (): bool => $this->originTestingUnavailableReason() !== null)
                ->tooltip(fn (): ?string => $this->originTestingUnavailableReason())
                ->action(function (DnsRecord $record): void {
                    $operation = $record->requestOriginTest(auth()->user(), 'backup');
                    Notification::make()->info()->title('Backup origin test queued')->body("Operation {$operation->id} will run on qualified edges.")->send();
                }),
            Action::make('previewGeo')->icon('phosphor-eye')->label('Preview')->visible(fn (DnsRecord $record): bool => $record->mode === 'geo_dns')
                ->slideOver()->modalHeading('Geo-DNS preview')->modalSubmitActionLabel('Preview route')
                ->schema([TextInput::make('ip')->label('IP address')->ip()->required()])
                ->action(function (DnsRecord $record, array $data): void {
                    $geo = app(GeoIpClassifier::class)->classify($data['ip']);
                    $targets = GeoDnsConfig::select($record->geo_config, $geo['country'], $geo['continent']);
                    $location = match (true) {
                        $geo['source'] === 'unknown' => 'Geo-IP data is unavailable. Default answers',
                        $geo['country'] === null && $geo['continent'] === null => 'No location was found for this IP. Default answers',
                        default => sprintf('%s / %s', $geo['country'] ?? 'unknown', $geo['continent'] ?? 'unknown'),
                    };
                    Notification::make()->info()->title('Geo-DNS preview')
                        ->body(sprintf('%s: %s. Runtime uses trusted ECS, otherwise the recursive resolver.', $location, implode(', ', $targets)))->send();
                }),
            DeleteAction::make()->iconButton()->visible(fn (DnsRecord $record): bool => $record->type !== 'NS' || auth()->user()?->isAdmin() === true)->using(function (DnsRecord $record): bool {
                return $this->deleteRecord($record);
            }),
        ])->toolbarActions([
            BulkActionGroup::make([
                BulkAction::make('delete')->icon('phosphor-trash')->label('Delete selected')->color('danger')->requiresConfirmation()->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records): void {
                        abort_if(
                            auth()->user()?->isAdmin() !== true && $records->contains(fn (DnsRecord $record): bool => $record->type === 'NS'),
                            403,
                            'Only administrators can manage delegated NS records.',
                        );
                        $domain = $this->getOwnerRecord();
                        DB::transaction(function () use ($domain, $records): void {
                            $locked = Domain::query()->lockForUpdate()->findOrFail($domain->id);
                            $ids = $records->pluck('id');
                            $deleted = $locked->dnsRecords()->whereIn('id', $ids)->delete();
                            if ($deleted > 0) {
                                $locked->forceFill(['revision' => $locked->revision + 1])->save();
                                AuditLog::record(auth()->user(), 'dns.records_bulk_deleted', $locked, ['revision' => $locked->revision, 'records' => $deleted], request()->ip());
                            }
                        });
                        $this->reconcileIfActive($domain->refresh());
                    }),
            ]),
        ])->defaultSort('id');
    }

    /** Shows a record name relative to its zone: the apex is "@", and "www.example.com" in example.com is "www". */
    private function relativeName(string $name): string
    {
        $zone = $this->getOwnerRecord()->name;

        return match (true) {
            $name === $zone || $name === '@' => '@',
            str_ends_with($name, '.'.$zone) => substr($name, 0, -strlen('.'.$zone)),
            default => $name,
        };
    }

    private function originTestingUnavailableReason(): ?string
    {
        $domain = $this->getOwnerRecord();

        if ($domain->lifecycle_state !== DomainLifecycleState::Active
            || $domain->nameservers_verified_at === null || $domain->disabled_at !== null) {
            return 'Requires an active, verified domain.';
        }

        return OriginMonitoring::manualAllowed() ? null : 'Manual origin tests are disabled by the platform.';
    }

    private function createRecord(array $input): DnsRecord
    {
        $input = $this->normalizeGeoForm($input);
        $input = $this->normalizeOriginForm($input);
        $domain = $this->getOwnerRecord();
        $record = DB::transaction(function () use ($domain, $input): DnsRecord {
            $locked = Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $data = $this->validateRecordForForm($input, $locked->name, $locked->isVerified());
            abort_if($data['type'] === 'NS' && auth()->user()?->isAdmin() !== true, 403, 'Only administrators can manage delegated NS records.');
            $rows = $locked->dnsRecords()->lockForUpdate()->get()->map(fn (DnsRecord $item): array => $this->row($item))->push($data);
            $this->assertZoneValidForForm($rows, $locked->name);
            $record = $locked->dnsRecords()->create($data);
            $this->changed($locked, 'dns.record_created', $record);

            return $record;
        });
        $this->reconcileIfActive($domain->refresh());
        $this->notifyRecordSaved($record, 'created');

        return $record;
    }

    private function updateRecord(DnsRecord $record, array $input): DnsRecord
    {
        $input = $this->normalizeGeoForm($input);
        $input = $this->normalizeOriginForm($input);
        abort_if($record->type === 'NS' && auth()->user()?->isAdmin() !== true, 403, 'Only administrators can manage delegated NS records.');
        $domain = $this->getOwnerRecord();
        DB::transaction(function () use ($domain, $record, $input): void {
            $locked = Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $data = $this->validateRecordForForm($input, $locked->name, $locked->isVerified());
            abort_if($data['type'] === 'NS' && auth()->user()?->isAdmin() !== true, 403, 'Only administrators can manage delegated NS records.');
            $rows = $locked->dnsRecords()->lockForUpdate()->whereKeyNot($record->id)->get()->map(fn (DnsRecord $item): array => $this->row($item))->push($data);
            $this->assertZoneValidForForm($rows, $locked->name);
            $record->update($data);
            $this->changed($locked, 'dns.record_updated', $record);
        });
        $this->reconcileIfActive($domain->refresh());
        $this->notifyRecordSaved($record->refresh(), 'updated');

        return $record->refresh();
    }

    private function deleteRecord(DnsRecord $record): bool
    {
        abort_if($record->type === 'NS' && auth()->user()?->isAdmin() !== true, 403, 'Only administrators can manage delegated NS records.');
        $domain = $this->getOwnerRecord();
        DB::transaction(function () use ($domain, $record): void {
            $locked = Domain::query()->lockForUpdate()->findOrFail($domain->id);
            $record->delete();
            $this->changed($locked, 'dns.record_deleted', $record);
        });
        $this->reconcileIfActive($domain->refresh());

        return true;
    }

    private function changed(Domain $domain, string $action, DnsRecord $record): void
    {
        $domain->forceFill(['revision' => $domain->revision + 1])->save();
        AuditLog::record(auth()->user(), $action, $record, ['domain_id' => $domain->id, 'revision' => $domain->revision], request()->ip());
    }

    private function reconcileIfActive(Domain $domain): void
    {
        Operation::coalesceDomain('edge.domain_reconcile', $domain->id, auth()->id());
        ReconcileEdgeDomain::dispatch($domain->id)->afterCommit();
        EnsureManagedCertificates::dispatch($domain->id)->afterCommit();
        if ($domain->lifecycle_state === DomainLifecycleState::Active && DnsCluster::query()->where('enabled', true)->exists()) {
            ReconcileDnsZone::dispatch($domain->id)->afterCommit();
        }
    }

    private function row(DnsRecord $record): array
    {
        return $record->only(['type', 'name', 'content', 'content_hash', 'ttl', 'priority', 'weight', 'port', 'mode', 'origin']);
    }

    private function normalizeGeoForm(array $input): array
    {
        if (($input['mode'] ?? 'dns_only') !== 'geo_dns') {
            unset($input['geo_default'], $input['geo_countries'], $input['geo_continents']);

            return $input;
        }
        foreach (['geo_countries', 'geo_continents'] as $field) {
            if (collect($input[$field] ?? [])->pluck('code')->duplicates()->isNotEmpty()) {
                throw $this->formValidationException([$field => 'Geographic override codes cannot be duplicated.']);
            }
        }
        $map = fn (string $field): array => collect($input[$field] ?? [])->mapWithKeys(fn (array $row): array => [$row['code'] => $row['targets']])->all();
        $input['geo'] = ['default' => $input['geo_default'] ?? [], 'countries' => $map('geo_countries'), 'continents' => $map('geo_continents')];
        unset($input['geo_default'], $input['geo_countries'], $input['geo_continents']);

        return $input;
    }

    private function ownerHostname(string $owner): string
    {
        try {
            return DnsRecordData::normalizeOwner($owner === '' ? '@' : $owner, $this->getOwnerRecord()->name);
        } catch (\InvalidArgumentException) {
            return $this->getOwnerRecord()->name;
        }
    }

    private function recordNameHelp(Get $get): ?string
    {
        if ($get('mode') === 'proxied') {
            return $this->ownerHostname((string) $get('name')) === $this->getOwnerRecord()->name
                ? 'Apex proxy: edit or remove any existing apex A, AAAA, or CNAME first. MX, TXT, CAA, and other non-routing apex records may remain.'
                : 'Subdomain proxy: this becomes a pool-specific CNAME and must be the only record at this hostname.';
        }

        return $get('type') === 'CNAME'
            ? 'A CNAME must be the only DNS record at this hostname. Use a new hostname if another record already exists there.'
            : null;
    }

    private function hydrateGeoForm(array $data, DnsRecord $record): array
    {
        if ($record->mode !== 'geo_dns') {
            return $data;
        }
        $data['geo_default'] = $record->geo_config['default'];
        $data['geo_countries'] = collect($record->geo_config['countries'])->map(fn (array $targets, string $code): array => compact('code', 'targets'))->values()->all();
        $data['geo_continents'] = collect($record->geo_config['continents'])->map(fn (array $targets, string $code): array => compact('code', 'targets'))->values()->all();

        return $data;
    }

    private function normalizeOriginForm(array $input): array
    {
        if (($input['mode'] ?? 'dns_only') !== 'proxied' || ! is_array($input['origin'] ?? null)) {
            return $input;
        }

        if (($input['origin']['scheme'] ?? 'https') === 'http') {
            $input['origin']['port'] = 80;
            $input['origin']['verify_tls'] = false;
            $input['origin']['sni'] = null;
        } else {
            $input['origin']['port'] = 443;
        }
        if (! (bool) data_get($input, 'origin.health_check.enabled', false)) {
            $input['origin']['health_check'] = null;
        } else {
            $input['origin']['health_check']['path'] = filled($input['origin']['health_check']['path'] ?? null) ? $input['origin']['health_check']['path'] : '/';
            $input['origin']['health_check']['interval_seconds'] = filled($input['origin']['health_check']['interval_seconds'] ?? null) ? $input['origin']['health_check']['interval_seconds'] : 600;
        }
        if (! (bool) data_get($input, 'origin.backup_enabled', false)) {
            $input['origin']['backup'] = null;
            $input['origin']['failover'] = null;
        } else {
            $backup = &$input['origin']['backup'];
            $backup['port'] = ($backup['scheme'] ?? 'https') === 'http' ? 80 : 443;
            $backup['verify_tls'] = ($backup['scheme'] ?? 'https') !== 'http' && (bool) ($backup['verify_tls'] ?? false);
            $backup['sni'] = ($backup['scheme'] ?? 'https') === 'http' ? null : ($backup['sni'] ?? null);
            $backup['retry_count'] = 0;
            $backup['websocket'] = (bool) ($input['origin']['websocket'] ?? false);
            $backup['health_check'] = null;
        }
        unset($input['origin']['backup_enabled']);

        return $input;
    }

    private function hydrateOriginForm(array $data, DnsRecord $record): array
    {
        if ($record->mode === 'proxied') {
            $data['origin']['backup_enabled'] = is_array($record->origin['backup'] ?? null);
        }

        return $data;
    }

    private function assertZoneValidForForm(Collection $rows, string $zone): void
    {
        try {
            DnsZoneValidator::assertValid($rows, $zone);
        } catch (ValidationException $exception) {
            $zoneErrors = $exception->errors()['records'] ?? null;
            if ($zoneErrors !== null) {
                throw $this->formValidationException(['name' => $zoneErrors]);
            }

            throw $exception;
        }
    }

    private function notifyRecordSaved(DnsRecord $record, string $verb): void
    {
        if ($record->mode !== 'proxied') {
            Notification::make()->success()->title("DNS record {$verb}")
                ->body('Desired state was saved and DNS reconciliation was queued when the domain is active.')->send();

            return;
        }

        $readyEdgeExists = Edge::query()->readyForTraffic()->exists();
        Notification::make()
            ->title($readyEdgeExists ? "Proxied record {$verb}" : 'Proxied desired state saved')
            ->body($readyEdgeExists
                ? 'The latest desired revision is queued for edge deployment.'
                : 'No ready edge is connected yet. The origin and proxy policy are safely stored in PostgreSQL and will deploy after an edge enrolls and reports a ready listener.')
            ->color($readyEdgeExists ? 'success' : 'warning')
            ->send();
    }

    private function desiredRoute(DnsRecord $record): ?string
    {
        if ($record->mode !== 'proxied') {
            return null;
        }
        $domain = $this->getOwnerRecord();
        $target = $this->desiredRoutingTarget();
        if ($target === null) {
            return 'Waiting for service-pool placement';
        }

        return $record->name === $domain->name ? "Managed A + AAAA via {$target}" : "CNAME → {$target}";
    }

    private function desiredRoutingTarget(): ?string
    {
        if ($this->desiredRoutingTargetResolved) {
            return $this->desiredRoutingTarget;
        }
        $this->desiredRoutingTargetResolved = true;
        $domain = $this->getOwnerRecord();
        $placement = $domain->edgePlacement()->with(['activePool', 'targetPool'])->first();
        $pool = $placement?->state === 'draining' ? $placement->targetPool : $placement?->activePool;
        $settings = PlatformDnsSetting::query()->find(1);
        if ($pool !== null && $settings !== null) {
            $this->desiredRoutingTarget = EdgeRoutingCompiler::poolHostname($settings, $pool);
        }

        return $this->desiredRoutingTarget;
    }

    private function validateRecordForForm(array $input, string $zone, bool $verified = true): array
    {
        try {
            return DnsRecordData::validate($input, $zone, $verified);
        } catch (ValidationException $exception) {
            $originFields = ['host', 'port', 'scheme', 'host_header', 'sni', 'verify_tls', 'connect_timeout_ms', 'response_timeout_ms', 'retry_count', 'websocket', 'health_check'];
            $messages = [];
            foreach ($exception->errors() as $field => $errors) {
                $root = explode('.', $field, 2)[0];
                $visibleField = match (true) {
                    in_array($root, $originFields, true) => 'origin.'.$field,
                    $root === 'default' => 'geo_default',
                    $root === 'countries' => 'geo_countries',
                    $root === 'continents' => 'geo_continents',
                    default => $field,
                };
                $messages[$visibleField] = $errors;
            }

            throw $this->formValidationException($messages);
        }
    }

    private function formValidationException(array $messages): ValidationException
    {
        $statePath = $this->getMountedActionSchema()?->getStatePath();
        if (blank($statePath)) {
            return ValidationException::withMessages($messages);
        }

        return ValidationException::withMessages(collect($messages)
            ->mapWithKeys(fn (mixed $errors, string $field): array => ["{$statePath}.{$field}" => $errors])
            ->all());
    }
}
