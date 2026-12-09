<?php

namespace Tests\Concerns;

use App\Enums\DomainLifecycleState;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Str;

/** Typed filter query strings, stored events and an owned domain, shared by the log API and log page tests. */
trait BuildsRequestLogs
{
    private function filters(array ...$filters): string
    {
        return http_build_query(['filters' => array_map(fn (array $filter): array => ['field' => $filter[0], 'operator' => $filter[1], 'value' => $filter[2]], $filters)]);
    }

    private function parametersOf(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    private function event(Domain $domain, array $values = []): array
    {
        return [...['occurred_at' => now('UTC')->subMinutes(5)->format('Y-m-d H:i:s.v'), 'event_id' => (string) Str::uuid(), 'event_type' => 'request', 'domain_id' => $domain->id,
            'hostname' => $domain->name, 'method' => 'GET', 'path' => '/', 'status' => 200, 'cache_status' => 'HIT', 'security_action' => 'allow', 'server_protocol' => 'h2',
            'request_time_ms' => 12, 'client_ip' => '203.0.113.77', 'country' => 'DE', 'asn' => 0], ...$values];
    }

    private function ownedDomain(string $name = 'logs.example.test'): array
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create([
            'name' => $name, 'display_name' => $name, 'revision' => 1,
            'lifecycle_state' => DomainLifecycleState::Active,
            'nameservers_verified_at' => now(),
        ]);
        $domain->users()->attach($user, ['created_at' => now()]);

        return [$user, $domain];
    }
}
