<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAuditAndDeploymentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_audit_log_is_admin_only_newest_first_and_cursor_paginated(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        foreach (range(1, 55) as $number) {
            AuditLog::query()->create(['actor_id' => $admin->id, 'action' => 'test.event_'.$number, 'subject_type' => 'test', 'subject_id' => (string) $number, 'ip_address' => '192.0.2.1']);
        }

        $this->getJson('/api/admin/audit-logs')->assertUnauthorized();
        $this->actingAs($user)->getJson('/api/admin/audit-logs')->assertForbidden();

        $first = $this->actingAs($admin)->getJson('/api/admin/audit-logs')->assertOk();
        $this->assertCount(50, $first->json('data'));
        $this->assertSame('test.event_55', $first->json('data.0.action'));
        $this->assertNotNull($first->json('meta.next_cursor'));
        $second = $this->actingAs($admin)->getJson($first->json('links.next'))->assertOk();
        $this->assertGreaterThanOrEqual(5, count($second->json('data')));
        $this->assertSame('test.event_5', $second->json('data.0.action'));
    }

    public function test_edge_deployments_are_admin_only_and_list_placements_with_their_domains(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create();
        Domain::query()->create(['name' => 'placement.example', 'display_name' => 'Placement', 'lifecycle_state' => 'active', 'revision' => 1]);

        $this->getJson('/api/admin/edge-deployments')->assertUnauthorized();
        $this->actingAs($user)->getJson('/api/admin/edge-deployments')->assertForbidden();
        $this->actingAs($admin)->getJson('/api/admin/edge-deployments')->assertOk()->assertJsonStructure(['data' => ['data', 'next_cursor']]);
    }
}
