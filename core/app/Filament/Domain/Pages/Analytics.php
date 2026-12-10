<?php

namespace App\Filament\Domain\Pages;

use App\Filament\Domain\Widgets\AnalyticsActiveFilters;
use App\Filament\Domain\Widgets\AnalyticsBreakdowns;
use App\Filament\Domain\Widgets\AnalyticsDiagnosis;
use App\Filament\Domain\Widgets\AnalyticsDomainTable;
use App\Filament\Domain\Widgets\AnalyticsRecentLogs;
use App\Filament\Domain\Widgets\AnalyticsResponsesChart;
use App\Filament\Domain\Widgets\AnalyticsResponseTime;
use App\Filament\Domain\Widgets\AnalyticsSecurityBreakdowns;
use App\Filament\Domain\Widgets\AnalyticsSummary;
use App\Filament\Domain\Widgets\AnalyticsTrafficChart;
use App\Filament\Domain\Widgets\AnalyticsUsage;
use App\Filament\Domain\Widgets\Concerns\AnalyticsFilterOptions;
use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Dashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Livewire\Attributes\On;

/** Analytics across every domain assigned to the user, narrowed by date range and domains. */
class Analytics extends Dashboard
{
    use HasFiltersForm;

    protected static string $routePath = 'analytics';

    protected static ?string $title = 'Analytics';

    protected static string|\BackedEnum|null $navigationIcon = 'phosphor-chart-bar';

    protected static ?string $navigationLabel = 'Analytics and logs';

    protected static string|\UnitEnum|null $navigationGroup = 'Observe';

    protected static ?int $navigationSort = 10;

    public function mount(): void
    {
        // Links that name one domain (?domain=ID) open the page narrowed to it.
        $domain = request()->integer('domain');
        if ($domain > 0 && blank($this->filters['domains'] ?? null)) {
            $this->filters = [...($this->filters ?? []), 'domains' => [(string) $domain]];
            $this->getFiltersForm()->fill($this->filters);
        }
    }

    public function persistsFiltersInSession(): bool
    {
        return false;
    }

    public function getSubheading(): ?string
    {
        return AnalyticsFilterOptions::assignedDomains()->exists() ? null : 'No domains are assigned to your account yet.';
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->compact()->columnSpanFull()
                ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                ->extraAttributes(['data-testid' => 'analytics-filters'])
                ->schema([
                    Select::make('range')->label('Time range')
                        ->options(fn (Get $get): array => $get('range') === 'window' ? [...AnalyticsFilterOptions::RANGES, 'window' => AnalyticsFilterOptions::WINDOW_LABEL] : AnalyticsFilterOptions::RANGES)
                        ->default('24h')->selectablePlaceholder(false)->native(false)
                        ->helperText('Totals count every whole UTC hour the range touches.'),
                    DatePicker::make('from')->label('From')->native(false)->displayFormat('Y-m-d')
                        ->minDate(now()->subDays(AnalyticsFilterOptions::HOURLY_RETENTION_DAYS))->maxDate(now())
                        ->visible(fn (Get $get): bool => $get('range') === 'custom'),
                    DatePicker::make('to')->label('To')->native(false)->displayFormat('Y-m-d')
                        ->minDate(now()->subDays(AnalyticsFilterOptions::HOURLY_RETENTION_DAYS))->maxDate(now())
                        ->visible(fn (Get $get): bool => $get('range') === 'custom'),
                    Select::make('domains')->label('Domains')->placeholder('All domains')->multiple()->searchable()->native(false)
                        ->maxItems(AnalyticsStore::MAX_SCOPE_DOMAINS)
                        ->options(fn (): array => AnalyticsFilterOptions::assignedDomains()->orderBy('name')->limit(50)->pluck('name', 'domains.id')->all())
                        ->getSearchResultsUsing(fn (string $search): array => AnalyticsFilterOptions::assignedDomains()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'domains.id')->all())
                        ->getOptionLabelsUsing(fn (array $values): array => AnalyticsFilterOptions::assignedDomains()->whereKey($values)->pluck('name', 'domains.id')->all())
                        ->columnSpan(fn (Get $get): int => $get('range') === 'custom' ? 1 : 3),
                    Toggle::make('compare')->label('Compare previous period')->default(true)->inline(false)
                        ->helperText('Shows each total beside the same length of time just before the chosen range.')->columnSpanFull(),
                    Hidden::make('window_from'), Hidden::make('window_to'),
                    Hidden::make('status'), Hidden::make('country'), Hidden::make('hostname'), Hidden::make('path'),
                ]),
        ]);
    }

    /** A click on a status, country, hostname or path row filters the whole page by it. */
    #[On('analytics-filter')]
    public function applyFilter(string $field, string $value): void
    {
        abort_unless(array_key_exists($field, AnalyticsFilterOptions::DIMENSIONS), 404);
        $valid = AnalyticsFilterOptions::dimensions([$field => $value]);
        if ($valid !== []) {
            $this->setFilters([...$this->filters ?? [], $field => (string) $valid[$field]]);
        }
    }

    #[On('analytics-filter-remove')]
    public function removeFilter(string $field): void
    {
        abort_unless(array_key_exists($field, AnalyticsFilterOptions::DIMENSIONS), 404);
        $this->setFilters([...$this->filters ?? [], $field => null]);
    }

    #[On('analytics-filters-clear')]
    public function clearFilters(): void
    {
        $this->setFilters([...$this->filters ?? [], 'status' => null, 'country' => null, 'hostname' => null, 'path' => null, ...$this->windowCleared()]);
    }

    #[On('analytics-window-clear')]
    public function clearWindow(): void
    {
        $this->setFilters([...$this->filters ?? [], ...$this->windowCleared()]);
    }

    /** @return array<string, mixed> */
    private function windowCleared(): array
    {
        return ($this->filters['range'] ?? null) === 'window' ? ['range' => '24h', 'window_from' => null, 'window_to' => null] : [];
    }

    /** A click on a chart point narrows the range to that bucket: one hour on an hourly chart, one day on a daily chart. */
    #[On('analytics-window')]
    public function applyWindow(string $start, string $bucket): void
    {
        abort_unless(in_array($bucket, ['hour', 'day'], true), 404);
        try {
            $from = CarbonImmutable::parse($start, 'UTC')->utc();
        } catch (\Throwable) {
            return;
        }
        $from = $bucket === 'day' ? $from->startOfDay() : $from->startOfHour();
        $to = $bucket === 'day' ? $from->addDay() : $from->addHour();
        $this->setFilters([...$this->filters ?? [], 'range' => 'window', 'window_from' => $from->toIso8601String(), 'window_to' => $to->toIso8601String()]);
    }

    /** @param  array<string, mixed>  $filters */
    private function setFilters(array $filters): void
    {
        $this->filters = array_filter($filters, fn (mixed $value): bool => $value !== null && $value !== '');
        $this->getFiltersForm()->fill($this->filters);
    }

    public function getWidgets(): array
    {
        return [
            AnalyticsActiveFilters::class,
            AnalyticsSummary::class,
            AnalyticsTrafficChart::class,
            AnalyticsResponsesChart::class,
            AnalyticsResponseTime::class,
            AnalyticsDomainTable::class,
            AnalyticsBreakdowns::class,
            AnalyticsDiagnosis::class,
            AnalyticsSecurityBreakdowns::class,
            AnalyticsRecentLogs::class,
            AnalyticsUsage::class,
        ];
    }

    public function getColumns(): int|array
    {
        return ['default' => 1, 'xl' => 2];
    }
}
