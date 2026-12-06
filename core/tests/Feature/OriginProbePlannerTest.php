<?php

namespace Tests\Feature;

use App\Models\Edge;
use App\Support\OriginProbePlanner;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The planner is pure, so the topologies are built in memory: no database and no host. */
class OriginProbePlannerTest extends TestCase
{
    /** @return Collection<int, Edge> */
    private function edges(int $count, array $continents = ['EU'], ?string $group = null): Collection
    {
        return collect(range(1, $count))->map(function (int $index) use ($continents, $group): Edge {
            $edge = new Edge(['name' => "edge-$index", 'continent_code' => $continents[($index - 1) % count($continents)], 'probe_group' => $group, 'origin_probe_worker_ready' => true, 'origin_probe_ipv4' => true, 'origin_probe_ipv6' => true, 'origin_probe_reported_at' => now()]);
            $edge->id = (string) Str::uuid();

            return $edge;
        });
    }

    private function plan(Collection $placement, Collection $usable, string $destination, int $maximum, int $epoch): array
    {
        return OriginProbePlanner::plan($placement, $usable, $destination, $maximum, 4, now()->subSeconds(180), $epoch);
    }

    public function test_the_number_of_checks_follows_the_groups_and_not_the_edges(): void
    {
        $counts = [];
        foreach ([3, 10, 80, 100, 200, 400] as $size) {
            $edges = $this->edges($size, ['EU', 'AS', 'NA', 'SA', 'AF', 'OC']);
            $counts[$size] = count($this->plan($edges, $edges, 'origin.example:443', 3, 1)['representatives']);
        }
        $this->assertSame([3 => 3, 10 => 3, 80 => 3, 100 => 3, 200 => 3, 400 => 3], $counts);
        $one = $this->edges(3);
        $this->assertCount(1, $this->plan($one, $one, 'origin.example:443', 3, 1)['representatives'], 'one region is one group');
    }

    public function test_a_representative_changes_only_when_it_is_unavailable_or_the_epoch_changes(): void
    {
        $edges = $this->edges(12, ['EU', 'AS', 'NA']);
        $first = $this->plan($edges, $edges, 'origin.example:443', 3, 5);
        $again = $this->plan($edges, $edges, 'origin.example:443', 3, 5);
        $this->assertSame(array_column($first['groups'], 'edge_id'), array_column($again['groups'], 'edge_id'));

        $lost = $first['representatives'][0];
        $remaining = $edges->reject(fn (Edge $edge): bool => $edge->id === $lost->id);
        $after = $this->plan($edges, $remaining, 'origin.example:443', 3, 5);
        $this->assertSame(
            array_column(array_slice($first['groups'], 1), 'edge_id'),
            array_column(array_filter($after['groups'], fn (array $row): bool => $row['group'] !== $first['groups'][0]['group']), 'edge_id'),
            'only the group of the lost worker changes its representative'
        );
        $this->assertNotSame($lost->id, $after['groups'][0]['edge_id']);
    }

    public function test_a_group_with_no_usable_edge_is_reported_as_not_monitored(): void
    {
        $edges = $this->edges(6, ['EU', 'AS']);
        $usable = $edges->filter(fn (Edge $edge): bool => $edge->continent_code === 'EU');
        $plan = $this->plan($edges, $usable, 'origin.example:443', 3, 1);
        $this->assertCount(1, $plan['representatives']);
        $this->assertContains(null, array_column($plan['groups'], 'edge_id'), 'a group nobody can probe stays visible instead of reading healthy');
    }

    public function test_an_administrator_label_splits_a_region_into_networks(): void
    {
        $transitA = $this->edges(4, ['EU'], 'transit-a');
        $transitB = $this->edges(4, ['EU'], 'transit-b');
        $all = $transitA->concat($transitB);
        $plan = $this->plan($all, $all, 'origin.example:443', 3, 1);
        $this->assertEqualsCanonicalizing(['group:transit-a|egress:4+6', 'group:transit-b|egress:4+6'], array_column($plan['groups'], 'group'));
        $this->assertCount(2, $plan['representatives']);
    }

    public function test_different_destinations_spread_over_the_workers_of_a_group(): void
    {
        $edges = $this->edges(20);
        $chosen = [];
        foreach (range(1, 200) as $index) {
            $chosen[$this->plan($edges, $edges, "origin-$index.example:443", 1, 1)['representatives'][0]->id] = true;
        }
        $this->assertGreaterThan(15, count($chosen), 'the load of many origins is spread, not put on one worker');
    }

    public function test_an_ipv6_origin_uses_only_compatible_egress_groups(): void
    {
        $ipv4 = $this->edges(20, ['EU']);
        $ipv4->each(function (Edge $edge): void {
            $edge->origin_probe_ipv6 = false;
        });
        $ipv6 = $this->edges(2, ['EU']);
        $ipv6->each(function (Edge $edge): void {
            $edge->origin_probe_ipv4 = false;
        });
        $dual = $this->edges(2, ['EU']);
        $all = $ipv4->concat($ipv6)->concat($dual);
        $plan = OriginProbePlanner::plan($all, $all, 'ipv6.example:443', 3, 6, now()->subSeconds(180), 1);
        $this->assertCount(2, $plan['representatives']);
        foreach ($plan['representatives'] as $edge) {
            $this->assertTrue($edge->origin_probe_ipv6);
        }
        $this->assertEqualsCanonicalizing(['continent:EU|egress:6', 'continent:EU|egress:4+6'], array_column($plan['groups'], 'group'));
    }

    public function test_unknown_unavailable_stale_or_future_worker_evidence_never_supplies_a_probe(): void
    {
        $this->freezeTime();
        $edges = $this->edges(4);
        $edges[0]->origin_probe_reported_at = null;
        $edges[1]->origin_probe_worker_ready = false;
        $edges[2]->origin_probe_reported_at = now()->subSeconds(181);
        $edges[3]->origin_probe_reported_at = now()->addMinutes(2);
        $plan = OriginProbePlanner::plan($edges, $edges, 'origin.example:443', 3, 4, now()->subSeconds(180), 1);
        $this->assertCount(0, $plan['representatives']);
        $this->assertNotEmpty($plan['groups']);
        $this->assertSame([null], array_values(array_unique(array_column($plan['groups'], 'edge_id'))));
    }

    public function test_no_compatible_group_stays_visible_and_never_reads_as_healthy(): void
    {
        $edges = $this->edges(6, ['EU', 'AS']);
        $edges->each(function (Edge $edge): void {
            $edge->origin_probe_ipv6 = false;
        });
        $plan = OriginProbePlanner::plan($edges, $edges, 'ipv6.example:443', 3, 6, now()->subSeconds(180), 1);
        $this->assertCount(0, $plan['representatives']);
        $this->assertCount(2, $plan['groups']);
        $this->assertSame([null, null], array_column($plan['groups'], 'edge_id'));
    }

    public function test_a_caller_cannot_expand_the_group_budget_past_three(): void
    {
        $edges = $this->edges(40);
        $edges->each(fn (Edge $edge, int $index) => $edge->probe_group = 'network-'.$index);
        $plan = OriginProbePlanner::plan($edges, $edges, 'origin.example:443', 100, 4, now()->subSeconds(180), 1);
        $this->assertCount(3, $plan['representatives']);
        $this->assertCount(3, $plan['groups']);
    }
}
