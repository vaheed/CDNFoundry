<?php

namespace App\Filament\Domain\Widgets;

use App\Filament\Domain\Widgets\Concerns\UsesAnalyticsFilters;
use App\Support\AnalyticsStore;
use Filament\Widgets\Widget;
use Throwable;

/** Why requests miss the cache or fail at the origin: the administrator drill-down tables, for the user's own domains. */
class AnalyticsDiagnosis extends Widget
{
    use UsesAnalyticsFilters;

    public const TABS = ['cache' => 'Cache', 'origin' => 'Origin'];

    protected string $view = 'filament.domain.widgets.analytics.diagnosis';

    protected int|string|array $columnSpan = 'full';

    public string $tab = 'cache';

    public function selectTab(string $tab): void
    {
        abort_unless(array_key_exists($tab, self::TABS), 404);
        $this->tab = $tab;
    }

    protected function getViewData(): array
    {
        $tab = array_key_exists($this->tab, self::TABS) ? $this->tab : 'cache';
        $base = ['tabs' => self::TABS, 'active' => $tab, 'tables' => [], 'formatBytes' => $this->formatBytes(...)];
        $domains = $this->analyticsScope()['domains'];
        if ($domains === []) {
            return [...$base, 'state' => 'no_data'];
        }
        try {
            $tables = app(AnalyticsStore::class)->withinWidgetBudget()->investigation($domains, $this->analyticsRange(), $this->analyticsRawRange(), $tab);
        } catch (Throwable) {
            return [...$base, 'state' => 'unavailable'];
        }
        $recorded = array_filter($tables, fn (array $table): bool => $table['rows'] !== []);

        return [...$base, 'state' => $recorded === [] ? 'no_data' : 'ready', 'tables' => $tables];
    }
}
