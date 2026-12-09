<?php

namespace App\Filament\Shared\Pages;

use App\Exceptions\AnalyticsUnavailableException;
use App\Jobs\ExportRequestLogs;
use App\Models\Domain;
use App\Support\AnalyticsStore;
use App\Support\EdgeLogRow;
use App\Support\FilamentHelp;
use App\Support\GeoVocabulary;
use App\Support\LogFilters;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;
use Livewire\Attributes\Url;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Stored request events of a bounded window, with typed filters, an outcome chart that narrows the window, rows that open to
 * every field the viewer may see, and cursor paging. Both panels use this page; each subclass decides which domains and
 * fields the signed-in account may read. There is no live mode: log push delivers a stream.
 */
abstract class RequestLogsPage extends Page
{
    public const RANGES = ['15m' => 'Last 15 minutes', '1h' => 'Last hour', '6h' => 'Last 6 hours', '24h' => 'Last 24 hours', 'custom' => 'Custom times'];

    private const RANGE_SECONDS = ['15m' => 900, '1h' => 3600, '6h' => 21600, '24h' => 86400];

    /** Chart steps in seconds; the smallest that gives at most MAX_BARS bars is used. */
    private const STEPS = [1, 2, 5, 10, 30, 60, 120, 300, 600, 900, 1800, 3600];

    private const MAX_BARS = 30;

    private const RETENTION_DAYS = 7;

    private const TIME_FORMAT = 'Y-m-d H:i:s';

    protected static ?string $slug = 'logs';

    protected static ?string $title = 'Request logs';

    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-list-magnifying-glass';

    protected static ?string $navigationLabel = 'Request logs';

    protected static string|\UnitEnum|null $navigationGroup = 'Observe';

    protected static ?int $navigationSort = 11;

    protected string $view = 'filament.shared.pages.request-logs';

    #[Url(history: true)]
    public string $range = '1h';

    #[Url(history: true)]
    public ?string $from = null;

    #[Url(history: true)]
    public ?string $to = null;

    #[Url(history: true)]
    public ?string $domain = null;

    /** @var array<int, mixed> typed filters, the same shape the log APIs accept */
    #[Url(history: true)]
    public array $filters = [];

    /** @var array<int, string> the optional columns shown, kept for the session */
    #[Session]
    public array $columns = [];

    /** @var list<string> the cursor that opened each older page; empty on the newest page */
    #[Locked]
    public array $cursors = [];

    /** The cursor that opens the page older than the one shown. */
    #[Locked]
    public ?string $olderCursor = null;

    /** The end of a relative window, fixed until the query changes so that pages and the chart describe the same events. */
    #[Locked]
    public ?string $anchor = null;

    public static function canAccess(): bool
    {
        return parent::canAccess() && app(PlatformSettings::class)->requestLogsEnabled();
    }

    /** Whether the account may see edge, cell and other platform names. */
    abstract protected function internal(): bool;

    /** @return Builder<Domain> the domains this account may read */
    abstract protected function domainQuery(): Builder;

    /**
     * The scope of the selected domain, or of every readable domain when none is selected. A selection the account may not
     * read gives an empty list, which matches nothing.
     *
     * @return Domain|array<int, Domain>|null
     */
    abstract protected function logScope(): Domain|array|null;

    public function mount(): void
    {
        $this->anchor = CarbonImmutable::now('UTC')->toIso8601String();
        if ($this->columns === []) {
            $this->columns = array_keys(array_filter($this->availableColumns(), fn (array $column): bool => $column['default']));
        }
    }

    public function getSubheading(): ?string
    {
        return 'At most 24 hours at a time from the last 7 days. Client addresses are masked.';
    }

    public function updated(string $property): void
    {
        if (str($property)->before('.')->is(['range', 'from', 'to', 'domain', 'filters'])) {
            if ($property === 'range' && $this->range === 'custom' && ($this->from === null || $this->to === null)) {
                $end = $this->anchorTime();
                $this->from = $this->local($end->subHour());
                $this->to = $this->local($end);
            }
            $this->restart();
        }
    }

    public function refreshLogs(): void
    {
        $this->anchor = CarbonImmutable::now('UTC')->toIso8601String();
        $this->restart();
    }

    private function restart(): void
    {
        $this->cursors = [];
        $this->olderCursor = null;
    }

    public function older(): void
    {
        if ($this->olderCursor !== null) {
            $this->cursors[] = $this->olderCursor;
        }
    }

    public function newer(): void
    {
        array_pop($this->cursors);
    }

    public function removeFilter(int $index): void
    {
        unset($this->filters[$index]);
        $this->filters = array_values($this->filters);
        $this->restart();
    }

    public function clearFilters(): void
    {
        $this->filters = [];
        $this->restart();
    }

    /** Narrows the window to one chart bar. */
    public function narrow(int $bucket): void
    {
        $window = $this->window();
        if (is_string($window)) {
            return;
        }
        $step = $this->step($window);
        $start = CarbonImmutable::createFromTimestampUTC($bucket)->max($window['from']->startOfSecond());
        $end = CarbonImmutable::createFromTimestampUTC($bucket + $step)->min($window['to']->addSecond()->startOfSecond());
        if ($start->greaterThanOrEqualTo($end)) {
            return;
        }
        $this->range = 'custom';
        $this->from = $this->local($start);
        $this->to = $this->local($end);
        $this->restart();
    }

    public function queryForm(Schema $schema): Schema
    {
        $timezone = app(PlatformSettings::class)->displayTimezone();

        return $schema->components([
            Section::make()->compact()->columns(['default' => 1, 'md' => 2, 'xl' => 4])->extraAttributes(['data-testid' => 'logs-window'])->schema([
                Select::make('range')->label(FilamentHelp::label('Time range', 'One query reads at most 24 hours. Click a chart bar to narrow it.'))
                    ->options(self::RANGES)->selectablePlaceholder(false)->live(),
                Select::make('domain')->label(FilamentHelp::label('Domain', 'Show the requests of one domain only.'))
                    ->placeholder('All domains')->searchable()->native(false)->live()
                    ->options(fn (): array => $this->domainQuery()->orderBy('name')->limit(50)->pluck('name', 'domains.id')->all())
                    ->getSearchResultsUsing(fn (string $search): array => $this->domainQuery()->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')->orderBy('name')->limit(50)->pluck('name', 'domains.id')->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => $this->domainQuery()->whereKey((int) $value)->first()?->name),
                DateTimePicker::make('from')->label(FilamentHelp::label('From', "Start of the window, in {$timezone} time."))
                    ->live(onBlur: true)->visible(fn (Get $get): bool => $get('range') === 'custom'),
                DateTimePicker::make('to')->label(FilamentHelp::label('To', "End of the window, in {$timezone} time."))
                    ->live(onBlur: true)->visible(fn (Get $get): bool => $get('range') === 'custom'),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refreshLogs')->label('Refresh')->icon('phosphor-arrows-clockwise')->color('gray')
                ->extraAttributes(['data-testid' => 'logs-refresh'])->action(fn () => $this->refreshLogs()),
            $this->exportAction(),
            $this->addFilterAction(),
        ];
    }

    private function exportAction(): Action
    {
        return Action::make('exportLogs')->label('Export')->icon('phosphor-download-simple')->color('gray')
            ->extraAttributes(['data-testid' => 'logs-export'])
            ->modalHeading('Export request logs')->modalWidth(Width::Medium)->modalSubmitActionLabel('Start export')
            ->modalDescription('Exports the window and filters on this page, up to '.number_format(ExportRequestLogs::MAX_ROWS).' requests. Client addresses stay masked.')
            ->schema([
                Select::make('format')->label(FilamentHelp::label('Format', 'CSV opens in a spreadsheet. NDJSON holds one JSON object per line.'))
                    ->options(['csv' => 'CSV', 'ndjson' => 'NDJSON'])->default('csv')->selectablePlaceholder(false)->required(),
            ])
            ->action(function (array $data): void {
                $fail = fn (string $problem) => Notification::make()->danger()->title('The export did not start')->body($problem)->send();
                $window = $this->window();
                if (is_string($window)) {
                    $fail($window);

                    return;
                }
                $scope = $this->logScope();
                if ($scope === []) {
                    $fail('No domains are assigned to your account yet.');

                    return;
                }
                try {
                    $filters = LogFilters::parse(array_values($this->filters), 'requests', $this->internal());
                    ExportRequestLogs::request(
                        auth()->user(),
                        $scope === null ? null : array_map(fn (Domain $domain): int => $domain->id, is_array($scope) ? $scope : [$scope]),
                        $scope instanceof Domain ? $scope->id : null,
                        $window, $filters, $data['format'], $this->internal(), request()->ip(),
                    );
                } catch (ValidationException $exception) {
                    $fail(collect($exception->errors())->flatten()->first());

                    return;
                } catch (HttpException $exception) {
                    $fail($exception->getMessage());

                    return;
                }
                $this->dispatch('log-export-requested');
                Notification::make()->success()->title('Export started')->body('It appears under Exports when it is ready.')->send();
            });
    }

    private function addFilterAction(): Action
    {
        $fields = fn (): array => LogFilters::fields('requests', $this->internal());
        $field = fn (Get $get): ?array => $fields()[$get('field') ?? ''] ?? null;
        $chooses = fn (Get $get): bool => isset($field($get)['options']);
        // The same validation as the API, reported next to the value.
        $valid = fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
            try {
                LogFilters::parse([['field' => $get('field'), 'operator' => $get('operator'), 'value' => (string) $value]], 'requests', $this->internal());
            } catch (ValidationException $exception) {
                $fail(collect($exception->errors())->flatten()->first());
            }
        };

        return Action::make('addFilter')->label('Add filter')->icon('phosphor-funnel')
            ->extraAttributes(['data-testid' => 'logs-add-filter'])
            ->disabled(fn (): bool => count($this->filters) >= LogFilters::MAX_FILTERS)
            ->tooltip(fn (): ?string => count($this->filters) >= LogFilters::MAX_FILTERS ? 'At most '.LogFilters::MAX_FILTERS.' filters' : null)
            ->modalHeading('Add filter')->modalWidth(Width::Medium)->modalSubmitActionLabel('Add filter')
            ->schema([
                Select::make('field')->label(FilamentHelp::label('Field', 'What to compare, grouped by request, client, response, cache, origin and security.'))
                    ->placeholder('Choose a field')->required()->live()
                    ->options(fn (): array => collect(LogFilters::GROUPS)->mapWithKeys(fn (string $label, string $group): array => [$label => array_map(fn (array $item): string => $item['label'], array_filter($fields(), fn (array $item): bool => $item['group'] === $group))])->all())
                    ->afterStateUpdated(function (Set $set, ?string $state) use ($fields): void {
                        $set('operator', $fields()[$state ?? '']['operators'][0] ?? null);
                        $set('value', null);
                        $set('choice', null);
                    }),
                Select::make('operator')->label(FilamentHelp::label('Operator', 'How the field is compared with the value.'))
                    ->placeholder('Choose how to compare')->required()->selectablePlaceholder(false)
                    ->options(fn (Get $get): array => collect($field($get)['operators'] ?? [])->mapWithKeys(fn (string $operator): array => [$operator => LogFilters::OPERATORS[$operator]])->all()),
                TextInput::make('value')->label(FilamentHelp::label('Value', 'The value to compare with. Every filter must match.'))
                    ->required()->maxLength(LogFilters::MAX_VALUE)
                    ->placeholder(fn (Get $get): string => $field($get)['example'] ?? 'Choose a field first')
                    ->helperText(fn (Get $get): ?string => $field($get)['help'] ?? null)
                    ->visible(fn (Get $get): bool => ! $chooses($get))->rule($valid),
                Select::make('choice')->label(FilamentHelp::label('Value', 'The value to compare with. Every filter must match.'))
                    ->placeholder('Choose a value')->required()->native(false)->searchable()
                    ->options(fn (Get $get): array => $field($get)['options'] ?? [])
                    ->helperText(fn (Get $get): ?string => $field($get)['help'] ?? null)
                    ->visible($chooses),
            ])
            ->action(function (array $data): void {
                $filter = ['field' => $data['field'], 'operator' => $data['operator'], 'value' => (string) ($data['value'] ?? $data['choice'])];
                $parsed = LogFilters::parse([...$this->filters, $filter], 'requests', $this->internal());
                $this->filters = $parsed->toArray();
                $this->restart();
            });
    }

    /** @return array<string, array{label: string, default: bool, numeric?: bool}> */
    public function availableColumns(): array
    {
        $column = fn (string $label, bool $default = false, bool $numeric = false): array => compact('label', 'default', 'numeric');

        return [
            'status' => $column('Status', true),
            'outcome' => $column('Outcome', true),
            'cache' => $column('Cache'),
            'response_ms' => $column('Time (ms)', true, true),
            'origin_ms' => $column('Origin (ms)', false, true),
            'bytes' => $column('Bytes sent', false, true),
            'client' => $column('Client', true),
            'country' => $column('Country', true),
            'asn' => $column('ASN', false, true),
            'reason' => $column('Security reason'),
            'user_agent' => $column('User agent'),
            'request_id' => $column('Request ID'),
        ] + ($this->internal() ? ['edge' => $column('Edge'), 'cell' => $column('Cell')] : []);
    }

    /**
     * The bounded window to query, or why there is none.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable, raw: true}|string
     */
    private function window(): array|string
    {
        $now = CarbonImmutable::now('UTC');
        if (isset(self::RANGE_SECONDS[$this->range])) {
            $end = $this->anchorTime();

            return ['from' => $end->subSeconds(self::RANGE_SECONDS[$this->range]), 'to' => $end, 'raw' => true];
        }
        if ($this->range !== 'custom') {
            return 'Choose a time range.';
        }
        $timezone = app(PlatformSettings::class)->displayTimezone();
        try {
            if (blank($this->from) || blank($this->to)) {
                return 'Choose a start and end time.';
            }
            $from = CarbonImmutable::parse($this->from, $timezone)->utc();
            $to = CarbonImmutable::parse($this->to, $timezone)->utc();
        } catch (Throwable) {
            return 'Choose a start and end time.';
        }

        return match (true) {
            $from->greaterThanOrEqualTo($to) => 'The start must be before the end.',
            $from->diffInSeconds($to) > 86400 => 'Choose 24 hours or less.',
            $to->lessThan($now->subDays(self::RETENTION_DAYS)) => 'Request events are kept for 7 days. Choose a later window.',
            default => ['from' => $from, 'to' => $to->min($now->addMinute()), 'raw' => true],
        };
    }

    private function anchorTime(): CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($this->anchor ?? 'now', 'UTC')->utc()->min(CarbonImmutable::now('UTC'));
        } catch (Throwable) {
            return CarbonImmutable::now('UTC');
        }
    }

    private function local(CarbonImmutable $time): string
    {
        return $time->setTimezone(app(PlatformSettings::class)->displayTimezone())->format(self::TIME_FORMAT);
    }

    private function step(array $window): int
    {
        $seconds = $window['to']->getTimestamp() - $window['from']->getTimestamp();

        return collect(self::STEPS)->first(fn (int $step): bool => $seconds / $step <= self::MAX_BARS) ?? 3600;
    }

    protected function getViewData(): array
    {
        $fields = LogFilters::fields('requests', $this->internal());
        $data = [
            'chips' => $this->chips($fields), 'problem' => null, 'chart' => null, 'rows' => [], 'state' => 'no_data',
            'available' => $this->availableColumns(), 'shown' => [], 'note' => null,
        ];
        $data['shown'] = array_intersect_key($data['available'], array_flip($this->columns));
        try {
            $filters = LogFilters::parse(array_values($this->filters), 'requests', $this->internal());
        } catch (ValidationException $exception) {
            return [...$data, 'state' => 'invalid', 'problem' => collect($exception->errors())->flatten()->first()];
        }
        $window = $this->window();
        if (is_string($window)) {
            return [...$data, 'state' => 'invalid', 'problem' => $window];
        }
        $scope = $this->logScope();
        if ($scope === []) {
            return [...$data, 'note' => $this->domain === null ? 'No domains are assigned to your account yet.' : null];
        }
        if (is_array($scope) && count($scope) >= AnalyticsStore::MAX_SCOPE_DOMAINS && $this->domainQuery()->count() > count($scope)) {
            $data['note'] = 'Showing your first '.AnalyticsStore::MAX_SCOPE_DOMAINS.' domains. Choose a domain to see another.';
        }
        $store = app(AnalyticsStore::class)->withinWidgetBudget();
        try {
            $data['chart'] = $this->chart($store, $scope, $window, $filters);
        } catch (AnalyticsUnavailableException) {
            $data['chart'] = ['state' => 'unavailable'];
        }
        try {
            $result = $store->logEvents($scope, $window, $filters, end($this->cursors) ?: null, $this->internal());
        } catch (AnalyticsUnavailableException) {
            $this->olderCursor = null;

            return [...$data, 'state' => 'unavailable'];
        }
        $this->olderCursor = $result['next_cursor'];
        $names = $this->internal() ? Domain::withTrashed()->whereKey(array_unique(array_column($result['items'], 'domain_id')))->pluck('name', 'id')->all() : [];

        return [
            ...$data,
            'state' => $result['items'] === [] ? 'no_data' : 'ready',
            'rows' => array_map(fn (array $row): array => $this->row($row, $names), $result['items']),
        ];
    }

    /** @return list<array{index: int, field: string, operator: string, value: string}> */
    private function chips(array $fields): array
    {
        $chips = [];
        foreach (array_values($this->filters) as $index => $filter) {
            $name = is_array($filter) && is_string($filter['field'] ?? null) ? $filter['field'] : '';
            $value = is_array($filter) && is_scalar($filter['value'] ?? null) ? (string) $filter['value'] : '';
            $operator = is_array($filter) && is_string($filter['operator'] ?? null) ? $filter['operator'] : '';
            $chips[] = [
                'index' => $index,
                'field' => $fields[$name]['label'] ?? 'Unknown field',
                'operator' => LogFilters::OPERATORS[$operator] ?? '?',
                'value' => (string) ($fields[$name]['options'][$value] ?? $value),
            ];
        }

        return $chips;
    }

    private function chart(AnalyticsStore $store, Domain|array|null $scope, array $window, LogFilters $filters): array
    {
        $step = $this->step($window);
        $rows = collect($store->logOutcomes($scope, $window, $filters, $step))->keyBy('bucket');
        if ($rows->isEmpty()) {
            return ['state' => 'no_data'];
        }
        $settings = app(PlatformSettings::class);
        $format = $step < 60 ? 'H:i:s' : 'H:i';
        $first = intdiv($window['from']->getTimestamp(), $step) * $step;
        $bars = [];
        for ($bucket = $first; $bucket < $window['to']->getTimestamp() && count($bars) <= self::MAX_BARS + 1; $bucket += $step) {
            $counts = array_intersect_key($rows->get($bucket, []), LogFilters::OUTCOMES) + array_fill_keys(array_keys(LogFilters::OUTCOMES), 0);
            $start = $settings->formatTimestamp(CarbonImmutable::createFromTimestampUTC($bucket), $format);
            $end = $settings->formatTimestamp(CarbonImmutable::createFromTimestampUTC($bucket + $step), $format);
            $parts = collect(LogFilters::OUTCOMES)->filter(fn (string $label, string $key): bool => $counts[$key] > 0)->map(fn (string $label, string $key): string => number_format($counts[$key]).' '.lcfirst($label))->implode(', ');
            $bars[] = ['bucket' => $bucket, 'start' => $start, 'counts' => $counts, 'total' => array_sum($counts), 'label' => "{$start} to {$end}: ".($parts ?: 'no requests')];
        }
        $totals = [];
        foreach (array_keys(LogFilters::OUTCOMES) as $key) {
            $totals[$key] = $rows->sum($key);
        }

        return [
            'state' => 'ready', 'bars' => $bars, 'totals' => $totals, 'peak' => max(1, max(array_column($bars, 'total'))),
            'step' => $step < 60 ? "{$step} seconds" : ($step < 3600 ? ($step / 60).' min' : 'hour'),
            'middle' => $bars[intdiv(count($bars), 2)]['start'], 'last' => $settings->formatTimestamp($window['to'], $format),
        ];
    }

    /** One table row: the cells of every optional column and the full detail of the stored event. */
    private function row(array $row, array $names): array
    {
        $settings = app(PlatformSettings::class);
        $time = CarbonImmutable::parse((string) $row['occurred_at'], 'UTC');
        $outcome = LogFilters::outcomeOf($row);
        $timed = ($row['server_protocol'] ?? '') !== '';
        $reason = EdgeLogRow::reason($row);

        return [
            'id' => (string) $row['event_id'],
            'time' => $settings->formatTimestamp($time, $settings->formatTimestamp($time, 'Y-m-d') === $settings->formatTimestamp(CarbonImmutable::now('UTC'), 'Y-m-d') ? 'H:i:s' : 'M j H:i:s'),
            'full_time' => $settings->formatTimestamp($time, self::TIME_FORMAT),
            'method' => (string) ($row['method'] ?? ''),
            'host' => (string) ($row['hostname'] ?? ''),
            'path' => (string) ($row['path'] ?? ''),
            'request_id' => (string) ($row['request_id'] ?? ''),
            'status' => EdgeLogRow::status($row),
            'outcome' => $outcome,
            'cells' => [
                'cache' => (string) ($row['cache_status'] ?? ''),
                'response_ms' => $timed ? number_format((int) ($row['request_time_ms'] ?? 0)) : '',
                'origin_ms' => ($row['origin_latency_ms'] ?? null) === null ? '' : number_format((int) $row['origin_latency_ms']),
                'bytes' => number_format((int) ($row['bytes_sent'] ?? 0)),
                'client' => (string) ($row['client_ip'] ?? ''),
                'country' => in_array($row['country'] ?? '', ['', 'ZZ'], true) ? '' : GeoVocabulary::countryName($row['country']),
                'asn' => (int) ($row['asn'] ?? 0) === 0 ? '' : (string) $row['asn'],
                'reason' => (string) $reason,
                'user_agent' => (string) ($row['user_agent'] ?? ''),
                'request_id' => (string) ($row['request_id'] ?? ''),
                'edge' => (string) ($row['edge_id'] ?? ''),
                'cell' => (string) ($row['cell'] ?? ''),
            ],
            ...$this->detail($row, $names),
        ];
    }

    /**
     * Every stored field of an event the viewer may see, grouped like the filters. A field the event has no value for is
     * only named, so a missing value is never read as zero.
     *
     * @return array{detail: array<string, array<string, string>>, empty: list<string>}
     */
    private function detail(array $row, array $names): array
    {
        $groups = [
            'Request' => ['occurred_at' => 'Time', 'request_id' => 'Request ID', 'hostname' => 'Hostname', 'method' => 'Method', 'path' => 'Path', 'query_hash' => 'Query hash', 'scheme' => 'Scheme', 'server_protocol' => 'Protocol', 'ssl_protocol' => 'TLS version', 'ssl_cipher' => 'TLS cipher', 'referrer' => 'Referrer', 'bytes_in' => 'Bytes received', 'request_rule' => 'Request rules', 'event_type' => 'Event type', 'event_id' => 'Event ID', 'domain_id' => 'Domain ID'],
            'Client' => ['client_ip' => 'Client network', 'ip_version' => 'IP version', 'country' => 'Country', 'continent' => 'Continent', 'asn' => 'ASN', 'user_agent' => 'User agent', 'client_key' => 'Client key', 'client_report' => 'Browser report'],
            'Response' => ['status' => 'Status', 'bytes_out' => 'Body bytes', 'bytes_sent' => 'Bytes sent', 'request_time_ms' => 'Total time (ms)', 'compression_encoding' => 'Compression', 'compression_ratio' => 'Compression ratio', 'compression_profile' => 'Compression profile', 'compression_fallback' => 'Compression fallback'],
            'Cache' => ['cache_status' => 'Cache status'],
            'Origin' => ['origin_latency_ms' => 'Origin time (ms)', 'upstream_connect_ms' => 'Connect time (ms)', 'upstream_header_ms' => 'Header time (ms)', 'origin_error' => 'Origin error', 'origin_role' => 'Origin used', 'origin_transition' => 'Failover reason'],
            'Security' => ['security_action' => 'Action', 'security_reason' => 'Reason', 'security_rule' => 'Rule', 'shadow_rule' => 'Shadow rules', 'security_class' => 'Class', 'attack_score' => 'Attack score', 'attack_score_sqli' => 'SQL injection score', 'attack_score_xss' => 'XSS score', 'attack_score_rce' => 'Code execution score', 'waf_profile' => 'WAF profile', 'waf_action' => 'WAF decision', 'waf_rule_id' => 'WAF rule', 'waf_rule_ids' => 'WAF rules matched', 'waf_score' => 'WAF score', 'waf_processing_us' => 'WAF time (µs)', 'waf_body_limit' => 'WAF body inspection', 'waf_exclusion_id' => 'WAF exclusion', 'waf_engine' => 'WAF engine', 'upload_verdict' => 'Upload verdict', 'upload_reason' => 'Upload reason', 'upload_engine' => 'Upload scanner', 'tls_error' => 'TLS error', 'snapshot_sequence' => 'Policy revision'],
        ];
        if ($this->internal()) {
            $groups['Platform'] = ['edge_id' => 'Edge', 'cell' => 'Cell', 'pop' => 'PoP', 'region' => 'Region'];
        }
        // Zero means "none" in these columns, so it is not a measurement.
        $zeroIsNone = ['asn', 'attack_score', 'attack_score_sqli', 'attack_score_xss', 'attack_score_rce', 'waf_rule_id', 'waf_exclusion_id', 'snapshot_sequence'];
        $detail = $empty = [];
        foreach ($groups as $group => $columns) {
            foreach ($columns as $column => $label) {
                $value = $row[$column] ?? null;
                if ($value === null || $value === '' || (in_array($column, $zeroIsNone, true) && (int) $value === 0)
                    || ($column === 'request_time_ms' && ($row['server_protocol'] ?? '') === '')) {
                    $empty[] = $label;

                    continue;
                }
                $detail[$group][$label] = match (true) {
                    $column === 'occurred_at' => app(PlatformSettings::class)->formatTimestamp((string) $value, 'Y-m-d H:i:s.v T'),
                    $column === 'domain_id' && isset($names[(int) $value]) => $value.' ('.$names[(int) $value].')',
                    default => $this->words($column, (string) $value),
                };
            }
        }

        return ['detail' => $detail, 'empty' => $empty];
    }

    /** A stored code of a closed list as a person reads it. Reason and rule codes stay as stored, because filters match them. */
    private function words(string $column, string $value): string
    {
        return match ($column) {
            'country' => $value === 'ZZ' ? 'Unknown' : GeoVocabulary::countryName($value),
            'continent' => GeoVocabulary::continentOptions()[$value] ?? $value,
            'ip_version' => "IPv{$value}",
            'security_action', 'waf_action' => LogFilters::fields('requests', false)[$column]['options'][$value] ?? $value,
            'event_type', 'waf_profile', 'waf_body_limit', 'origin_role', 'upload_verdict' => str($value)->replace('_', ' ')->ucfirst()->toString(),
            default => $value,
        };
    }
}
