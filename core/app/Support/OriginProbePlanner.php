<?php

namespace App\Support;

use App\Models\Edge;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Chooses which edges check one origin. The number of checks follows the number of reachability groups, never the number of edges.
 *
 * A reachability group is the administrator's `probe_group` label when an edge has one, else its continent. The groups present in
 * the domain's placement are ranked for the destination by rendezvous hashing and the first few are monitored; in each, one
 * representative is chosen from the edges that can work now, again by rendezvous hashing, so it changes only when it becomes
 * unavailable or the rotation epoch changes. A group with no usable edge is reported as not monitored and is never counted healthy.
 * A group's worker-reported egress families form part of its identity. Unknown or stale worker evidence never supplies a probe.
 */
final class OriginProbePlanner
{
    /** Representatives rotate once a day so one edge does not carry a destination's checks for ever. */
    public const ROTATION_SECONDS = 86400;

    /** @return string the reachability group of an edge */
    public static function group(Edge $edge): string
    {
        $region = filled($edge->probe_group) ? 'group:'.$edge->probe_group : 'continent:'.strtoupper((string) $edge->continent_code);
        $families = array_filter([4 => $edge->origin_probe_ipv4, 6 => $edge->origin_probe_ipv6], fn ($available): bool => $available === true);

        return $region.'|egress:'.($families === [] ? 'unknown' : implode('+', array_keys($families)));
    }

    public static function supports(Edge $edge, int $family, CarbonInterface $reportedAfter): bool
    {
        $reportedAt = $edge->getAttribute('origin_probe_reported_at');

        return in_array($family, [4, 6], true) && $edge->origin_probe_worker_ready === true
            && ($family === 4 ? $edge->origin_probe_ipv4 : $edge->origin_probe_ipv6) === true
            && $reportedAt instanceof CarbonInterface && $reportedAt->gte($reportedAfter)
            && $reportedAt->lte(now()->addMinute());
    }

    /** @param list<string> $addresses
     * @return list<int>
     */
    public static function families(array $addresses): array
    {
        return array_values(array_filter([4, 6], fn (int $family): bool => collect($addresses)->contains(
            fn ($address): bool => is_string($address) && filter_var($address, FILTER_VALIDATE_IP, $family === 4 ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6) !== false)));
    }

    /** @param list<string> $addresses */
    public static function nextFamily(array $addresses, ?int $previous): ?int
    {
        $families = self::families($addresses);

        return count($families) === 2 ? ($previous === 4 ? 6 : 4) : ($families[0] ?? null);
    }

    /**
     * @param  Collection<int, Edge>  $placement  every edge that serves the domain
     * @param  Collection<int, Edge>  $usable  the edges of the placement that are enabled, registered and heartbeat-fresh
     * @return array{representatives: list<Edge>, groups: list<array{group: string, edge_id: ?string}>}
     */
    public static function plan(Collection $placement, Collection $usable, string $destination, int $maxGroups, int $family, CarbonInterface $reportedAfter, ?int $epoch = null): array
    {
        $epoch ??= intdiv(time(), self::ROTATION_SECONDS);
        $usableIds = $usable->pluck('id')->flip();
        $groups = $placement->groupBy(fn (Edge $edge): string => self::group($edge))->all();
        $compatible = array_filter($groups, fn (Collection $group): bool => $group->contains(
            fn (Edge $edge): bool => ($family === 4 ? $edge->origin_probe_ipv4 : ($family === 6 && $edge->origin_probe_ipv6)) === true));
        // Do not let an IPv4-only group displace a compatible IPv6 group. With no compatible group, retain a bounded report of
        // the placement's groups so an origin nobody can monitor is visible, with no representative and never a healthy result.
        $groups = $compatible !== [] ? $compatible : $groups;
        uksort($groups, fn (string $a, string $b): int => strcmp(self::score($destination, $b), self::score($destination, $a)) ?: strcmp($a, $b));
        $representatives = [];
        $report = [];
        foreach (array_slice(array_keys($groups), 0, min(3, max(1, $maxGroups))) as $group) {
            $candidates = collect($groups[$group])->filter(fn (Edge $edge): bool => $usableIds->has($edge->id) && self::supports($edge, $family, $reportedAfter))
                ->sort(fn (Edge $a, Edge $b): int => strcmp(self::score("$destination|$group|$epoch", $b->id), self::score("$destination|$group|$epoch", $a->id)) ?: strcmp($a->id, $b->id));
            $chosen = $candidates->first();
            $report[] = ['group' => $group, 'edge_id' => $chosen?->id];
            if ($chosen !== null) {
                $representatives[] = $chosen;
            }
        }

        return ['representatives' => $representatives, 'groups' => $report];
    }

    private static function score(string $seed, string $item): string
    {
        return hash('sha256', $seed.'|'.$item);
    }
}
