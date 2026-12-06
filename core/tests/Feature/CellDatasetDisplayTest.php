<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\EdgePools\Pages\ListEdgePools;
use App\Filament\Admin\Resources\Edges\Pages\ViewEdge;
use App\Filament\Admin\Resources\Edges\RelationManagers\CellsRelationManager;
use App\Models\Edge;
use App\Models\EdgeCell;
use App\Models\EdgePool;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CellDatasetDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_or_invalid_versions_are_unknown(): void
    {
        foreach ([null, '', [], str_repeat('A', 64), str_repeat('a', 63)] as $value) {
            $cell = new EdgeCell(['capacity' => ['dataset_versions' => ['ip_lists' => $value]]]);
            $this->assertNull($cell->ipListVersion());
        }
        $cell = new EdgeCell(['capacity' => ['dataset_versions' => ['ip_lists' => str_repeat('a', 64)]]]);
        $this->assertSame(str_repeat('a', 64), $cell->ipListVersion());
    }

    public function test_pool_versions_are_cell_specific_and_stopped_cells_are_excluded(): void
    {
        $pool = new EdgePool;
        $pool->setRelation('cells', collect([
            new EdgeCell(['status' => 'ready', 'capacity' => ['dataset_versions' => ['ip_lists' => str_repeat('b', 64)]]]),
            new EdgeCell(['status' => 'ready', 'capacity' => ['dataset_versions' => ['ip_lists' => str_repeat('a', 64)]]]),
            new EdgeCell(['status' => 'ready', 'capacity' => []]),
            new EdgeCell(['status' => 'stopped', 'capacity' => ['dataset_versions' => ['ip_lists' => str_repeat('c', 64)]]]),
        ]));
        $this->assertSame(['reported' => 2, 'total' => 3, 'versions' => [str_repeat('a', 64), str_repeat('b', 64)]], $pool->ipListVersionSummary());
        $pool->setRelation('cells', collect());
        $this->assertSame(['reported' => 0, 'total' => 0, 'versions' => []], $pool->ipListVersionSummary());
    }

    public function test_the_pool_version_sample_is_bounded_and_independent_of_cell_order(): void
    {
        $cells = collect(range(1, 500))->map(fn (int $number): EdgeCell => new EdgeCell([
            'status' => 'ready', 'capacity' => ['dataset_versions' => ['ip_lists' => hash('sha256', (string) $number)]],
        ]));
        $pool = new EdgePool;
        $pool->setRelation('cells', $cells);
        $summary = $pool->ipListVersionSummary();
        $this->assertSame(500, $summary['reported']);
        $this->assertSame(500, $summary['total']);
        $this->assertCount(3, $summary['versions']);
        $pool->setRelation('cells', $cells->reverse());
        $this->assertSame($summary, $pool->ipListVersionSummary());
    }

    public function test_an_administrator_sees_reported_unknown_and_empty_dataset_states(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->admin()->create());
        $edge = Edge::query()->create(['name' => 'dataset-display-edge', 'country_code' => 'DE', 'continent_code' => 'EU']);
        $pool = EdgePool::query()->create(['name' => 'dataset-display-pool']);
        EdgePool::query()->create(['name' => 'empty-dataset-pool']);
        $edge->cells()->create(['slot' => 1, 'edge_pool_id' => $pool->id, 'status' => 'ready', 'capacity' => ['dataset_versions' => ['ip_lists' => str_repeat('a', 64)]]]);
        $edge->cells()->create(['slot' => 2, 'edge_pool_id' => $pool->id, 'status' => 'ready', 'capacity' => []]);

        Livewire::test(CellsRelationManager::class, ['ownerRecord' => $edge, 'pageClass' => ViewEdge::class])
            ->assertSee('IP lists')->assertSee(str_repeat('a', 12))->assertSee('Not reported');
        Livewire::test(ListEdgePools::class)
            ->assertSee('IP lists')->assertSee('1 of 2 cells reported')->assertSee(str_repeat('a', 12))->assertSee('No cells');
    }

    public function test_a_domain_user_cannot_access_the_dataset_inventory(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/edges')->assertForbidden();
        $this->get('/admin/edge-pools')->assertForbidden();
    }
}
