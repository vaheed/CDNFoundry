<?php

namespace Tests\Feature;

use App\Jobs\ReconcileEdgeDomain;
use App\Models\Domain;
use App\Models\EdgePool;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SafeUploadTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = ['mode' => 'block', 'endpoints' => [['path_prefix' => '/upload', 'methods' => ['POST', 'PUT', 'POST']]]];

    public function test_settings_are_off_by_default_and_refused_without_a_capable_pool(): void
    {
        Queue::fake();
        [$owner, $domain] = $this->ownedDomain();

        $this->actingAs($owner)->getJson("/api/domains/{$domain->id}/safe-upload")->assertOk()->assertJsonPath('data.mode', 'off');
        $this->actingAs($owner)->patchJson("/api/domains/{$domain->id}/safe-upload", self::SETTINGS)
            ->assertConflict()->assertJsonPath('code', 'upload_scan_pool_unavailable');
        $this->assertNull($domain->refresh()->safe_upload);
        $this->assertSame(1, $domain->revision);
    }

    public function test_settings_are_typed_revisioned_authorized_and_idempotent(): void
    {
        Queue::fake();
        $this->capableSharedPool();
        [$owner, $domain] = $this->ownedDomain();
        $url = "/api/domains/{$domain->id}/safe-upload";
        $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();
        $this->actingAs($owner)->patchJson($url, ['mode' => 'block'])->assertUnprocessable()->assertJsonValidationErrors('endpoints');
        foreach (['/a/../b', 'upload', '/%2e'] as $path) {
            $this->actingAs($owner)->patchJson($url, ['mode' => 'block', 'endpoints' => [['path_prefix' => $path, 'methods' => ['POST']]]])
                ->assertUnprocessable()->assertJsonValidationErrors('endpoints.0.path_prefix');
        }
        $this->actingAs($owner)->patchJson($url, [...self::SETTINGS, 'max_total_bytes' => 8388609, 'denied_extensions' => ['.PHP']])
            ->assertUnprocessable()->assertJsonValidationErrors(['max_total_bytes', 'denied_extensions.0']);

        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $this->actingAs($owner)->withHeaders($headers)->patchJson($url, self::SETTINGS)->assertAccepted()
            ->assertJsonPath('data.endpoints.0.methods', ['POST', 'PUT'])->assertJsonPath('data.deny_executables', true);
        $this->actingAs($owner)->withHeaders($headers)->patchJson($url, ['mode' => 'off'])->assertConflict();
        $this->assertSame(2, $domain->refresh()->revision);
        $this->assertDatabaseHas('audit_logs', ['action' => 'safe_upload.updated', 'subject_id' => (string) $domain->id]);
        Queue::assertPushed(ReconcileEdgeDomain::class);
    }

    public function test_scanning_capability_in_use_cannot_be_removed(): void
    {
        Queue::fake();
        $pool = $this->capableSharedPool();
        [, $domain] = $this->ownedDomain();
        $domain->update(['safe_upload' => self::SETTINGS]);
        $domain->dnsRecords()->create(['type' => 'A', 'name' => $domain->name, 'content' => '8.8.8.8', 'content_hash' => hash('sha256', 'a'), 'ttl' => 300, 'mode' => 'proxied']);

        $this->actingAs(User::factory()->admin()->create())->withHeader('Idempotency-Key', (string) Str::uuid())
            ->patchJson("/api/admin/edge-pools/{$pool->id}", ['upload_scan_capable' => false])
            ->assertConflict()->assertJsonPath('code', 'upload_scan_capability_in_use')->assertJsonPath('details.domains', 1);
        $this->assertTrue($pool->refresh()->upload_scan_capable);
    }

    private function capableSharedPool(): EdgePool
    {
        $pool = EdgePool::query()->where('kind', 'shared')->firstOrFail();
        $pool->update(['enabled' => true, 'upload_scan_capable' => true]);

        return $pool;
    }

    /** @return array{User, Domain} */
    private function ownedDomain(): array
    {
        $owner = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'uploads.example', 'display_name' => 'Uploads', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $domain->users()->attach($owner);

        return [$owner, $domain];
    }
}
