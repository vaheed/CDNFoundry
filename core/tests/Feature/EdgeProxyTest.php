<?php

namespace Tests\Feature;

use App\Jobs\EnsureManagedCertificates;
use App\Jobs\ReconcileEdgeDomain;
use App\Models\Domain;
use App\Models\DomainEdgeCell;
use App\Models\DomainEdgePlacement;
use App\Models\Edge;
use App\Models\EdgeArtifact;
use App\Models\EdgePool;
use App\Models\EdgeRevision;
use App\Models\EdgeTask;
use App\Models\Operation;
use App\Models\PlatformDnsSetting;
use App\Models\User;
use App\Support\ArtifactSigner;
use App\Support\EdgeCertificateAuthority;
use App\Support\EdgeKeyEnvelope;
use App\Support\OriginHealth;
use App\Support\PowerDnsZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class EdgeProxyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableOriginMonitoring();
    }

    public function test_edge_identity_is_a_leaf_and_authentication_binds_the_enrolled_certificate(): void
    {
        $edge = Edge::query()->create(['name' => 'certificate-bound-edge', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $signed = EdgeCertificateAuthority::sign($this->certificateRequest($edge->id), $edge->id);
        $parsed = openssl_x509_parse($signed['certificate']);
        $this->assertSame('CA:FALSE', $parsed['extensions']['basicConstraints']);
        $this->assertSame('Digital Signature', $parsed['extensions']['keyUsage']);
        $this->assertStringContainsString('TLS Web Client Authentication', $parsed['extensions']['extendedKeyUsage']);
        $edge->update(['identity_certificate' => $signed['certificate'], 'identity_certificate_serial' => $signed['serial'], 'identity_certificate_expires_at' => now()->addDay()]);
        $headers = $this->edgeIdentityHeaders($signed['serial']);
        $this->withHeaders($headers)->getJson('/edge/v1/tasks')->assertOk();
        $other = EdgeCertificateAuthority::sign($this->certificateRequest($edge->id), $edge->id);
        // A different valid certificate with the same claimed serial header
        // must not impersonate the identity selected by that serial.
        $this->withHeaders([...$headers, 'X-Edge-Certificate-Pem' => rawurlencode($other['certificate'])])
            ->getJson('/edge/v1/tasks')->assertUnauthorized();
        $this->withHeaders([...$headers, 'X-Edge-Certificate-Pem' => ''])->getJson('/edge/v1/tasks')->assertUnauthorized();
    }

    public function test_certificate_keys_are_sealed_to_the_assigned_edge_and_never_enter_artifacts(): void
    {
        $assigned = Edge::query()->create(['name' => 'key-assigned', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $other = Edge::query()->create(['name' => 'key-other', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $keys = [];
        foreach ([$assigned, $other] as $edge) {
            $signed = EdgeCertificateAuthority::sign($this->certificateRequest($edge->id, $keys[$edge->id]), $edge->id);
            $edge->update(['identity_certificate' => $signed['certificate'], 'identity_certificate_serial' => $signed['serial'], 'identity_certificate_expires_at' => now()->addDay()]);
        }
        $cell = $assigned->cells()->create(['slot' => 1, 'status' => 'ready']);
        $domain = Domain::query()->create(['name' => 'sealed.test', 'display_name' => 'Sealed', 'lifecycle_state' => 'active', 'revision' => 1, 'nameservers_verified_at' => now()]);
        $secret = "-----BEGIN PRIVATE KEY-----\nSEALEDKEYMATERIAL\n-----END PRIVATE KEY-----";
        $certificate = $domain->tlsCertificates()->create([
            'kind' => 'custom', 'status' => 'active', 'certificate_pem' => 'cert', 'chain_pem' => '', 'private_key_ciphertext' => $secret,
            'names' => ['sealed.test'], 'fingerprint_sha256' => str_repeat('a', 64), 'not_before' => now()->subDay(), 'expires_at' => now()->addMonth(),
        ]);
        DomainEdgeCell::query()->create(['domain_id' => $domain->id, 'edge_id' => $assigned->id, 'replica' => 1, 'active_cell_id' => $cell->id, 'desired_revision' => 1, 'state' => 'active']);

        $response = $this->withHeaders($this->edgeIdentityHeaders($assigned->refresh()->identity_certificate_serial))
            ->getJson("/edge/v1/certificates/{$certificate->id}/key")->assertOk();
        $this->assertStringNotContainsString('SEALEDKEYMATERIAL', $response->getContent());
        $envelope = $response->json('data');
        $point = base64_decode($envelope['ephemeral_public_key']);
        $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$point;
        $peer = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n").'-----END PUBLIC KEY-----';
        $context = EdgeKeyEnvelope::context($assigned->id, $certificate->id);
        $aesKey = hash_hkdf('sha256', openssl_pkey_derive($peer, $keys[$assigned->id]), 32, $context);
        $sealed = base64_decode($envelope['ciphertext']);
        $plain = openssl_decrypt(substr($sealed, 0, -16), 'aes-256-gcm', $aesKey, OPENSSL_RAW_DATA, base64_decode($envelope['nonce']), substr($sealed, -16), $context);
        $this->assertSame($secret, $plain);

        $this->withHeaders($this->edgeIdentityHeaders($other->refresh()->identity_certificate_serial))
            ->getJson("/edge/v1/certificates/{$certificate->id}/key")->assertNotFound();
        $this->withHeaders($this->edgeIdentityHeaders($assigned->identity_certificate_serial))
            ->getJson('/edge/v1/certificates/'.fake()->uuid().'/key')->assertNotFound();

        $domain->update(['tls_mode' => 'custom', 'active_tls_certificate_id' => $certificate->id]);
        $domain->dnsRecords()->create(['name' => 'sealed.test', 'type' => 'A', 'content' => '8.8.8.8', 'content_hash' => hash('sha256', '8.8.8.8'), 'mode' => 'proxied', 'ttl' => 60,
            'origin' => ['host' => '8.8.8.8', 'port' => 80, 'scheme' => 'http', 'host_header' => 'sealed.test', 'sni' => null, 'verify_tls' => false, 'connect_timeout_ms' => 1000, 'response_timeout_ms' => 5000, 'retry_count' => 0, 'websocket' => false, 'health_check' => null]]);
        (new ReconcileEdgeDomain($domain->id))->handle();
        $stored = json_encode([EdgeRevision::query()->get()->toArray(), EdgeArtifact::query()->get()->toArray()]);
        $this->assertStringContainsString($certificate->id, $stored);
        $this->assertStringNotContainsString('SEALEDKEYMATERIAL', $stored);
        $this->assertStringNotContainsString('private_key', $stored);
    }

    public function test_edge_telemetry_only_changes_domains_assigned_to_that_edge(): void
    {
        Queue::fake();
        $edge = Edge::query()->create(['name' => 'telemetry-scope', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $signed = EdgeCertificateAuthority::sign($this->certificateRequest($edge->id), $edge->id);
        $edge->update(['identity_certificate' => $signed['certificate'], 'identity_certificate_serial' => $signed['serial'], 'identity_certificate_expires_at' => now()->addDay()]);
        $cell = $edge->cells()->create(['slot' => 1, 'status' => 'ready']);
        $reports = [];
        foreach (['assigned', 'unassigned'] as $scope) {
            $domain = Domain::query()->create(['name' => $scope.'.test', 'display_name' => $scope, 'lifecycle_state' => 'active', 'revision' => 1, 'nameservers_verified_at' => now()]);
            $record = $domain->dnsRecords()->create(['name' => $domain->name, 'type' => 'A', 'content' => '8.8.8.8', 'content_hash' => hash('sha256', '8.8.8.8'), 'mode' => 'proxied', 'ttl' => 60, 'origin' => ['host' => '8.8.8.8', 'port' => 80, 'scheme' => 'http', 'host_header' => 'origin.example', 'sni' => null, 'verify_tls' => false, 'connect_timeout_ms' => 1000, 'response_timeout_ms' => 5000, 'retry_count' => 0, 'health_check' => null]]);
            if ($scope === 'assigned') {
                DomainEdgeCell::query()->create(['domain_id' => $domain->id, 'edge_id' => $edge->id, 'replica' => 1, 'active_cell_id' => $cell->id, 'desired_revision' => 1, 'state' => 'active']);
            }
            $reports[$scope] = [$domain, $record];
        }
        $payload = [
            'agent_version' => '1.2.0', 'listener_ready' => false, 'active_sequence' => 0, 'cells' => [['name' => 'cell-01', 'status' => 'stopped', 'capacity' => ['active_connections' => 0]]],
            'noisy_domains' => array_map(fn ($pair) => ['domain_id' => $pair[0]->id, 'hostname' => $pair[0]->name, 'reason_code' => 'client_rate_exceeded', 'count' => 1, 'occurred_at' => now()->timestamp], array_values($reports)),
            'passive_origins' => array_map(fn ($pair) => ['domain' => $pair[0]->name, 'hostname' => $pair[0]->name, 'failure_count' => 1, 'last_status' => 502, 'last_failed_at' => now()->timestamp], array_values($reports)),
        ];
        $this->withHeaders($this->edgeIdentityHeaders($signed['serial']))->postJson('/edge/v1/heartbeat', $payload)->assertOk();
        $this->assertSame('unhealthy', OriginHealth::summarize($reports['assigned'][1]->refresh())['state']);
        $this->assertNull($reports['unassigned'][1]->refresh()->origin_signals);
        $this->assertDatabaseHas('security_events', ['domain_id' => $reports['assigned'][0]->id]);
        $this->assertDatabaseMissing('security_events', ['domain_id' => $reports['unassigned'][0]->id]);
        $payload['noisy_domains'] = [[...$payload['noisy_domains'][0], 'count' => 51, 'clients' => 12]];
        $this->postJson('/edge/v1/heartbeat', $payload)->assertOk();
        $assigned = $reports['assigned'][0]->refresh();
        $this->assertSame('suspected', $assigned->automatic_security_state);
        $this->assertSame('normal', $assigned->security_state);
        $this->assertSame(1, $assigned->revision, 'an automatic state change is not a configuration revision');
        Queue::assertNotPushed(ReconcileEdgeDomain::class);
        $this->assertDatabaseHas('edge_tasks', ['edge_id' => $edge->id, 'type' => 'security_overlay']);
    }

    public function test_pool_move_publishes_latest_state_when_its_requested_revision_is_superseded(): void
    {
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        $domain->update(['lifecycle_state' => 'active']);
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('www', '8.8.8.8'))->assertCreated();
        $shared = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $quarantine = EdgePool::query()->where('kind', 'quarantine')->firstOrFail();
        DomainEdgePlacement::query()->create([
            'domain_id' => $domain->id,
            'active_pool_id' => $shared->id,
            'desired_revision' => $domain->refresh()->revision,
            'state' => 'active',
        ]);
        $edge = Edge::query()->create([
            'name' => 'coalesced-move-edge', 'country_code' => 'IR', 'continent_code' => 'AS',
        ]);
        foreach ([$shared, $quarantine] as $slot => $pool) {
            $edge->cells()->create(['slot' => $slot + 1, 'edge_pool_id' => $pool->id, 'status' => 'assigned']);
            $pool->endpoints()->create(['edge_id' => $edge->id, 'ipv4' => $slot === 0 ? '1.0.0.1' : '9.9.9.9']);
        }
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->postJson("/api/admin/domains/{$domain->id}/move", ['pool_id' => $quarantine->id])->assertAccepted();
        $moveRevision = $domain->refresh()->revision;

        $domain->update(['revision' => $moveRevision + 1]);
        (new ReconcileEdgeDomain($domain->id))->handle();

        $this->assertDatabaseMissing('edge_revisions', ['domain_id' => $domain->id, 'revision' => $moveRevision]);
        $this->assertDatabaseHas('domain_edge_placements', [
            'domain_id' => $domain->id,
            'active_pool_id' => $shared->id,
            'target_pool_id' => $quarantine->id,
            'desired_revision' => $moveRevision + 1,
            'state' => 'deploying',
        ]);
        $artifact = EdgeArtifact::query()->where('edge_id', $edge->id)->where('domain_id', $domain->id)->firstOrFail();
        $this->assertSame($moveRevision + 1, $artifact->revision);
        $this->assertSame(['quarantine-default', 'shared-default'], $artifact->payload['pools']);
    }

    public function test_only_address_and_cname_records_can_be_proxied_without_dns_content(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $origin = $this->origin('8.8.8.8');
        $origin['host_header'] = $domain->name;
        $origin['health_check'] = ['enabled' => false];

        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", [
            'type' => 'TXT', 'name' => '@', 'ttl' => 300, 'mode' => 'proxied', 'origin' => $origin,
        ])->assertUnprocessable()->assertJsonValidationErrors('mode');

        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", [
            'type' => 'A', 'name' => '@', 'ttl' => 300, 'mode' => 'proxied', 'origin' => $origin,
        ])->assertCreated()->assertJsonPath('data.content', '8.8.8.8')->assertJsonPath('data.origin.health_check', null);
    }

    public function test_returning_to_previous_pool_policy_publishes_a_fresh_sequence(): void
    {
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        $domain->update(['lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('www', '8.8.8.8'))->assertCreated();
        $pool = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $edge = Edge::query()->create(['name' => 'repeated-policy', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $edge->cells()->create(['slot' => 1, 'edge_pool_id' => $pool->id, 'status' => 'assigned']);
        $pool->endpoints()->create(['edge_id' => $edge->id, 'ipv4' => '1.0.0.1']);
        $domain->edgePlacement()->create(['target_pool_id' => $pool->id, 'desired_revision' => $domain->refresh()->revision, 'state' => 'deploying']);
        $artifacts = [];
        foreach (['standard', 'small', 'standard'] as $profile) {
            $pool->update(['cache_profile' => $profile, 'revision' => $pool->revision + 1]);
            (new ReconcileEdgeDomain($domain->id))->handle();
            // Drain the one coalesced follow-up after inherited policy advances revision.
            (new ReconcileEdgeDomain($domain->id))->handle();
            $artifacts[] = $edge->artifacts()->latest('sequence')->firstOrFail();
        }
        $this->assertGreaterThan($artifacts[0]->sequence, $artifacts[1]->sequence);
        $this->assertGreaterThan($artifacts[1]->sequence, $artifacts[2]->sequence);
        $this->assertGreaterThan($artifacts[1]->revision, $artifacts[2]->revision);
        $this->assertSame($artifacts[0]->payload['cache'], $artifacts[2]->payload['cache']);
        $this->assertSame(3, EdgeRevision::query()->where('domain_id', $domain->id)->count());
        $this->assertSame('standard', $artifacts[2]->payload['cache']['profile_name']);
        (new ReconcileEdgeDomain($domain->id))->handle();
        $this->assertSame($artifacts[2]->sequence, $edge->artifacts()->max('sequence'));
        $this->assertSame(3, $edge->artifacts()->count());
    }

    public function test_no_cell_assignment_cannot_receive_domain_artifacts(): void
    {
        Queue::fake();
        [$user, $domain] = $this->ownedDomain();
        $domain->update(['lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('private-origin', '8.8.8.8'))->assertCreated();
        $edge = Edge::query()->create(['name' => 'unassigned-artifacts', 'country_code' => 'IR', 'continent_code' => 'AS']);
        $signed = EdgeCertificateAuthority::sign($this->certificateRequest($edge->id), $edge->id);
        $edge->update(['identity_certificate' => $signed['certificate'], 'identity_certificate_serial' => $signed['serial'], 'identity_certificate_expires_at' => now()->addDay()]);
        (new ReconcileEdgeDomain($domain->id))->handle();
        $this->assertDatabaseMissing('edge_artifacts', ['edge_id' => $edge->id, 'domain_id' => $domain->id]);
        $this->withHeaders($this->edgeIdentityHeaders($signed['serial']))->getJson('/edge/v1/config/manifest')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/edge/v1/config/full')->assertOk()->assertJsonPath('data.artifact_count', 0);
    }

    public function test_first_edge_registration_backfills_proxy_state_saved_before_the_edge_existed(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('waiting', '8.8.8.8'))
            ->assertCreated();
        $this->assertSame(0, EdgeArtifact::query()->where('domain_id', $domain->id)->count());

        $admin = User::factory()->admin()->create();
        $created = $this->actingAs($admin)->postJson('/api/admin/edges', [
            'name' => 'first-edge', 'country_code' => 'IR', 'continent_code' => 'AS',
        ])->assertCreated();
        $edgeId = $created->json('data.id');
        $edge = Edge::query()->findOrFail($edgeId);
        $poolId = $domain->edgePlacement()->sole()->target_pool_id;
        $edge->cells()->orderBy('slot')->firstOrFail()->update(['edge_pool_id' => $poolId, 'status' => 'assigned']);
        EdgePool::query()->findOrFail($poolId)->endpoints()->create(['edge_id' => $edgeId, 'ipv4' => '1.0.0.1']);
        $this->postJson('/edge/v1/register', [
            'edge_id' => $edgeId,
            'bootstrap_token' => $created->json('data.bootstrap_token'),
            'agent_version' => '1.0.0',
            'certificate_request' => $this->certificateRequest($edgeId),
        ])->assertCreated();

        $this->assertDatabaseHas('edge_artifacts', [
            'edge_id' => $edgeId,
            'domain_id' => $domain->id,
            'revision' => $domain->refresh()->revision,
            'kind' => 'domain',
        ]);
    }

    public function test_proxied_hosts_have_distinct_safe_origins_and_revisioned_artifacts(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $first = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('www', '8.8.8.8'))
            ->assertCreated()->assertJsonPath('data.mode', 'proxied')->json('data.id');
        $second = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('api', '1.1.1.1'))
            ->assertCreated()->json('data.id');
        $this->assertNotSame($first, $second);
        $this->assertSame('8.8.8.8', $domain->dnsRecords()->find($first)->origin['host']);
        $this->assertSame('1.1.1.1', $domain->dnsRecords()->find($second)->origin['host']);
        $this->assertDatabaseHas('domain_edge_placements', ['domain_id' => $domain->id, 'state' => 'deploying']);
        $this->assertSame(2, EdgeRevision::query()->where('domain_id', $domain->id)->count());
        $compression = EdgeRevision::query()->where('domain_id', $domain->id)->latest('revision')->firstOrFail()->snapshot['compression'];
        $this->assertFalse(EdgeRevision::query()->where('domain_id', $domain->id)->latest('revision')->firstOrFail()->snapshot['settings']['diagnostic_headers'], 'Diagnostic response headers are hidden unless the platform setting turns them on.');
        $this->assertSame(['enabled' => true, 'prefix' => 'cdnf-', 'pop' => '', 'diagnostics' => false], EdgeRevision::query()->where('domain_id', $domain->id)->latest('revision')->firstOrFail()->snapshot['settings']['public_headers']);
        $this->assertSame('standard', $compression['profile_name']);
        $this->assertTrue($compression['gzip']);
        $this->assertFalse($compression['brotli']);
        $this->assertSame(32, $compression['maximum_active_requests']);
        $this->assertDatabaseHas('operations', ['type' => 'edge.domain_reconcile', 'actor_id' => $user->id, 'status' => 'running']);

        $this->actingAs($user)->putJson("/api/domains/{$domain->id}/dns/records/$first/origin", array_merge($this->origin('9.9.9.9'), ['host' => '127.0.0.1']))->assertUnprocessable();
        config()->set('edge.private_origin_allowlist', ['0.0.0.0/0', '::/0']);
        $this->actingAs($user)->putJson("/api/domains/{$domain->id}/dns/records/$first/origin", array_merge($this->origin('9.9.9.9'), ['host' => '169.254.169.254']))->assertUnprocessable();
        $this->actingAs($user)->putJson("/api/domains/{$domain->id}/dns/records/$first/origin", array_merge($this->origin('9.9.9.9'), ['host' => '::ffff:127.0.0.1']))->assertUnprocessable();
        $this->actingAs($user)->putJson("/api/domains/{$domain->id}/dns/records/$first/origin", $this->origin('9.9.9.9'))->assertAccepted();
        $this->assertSame('9.9.9.9', $domain->dnsRecords()->find($first)->origin['host']);
    }

    public function test_one_hostname_cannot_have_multiple_proxy_records_or_origins(): void
    {
        [$user, $domain] = $this->ownedDomain();
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('www', '8.8.8.8'))->assertCreated();
        $duplicateFamily = $this->record('www', '1.1.1.1');
        $duplicateFamily['type'] = 'AAAA';
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $duplicateFamily)
            ->assertUnprocessable()->assertJsonValidationErrors('records');
        $this->assertSame(1, $domain->dnsRecords()->where('name', 'www.'.$domain->name)->count());
    }

    public function test_apex_proxy_coexists_with_mail_and_text_records_and_renders_pool_routing(): void
    {
        [$user, $domain] = $this->ownedDomain();
        foreach ([
            ['type' => 'MX', 'name' => '@', 'ttl' => 300, 'priority' => 10, 'mode' => 'geo_dns', 'geo' => [
                'default' => ['mail.example.net.'], 'countries' => ['IR' => ['mail-ir.example.net.']],
            ]],
            ['type' => 'TXT', 'name' => '@', 'ttl' => 300, 'mode' => 'geo_dns', 'geo' => [
                'default' => ['verification=present'], 'countries' => ['IR' => ['verification=ir']],
            ]],
            ['type' => 'CAA', 'name' => '@', 'content' => '0 issue letsencrypt.org', 'ttl' => 300],
        ] as $record) {
            $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $record)->assertCreated();
        }

        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('@', '8.8.8.8'))->assertCreated();
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('www', '1.1.1.1'))->assertCreated();

        $competingAddress = ['type' => 'AAAA', 'name' => '@', 'content' => '2001:db8::99', 'ttl' => 300];
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $competingAddress)
            ->assertUnprocessable()
            ->assertJsonPath('errors.records.0', "A proxied hostname cannot coexist with another A, AAAA, or CNAME at {$domain->name}. Edit or remove the existing address/alias record.");
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", [
            'type' => 'TXT', 'name' => 'www', 'content' => 'cannot-coexist', 'ttl' => 300,
        ])->assertUnprocessable()
            ->assertJsonPath('errors.records.0', "A non-apex proxied hostname publishes as a CNAME and must be the only record at www.{$domain->name}.");

        $settings = PlatformDnsSetting::query()->create([
            'id' => 1, 'platform_domain' => 'cdnf.test', 'proxy_hostname' => 'proxy.cdnf.test',
            'nameservers' => [
                ['hostname' => 'ns1.cdnf.test', 'ipv4' => '192.0.2.1', 'ipv6' => '2001:db8::1'],
                ['hostname' => 'ns2.cdnf.test', 'ipv4' => '192.0.2.2', 'ipv6' => '2001:db8::2'],
            ],
            'soa_primary' => 'ns1.cdnf.test', 'soa_mailbox' => 'hostmaster.cdnf.test',
            'soa_refresh' => 3600, 'soa_retry' => 600, 'soa_expire' => 1209600,
            'soa_minimum_ttl' => 300, 'default_ttl' => 300,
        ]);
        $pool = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        DomainEdgePlacement::query()->updateOrCreate(['domain_id' => $domain->id], [
            'active_pool_id' => $pool->id, 'target_pool_id' => null, 'state' => 'active',
            'desired_revision' => $domain->refresh()->revision,
        ]);

        $rows = collect(PowerDnsZone::render($domain->refresh()));
        $apexRows = $rows->where('name', $domain->name.'.');
        $this->assertSame(['A', 'AAAA', 'MX', 'TXT'], $apexRows->where('type', 'LUA')->flatMap(fn (array $row): array => $row['records'])
            ->pluck('content')->map(fn (string $content): string => strtok($content, ' '))->sort()->values()->all());
        $this->assertSame(['CAA', 'NS', 'SOA'], $apexRows->where('type', '!=', 'LUA')->pluck('type')->sort()->unique()->values()->all());
        $this->assertSame('pool-'.$pool->id.'.'.$settings->proxy_hostname.'.', $rows->firstWhere('name', 'www.'.$domain->name.'.')['records'][0]['content']);
    }

    public function test_edge_bootstrap_is_one_time_and_artifacts_require_active_identity(): void
    {
        // Managed issuance has its own real-runtime qualification; keep it
        // asynchronous while this test exercises edge enrollment and delivery.
        Queue::fake([EnsureManagedCertificates::class]);
        $admin = User::factory()->create(['type' => 'admin']);
        $created = $this->actingAs($admin)->postJson('/api/admin/edges', ['name' => 'edge-ir-1', 'country_code' => 'IR', 'continent_code' => 'AS'])
            ->assertCreated();
        $id = $created->json('data.id');
        $slots = Edge::query()->findOrFail($id)->cells()->orderBy('slot')->get();
        $this->assertSame(8, $slots->whereNull('edge_pool_id')->where('status', 'unassigned')->count(), 'Creating an edge must leave every cell explicit and unassigned.');
        $cell = $slots->first();
        $sharedPool = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $cell->update(['edge_pool_id' => $sharedPool->id, 'status' => 'assigned']);
        $sharedPool->endpoints()->create([
            'edge_id' => $id,
            'ipv4' => '1.0.0.1',
        ]);
        $this->assertCount(8, $slots);
        $this->assertSame(['cell-01', 'cell-02', 'cell-03', 'cell-04', 'cell-05', 'cell-06', 'cell-07', 'cell-08'], $slots->pluck('name')->all());
        $this->assertCount(8, $slots->pluck('runtime_path')->unique());
        $this->assertCount(8, $slots->pluck('http_port')->unique());
        $this->assertSame(7, $slots->whereNull('edge_pool_id')->where('status', 'unassigned')->count());
        $this->assertSame(536870912, $slots->first()->resource_limits['memory_bytes']);
        $this->actingAs($admin)->postJson('/api/admin/edges', ['name' => 'too-many-slots', 'country_code' => 'IR', 'continent_code' => 'AS', 'cell_slot_count' => 33])->assertUnprocessable();
        foreach ([1, 16] as $unsupported) {
            $this->actingAs($admin)->postJson('/api/admin/edges', ['name' => "slots-{$unsupported}", 'country_code' => 'IR', 'continent_code' => 'AS', 'cell_slot_count' => $unsupported])
                ->assertUnprocessable()->assertJsonValidationErrors('cell_slot_count');
        }
        $bootstrap = $created->json('data.bootstrap_token');
        $registration = ['edge_id' => $id, 'bootstrap_token' => $bootstrap, 'agent_version' => '1.0.0', 'certificate_request' => $this->certificateRequest($id)];
        $registered = $this->postJson('/edge/v1/register', $registration)->assertCreated();
        $identity = $this->edgeIdentityHeaders($registered->json('data.identity_certificate_serial'));
        $this->postJson('/edge/v1/register', $registration)->assertCreated()
            ->assertJsonPath('data.identity_certificate_serial', $registered->json('data.identity_certificate_serial'));
        $differentRegistration = [...$registration, 'certificate_request' => $this->certificateRequest($id)];
        $this->postJson('/edge/v1/register', $differentRegistration)->assertUnauthorized();
        $this->withHeaders($identity)->postJson('/edge/v1/heartbeat', ['agent_version' => '1.0.0', 'listener_ready' => true, 'active_sequence' => 0, 'cells' => [
            ['name' => 'cell-01', 'status' => 'ready', 'capacity' => ['active_connections' => 0, 'memory_usage' => 0]],
        ], 'gateway' => [
            'ready' => true, 'active_revision' => 0, 'routes' => 2, 'listeners' => 4,
            'connections_active' => 0, 'connections_accepted' => 12, 'connections_rejected' => 3,
            'errors' => 1, 'candidate_rejections' => 1,
        ]])->assertOk();
        $this->postJson('/edge/v1/register', $registration)->assertUnauthorized();
        $this->assertDatabaseHas('edge_cells', ['edge_id' => $id, 'name' => 'cell-01', 'slot' => 1, 'status' => 'ready']);
        $this->assertSame(4, Edge::query()->findOrFail($id)->capacity['gateway']['listeners']);

        [$user, $domain] = $this->ownedDomain();
        $domain->update(['lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        DomainEdgePlacement::query()->create([
            'domain_id' => $domain->id, 'target_pool_id' => $sharedPool->id,
            'desired_revision' => $domain->revision, 'state' => 'deploying',
        ]);
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('edge-loop', '203.0.113.10'))->assertUnprocessable();
        $record = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('www', '8.8.8.8'))->assertCreated()->json('data.id');
        $artifact = EdgeArtifact::query()->where('edge_id', $id)->where('domain_id', $domain->id)->latest('sequence')->firstOrFail();
        $this->assertTrue(sodium_crypto_sign_verify_detached(hex2bin($artifact->signature), $artifact->checksum, hex2bin($registered->json('data.signing_public_key'))));
        $delivered = $this->withHeaders($identity)->getJson("/edge/v1/config/artifacts/{$artifact->checksum}")->assertOk()
            ->assertJsonPath('encoded_payload', base64_encode(ArtifactSigner::encode($artifact->payload)));
        $this->assertTrue(sodium_crypto_sign_verify_detached(
            hex2bin($delivered->json('delivery_signature')),
            // The scope is spelled out here, not built by the signer: the Go agent rebuilds the same string.
            "artifact:{$artifact->kind}:{$artifact->domain_id}:{$artifact->revision}|{$artifact->checksum}|{$artifact->sequence}|{$delivered->json('expires_at')}",
            hex2bin($registered->json('data.signing_public_key')),
        ));
        $this->withHeaders($identity)->getJson('/edge/v1/config/manifest?cursor=0')->assertOk()
            ->assertJsonFragment(['checksum' => $artifact->checksum]);
        $full = $this->withHeaders($identity)->getJson('/edge/v1/config/full')->assertOk()
            ->assertJsonPath('data.artifact_count', 1)->assertJsonPath('encoding', 'gzip');
        $snapshot = json_decode(gzdecode(base64_decode($full->json('encoded_snapshot'), true)), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($domain->refresh()->revision, $snapshot['artifacts'][0]['revision']);
        $this->assertTrue(sodium_crypto_sign_verify_detached(hex2bin($full->json('signature')), $full->json('checksum'), hex2bin($full->json('signing_public_key'))));
        $this->assertSame($artifact->sequence, $full->json('sequence'));
        $this->assertTrue(sodium_crypto_sign_verify_detached(
            hex2bin($full->json('delivery_signature')),
            'snapshot|'.$full->json('checksum').'|'.$full->json('sequence').'|'.$full->json('expires_at'),
            hex2bin($full->json('signing_public_key')),
        ));
        $this->withHeaders($identity)->postJson('/edge/v1/config/applied', ['sequence' => $artifact->sequence + 100])->assertUnprocessable();
        // Keep the readiness evidence independent of runner speed. Production
        // agents heartbeat every five seconds while downloading and validating
        // artifacts; placement promotion must still fail closed on stale state.
        $this->withHeaders($identity)->postJson('/edge/v1/heartbeat', [
            'agent_version' => '1.0.0', 'listener_ready' => true, 'active_sequence' => 0,
            'cells' => [['name' => 'cell-01', 'status' => 'ready', 'capacity' => ['active_connections' => 0, 'memory_usage' => 0]]],
        ])->assertOk();
        $this->assertTrue(Edge::query()->readyForTraffic()->whereKey($id)->exists());
        $this->assertTrue($sharedPool->fresh()->isReady());
        $placement = DomainEdgePlacement::query()->where('domain_id', $domain->id)->firstOrFail();
        $this->assertSame($domain->revision, $placement->desired_revision);
        $this->assertSame($domain->revision, $artifact->revision);
        $this->assertSame($sharedPool->id, $placement->target_pool_id);
        $this->assertSame(
            $sharedPool->replicas_per_edge,
            DomainEdgeCell::query()->where('domain_id', $domain->id)->where('edge_id', $id)
                ->where('desired_revision', $domain->revision)->whereNotNull('target_cell_id')
                ->whereHas('targetCell', fn ($query) => $query->where('status', 'ready')->where('drained', false))->count(),
        );
        $this->withHeaders($identity)->postJson('/edge/v1/config/applied', ['sequence' => $artifact->sequence])->assertOk();
        $this->assertDatabaseHas('domain_edge_placements', ['domain_id' => $domain->id, 'state' => 'active', 'desired_revision' => $domain->revision]);
        $this->assertSame($domain->revision, $domain->refresh()->active_edge_revision);
        $artifactCount = EdgeArtifact::query()->where('domain_id', $domain->id)->count();
        $hostname = $domain->dnsRecords()->findOrFail($record)->name;
        $this->withHeaders($identity)->postJson('/edge/v1/heartbeat', ['agent_version' => '1.0.0', 'listener_ready' => true, 'active_sequence' => $artifact->sequence, 'cells' => [
            ['name' => 'cell-01', 'status' => 'ready', 'capacity' => ['active_connections' => 1]],
        ], 'passive_origins' => [[
            'domain' => $domain->name, 'hostname' => $hostname, 'failure_count' => 2,
            'last_status' => 502, 'last_failed_at' => now()->timestamp,
        ]]])->assertOk();
        $this->assertSame('unhealthy', $domain->dnsRecords()->findOrFail($record)->origin_signals['primary']['passive']['status']);
        $this->assertSame($artifactCount, EdgeArtifact::query()->where('domain_id', $domain->id)->count());
        // Columns are projected by name: a stale name would read back as the literal string under SQLite and
        // fail only against PostgreSQL, so the routing row is pinned to the columns the edges table has.
        $this->actingAs($admin)->getJson('/api/admin/edge-routing')->assertOk()->assertJsonPath('data.global.0.id', $id)
            ->assertJsonStructure(['data' => ['global' => [['id', 'name', 'country_code', 'continent_code', 'last_heartbeat_at']]]]);
        $routing = $this->actingAs($admin)->getJson('/api/admin/edge-routing')->json('data.global.0');
        $this->assertSame(['id', 'name', 'country_code', 'continent_code', 'last_heartbeat_at'], array_keys($routing));
        $this->actingAs($admin)->postJson("/api/admin/edge-cells/{$cell->id}/drain")->assertAccepted();
        $this->assertTrue($cell->refresh()->drained);
        $this->actingAs($admin)->postJson("/api/admin/edge-cells/{$cell->id}/undrain")->assertAccepted();
        $this->assertFalse($cell->refresh()->drained);
        $undrainTask = EdgeTask::query()->where('type', 'cell_undrain')->where('payload->cell_id', $cell->id)->firstOrFail();
        $this->withHeaders($identity)->postJson("/edge/v1/tasks/{$undrainTask->id}/result", [
            'status' => 'succeeded', 'result' => ['status' => 'completed'],
        ])->assertOk();
        $this->assertSame('assigned', $cell->refresh()->status);
        $unassignedCell = Edge::query()->findOrFail($id)->cells()->whereNull('edge_pool_id')->firstOrFail();
        $this->actingAs($admin)->postJson("/api/admin/edge-cells/{$unassignedCell->id}/drain")->assertAccepted();
        $this->actingAs($admin)->postJson("/api/admin/edge-cells/{$unassignedCell->id}/undrain")->assertAccepted();
        $unassignedTask = EdgeTask::query()->where('type', 'cell_undrain')->where('payload->cell_id', $unassignedCell->id)->firstOrFail();
        $this->withHeaders($identity)->postJson("/edge/v1/tasks/{$unassignedTask->id}/result", [
            'status' => 'succeeded', 'result' => ['status' => 'completed'],
        ])->assertOk();
        $this->assertSame('unassigned', $unassignedCell->refresh()->status);
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/deploy")->assertAccepted();
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/deploy")->assertAccepted();
        $this->assertSame(1, EdgeArtifact::query()->where('edge_id', $id)->where('domain_id', $domain->id)->count());
        $this->assertDatabaseHas('domain_edge_placements', ['domain_id' => $domain->id, 'state' => 'active']);

        $validatedRevision = $domain->revision;
        $extraRecord = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('rollback-extra', '1.1.1.1'))->assertCreated()->json('data.id');
        $this->actingAs($user)->putJson("/api/domains/{$domain->id}/dns/records/$record/origin", $this->origin('9.9.9.9'))->assertAccepted();
        $beforeRollback = $domain->refresh()->revision;
        $this->actingAs($user)->postJson("/api/domains/{$domain->id}/rollback", ['revision' => $validatedRevision])->assertAccepted();
        $this->assertSame($beforeRollback + 1, $domain->refresh()->revision);
        $this->assertSame('8.8.8.8', $domain->dnsRecords()->findOrFail($record)->origin['host']);
        $this->assertNull($domain->dnsRecords()->find($extraRecord));
        $this->assertDatabaseHas('audit_logs', ['action' => 'proxy.revision_rolled_back', 'subject_id' => (string) $domain->id]);

        $poolResponse = $this->actingAs($admin)->postJson('/api/admin/edge-pools', ['name' => 'dedicated-test', 'kind' => 'dedicated'])->assertCreated();
        $pool = $poolResponse->json('data.id');
        $this->assertSame(8, Edge::query()->findOrFail($id)->cells()->count());
        $this->assertSame(7, Edge::query()->findOrFail($id)->cells()->whereNull('edge_pool_id')->count(), 'Creating a pool must not consume a cell.');
        $dedicatedCell = Edge::query()->findOrFail($id)->cells()->whereNull('edge_pool_id')->orderBy('slot')->firstOrFail();
        $this->actingAs($admin)->putJson("/api/admin/edge-pools/{$pool}/cells/{$dedicatedCell->id}", [])->assertAccepted();
        $this->assertSame(2, $dedicatedCell->refresh()->slot);
        $this->actingAs($admin)->postJson("/api/admin/edge-pools/{$pool}/edges/{$id}/endpoint", [
            'ipv4' => '9.9.9.9',
        ])->assertAccepted();
        $this->actingAs($admin)->postJson("/api/admin/edge-pools/{$pool}/enable")->assertOk();
        $spectator = Edge::query()->create([
            'name' => 'edge-without-dedicated-addresses',
            'country_code' => 'DE',
            'continent_code' => 'EU',
            'registered_at' => now(),
            'last_heartbeat_at' => now(),
            'agent_version' => '1.0.0',
            'capacity' => ['listener_ready' => true],
        ]);
        $spectator->cells()->create([
            'edge_pool_id' => $sharedPool->id,
            'name' => $sharedPool->name,
            'status' => 'ready',
        ]);
        $spectator->cells()->create([
            'edge_pool_id' => $pool,
            'name' => 'dedicated-test',
            'status' => 'ready',
        ]);
        $move = $this->actingAs($admin)->postJson("/api/admin/domains/{$domain->id}/move", ['pool_id' => $pool])->assertAccepted();
        $operation = Operation::query()->findOrFail($move->json('data.operation_id'));
        $moveArtifact = EdgeArtifact::query()->where('edge_id', $id)->where('domain_id', $domain->id)->latest('sequence')->firstOrFail();
        $this->withHeaders($identity)->postJson('/edge/v1/heartbeat', ['agent_version' => '1.0.0', 'listener_ready' => true, 'active_sequence' => $artifact->sequence, 'cells' => [
            ['name' => 'cell-01', 'status' => 'ready', 'capacity' => ['active_connections' => 1]],
            ['name' => $dedicatedCell->name, 'status' => 'ready', 'capacity' => ['active_connections' => 0]],
        ]])->assertOk();
        $this->withHeaders($identity)->postJson('/edge/v1/config/applied', ['sequence' => $moveArtifact->sequence])->assertOk();
        $this->assertDatabaseHas('domain_edge_placements', ['domain_id' => $domain->id, 'active_pool_id' => 1, 'target_pool_id' => $pool, 'state' => 'draining']);
        $this->assertNull($domain->edgePlacement->refresh()->drain_after, 'The source drain must not begin before target DNS deployment succeeds.');
        $this->assertSame('running', $operation->refresh()->status);
        $moveRevision = $domain->refresh()->revision;
        $scheduledDrain = now()->addMinutes(5)->startOfSecond();
        DomainEdgePlacement::query()->where('domain_id', $domain->id)->update(['drain_after' => $scheduledDrain]);
        (new ReconcileEdgeDomain($domain->id))->handle();
        $placement = $domain->edgePlacement->refresh();
        $this->assertSame('draining', $placement->state, 'A duplicate reconcile must not restart an acknowledged migration.');
        $this->assertTrue($placement->drain_after->equalTo($scheduledDrain), 'A duplicate reconcile must preserve the scheduled source drain.');
        DomainEdgePlacement::query()->where('domain_id', $domain->id)->update(['drain_after' => now()->subSecond()]);
        $this->artisan('cdnf:edge:complete-placement-drains')->assertSuccessful();
        $this->assertSame($moveRevision + 1, $domain->refresh()->revision);
        $this->assertDatabaseHas('domain_edge_placements', [
            'domain_id' => $domain->id,
            'active_pool_id' => $pool,
            'target_pool_id' => $pool,
            'desired_revision' => $moveRevision + 1,
            'state' => 'deploying',
        ]);
        $drainedArtifact = EdgeArtifact::query()->where('edge_id', $id)->where('domain_id', $domain->id)->latest('sequence')->firstOrFail();
        $this->assertGreaterThan($moveArtifact->sequence, $drainedArtifact->sequence);
        $this->withHeaders($identity)->postJson('/edge/v1/config/applied', ['sequence' => $drainedArtifact->sequence])->assertOk();
        $this->assertDatabaseHas('domain_edge_placements', ['domain_id' => $domain->id, 'active_pool_id' => $pool, 'target_pool_id' => null, 'state' => 'active']);
        $this->assertSame(['dedicated-test'], $drainedArtifact->payload['pools']);

        $this->actingAs($admin)->postJson("/api/admin/edges/$id/rotate-identity")->assertOk();
        $this->withHeaders($identity)->getJson('/edge/v1/config/manifest?cursor=0')->assertUnauthorized();
        $this->assertNotNull(Edge::query()->findOrFail($id)->identity_revoked_at);
    }

    public function test_origin_test_tasks_and_phase_four_operations_are_visible_to_administrators(): void
    {
        $admin = User::factory()->create(['type' => 'admin']);
        $created = $this->actingAs($admin)->postJson('/api/admin/edges', ['name' => 'edge-test', 'country_code' => 'IR', 'continent_code' => 'AS'])
            ->assertCreated();
        $edgeId = $created->json('data.id');
        $registered = $this->postJson('/edge/v1/register', ['edge_id' => $edgeId, 'bootstrap_token' => $created->json('data.bootstrap_token'), 'agent_version' => '1.0.0', 'certificate_request' => $this->certificateRequest($edgeId)])->assertCreated();
        $identity = $this->edgeIdentityHeaders($registered->json('data.identity_certificate_serial'));
        $this->withHeaders($identity)->postJson('/edge/v1/heartbeat', ['agent_version' => '1.0.0', 'listener_ready' => true, 'active_sequence' => 0, 'origin_probe_worker' => ['ready' => true, 'ipv4' => true, 'ipv6' => false], 'cells' => [
            ['name' => 'cell-01', 'status' => 'ready', 'capacity' => ['active_connections' => 0]],
        ]])->assertOk();

        [$user, $domain] = $this->ownedDomain();
        $record = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records", $this->record('www', '8.8.8.8'))->assertCreated()->json('data.id');
        $domain->update(['lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $scheduledOrigin = $domain->dnsRecords()->findOrFail($record)->origin;
        $scheduledOrigin['health_check'] = ['enabled' => true, 'path' => '/', 'interval_seconds' => 60];
        $domain->dnsRecords()->whereKey($record)->update(['origin' => $scheduledOrigin, 'created_at' => now()->subHour()]);
        DomainEdgeCell::query()->create(['domain_id' => $domain->id, 'edge_id' => $edgeId, 'desired_revision' => 1, 'state' => 'active']);
        $this->artisan('cdnf:edge:dispatch-origin-checks', ['--limit' => 1])->assertSuccessful();
        $this->assertDatabaseHas('operations', ['type' => 'edge.origin_test', 'status' => 'running']);
        $this->assertSame(1, Operation::query()->where('input->scheduled', true)->count());
        $response = $this->actingAs($user)->postJson("/api/domains/{$domain->id}/dns/records/$record/origin/test", [])->assertAccepted();
        $operation = Operation::query()->findOrFail($response->json('data.operation_id'));
        $this->assertSame('running', $operation->status);
        $task = EdgeTask::query()->where('payload->operation_id', $operation->id)->firstOrFail();
        $this->withHeaders($identity)->postJson("/edge/v1/tasks/{$task->id}/result", ['status' => 'succeeded', 'result' => [
            'status' => 'healthy', 'latency_ms' => 12, 'resolved_address' => '8.8.8.8', 'tls_result' => null, 'http_status' => 200, 'failure_reason' => null,
        ]])->assertOk();
        $this->assertSame('succeeded', $operation->refresh()->status);

        $this->actingAs($admin)->get('/admin/operations')->assertOk()
            ->assertSee('Edge domain deployment')->assertSee('Edge origin test');
    }

    private function record(string $name, string $host): array
    {
        return ['type' => 'A', 'name' => $name, 'content' => $host, 'ttl' => 60, 'mode' => 'proxied', 'origin' => $this->origin($host)];
    }

    private function certificateRequest(string $edgeId, ?string &$identityKeyPem = null): string
    {
        $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($privateKey, $identityKeyPem);
        $request = openssl_csr_new(['commonName' => $edgeId], $privateKey, ['digest_alg' => 'sha256']);
        $this->assertTrue(openssl_csr_export($request, $pem));

        return $pem;
    }

    private function edgeIdentityHeaders(string $serial): array
    {
        return ['X-Edge-Proxy-Secret' => config('edge.proxy_secret'), 'X-Edge-Certificate-Verify' => 'SUCCESS', 'X-Edge-Certificate-Serial' => $serial,
            'X-Edge-Certificate-Pem' => rawurlencode(Edge::query()->where('identity_certificate_serial', $serial)->sole()->identity_certificate)];
    }

    private function origin(string $host): array
    {
        return ['host' => $host, 'port' => 80, 'scheme' => 'http', 'host_header' => 'origin.example', 'sni' => null, 'verify_tls' => false, 'connect_timeout_ms' => 1000, 'response_timeout_ms' => 5000, 'retry_count' => 1];
    }

    private function ownedDomain(): array
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => uniqid('d').'.example', 'display_name' => 'Example', 'revision' => 1, 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user);

        return [$user, $domain];
    }
}
