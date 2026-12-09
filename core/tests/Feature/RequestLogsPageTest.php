<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\RequestLogs as AdminRequestLogs;
use App\Filament\Domain\Pages\RequestLogs as DomainRequestLogs;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRequestLogs;
use Tests\TestCase;

class RequestLogsPageTest extends TestCase
{
    use BuildsRequestLogs;
    use RefreshDatabase;

    public function test_the_page_filters_expands_pages_and_hides_platform_fields_from_domain_users(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        [$user, $domain] = $this->ownedDomain();
        [, $foreign] = $this->ownedDomain('foreign.example.test');
        $rows = [];
        foreach (range(1, 51) as $n) {
            $rows[] = json_encode($this->event($domain, ['event_id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'path' => "/page-{$n}", 'edge_id' => 'edge-secret-1', 'cell' => 'cell-secret']));
        }
        Http::fake(['*' => fn (Request $request) => str_contains($request->body(), 'AS bucket')
            ? Http::response(json_encode(['bucket' => intdiv(now()->getTimestamp() - 600, 120) * 120, 'cache_requests' => 7, 'origin_requests' => 3, 'blocked_requests' => 2, 'edge_requests' => 0]))
            : Http::response(implode("\n", $rows))]);

        $page = Livewire::actingAs($user)->test(DomainRequestLogs::class)
            ->assertSee('/page-1')->assertSee('203.0.113.0/24')->assertDontSee('203.0.113.77')
            ->assertSee('Served from cache')->assertSee('No value recorded')->assertSee('Newer')
            // The opened row reads in words, not stored codes.
            ->assertSee('Germany')->assertSee('Allowed')->assertDontSee('<span>allow</span>', false)
            ->assertDontSee('edge-secret-1')->assertDontSee('cell-secret');
        Http::assertSent(fn (Request $request): bool => str_contains($request->body(), 'domain_id IN {domain_ids:Array(UInt64)}') && $this->parametersOf($request)['param_domain_ids'] === "[{$domain->id}]");
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->body(), 'edge_id') || str_contains($request->body(), 'region'));

        $page->call('older');
        $this->assertCount(1, $page->get('cursors'));
        Http::assertSent(fn (Request $request): bool => ($this->parametersOf($request)['param_cursor_id'] ?? '') === '00000000-0000-4000-8000-000000000050');
        $page->callAction('addFilter', ['field' => 'status', 'operator' => 'at_least', 'value' => '500'])->assertHasNoActionErrors();
        $this->assertSame([['field' => 'status', 'operator' => 'at_least', 'value' => '500']], $page->get('filters'));
        $this->assertSame([], $page->get('cursors'), 'a new filter starts from the newest page');
        $page->callAction('addFilter', ['field' => 'status', 'operator' => 'at_least', 'value' => 'high'])->assertHasActionErrors(['value']);
        $page->call('removeFilter', 0);
        $this->assertSame([], $page->get('filters'));

        $page->call('narrow', intdiv(now()->getTimestamp() - 600, 120) * 120);
        $this->assertSame('custom', $page->get('range'));
        $this->assertSame(120, (int) abs(CarbonImmutable::parse($page->get('from'))->diffInSeconds($page->get('to'))));

        // A domain that is not assigned narrows to nothing; it never widens to every domain.
        Http::fake(['*' => Http::response(json_encode($this->event($foreign, ['path' => '/foreign-only'])))]);
        Livewire::actingAs($user)->test(DomainRequestLogs::class)->set('domain', (string) $foreign->id)
            ->assertSee('No request in this window matches')->assertDontSee('/foreign-only');
    }

    /** @return array<string, array{string}> */
    public static function clickHouseFailures(): array
    {
        return ['an error response' => ['error'], 'a refused connection or timeout' => ['connection'], 'an error inside a successful response' => ['inline']];
    }

    #[DataProvider('clickHouseFailures')]
    public function test_both_panels_and_apis_stay_up_when_clickhouse_fails(string $failure): void
    {
        [$user, $domain] = $this->ownedDomain();
        $admin = User::factory()->admin()->create();
        $revision = $domain->revision;
        $failing = false;
        $rows = implode("\n", array_map(fn (int $n): string => json_encode($this->event($domain, ['event_id' => sprintf('00000000-0000-4000-8000-%012d', $n)])), range(1, 51)));
        $bar = intdiv(now()->getTimestamp() - 600, 120) * 120;
        Http::fake(['*' => function (Request $request) use (&$failing, $failure, $rows, $bar) {
            if (! $failing) {
                return Http::response(str_contains($request->body(), 'AS bucket') ? json_encode(['bucket' => $bar, 'cache_requests' => 1, 'origin_requests' => 0, 'blocked_requests' => 0, 'edge_requests' => 0]) : $rows);
            }

            return match ($failure) {
                'error' => Http::response('Code: 241. DB::Exception: Memory limit exceeded', 500),
                'connection' => Http::failedConnection()($request),
                'inline' => Http::response(json_encode(['exception' => 'Code: 159. DB::Exception: Timeout exceeded'])),
            };
        }]);

        foreach (['app' => [DomainRequestLogs::class, $user], 'admin' => [AdminRequestLogs::class, $admin]] as $panel => [$class, $actor]) {
            Filament::setCurrentPanel(Filament::getPanel($panel));
            Cache::flush();
            $failing = false;
            $page = Livewire::actingAs($actor)->test($class)->assertSee('Older');
            $failing = true;
            // Paging, narrowing from the chart, adding and removing a filter, and changing the range all keep answering.
            $page->call('older')->assertOk()->assertSee('Request logs could not be loaded')->assertSee('The chart could not be loaded')->assertSee('Newer')
                ->call('newer')->assertOk()->assertSee('Request logs could not be loaded')
                ->call('narrow', $bar)->assertOk()->assertSee('Request logs could not be loaded')
                ->callAction('addFilter', ['field' => 'status', 'operator' => 'equals', 'value' => '502'])->assertHasNoActionErrors()->assertSee('Request logs could not be loaded')
                ->call('removeFilter', 0)->assertOk()->set('range', '24h')->assertOk()->assertSee('Request logs could not be loaded')
                ->call('refreshLogs')->assertOk()->assertSee('Request logs could not be loaded');
            $this->actingAs($actor)->get("/{$panel}/logs")->assertOk()->assertSee('Request logs could not be loaded');
        }

        foreach (['requests', 'dns', 'errors', 'security'] as $stream) {
            Cache::flush();
            $this->actingAs($user)->getJson("/api/domains/{$domain->id}/logs/{$stream}?".$this->filters(['country', 'equals', 'DE']))
                ->assertStatus(503)->assertJsonPath('code', 'analytics_unavailable');
        }
        foreach (['requests', 'errors', 'security', 'edges'] as $stream) {
            Cache::flush();
            $this->actingAs($admin)->getJson("/api/admin/logs/{$stream}")->assertStatus(503)->assertJsonPath('code', 'analytics_unavailable');
        }
        $this->assertSame($revision, $domain->refresh()->revision);
    }

    public function test_the_page_reports_bad_input_and_an_outage_without_failing(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        [$user, $domain] = $this->ownedDomain();
        $revision = $domain->revision;
        Http::fake(['*' => Http::response('unavailable', 503)]);

        Livewire::actingAs($user)->test(DomainRequestLogs::class)
            ->assertSee('Request logs could not be loaded')->assertSee('The chart could not be loaded');
        Livewire::actingAs($user)->withQueryParams(['filters' => [['field' => 'edge', 'operator' => 'equals', 'value' => 'edge-1']]])
            ->test(DomainRequestLogs::class)->assertSee('This query cannot run')->assertSee('This field cannot be filtered');
        Livewire::actingAs($user)->withQueryParams(['range' => 'custom', 'from' => now()->subDays(3)->toDateTimeString(), 'to' => now()->subDay()->toDateTimeString()])
            ->test(DomainRequestLogs::class)->assertSee('Choose 24 hours or less.');
        $this->assertSame($revision, $domain->refresh()->revision);
    }

    public function test_administrators_see_platform_fields_and_domain_users_cannot_open_the_admin_page(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $admin = User::factory()->admin()->create();
        Http::fake(['*' => fn (Request $request) => str_contains($request->body(), 'AS bucket') ? Http::response('') : Http::response(json_encode($this->event($domain, ['edge_id' => 'edge-visible-1', 'cell' => 'cell-07'])))]);

        $this->actingAs($user)->get('/admin/logs')->assertForbidden();
        $this->actingAs($user)->get('/app/logs')->assertOk()->assertSee('Request logs');
        $this->actingAs($admin)->get('/admin/logs')->assertOk()->assertSee('edge-visible-1');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($admin)->test(AdminRequestLogs::class)->assertSee('cell-07')
            ->callAction('addFilter', ['field' => 'edge', 'operator' => 'equals', 'value' => 'edge-visible-1'])->assertHasNoActionErrors();
    }
}
