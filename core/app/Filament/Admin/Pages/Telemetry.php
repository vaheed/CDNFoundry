<?php

namespace App\Filament\Admin\Pages;

use App\Exceptions\AnalyticsUnavailableException;
use App\Http\Controllers\Admin\UsageController;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\UsageCoverage;
use App\Models\UsageRollup;
use App\Ops\Data\OpsDashboardContext;
use App\Support\AnalyticsStore;
use App\Support\PlatformSettings;
use App\Support\UsageDatabase;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Http;
use Livewire\Attributes\Url;
use Throwable;

class Telemetry extends Page
{
    #[Url]
    public string $range = '24h';

    #[Url]
    public ?string $domain = null;

    #[Url]
    public ?string $edge = null;

    #[Url(as: 'view')]
    public ?string $investigationView = null;

    #[Url(as: 'status_family')]
    public ?string $statusFamily = null;

    /** @var array<string, int> */
    public array $logLimits = [];

    public int $compressionLimit = 5;

    public int $trafficLimit = 12;

    public int $dnsLimit = 12;

    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-chart-line';

    protected static ?string $navigationLabel = 'Traffic and telemetry';

    protected static string|\UnitEnum|null $navigationGroup = 'Observe';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.admin.pages.telemetry';

    /** @return array{domains: array<int, string>, edges: array<string, string>} */
    public function getFilterOptionsProperty(): array
    {
        return [
            'domains' => Domain::query()->verified()->orderBy('name')->limit(500)->pluck('name', 'id')->all(),
            'edges' => Edge::query()->orderBy('name')->limit(500)->pluck('name', 'id')->all(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('rebuildUsage')
                ->label('Rebuild usage')
                ->icon('phosphor-arrows-clockwise')
                ->color('warning')
                ->schema([
                    Select::make('domain_id')->label('Domain (optional)')
                        ->options(fn (): array => Domain::query()->verified()->orderBy('name')->limit(500)->pluck('name', 'id')->all())
                        ->searchable(),
                    DateTimePicker::make('from')->label(fn (): string => 'From')->seconds(false)->required(),
                    DateTimePicker::make('to')->label(fn (): string => 'To')->seconds(false)->required()->after('from'),
                ])
                ->fillForm(fn (): array => [
                    'from' => CarbonImmutable::now('UTC')->subHour()->startOfHour(),
                    'to' => CarbonImmutable::now('UTC')->startOfHour(),
                ])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    request()->merge([
                        'domain_id' => $data['domain_id'] ?? null,
                        'from' => CarbonImmutable::parse($data['from'], 'UTC')->startOfHour()->toIso8601String(),
                        'to' => CarbonImmutable::parse($data['to'], 'UTC')->startOfHour()->toIso8601String(),
                    ]);
                    $response = app(UsageController::class)->rebuild(request());
                    $operation = $response->getData(true)['data'];
                    Notification::make()->info()->title('Usage rebuild queued')
                        ->body("Operation {$operation['operation_id']} will rebuild complete UTC hours without changing serving behavior.")->send();
                }),
        ];
    }

    public function getStateProperty(): array
    {
        $store = app(AnalyticsStore::class);
        $context = OpsDashboardContext::fromFilters([
            'range' => $this->range,
            'compare' => true,
            'domain_id' => $this->domain,
            'edge_id' => $this->edge,
        ], auth()->user());
        $range = $context->rangeValue();
        $rawTo = CarbonImmutable::now('UTC');
        $rawHours = min(24, max(1, (int) ceil(OpsDashboardContext::RANGES[$context->range] / 3600)));
        $rawRange = ['from' => $rawTo->subHours($rawHours), 'to' => $rawTo, 'raw' => true];
        $domain = $context->domainId === null ? null : Domain::query()->find($context->domainId);
        $investigationView = in_array($this->investigationView, ['traffic', 'cache', 'origin', 'dns'], true) ? $this->investigationView : null;
        $statusFamily = in_array($this->statusFamily, ['4xx', '5xx'], true) ? $this->statusFamily : null;
        $filterErrors = $context->errors;
        if (filled($this->investigationView) && $investigationView === null) {
            $filterErrors[] = 'The requested analytics focus is invalid.';
        }
        if (filled($this->statusFamily) && $statusFamily === null) {
            $filterErrors[] = 'The requested HTTP status family is invalid.';
        }
        // Usage can be stored on a separate database. If it is down, only this section says so.
        $usage = UsageDatabase::attempt(fn (): array => [
            'recent' => $this->recentUsage($domain),
            'coverage' => UsageCoverage::dashboardSummary($rawTo->subDay()->startOfHour(), $rawTo->startOfHour(), $rawTo),
            'counters' => UsageRollup::counterSummary($rawTo->subDay()->startOfHour(), $rawTo->startOfHour(), $domain === null ? null : [(int) $domain->getKey()]),
        ]);
        $state = [
            'available' => false,
            'failedSections' => [],
            'meta' => [
                'from' => $range['from']->toIso8601String(), 'to' => $range['to']->toIso8601String(),
                'partial' => true,
                'raw_window_hours' => $rawHours,
                'finalization_delay_minutes' => app(PlatformSettings::class)->integer('telemetry', 'finalization_delay_minutes'),
            ],
            'summary' => [],
            'traffic' => ['items' => [], 'has_more' => false, 'expanded' => false],
            'dns' => ['items' => [], 'has_more' => false, 'expanded' => false],
            'investigation' => [],
            'compression' => ['items' => [], 'has_more' => false, 'expanded' => false],
            'logs' => ['errors' => [], 'security' => [], 'requests' => []],
            'buffer' => $this->bufferStatus(),
            'usageUnavailable' => $usage === null,
            'usage' => $usage['recent'] ?? [],
            'usageCoverage' => $usage['coverage'] ?? null,
            'usageCounters' => $usage['counters'] ?? null,
            'filters' => [
                'range' => $context->range, 'domain' => $domain, 'edge' => $context->edgeId,
                'view' => $investigationView, 'status_family' => $statusFamily, 'errors' => $filterErrors,
            ],
        ];
        if (! $context->isValid() || count($filterErrors) > count($context->errors)) {
            return $state;
        }
        $read = static function (string $section, callable $query) use (&$state, $store): array {
            try {
                $result = $query($store->withinWidgetBudget());
                $state['available'] = true;

                return $result;
            } catch (AnalyticsUnavailableException) {
                $state['failedSections'][$section] = true;

                return [];
            }
        };

        $state['meta'] = $store->metadata($range);
        $state['meta']['raw_window_hours'] = $rawHours;
        $state['summary'] = $read('summary', fn (AnalyticsStore $analytics) => $analytics->summary($domain, $range));
        $traffic = $read('traffic', fn (AnalyticsStore $analytics) => $analytics->aggregate($domain, $range, 'traffic'));
        $latestTrafficBucket = collect($traffic)->pluck('bucket')->filter()->sort()->last();
        $latestTraffic = is_string($latestTrafficBucket) ? CarbonImmutable::parse($latestTrafficBucket, 'UTC') : null;
        $state['meta']['aggregate_source_timestamp'] = $latestTraffic?->toIso8601String();
        $aggregateAge = $latestTraffic === null ? null : abs($rawTo->diffInSeconds($latestTraffic));
        $state['meta']['aggregate_state'] = match (true) {
            $aggregateAge === null => 'no_data',
            $aggregateAge > 14400 => 'stale',
            $aggregateAge > 7200 => 'delayed',
            default => 'fresh',
        };
        $state['traffic'] = $this->preview($traffic, $this->trafficLimit, 12);
        $state['dns'] = $this->preview($read('dns', fn (AnalyticsStore $analytics) => $analytics->aggregate($domain, $range, 'dns')), $this->dnsLimit, 12);
        $state['compression'] = $this->preview($read('compression', fn (AnalyticsStore $analytics) => $analytics->aggregate($domain, $rawRange, 'compression')), $this->compressionLimit, 5);
        foreach (array_keys($state['logs']) as $stream) {
            $result = $read($stream, fn (AnalyticsStore $analytics) => $analytics->logs($domain, $rawRange, $stream, null, $stream === 'security' ? null : $statusFamily));
            $state['logs'][$stream] = $this->preview($result['items'] ?? [], $this->logLimits[$stream] ?? 5, 5, isset($result['next_cursor']));
        }
        if ($investigationView !== null) {
            $state['investigation'] = $read('investigation', fn (AnalyticsStore $analytics) => $analytics->investigation($domain, $range, $rawRange, $investigationView, $statusFamily));
        }

        return $state;
    }

    public function showMoreLogs(string $stream): void
    {
        abort_unless(in_array($stream, ['errors', 'security', 'requests'], true), 404);
        $this->logLimits[$stream] = min(100, ($this->logLimits[$stream] ?? 5) + 20);
    }

    public function showMoreCompression(): void
    {
        $this->compressionLimit = min(1000, $this->compressionLimit + 20);
    }

    public function showMoreTraffic(): void
    {
        $this->trafficLimit = 24;
    }

    public function showFewerTraffic(): void
    {
        $this->trafficLimit = 12;
    }

    public function showMoreDns(): void
    {
        $this->dnsLimit = min(1000, $this->dnsLimit + 24);
    }

    public function showFewerDns(): void
    {
        $this->dnsLimit = 12;
    }

    public function showFewerCompression(): void
    {
        $this->compressionLimit = 5;
    }

    public function showFewerLogs(string $stream): void
    {
        abort_unless(in_array($stream, ['errors', 'security', 'requests'], true), 404);
        $this->logLimits[$stream] = 5;
    }

    private function preview(array $items, int $limit, int $defaultLimit, bool $hasNextPage = false): array
    {
        return [
            'items' => array_slice($items, 0, $limit),
            'has_more' => count($items) > $limit || $hasNextPage,
            'expanded' => $limit > $defaultLimit,
        ];
    }

    private function recentUsage(?Domain $domain): array
    {
        return UsageRollup::query()->with('domain:id,name')->whereIn('status', ['finalized', 'corrected', 'reconciled'])
            ->when($domain, fn ($query) => $query->whereBelongsTo($domain))
            ->latest('interval_start')->limit(5)->get()
            ->map(fn (UsageRollup $row): array => [
                'domain' => $row->domain_name ?? $row->domain?->name ?? Domain::nameFor($row->domain_id) ?? 'Removed domain',
                'interval' => $row->interval_start->toIso8601String(),
                'requests' => $row->requests,
                'bytes' => $row->bytes_in + $row->bytes_out,
                'dns_queries' => $row->dns_queries,
                'status' => $row->status,
                'state' => $row->stateBadge(),
            ])->all();
    }

    private function bufferStatus(): array
    {
        try {
            $metrics = Http::connectTimeout(1)->timeout(2)->get('http://vector:9598/metrics')->throw()->body();
            preg_match_all('/^(vector_buffer_(?:byte_size|events)|vector_component_(?:discarded_events_total|errors_total))(\{[^}]*\})?\s+([0-9.eE+-]+)(?:\s+\d+)?$/m', $metrics, $matches, PREG_SET_ORDER);
            $values = [
                'vector_buffer_byte_size' => 0.0,
                'vector_buffer_events' => 0.0,
                'vector_component_discarded_events_total' => 0.0,
                'vector_component_errors_total' => 0.0,
            ];
            $components = [];
            foreach ($matches as $match) {
                $value = (float) $match[3];
                $values[$match[1]] += $value;
                if ($value > 0 && str_starts_with($match[1], 'vector_component_') && preg_match('/component_id="([^"]+)"/', $match[2], $componentMatch)) {
                    $component = $componentMatch[1];
                    $components[$component][$match[1]] = ($components[$component][$match[1]] ?? 0) + $value;
                }
            }

            ksort($components);

            return ['available' => true, 'metrics' => $values, 'components' => $components];
        } catch (Throwable) {
            return ['available' => false, 'metrics' => [], 'components' => []];
        }
    }
}
