<?php

namespace Tests\Feature;

use App\Enums\DomainLifecycleState;
use App\Filament\Admin\Pages\SystemDnsIdentity;
use App\Filament\Admin\Pages\Telemetry;
use App\Filament\Admin\Resources\DnsClusters\Pages\ListDnsClusters;
use App\Filament\Admin\Resources\EdgePools\Pages\EditEdgePool as EditServicePool;
use App\Filament\Admin\Resources\EdgePools\Pages\ListEdgePools;
use App\Filament\Admin\Resources\Edges\EdgeResource;
use App\Filament\Admin\Resources\Edges\Pages\CreateEdge;
use App\Filament\Admin\Resources\Edges\Pages\EditEdge;
use App\Filament\Admin\Resources\Edges\Pages\ListEdges;
use App\Filament\Admin\Resources\Edges\Pages\ViewEdge;
use App\Filament\Admin\Resources\Edges\RelationManagers\CellsRelationManager;
use App\Filament\Admin\Resources\Operations\Pages\ListOperations;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Domain\Resources\Domains\DomainResource;
use App\Filament\Domain\Resources\Domains\Pages\CreateDomain;
use App\Filament\Domain\Resources\Domains\Pages\ViewDomain;
use App\Filament\Domain\Resources\Domains\RelationManagers\DnsRecordsRelationManager;
use App\Filament\Domain\Resources\Domains\RelationManagers\IpListsRelationManager;
use App\Filament\Domain\Resources\Domains\RelationManagers\UsersRelationManager;
use App\Filament\Domain\Resources\Domains\Widgets\DomainNeedsAttention;
use App\Filament\Shared\Pages\ApiTokens;
use App\Jobs\AllocateNameserverPair;
use App\Jobs\BuildUsageRollups;
use App\Jobs\ReconcileAllDnsZones;
use App\Jobs\ReconcileAllEdgeDomains;
use App\Jobs\ReconcileDnsZone;
use App\Jobs\ReconcileEdgeDomain;
use App\Jobs\ReconcilePlatformDnsIdentity;
use App\Jobs\VerifyDomainNameservers;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\DomainEdgeCell;
use App\Models\DomainEdgePlacement;
use App\Models\Edge;
use App\Models\EdgeArtifact;
use App\Models\EdgeCell;
use App\Models\EdgePool;
use App\Models\Operation;
use App\Models\User;
use App\Support\DnsRecordData;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_firewall_groups_its_lists_and_domain_links_use_stable_tab_keys(): void
    {
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'navigation.example', 'display_name' => 'Navigation', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user);
        $this->actingAs($user);

        $relations = DomainResource::getRelations();
        $this->assertInstanceOf(RelationGroup::class, $relations['firewall']);
        $this->assertContains(IpListsRelationManager::class, $relations['firewall']->getManagers());
        foreach (['firewall', 'scripts', 'log-push'] as $tab) {
            Livewire::test(ViewDomain::class, ['record' => $domain->id, 'activeRelationManager' => $tab])
                ->assertSet('activeRelationManager', $tab);
        }
        $domain->update(['nameservers_verified_at' => null]);
        $page = Livewire::test(ViewDomain::class, ['record' => $domain->id]);
        $this->assertSame(['dns', 'history'], array_keys($page->instance()->getRelationManagers()));
    }

    public function test_dns_identity_review_lists_every_customer_nameserver_pair(): void
    {
        $page = new SystemDnsIdentity;
        $page->preview = ['customer_nameserver_pairs' => [
            [['hostname' => 'cary.ns.cdn.example.net', 'ipv4' => '93.184.216.20', 'ipv6' => null], ['hostname' => 'seri.ns.cdn.example.net', 'ipv4' => '93.184.216.21', 'ipv6' => null]],
            [['hostname' => 'elfy.ns.cdn.example.net', 'ipv4' => '93.184.216.20', 'ipv6' => null], ['hostname' => 'orki.ns.cdn.example.net', 'ipv4' => '93.184.216.21', 'ipv6' => null]],
        ]];

        $rows = (new \ReflectionMethod($page, 'customerPairRows'))->invoke($page);

        $this->assertSame(['Pair 1', 'Pair 1', 'Pair 2', 'Pair 2'], array_column($rows, 'pair'));
        $this->assertSame(['cary.ns.cdn.example.net', 'seri.ns.cdn.example.net', 'elfy.ns.cdn.example.net', 'orki.ns.cdn.example.net'], array_column($rows, 'hostname'));
    }

    public function test_dns_identity_repeater_buttons_use_plain_text_instead_of_the_tooltip_markup(): void
    {
        $admin = User::factory()->admin()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(SystemDnsIdentity::class)->assertSee('Add nameserver')->assertSee('Add pair')->assertDontSee('Add to');
    }

    public function test_user_panel_disable_revokes_tokens_and_delete_requires_revocation(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $user->createToken('panel-test');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->assertActionDisabled('delete');
        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('toggleAccess')->assertHasNoActionErrors();
        $this->assertTrue($user->fresh()->isDisabled());
        $this->assertSame(0, $user->tokens()->count());

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->callAction('delete')->assertHasNoActionErrors();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.disabled', 'subject_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.deleted', 'subject_id' => $user->id]);
    }

    public function test_administrator_relation_manager_assigns_an_active_domain_user(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        $disabled = User::factory()->disabled()->create();
        $domain = Domain::query()->create(['name' => 'assignment-ui.example.test', 'display_name' => 'Assignment UI', 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(UsersRelationManager::class, [
            'ownerRecord' => $domain,
            'pageClass' => ViewDomain::class,
        ])->callTableAction('attach', null, ['recordId' => $user->id])->assertHasNoActionErrors();
        Livewire::test(UsersRelationManager::class, [
            'ownerRecord' => $domain,
            'pageClass' => ViewDomain::class,
        ])->callTableAction('attach', null, ['recordId' => $disabled->id])->assertHasFormErrors(['recordId']);

        $this->assertTrue($domain->users()->whereKey($user->id)->exists());
        $this->assertFalse($domain->users()->whereKey($disabled->id)->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'domain.user_assigned', 'subject_id' => (string) $domain->id]);
    }

    public function test_panel_token_creation_respects_the_active_token_limit(): void
    {
        $user = User::factory()->create();
        for ($index = 1; $index <= User::MAX_ACTIVE_TOKENS; $index++) {
            $user->createToken("existing-{$index}");
        }
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs($user);

        Livewire::test(ApiTokens::class)->set('name', 'over-limit')->call('createToken')->assertHasErrors(['name']);

        $this->assertSame(User::MAX_ACTIVE_TOKENS, $user->tokens()->count());
    }

    public function test_api_tokens_page_links_to_the_api_reference_in_both_panels(): void
    {
        $this->actingAs(User::factory()->create(['type' => 'admin']));
        foreach (['app', 'admin'] as $panel) {
            Filament::setCurrentPanel(Filament::getPanel($panel));
            Livewire::test(ApiTokens::class)
                ->assertActionExists('apiReference')
                ->assertActionHasUrl('apiReference', ApiTokens::API_REFERENCE_URL)
                ->assertActionShouldOpenUrlInNewTab('apiReference');
        }
    }

    public function test_panel_token_issuance_rolls_back_when_audit_write_fails(): void
    {
        $user = User::factory()->create();
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs($user);
        AuditLog::creating(function (): void {
            throw new \RuntimeException('injected audit failure');
        });

        try {
            Livewire::test(ApiTokens::class)->set('name', 'audit-failure')->call('createToken');
            $this->fail('Injected audit failure did not occur');
        } catch (\RuntimeException $exception) {
            $this->assertSame('injected audit failure', $exception->getMessage());
        } finally {
            AuditLog::flushEventListeners();
        }

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_domain_creation_automatically_queues_zone_provisioning_and_nameserver_verification(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(CreateDomain::class)
            ->fillForm(['name' => 'Onboarding.Example.COM.'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $domain = Domain::query()->where('name', 'onboarding.example.com')->firstOrFail();
        $this->assertSame(DomainLifecycleState::PendingVerification, $domain->lifecycle_state);
        Queue::assertPushed(AllocateNameserverPair::class, fn ($job): bool => $job->domainId === $domain->id);
        $this->assertDatabaseHas('operations', [
            'type' => 'domain.nameservers_verify',
            'status' => 'pending',
        ]);
        Queue::assertNotPushed(VerifyDomainNameservers::class);
    }

    public function test_edge_creation_opens_a_one_time_deployment_neutral_enrollment_modal(): void
    {
        $admin = User::factory()->admin()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(CreateEdge::class)
            ->fillForm([
                'name' => 'pop-1',
                'cell_slot_count' => 8,
                'country_code' => 'IR',
                'continent_code' => 'AS',
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $edge = Edge::query()->where('name', 'pop-1')->firstOrFail();
        $enrollment = session('edge_enrollment');
        $this->assertIsArray($enrollment);
        $this->assertSame((string) $edge->id, $enrollment['edge_id']);
        $this->assertSame(64, strlen($enrollment['bootstrap_token']));
        $this->assertSame(hash('sha256', $enrollment['bootstrap_token']), $edge->bootstrap_token_hash);

        Livewire::test(ViewEdge::class, ['record' => $edge->id])
            ->assertSet('defaultAction', 'showEnrollment')
            ->mountAction('showEnrollment')
            ->assertActionMounted('showEnrollment')
            ->assertMountedActionModalSee([
                (string) $edge->id,
                $enrollment['bootstrap_token'],
                'Prepared edge host',
                'EDGE_ID='.((string) $edge->id),
                'EDGE_BOOTSTRAP_TOKEN='.$enrollment['bootstrap_token'],
                'sudo docker compose --env-file .env.prod --profile edge up -d',
                'No Fleet command',
            ])
            ->assertMountedActionModalDontSee('cdnfoundry-fleet')
            ->assertMountedActionModalDontSee('Fleet authority')
            ->assertMountedActionModalSee('cdn-enrollment', false)
            ->setActionData(['saved' => true])
            ->callMountedAction()
            ->assertSet('bootstrapToken', null)
            ->assertActionNotMounted()
            ->assertActionHidden('showEnrollment');

        $this->assertNull(session('edge_enrollment'));
    }

    public function test_identity_rotation_replaces_the_token_toast_with_guided_recovery_instructions(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $edge = Edge::query()->create([
            'name' => 'pop-rotate',
            'country_code' => 'IR',
            'continent_code' => 'AS',
            'identity_hash' => hash('sha256', 'old-identity'),
            'identity_certificate_serial' => 'old-serial',
            'registered_at' => now(),
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListEdges::class)
            ->assertTableActionHasUrl(
                'rotateIdentity',
                EdgeResource::getUrl('view', ['record' => $edge, 'action' => 'rotateIdentity']),
                $edge,
            );

        $component = Livewire::test(ViewEdge::class, ['record' => $edge->id])
            ->callAction('rotateIdentity', data: ['confirm_rotation' => true])
            ->assertHasNoActionErrors()
            ->assertActionMounted('showRotatedIdentity');

        $mountedActions = $component->get('mountedActions');
        $arguments = $mountedActions[array_key_last($mountedActions)]['arguments'];
        $token = $arguments['bootstrapToken'];

        $this->assertSame((string) $edge->id, $arguments['edgeId']);
        $this->assertSame('pop-rotate', $arguments['nodeName']);
        $this->assertSame(64, strlen($token));
        $this->assertSame(hash('sha256', $token), $edge->refresh()->bootstrap_token_hash);
        $this->assertNull($edge->identity_hash);
        $this->assertNull($edge->identity_certificate_serial);
        $this->assertNotNull($edge->identity_revoked_at);
        $this->assertNull($edge->registered_at);

        $component
            ->assertMountedActionModalSee([
                'The old certificate is revoked.',
                (string) $edge->id,
                $token,
                'EDGE_ID='.((string) $edge->id),
                'EDGE_BOOTSTRAP_TOKEN='.$token,
                'sudo docker compose --env-file .env.prod --profile edge up -d',
                'Restart the edge profile',
            ])
            ->assertMountedActionModalDontSee('cdnfoundry-fleet')
            ->assertMountedActionModalDontSee('clear-edge-bootstrap-token')
            ->assertMountedActionModalSee('cdn-enrollment-layout', false)
            ->assertMountedActionModalDontSee('cdn-rotation', false)
            ->assertMountedActionModalDontSee('New one-time bootstrap token')
            ->setActionData(['saved' => true])
            ->callMountedAction()
            ->assertActionNotMounted();

        Queue::assertPushed(ReconcilePlatformDnsIdentity::class);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'edge.identity_rotated',
            'subject_id' => (string) $edge->id,
        ]);
    }

    public function test_pool_policy_form_limits_replication_and_queues_reconciliation(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $shared = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $reserved = EdgePool::query()->create([
            'name' => 'ui-policy', 'kind' => 'reserved', 'enabled' => true,
            'minimum_ready_cells' => 1, 'replicas_per_edge' => 1, 'maximum_domains_per_cell' => 100,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditServicePool::class, ['record' => $shared->id])
            ->fillForm(['replicas_per_edge' => 2])
            ->call('save')
            ->assertHasFormErrors(['replicas_per_edge']);

        Livewire::test(EditServicePool::class, ['record' => $reserved->id])
            ->fillForm(['minimum_ready_cells' => 2, 'replicas_per_edge' => 2, 'maximum_domains_per_cell' => 80])
            ->call('save')
            ->assertHasNoFormErrors();

        $operation = Operation::query()->where('type', 'edge.global_reconcile')->latest('created_at')->firstOrFail();
        $this->assertSame(['pool_id' => $reserved->id, 'reason' => 'pool_policy_changed'], $operation->input);
        Queue::assertPushed(ReconcileAllEdgeDomains::class, fn (ReconcileAllEdgeDomains $job): bool => $job->operationId === $operation->id);
    }

    public function test_managed_waf_pool_workflow_uses_the_pinned_release_without_canary_input(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $pool = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditServicePool::class, ['record' => $pool->id])
            ->assertSee('Offer managed WAF protection')
            ->assertDontSee('WAF readiness')
            ->set('data.waf_capable', true)
            ->assertSet('data.waf_runtime_version', config('security.waf.ruleset'))
            ->call('save')
            ->assertHasNoFormErrors();

        $pool->refresh();
        $this->assertTrue($pool->waf_capable);
        $this->assertSame(config('security.waf.ruleset'), $pool->waf_runtime_version);
    }

    public function test_geo_cname_without_a_continent_saves_and_owner_conflicts_are_visible(): void
    {
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'geo-ui.example.test', 'display_name' => 'Geo UI', 'revision' => 1, 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(DnsRecordsRelationManager::class, [
            'ownerRecord' => $domain,
            'pageClass' => ViewDomain::class,
        ])->mountTableAction('create')
            ->set('mountedActions.0.data.type', 'CNAME')
            ->set('mountedActions.0.data.mode', 'geo_dns')
            ->set('mountedActions.0.data.name', 'regional')
            ->set('mountedActions.0.data.geo_default', ['default.example.net'])
            ->set('mountedActions.0.data.geo_countries', [['code' => 'IR', 'targets' => ['iran.example.net']]])
            ->set('mountedActions.0.data.geo_continents', [])
            ->set('mountedActions.0.data.ttl', 300)
            ->callMountedTableAction()
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('dns_records', [
            'domain_id' => $domain->id,
            'type' => 'CNAME',
            'name' => 'regional.geo-ui.example.test',
            'mode' => 'geo_dns',
        ]);
        $record = $domain->dnsRecords()->where('name', 'regional.geo-ui.example.test')->firstOrFail();
        $this->assertSame([], $record->geo_config['continents']);
        $this->assertSame(['iran.example.net.'], $record->geo_config['countries']['IR']);

        $domain->dnsRecords()->create(DnsRecordData::validate([
            'type' => 'A', 'name' => 'occupied', 'content' => '192.0.2.20', 'ttl' => 300,
        ], $domain->name));
        Livewire::test(DnsRecordsRelationManager::class, [
            'ownerRecord' => $domain->refresh(),
            'pageClass' => ViewDomain::class,
        ])->mountTableAction('create')
            ->set('mountedActions.0.data.type', 'CNAME')
            ->set('mountedActions.0.data.mode', 'geo_dns')
            ->set('mountedActions.0.data.name', 'occupied')
            ->set('mountedActions.0.data.geo_default', ['default.example.net'])
            ->set('mountedActions.0.data.geo_countries', [['code' => 'IR', 'targets' => ['iran.example.net']]])
            ->set('mountedActions.0.data.geo_continents', [])
            ->set('mountedActions.0.data.ttl', 300)
            ->callMountedTableAction()
            ->assertHasFormErrors(['name']);
    }

    public function test_plain_http_proxy_form_normalizes_tls_fields_and_reports_origin_errors(): void
    {
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'proxy-ui.example.test', 'display_name' => 'Proxy UI', 'revision' => 1, 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        $component = fn () => Livewire::test(DnsRecordsRelationManager::class, [
            'ownerRecord' => $domain->refresh(),
            'pageClass' => ViewDomain::class,
        ]);
        $input = [
            'type' => 'A',
            'mode' => 'proxied',
            'name' => 'www',
            'origin' => [
                'host' => '8.8.8.8',
                'scheme' => 'http',
                'port' => 443,
                'host_header' => 'www.proxy-ui.example.test',
                'sni' => 'must-be-removed.example.test',
                'verify_tls' => true,
                'connect_timeout_ms' => 2000,
                'response_timeout_ms' => 30000,
                'retry_count' => 0,
                'websocket' => false,
                'health_check' => ['enabled' => false, 'path' => '/', 'interval_seconds' => 300],
            ],
            'ttl' => 300,
        ];

        $component()->callTableAction('create', null, $input)->assertHasNoFormErrors();
        $origin = $domain->dnsRecords()->where('name', 'www.proxy-ui.example.test')->firstOrFail()->origin;
        $this->assertSame(80, $origin['port']);
        $this->assertFalse($origin['verify_tls']);
        $this->assertNull($origin['sni']);

        $blank = $input;
        $blank['name'] = 'checked';
        $blank['origin']['health_check'] = ['enabled' => true, 'path' => '', 'interval_seconds' => null];
        $component()->callTableAction('create', null, $blank)->assertHasNoFormErrors();
        $this->assertSame(['enabled' => true, 'path' => '/', 'interval_seconds' => 600],
            $domain->dnsRecords()->where('name', 'checked.proxy-ui.example.test')->firstOrFail()->origin['health_check']);

        $invalid = $input;
        $invalid['name'] = 'blocked';
        $invalid['origin']['host'] = '127.0.0.1';
        $component()->callTableAction('create', null, $invalid)->assertHasFormErrors(['origin.host']);
    }

    public function test_cells_show_enrollment_state_without_public_address_fields(): void
    {
        $admin = User::factory()->admin()->create();
        $edge = Edge::query()->create([
            'name' => 'edge-ui', 'country_code' => 'IR', 'continent_code' => 'AS',
        ]);
        $pool = EdgePool::query()->where('kind', 'shared')->orderBy('id')->firstOrFail();
        $cell = EdgeCell::query()->create([
            'edge_id' => $edge->id,
            'edge_pool_id' => $pool->id,
            'name' => $pool->name,
            'capacity' => [
                'cpu_usage' => 0.25,
                'memory_usage' => 67108864,
                'memory_limit' => 536870912,
                'cache_usage' => 10485760,
                'cache_limit' => 268435456,
                'temporary_storage_usage' => 1048576,
                'temporary_storage_limit' => 67108864,
            ],
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        $component = fn () => Livewire::test(CellsRelationManager::class, [
            'ownerRecord' => $edge->refresh(),
            'pageClass' => EditEdge::class,
        ]);

        $component()->assertSee('Awaiting agent enrollment')
            ->assertSee($pool->name)
            ->assertSee('64.0 MiB of 512.0 MiB')
            ->toggleAllTableColumns()
            ->assertSee('10.0 MiB of 256.0 MiB')
            ->assertSee('1.00 MiB of 64.0 MiB');
        $this->assertDatabaseHas('edge_cells', [
            'id' => $cell->id,
        ]);
    }

    public function test_cache_actions_save_visible_bounded_state_and_queue_purges(): void
    {
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'cache-ui.example.test', 'display_name' => 'Cache UI', 'revision' => 1, 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        $component = fn () => Livewire::test(ViewDomain::class, ['record' => $domain->id]);

        $component()->assertSee('Cache UI')->assertSee('cache-ui.example.test')
            ->assertSee('More actions')->assertSee('Delivery')->assertSee('Cache')->assertSee('TLS')->assertSee('Protection')
            ->assertDontSee('Deploy proxy configuration')
            ->assertSeeHtml('data-testid="overview-action-cache-settings"')->assertSeeHtml('data-testid="overview-action-development-mode"')->assertSeeHtml('data-testid="overview-action-purge-cache"')
            ->callAction('cacheSettings', data: [
                'enabled' => true, 'edge_ttl_seconds' => 600, 'browser_ttl_seconds' => 120,
                'maximum_object_bytes' => 104857600, 'respect_origin_headers' => true,
                'query_policy' => 'include_all', 'query_parameters' => [], 'ignore_cookie_names' => ['session_id', '_ga_*'],
                'status_ttl_seconds' => ['200' => 600, '404' => 30], 'admission_requests' => 2,
                'stale_if_error_seconds' => 30, 'stale_while_revalidate_seconds' => 15,
                'mode' => 'normal', 'maximum_variants_per_resource' => 16,
            ])->assertHasNoActionErrors();
        $this->assertSame(600, $domain->refresh()->cache_settings['edge_ttl_seconds']);
        $this->assertSame(['session_id', '_ga_*'], $domain->cache_settings['ignore_cookie_names']);
        $this->assertArrayNotHasKey('path_rules', $domain->cache_settings);

        $component()->callAction('developmentMode', data: ['duration_minutes' => 30])->assertHasNoActionErrors();
        $this->assertTrue($domain->refresh()->cache_development_mode_until->isFuture());

        $component()->callAction('purgeCache', data: ['type' => 'urls', 'urls' => "https://cache-ui.example.test/app.css\n"])->assertHasNoActionErrors();
        $this->assertDatabaseHas('cache_purges', ['domain_id' => $domain->id, 'type' => 'urls', 'status' => 'succeeded']);
    }

    public function test_custom_tls_mode_without_a_certificate_is_reported_as_an_action_validation_error(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create([
            'name' => 'custom-tls-ui.example.test',
            'display_name' => 'Custom TLS UI',
            'nameservers_verified_at' => now(),
            'revision' => 1,
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->callAction('tlsMode', data: ['mode' => 'custom'])
            ->assertHasActionErrors(['mode']);

        $this->assertSame('managed', $domain->refresh()->tls_mode);
        $this->assertSame(1, $domain->revision);
        Queue::assertNothingPushed();
    }

    public function test_security_profile_action_reacts_to_presets_and_refreshes_the_saved_profile(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'security-ui.example.test', 'display_name' => 'Security UI', 'revision' => 1, 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->mountAction('securitySettings')
            ->assertSet('mountedActions.0.data.profile', 'standard')
            ->set('mountedActions.0.data.profile', 'protected')
            ->assertSet('mountedActions.0.data.limits.requests_per_second', 50)
            ->assertSet('mountedActions.0.data.limits.origin_retry_limit', 1)
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('protected', $domain->refresh()->security_settings['profile']);
        $this->assertSame(2, $domain->revision);
        Queue::assertPushed(ReconcileEdgeDomain::class, fn (ReconcileEdgeDomain $job): bool => $job->domainId === $domain->id);
    }

    public function test_the_waf_dialog_saves_adjustments_to_the_managed_rules(): void
    {
        Queue::fake();
        EdgePool::query()->where('kind', 'shared')->update(['waf_capable' => true, 'waf_runtime_version' => 'sha256:test']);
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'waf-ui.example.test', 'display_name' => 'WAF UI', 'revision' => 1, 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->mountAction('wafProfile')
            ->assertSet('mountedActions.0.data.profile', 'off')
            ->fillForm(['profile' => 'balanced', 'paranoia_level' => 2, 'inbound_threshold' => 7, 'disabled_categories' => ['xss'], 'disabled_rules' => [942100], 'log_only_rules' => [913100]])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $domain->refresh();
        $this->assertSame('balanced', $domain->waf_profile);
        $this->assertSame(['paranoia_level' => 2, 'inbound_threshold' => 7, 'disabled_categories' => ['xss'], 'disabled_rules' => [942100], 'log_only_rules' => [913100], 'scoped_exclusions' => []], $domain->waf_tuning);
        Queue::assertPushed(ReconcileEdgeDomain::class);

        // An exclusion scoped to a path prefix and a method is saved with the other adjustments; one without a scope is refused.
        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->mountAction('wafProfile')
            ->fillForm(['scoped_exclusions' => [['categories' => ['xss'], 'rules' => [], 'path_prefix' => '/api/webhooks', 'methods' => ['POST']]]])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertSame([['rules' => [], 'categories' => ['xss'], 'path_prefix' => '/api/webhooks', 'methods' => ['POST']]], $domain->refresh()->waf_tuning['scoped_exclusions']);
        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->mountAction('wafProfile')
            ->fillForm(['scoped_exclusions' => [['categories' => ['xss'], 'rules' => [], 'path_prefix' => '', 'methods' => []]]])
            ->callMountedAction();
        $this->assertSame('/api/webhooks', $domain->refresh()->waf_tuning['scoped_exclusions'][0]['path_prefix'], 'an exclusion with no scope is refused and the saved one stays');

        // The dialog opens with the saved adjustments, and clearing every field clears the tuning.
        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->mountAction('wafProfile')
            ->assertSet('mountedActions.0.data.disabled_rules', [942100])
            ->fillForm(['paranoia_level' => null, 'inbound_threshold' => null, 'disabled_categories' => [], 'disabled_rules' => [], 'log_only_rules' => [], 'scoped_exclusions' => []])
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertNull($domain->refresh()->waf_tuning);
    }

    public function test_the_security_alert_dialog_saves_shows_and_removes_the_threshold(): void
    {
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'alert-ui.example.test', 'display_name' => 'Alert UI', 'revision' => 1, 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->assertDontSee('Remove alert')->mountAction('securityAlert')->assertSet('mountedActions.0.data.period_minutes', 5)
            ->fillForm(['threshold' => 250, 'period_minutes' => 15])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(['threshold' => 250, 'period_minutes' => 15], $domain->refresh()->security_alert);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->mountAction('securityAlert')->assertSet('mountedActions.0.data.threshold', 250)
            ->fillForm(['threshold' => 0])->callMountedAction()->assertHasActionErrors(['threshold']);
        $this->assertSame(250, $domain->refresh()->security_alert['threshold']);
        Livewire::test(ViewDomain::class, ['record' => $domain->id])->callAction(['securityAlert', 'turnOff']);
        $this->assertNull($domain->refresh()->security_alert);
    }

    public function test_domain_can_be_deleted_from_the_domain_page_and_the_action_then_disappears(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'delete-ui.example.test', 'display_name' => 'Delete UI', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->assertActionVisible('deleteDomain')
            ->callAction('deleteDomain')
            ->assertHasNoActionErrors()
            ->assertActionHidden('deleteDomain');

        $this->assertSame('deprovisioning', $domain->refresh()->lifecycle_state->value);
        $this->assertDatabaseHas('operations', ['type' => 'domain.deprovision', 'status' => 'pending']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'domain.deprovisioning_started']);
    }

    public function test_domain_maintenance_is_a_clear_reversible_action(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'maintenance-ui.example.test', 'display_name' => 'Maintenance UI', 'revision' => 1, 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->assertSeeHtml('data-testid="overview-action-start-maintenance"')
            ->assertSee('Under attack mode')
            ->assertDontSee('Enable Under Attack mode')
            ->assertSee('Firewall (WAF)')
            ->callAction('startMaintenance', data: ['body' => 'Planned maintenance'])
            ->assertHasNoActionErrors();

        $this->assertSame(['status' => 503, 'body' => 'Planned maintenance'], $domain->refresh()->proxy_settings['maintenance']);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->assertSeeHtml('data-testid="overview-action-end-maintenance"')
            ->callAction('endMaintenance')
            ->assertHasNoActionErrors();

        $this->assertNull($domain->refresh()->proxy_settings['maintenance']);
        $this->assertSame(3, $domain->revision);
        Queue::assertPushed(ReconcileEdgeDomain::class, 1);
    }

    public function test_disabling_from_the_domain_panel_automatically_queues_edge_reconciliation(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create([
            'name' => 'disable-ui.example.test',
            'display_name' => 'Disable UI',
            'lifecycle_state' => DomainLifecycleState::Active,
            'revision' => 4,
        ]);
        $edge = Edge::query()->create([
            'name' => 'disable-ui-edge', 'country_code' => 'IR', 'continent_code' => 'AS',
        ]);
        EdgeArtifact::query()->create([
            'edge_id' => $edge->id, 'domain_id' => $domain->id, 'revision' => 4, 'kind' => 'domain',
            'payload' => ['revision' => 4], 'checksum' => str_repeat('a', 64), 'signature' => str_repeat('b', 64),
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->callAction('disable')
            ->assertHasNoActionErrors();

        $this->assertSame(DomainLifecycleState::Disabled, $domain->refresh()->lifecycle_state);
        $this->assertSame(5, $domain->revision);
        Queue::assertPushed(ReconcileEdgeDomain::class, fn (ReconcileEdgeDomain $job): bool => $job->domainId === $domain->id);
    }

    public function test_administrator_can_queue_global_reconciliation_and_bounded_usage_rebuilds(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'usage-ui.example.test', 'display_name' => 'Usage UI', 'nameservers_verified_at' => now()]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListDnsClusters::class)->callAction('reconcileAllZones')->assertHasNoActionErrors();
        Livewire::test(ListEdges::class)->callAction('reconcileAllDomains')->assertHasNoActionErrors();
        Livewire::test(Telemetry::class)->callAction('rebuildUsage', data: [
            'domain_id' => $domain->id,
            'from' => '2026-07-20 08:00:00',
            'to' => '2026-07-20 10:00:00',
        ])->assertHasNoActionErrors();

        $this->assertSame(1, Operation::query()->where('type', 'dns.global_reconcile')->count());
        $this->assertSame(1, Operation::query()->where('type', 'edge.global_reconcile')->count());
        $this->assertDatabaseHas('operations', [
            'type' => 'usage.rebuild',
            'actor_id' => $admin->id,
        ]);
        Queue::assertPushed(ReconcileAllDnsZones::class);
        Queue::assertPushed(ReconcileAllEdgeDomains::class);
        Queue::assertPushed(BuildUsageRollups::class);
    }

    public function test_domain_delivery_status_lists_active_and_target_cells_by_edge(): void
    {
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'cells-ui.example.test', 'display_name' => 'Cells UI', 'revision' => 4, 'nameservers_verified_at' => now()]);
        $source = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $target = EdgePool::query()->where('kind', 'quarantine')->firstOrFail();
        $edge = Edge::query()->create(['name' => 'cells-ui-edge', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $activeCell = $edge->cells()->create(['slot' => 1, 'edge_pool_id' => $source->id, 'status' => 'assigned']);
        $targetCell = $edge->cells()->create(['slot' => 2, 'edge_pool_id' => $target->id, 'status' => 'assigned']);
        DomainEdgePlacement::query()->create(['domain_id' => $domain->id, 'active_pool_id' => $source->id, 'target_pool_id' => $target->id, 'desired_revision' => 4, 'state' => 'deploying']);
        DomainEdgeCell::query()->create([
            'domain_id' => $domain->id, 'edge_id' => $edge->id, 'replica' => 1,
            'active_cell_id' => $activeCell->id, 'target_cell_id' => $targetCell->id,
            'desired_revision' => 4, 'state' => 'deploying',
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->assertSee('Target cells')
            ->assertSee('cells-ui-edge replica 1: cell-01 (deploying)')
            ->assertSee('cells-ui-edge replica 1: cell-02 (deploying)');
    }

    public function test_domain_user_does_not_see_pool_cell_or_edge_names_or_the_raw_placement_error(): void
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'hidden-cells.example.test', 'display_name' => 'Hidden cells', 'revision' => 4, 'nameservers_verified_at' => now()]);
        $source = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $edge = Edge::query()->create(['name' => 'hidden-cells-edge', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $cell = $edge->cells()->create(['slot' => 1, 'edge_pool_id' => $source->id, 'status' => 'assigned']);
        DomainEdgePlacement::query()->create(['domain_id' => $domain->id, 'active_pool_id' => $source->id, 'desired_revision' => 4, 'state' => 'failed', 'last_error' => 'cell-01 on hidden-cells-edge rejected the bundle']);
        DomainEdgeCell::query()->create(['domain_id' => $domain->id, 'edge_id' => $edge->id, 'replica' => 1, 'active_cell_id' => $cell->id, 'desired_revision' => 4, 'state' => 'active']);
        $domain->users()->attach($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs($user);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->assertDontSee('hidden-cells-edge')
            ->assertDontSee('rejected the bundle')
            ->assertDontSee($source->name)
            ->assertSee('has not reached every edge yet');
        Livewire::test(DomainNeedsAttention::class, ['record' => $domain])
            ->assertDontSee('rejected the bundle')
            ->assertSee('has not reached every edge yet');
    }

    public function test_administrator_can_assign_a_free_cell_from_the_edge_screen(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $pool = EdgePool::query()->create(['name' => 'ui-cell-target', 'kind' => 'reserved', 'enabled' => false]);
        $edge = Edge::query()->create(['name' => 'ui-free-cell-edge', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $cell = $edge->cells()->create(['slot' => 2, 'status' => 'unassigned']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $component = fn () => Livewire::test(CellsRelationManager::class, [
            'ownerRecord' => $edge,
            'pageClass' => EditEdge::class,
        ]);
        $component()->callTableAction('assignPool', $cell, [
            'edge_pool_id' => $pool->id,
        ])->assertHasNoFormErrors();

        $this->assertDatabaseHas('edge_cells', [
            'id' => $cell->id, 'edge_pool_id' => $pool->id, 'status' => 'assigned',
        ]);
        $operation = Operation::query()->where('type', 'edge.global_reconcile')->firstOrFail();
        $this->assertSame(['pool_id' => $pool->id, 'cell_id' => $cell->id], $operation->input);
        Queue::assertPushed(ReconcileAllEdgeDomains::class, fn (ReconcileAllEdgeDomains $job): bool => $job->operationId === $operation->id);
    }

    public function test_administrator_can_unassign_a_pool_from_an_edge_cell(): void
    {
        $admin = User::factory()->admin()->create();
        $pool = EdgePool::query()->create([
            'name' => 'ui-cell-remove', 'kind' => 'shared', 'routing_mode' => 'simple_anycast',
            'anycast_ipv4' => '198.51.100.80', 'enabled' => false,
        ]);
        $edge = Edge::query()->create(['name' => 'ui-remove-cell-edge', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $cell = $edge->cells()->create(['slot' => 3, 'edge_pool_id' => $pool->id, 'status' => 'assigned']);
        $pool->endpoints()->create(['edge_id' => $edge->id, 'revision' => 1, 'gateway_state' => 'pending']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(CellsRelationManager::class, [
            'ownerRecord' => $edge,
            'pageClass' => EditEdge::class,
        ])->assertSee('Unassign service pool')
            ->callTableAction('unassignPool', $cell)
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('edge_cells', ['id' => $cell->id, 'edge_pool_id' => null, 'status' => 'unassigned']);
        $this->assertDatabaseMissing('edge_pool_endpoints', ['edge_id' => $edge->id, 'edge_pool_id' => $pool->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'edge.pool_cell_unassigned']);
    }

    public function test_administrator_can_move_a_domain_to_another_service_pool(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'move-ui.example.test', 'display_name' => 'Move UI', 'revision' => 5, 'nameservers_verified_at' => now()]);
        $domain->dnsRecords()->create(DnsRecordData::validate([
            'type' => 'A', 'name' => 'www', 'content' => '192.0.2.25', 'ttl' => 300, 'mode' => 'proxied',
            'origin' => [
                'host' => '8.8.8.8', 'port' => 80, 'scheme' => 'http', 'host_header' => 'www.move-ui.example.test',
                'sni' => null, 'verify_tls' => false, 'connect_timeout_ms' => 2000, 'response_timeout_ms' => 30000,
                'retry_count' => 0, 'websocket' => false, 'health_check' => null,
            ],
        ], $domain->name));
        $source = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $target = EdgePool::query()->create(['name' => 'move-ui-target', 'kind' => 'reserved', 'enabled' => true]);
        DomainEdgePlacement::query()->create([
            'domain_id' => $domain->id, 'active_pool_id' => $source->id,
            'desired_revision' => $domain->revision, 'state' => 'active',
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->callAction('moveEdgePool', data: ['pool_id' => $target->id])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('domain_edge_placements', [
            'domain_id' => $domain->id, 'active_pool_id' => $source->id, 'target_pool_id' => $target->id,
            'desired_revision' => 6, 'state' => 'deploying',
        ]);
        $operation = Operation::query()->where('type', 'edge.domain_reconcile')->firstOrFail();
        $this->assertSame(['domain_id' => $domain->id], $operation->input);
        Queue::assertPushed(ReconcileEdgeDomain::class, fn (ReconcileEdgeDomain $job): bool => $job->domainId === $domain->id);
    }

    public function test_operation_copy_control_contains_the_complete_identifier(): void
    {
        $admin = User::factory()->admin()->create();
        $operation = Operation::query()->create([
            'actor_id' => $admin->id, 'type' => 'edge.global_reconcile', 'status' => 'pending', 'input' => [],
        ]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $html = Livewire::test(ListOperations::class)->html();

        $this->assertMatchesRegularExpression(
            '/navigator\\.clipboard\\.writeText\\([^)]*'.preg_quote($operation->id, '/').'/s',
            html_entity_decode($html),
        );
    }

    public function test_service_pool_list_has_no_global_cell_assignment_action(): void
    {
        $admin = User::factory()->admin()->create();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $this->assertStringNotContainsString('Reconcile cells', Livewire::test(ListEdgePools::class)->html());
        $this->assertDatabaseMissing('operations', ['type' => 'edge.pool_provision']);
    }

    public function test_administrator_can_delete_an_empty_disabled_service_pool(): void
    {
        $admin = User::factory()->admin()->create();
        $pool = EdgePool::query()->create(['name' => 'ui-delete-pool', 'kind' => 'shared', 'enabled' => false]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListEdgePools::class)
            ->callTableAction('delete', $pool)
            ->assertHasNoFormErrors();

        $this->assertDatabaseMissing('edge_pools', ['id' => $pool->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'edge.pool_deleted', 'subject_id' => (string) $pool->id]);
    }

    public function test_domain_dns_reconcile_action_reuses_the_policy_aware_endpoint(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $domain = Domain::query()->create([
            'name' => 'reconcile-ui.example.test',
            'display_name' => 'Reconcile UI',
            'nameservers_verified_at' => now(),
            'lifecycle_state' => DomainLifecycleState::Active,
            'revision' => 3,
        ]);
        $domain->users()->attach($user);
        $domain->dnsRecords()->create(DnsRecordData::validate([
            'type' => 'A',
            'name' => 'www',
            'content' => '192.0.2.20',
            'ttl' => 300,
            'mode' => 'proxied',
            'origin' => [
                'host' => '8.8.8.8', 'port' => 443, 'scheme' => 'https',
                'host_header' => 'www.reconcile-ui.example.test', 'sni' => 'www.reconcile-ui.example.test',
                'verify_tls' => true, 'connect_timeout_ms' => 2000, 'response_timeout_ms' => 30000,
                'retry_count' => 0, 'websocket' => false, 'health_check' => null,
            ],
        ], $domain->name));
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $this->actingAs($user);

        Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->callAction('reconcileDns')->assertHasNoActionErrors();

        $this->assertDatabaseHas('operations', ['type' => 'dns.zone_reconcile', 'actor_id' => $user->id]);
        Queue::assertPushed(ReconcileDnsZone::class, fn (ReconcileDnsZone $job): bool => $job->domainId === $domain->id);
    }
}
