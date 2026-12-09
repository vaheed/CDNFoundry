<?php

namespace Tests\Feature;

use App\Actions\PromoteReadyEdgePlacements;
use App\Enums\UserType;
use App\Filament\Domain\Resources\Domains\Pages\ViewDomain;
use App\Jobs\ReconcileEdgeDomain;
use App\Models\DnsCluster;
use App\Models\DnsDeployment;
use App\Models\Domain;
use App\Models\Edge;
use App\Models\EdgeArtifact;
use App\Models\EdgePool;
use App\Models\Operation;
use App\Models\PlatformDnsSetting;
use App\Models\TlsOrder;
use App\Models\User;
use App\Support\DomainDeliveryStatus;
use App\Support\EdgeCertificateAuthority;
use App\Support\ManagedCertificateNames;
use App\Support\PowerDnsZone;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class DomainDeliveryStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private DnsCluster $cluster;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->user = User::factory()->create();
        $this->admin = User::factory()->create(['type' => UserType::Admin]);
        $this->cluster = DnsCluster::query()->create([
            'name' => 'dns-internal-eu', 'location' => 'eu', 'enabled' => true, 'api_url' => 'http://pdns.test', 'api_key' => 'key',
            'server_id' => 'localhost', 'nameservers' => [['hostname' => 'ns1.cdnf.test']], 'capacity_zones' => 1000,
        ]);
        PlatformDnsSetting::query()->create([
            'id' => 1, 'platform_domain' => 'cdnf.test', 'proxy_hostname' => 'proxy.cdnf.test',
            'nameservers' => [['hostname' => 'ns1.cdnf.test', 'ipv4' => '192.0.2.1', 'ipv6' => '2001:db8::1'], ['hostname' => 'ns2.cdnf.test', 'ipv4' => '192.0.2.2', 'ipv6' => '2001:db8::2']],
            'soa_primary' => 'ns1.cdnf.test', 'soa_mailbox' => 'hostmaster.cdnf.test', 'soa_refresh' => 3600,
            'soa_retry' => 600, 'soa_expire' => 604800, 'soa_minimum_ttl' => 300, 'default_ttl' => 300,
        ]);
    }

    public function test_only_the_assigned_user_and_administrators_may_read_it_with_a_session_or_a_token(): void
    {
        $domain = $this->domain();
        $path = "/api/domains/{$domain->id}/delivery-status";

        $this->getJson($path)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($path)->assertNotFound();
        $this->actingAs($this->user)->getJson($path)->assertOk()->assertJsonPath('data.domain_id', $domain->id);
        $this->actingAs($this->admin)->getJson($path)->assertOk();

        $this->app['auth']->forgetGuards();
        $token = $this->user->createToken('read', ['read'], now()->addDay())->plainTextToken;
        $this->withToken($token)->getJson($path)->assertOk();

        $this->app['auth']->forgetGuards();
        $other = $this->domain('other.test');
        $scoped = $this->user->createTokenWithinLimit('scoped', 'name', ['read'], now()->addDay(), [$other->id])->plainTextToken;
        $this->assertContains($this->withToken($scoped)->getJson($path)->status(), [403, 404]);

        $this->app['auth']->forgetGuards();
        $this->user->forceFill(['disabled_at' => now()])->save();
        $this->withoutToken()->actingAs($this->user->refresh())->getJson($path)->assertNotFound();
    }

    public function test_a_dns_only_domain_is_live_and_an_edge_only_revision_does_not_make_dns_pending(): void
    {
        $domain = $this->domain();
        $this->publishDns($domain);

        $this->delivery($domain)->assertJsonPath('data.state', 'live')->assertJsonPath('data.desired_revision', 1)
            ->assertJsonPath('data.applied_revision', 1)->assertJsonPath('data.dns.state', 'live')
            ->assertJsonPath('data.edge.state', 'not_required')->assertJsonPath('data.certificate.state', 'not_required')
            ->assertJsonPath('data.failing_step', null)->assertJsonPath('data.next_action', null);

        // The SOA serial follows the revision, so only the rest of the zone says whether something is waiting.
        $domain->forceFill(['revision' => 5])->save();
        $this->delivery($domain)->assertJsonPath('data.state', 'live')->assertJsonPath('data.applied_revision', 5);
    }

    public function test_an_unpublished_record_is_pending_and_a_failed_publication_names_the_step(): void
    {
        $domain = $this->domain();
        $this->publishDns($domain);
        $domain->dnsRecords()->create(['type' => 'TXT', 'name' => $domain->name, 'content' => 'new', 'ttl' => 300, 'content_hash' => hash('sha256', 'new')]);
        $domain->forceFill(['revision' => 2])->save();

        $this->delivery($domain)->assertJsonPath('data.state', 'pending')->assertJsonPath('data.dns.state', 'pending')
            ->assertJsonPath('data.dns.current_targets', 0)->assertJsonPath('data.applied_revision', 1)
            ->assertJsonPath('data.next_action.code', 'wait')->assertJsonPath('data.failing_step', null);

        DnsDeployment::query()->update(['status' => 'failed', 'failure_class' => 'platform', 'last_error' => 'dns-internal-eu answered 502']);
        $response = $this->delivery($domain)->assertJsonPath('data.state', 'failed')->assertJsonPath('data.failing_step', 'dns')
            ->assertJsonPath('data.dns.reason', 'publish_failed')->assertJsonPath('data.next_action.code', 'contact_administrator')
            ->assertJsonMissingPath('data.dns.errors')->assertJsonMissingPath('data.edge.waiting');
        $this->assertStringNotContainsString('dns-internal-eu', $response->getContent());

        $this->delivery($domain, $this->admin)->assertJsonPath('data.next_action.code', 'reconcile_dns')
            ->assertJsonPath('data.dns.errors.0.cluster', 'dns-internal-eu')->assertJsonPath('data.dns.errors.0.message', 'dns-internal-eu answered 502');

        DnsDeployment::query()->update(['failure_class' => 'customer_content']);
        $this->delivery($domain)->assertJsonPath('data.dns.reason', 'records_rejected')->assertJsonPath('data.next_action.code', 'review_dns_records');
    }

    public function test_edges_are_pending_until_each_one_acknowledges_the_published_configuration(): void
    {
        $domain = $this->domain();
        $this->proxy($domain);
        $first = $this->edge('edge-internal-one');
        $second = $this->edge('edge-internal-two');
        $operation = Operation::coalesceDomain('edge.domain_reconcile', $domain->id);

        $this->delivery($domain)->assertJsonPath('data.edge.state', 'pending')->assertJsonPath('data.edge.edges', 0);
        $this->delivery($domain, $this->admin)->assertJsonPath('data.edge.state', 'pending');

        (new ReconcileEdgeDomain($domain->id))->handle();
        $this->publishDns($domain);
        $response = $this->delivery($domain)->assertJsonPath('data.state', 'pending')->assertJsonPath('data.edge.edges', 2)
            ->assertJsonPath('data.edge.pending_edges', 2)->assertJsonPath('data.edge.applied_revision', null);
        $this->assertStringNotContainsString('edge-internal', $response->getContent());
        $this->assertStringNotContainsString('cell-0', $response->getContent());
        $this->assertStringNotContainsString($first->id, $response->getContent());
        $this->delivery($domain, $this->admin)->assertJsonPath('data.edge.waiting.0.name', 'edge-internal-one');

        $this->acknowledge($first);
        $this->acknowledge($second);
        PromoteReadyEdgePlacements::execute();
        $this->publishDns($domain);
        $this->certificateFor($domain);

        $this->assertSame('succeeded', $operation->refresh()->status);
        $this->delivery($domain)->assertJsonPath('data.edge.state', 'live')->assertJsonPath('data.edge.pending_edges', 0)
            ->assertJsonPath('data.edge.applied_revision', 1)->assertJsonPath('data.state', 'live')
            ->assertJsonPath('data.certificate.state', 'active')->assertJsonPath('data.next_action', null);

        // One edge falling behind after promotion is still reported, and a silent edge is the administrator's job.
        $domain->forceFill(['revision' => 2])->save();
        $domain->dnsRecords()->where('mode', 'proxied')->update(['ttl' => 120]);
        (new ReconcileEdgeDomain($domain->id))->handle();
        $this->acknowledge($first);
        $second->forceFill(['last_heartbeat_at' => now()->subHour()])->save();
        PromoteReadyEdgePlacements::execute();
        $this->publishDns($domain);

        $this->delivery($domain)->assertJsonPath('data.state', 'pending')->assertJsonPath('data.edge.pending_edges', 1)
            ->assertJsonPath('data.next_action.code', 'wait');
        $this->delivery($domain, $this->admin)->assertJsonPath('data.edge.waiting.0.name', 'edge-internal-two')
            ->assertJsonPath('data.edge.waiting.0.reporting', false)->assertJsonPath('data.next_action.code', 'check_edges');

        $second->forceFill(['enabled' => false])->save();
        $this->delivery($domain)->assertJsonPath('data.edge.pending_edges', 0);
    }

    public function test_an_edge_rejection_fails_the_edge_step_and_hides_its_detail_from_the_domain_user(): void
    {
        $domain = $this->domain();
        $this->proxy($domain);
        [$edge, $headers] = $this->identifiedEdge('edge-internal-one');
        Operation::coalesceDomain('edge.domain_reconcile', $domain->id);
        (new ReconcileEdgeDomain($domain->id))->handle();
        $this->publishDns($domain);
        $this->certificateFor($domain);
        $this->withHeaders($headers)->postJson('/edge/v1/config/rejected', [
            'sequence' => EdgeArtifact::query()->where('edge_id', $edge->id)->max('sequence'),
            'reason' => 'candidate_validation_failed', 'details' => 'cell-01 refused the bundle',
        ])->assertOk();
        $this->flushHeaders();

        $response = $this->delivery($domain)->assertJsonPath('data.state', 'failed')->assertJsonPath('data.failing_step', 'edge')
            ->assertJsonPath('data.edge.reason', 'edge_rejected')->assertJsonPath('data.next_action.code', 'contact_administrator');
        $this->assertStringNotContainsString('cell-01', $response->getContent());
        $this->delivery($domain, $this->admin)->assertJsonPath('data.next_action.code', 'retry_deployment')
            ->assertJsonPath('data.edge.error', 'candidate_validation_failed: cell-01 refused the bundle')
            ->assertJsonPath('data.edge.waiting.0.rejected', true);

        // A new attempt is under way, so the domain is no longer reported as failed once the edge accepts it.
        $domain->forceFill(['revision' => 2])->save();
        Operation::coalesceDomain('edge.domain_reconcile', $domain->id);
        (new ReconcileEdgeDomain($domain->id))->handle();
        $this->acknowledge($edge);
        $edge->forceFill(['capacity' => ['listener_ready' => true]])->save();
        PromoteReadyEdgePlacements::execute();
        $this->publishDns($domain);
        $this->delivery($domain)->assertJsonPath('data.state', 'live');
    }

    public function test_a_deployment_that_cannot_be_compiled_fails_until_a_later_configuration_exists(): void
    {
        $domain = $this->domain();
        $this->proxy($domain);
        $this->publishDns($domain);
        $this->certificateFor($domain);
        Operation::query()->create([
            'type' => 'edge.domain_reconcile', 'status' => 'failed', 'input' => ['domain_id' => $domain->id],
            'error' => 'No enabled edge pool exists.', 'finished_at' => now(),
        ]);

        $this->delivery($domain)->assertJsonPath('data.edge.state', 'failed')->assertJsonPath('data.edge.reason', 'deployment_failed')
            ->assertJsonMissingPath('data.edge.error');
        $this->delivery($domain, $this->admin)->assertJsonPath('data.edge.error', 'No enabled edge pool exists.');
    }

    public function test_certificate_states_cover_waiting_issuing_refused_expired_and_uncovered(): void
    {
        $domain = $this->domain();
        $this->proxy($domain);
        $this->publishDns($domain);

        $this->delivery($domain)->assertJsonPath('data.certificate.state', 'pending')->assertJsonPath('data.certificate.reason', 'not_yet_ordered');

        $names = ManagedCertificateNames::requiredSets($domain)[0];
        $order = TlsOrder::query()->create(['domain_id' => $domain->id, 'status' => 'pending', 'names' => $names, 'names_hash' => hash('sha256', implode("\0", $names))]);
        $this->delivery($domain)->assertJsonPath('data.certificate.reason', 'issuing');

        $order->update(['status' => 'failed', 'failure_class' => 'customer', 'last_error' => 'CAA record forbids issuance', 'finished_at' => now()]);
        $this->delivery($domain)->assertJsonPath('data.certificate.state', 'failed')->assertJsonPath('data.certificate.reason', 'authority_refused')
            ->assertJsonPath('data.state', 'failed')->assertJsonMissingPath('data.certificate.error');
        $this->delivery($domain, $this->admin)->assertJsonPath('data.certificate.error', 'CAA record forbids issuance');

        $order->update(['failure_class' => 'platform']);
        $this->delivery($domain)->assertJsonPath('data.certificate.reason', 'issuance_failed');

        // A valid certificate keeps serving while its renewal fails.
        $certificate = $this->certificateFor($domain);
        $this->delivery($domain)->assertJsonPath('data.certificate.state', 'active')->assertJsonPath('data.certificate.renewal_failing', true);

        $certificate->update(['kind' => 'custom', 'names' => ['unrelated.test']]);
        $domain->forceFill(['tls_mode' => 'custom', 'active_tls_certificate_id' => $certificate->id])->save();
        $this->delivery($domain)->assertJsonPath('data.certificate.reason', 'hostname_not_covered')->assertJsonPath('data.next_action.code', 'upload_certificate');
        $certificate->update(['names' => ['*.'.$domain->name], 'expires_at' => now()->subDay()]);
        $this->delivery($domain)->assertJsonPath('data.certificate.reason', 'certificate_expired');

        $domain->forceFill(['tls_mode' => 'disabled'])->save();
        $this->delivery($domain)->assertJsonPath('data.certificate.state', 'not_required');
    }

    public function test_lifecycle_states_report_what_the_owner_has_to_do(): void
    {
        $domain = $this->domain();
        $domain->forceFill(['lifecycle_state' => 'pending_verification', 'nameservers_verified_at' => null])->save();
        $this->delivery($domain)->assertJsonPath('data.state', 'waiting_for_verification')->assertJsonPath('data.next_action.code', 'verify_nameservers')
            ->assertJsonPath('data.applied_revision', null);

        $domain->forceFill(['nameservers_verified_at' => now()])->save();
        $this->delivery($domain)->assertJsonPath('data.state', 'waiting_for_activation')->assertJsonPath('data.next_action.code', 'activate_domain');

        $domain->forceFill(['lifecycle_state' => 'disabled'])->save();
        $this->delivery($domain)->assertJsonPath('data.state', 'disabled')->assertJsonPath('data.dns.state', 'not_required');

        Operation::coalesceDomain('edge.domain_reconcile', $domain->id);
        $this->delivery($domain)->assertJsonPath('data.state', 'pending')->assertJsonPath('data.edge.state', 'pending');

        $domain->forceFill(['lifecycle_state' => 'deprovisioning'])->save();
        Operation::query()->delete();
        $this->delivery($domain)->assertJsonPath('data.state', 'deprovisioning')->assertJsonPath('data.next_action', null);
    }

    public function test_no_enabled_dns_cluster_is_a_failure(): void
    {
        $domain = $this->domain();
        $this->cluster->update(['enabled' => false]);

        $this->delivery($domain)->assertJsonPath('data.dns.reason', 'no_dns_cluster')->assertJsonPath('data.state', 'failed');
        $this->delivery($domain, $this->admin)->assertJsonPath('data.next_action.code', 'enable_dns_cluster');
    }

    public function test_reading_the_status_changes_nothing_and_its_queries_do_not_grow_with_the_edges(): void
    {
        $domain = $this->domain();
        $this->proxy($domain);
        $this->edge('edge-internal-one');
        (new ReconcileEdgeDomain($domain->id))->handle();
        $this->publishDns($domain);
        $count = function () use ($domain): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            DomainDeliveryStatus::for($domain, true);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertSame([], array_values(array_filter($queries, fn (array $query): bool => ! str_starts_with(strtolower($query['query']), 'select'))));

            return count($queries);
        };
        $before = $count();

        foreach (['two', 'three', 'four'] as $name) {
            $edge = $this->edge("edge-internal-{$name}");
            EdgeArtifact::query()->create([
                'edge_id' => $edge->id, 'domain_id' => $domain->id, 'revision' => 1, 'kind' => 'domain',
                'checksum' => hash('sha256', $name), 'signature' => 'aa', 'payload' => [],
            ]);
        }

        $this->assertSame($before, $count());
        Queue::assertNothingPushed();
    }

    public function test_the_domain_page_shows_the_status_without_internal_names_to_a_domain_user(): void
    {
        $domain = $this->domain();
        $this->proxy($domain);
        $this->edge('edge-internal-one');
        (new ReconcileEdgeDomain($domain->id))->handle();
        $this->publishDns($domain);

        Filament::setCurrentPanel('app');
        $this->actingAs($this->user);
        $page = Livewire::test(ViewDomain::class, ['record' => $domain->id])
            ->assertSee('Latest change')->assertSee('0 of 1 edges updated')->assertSee('No action needed while the change spreads.');
        $this->assertStringNotContainsString('Waiting for</dt>', $page->html());

        Filament::setCurrentPanel('admin');
        $this->actingAs($this->admin);
        Livewire::test(ViewDomain::class, ['record' => $domain->id])->assertSee('Latest change')->assertSee('Waiting for');
    }

    private function delivery(Domain $domain, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->user)->getJson("/api/domains/{$domain->id}/delivery-status")->assertOk();
    }

    private function domain(string $name = 'delivery.test'): Domain
    {
        $domain = Domain::query()->create([
            'name' => $name, 'display_name' => $name, 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now(),
        ]);
        $domain->users()->attach($this->user);

        return $domain->refresh();
    }

    private function proxy(Domain $domain): void
    {
        $domain->dnsRecords()->create([
            'type' => 'A', 'name' => 'www.'.$domain->name, 'content' => '8.8.8.8', 'ttl' => 60, 'mode' => 'proxied', 'content_hash' => hash('sha256', 'origin'),
            'origin' => ['host' => '8.8.8.8', 'port' => 80, 'scheme' => 'http', 'host_header' => 'origin.example', 'sni' => null, 'verify_tls' => false, 'connect_timeout_ms' => 1000, 'response_timeout_ms' => 5000, 'retry_count' => 0],
        ]);
    }

    /** What a successful zone reconcile records, without a PowerDNS server. */
    private function publishDns(Domain $domain): void
    {
        $domain->refresh();
        DnsDeployment::query()->updateOrCreate(['domain_id' => $domain->id, 'dns_cluster_id' => $this->cluster->id], [
            'desired_revision' => $domain->revision, 'deployed_revision' => $domain->revision, 'status' => 'succeeded',
            'active_rrsets' => PowerDnsZone::render($domain), 'last_error' => null,
        ]);
    }

    private function certificateFor(Domain $domain)
    {
        return $domain->tlsCertificates()->create([
            'kind' => 'managed', 'status' => 'active', 'certificate_pem' => 'pem', 'chain_pem' => '', 'private_key_ciphertext' => 'key',
            'names' => [$domain->name, '*.'.$domain->name], 'fingerprint_sha256' => hash('sha256', $domain->name),
            'not_before' => now()->subDay(), 'expires_at' => now()->addDays(60), 'activated_at' => now(),
        ]);
    }

    private function edge(string $name): Edge
    {
        $edge = Edge::query()->create([
            'name' => $name, 'country_code' => 'DE', 'continent_code' => 'EU', 'cell_slot_count' => 8, 'enabled' => true, 'drained' => false,
            'registered_at' => now(), 'last_heartbeat_at' => now(), 'capacity' => ['listener_ready' => true], 'active_sequence' => 0,
        ]);
        $pool = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        foreach ([1, 2, 3] as $slot) {
            $edge->cells()->create(['slot' => $slot, 'name' => "cell-0{$slot}", 'edge_pool_id' => $pool->id, 'status' => 'ready']);
        }
        $edge->poolEndpoints()->create(['edge_pool_id' => $pool->id, 'ipv4' => '192.0.2.'.(10 + Edge::query()->count()), 'ipv6' => '2001:db8::'.(10 + Edge::query()->count())]);

        return $edge->refresh();
    }

    /** @return array{0: Edge, 1: array<string, string>} */
    private function identifiedEdge(string $name): array
    {
        $edge = $this->edge($name);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $csr = openssl_csr_new(['commonName' => $edge->id], $key, ['digest_alg' => 'sha256']);
        openssl_csr_export($csr, $csrPem);
        $signed = EdgeCertificateAuthority::sign($csrPem, $edge->id);
        $edge->update([
            'identity_certificate' => $signed['certificate'], 'identity_certificate_serial' => $signed['serial'],
            'identity_certificate_expires_at' => $signed['expires_at'],
        ]);

        return [$edge, ['X-Edge-Proxy-Secret' => config('edge.proxy_secret'), 'X-Edge-Certificate-Verify' => 'SUCCESS', 'X-Edge-Certificate-Serial' => $signed['serial'], 'X-Edge-Certificate-Pem' => rawurlencode($signed['certificate'])]];
    }

    private function acknowledge(Edge $edge): void
    {
        Edge::query()->whereKey($edge->id)->update(['active_sequence' => EdgeArtifact::query()->where('edge_id', $edge->id)->max('sequence')]);
    }
}
