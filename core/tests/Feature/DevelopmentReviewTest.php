<?php

namespace Tests\Feature;

use App\Console\Commands\SeedDevelopmentReview;
use App\Models\Domain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevelopmentReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_review_command_refuses_non_development_environments_without_writes(): void
    {
        $this->artisan('cdnf:development:review')->expectsOutput('Review fixtures require APP_ENV=local.')->assertFailed();
        $this->assertDatabaseCount('domains', 0);
    }

    public function test_review_is_idempotent_scoped_and_never_creates_serving_state(): void
    {
        $user = User::factory()->create();
        $unrelated = Domain::query()->create(['name' => 'keep.example', 'display_name' => 'Keep']);
        $this->app['env'] = 'local';
        try {
            foreach ([1, 2] as $attempt) {
                $this->artisan('cdnf:development:review', ['--user-id' => $user->id])->assertSuccessful();
            }
            $this->assertDatabaseCount('domains', 3);
            $this->assertDatabaseCount('ip_lists', 1);
            $this->assertDatabaseCount('security_rules', 1);
            $this->assertDatabaseCount('client_script_sightings', 1);
            $this->assertDatabaseCount('dns_records', 0);
            $this->assertDatabaseCount('domain_edge_cells', 0);
            $this->assertDatabaseCount('tls_certificates', 0);
            foreach (Domain::query()->whereIn('name', SeedDevelopmentReview::DOMAINS)->get() as $domain) {
                $this->assertTrue($domain->users()->whereKey($user->id)->exists());
                $this->assertSame('disabled', $domain->tls_mode);
            }
            $this->artisan('cdnf:development:review', ['--remove' => true])->assertSuccessful();
            $this->assertDatabaseCount('domains', 1);
            $this->assertNotNull($unrelated->fresh());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_cleanup_refuses_serving_configuration_and_rolls_back_earlier_fixture_deletions(): void
    {
        $this->app['env'] = 'local';
        try {
            $this->artisan('cdnf:development:review')->assertSuccessful();
            $domain = Domain::query()->where('name', SeedDevelopmentReview::DOMAINS[1])->firstOrFail();
            $domain->edgePlacement()->create(['desired_revision' => 1, 'state' => 'deploying']);
            try {
                $this->artisan('cdnf:development:review', ['--remove' => true])->run();
                $this->fail('Serving configuration must stop cleanup.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('serving configuration', $exception->getMessage());
                $this->assertDatabaseCount('domains', 2);
                $this->assertNotNull($domain->fresh());
                $this->assertTrue($domain->edgePlacement()->exists());
            }
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_a_name_collision_rolls_back_all_fixture_changes(): void
    {
        Domain::query()->create(['name' => SeedDevelopmentReview::DOMAINS[1], 'display_name' => 'Unrelated']);
        $this->app['env'] = 'local';
        try {
            $this->artisan('cdnf:development:review')->run();
            $this->fail('A collision must be refused.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('already in use', $exception->getMessage());
            $this->assertDatabaseCount('domains', 1);
        } finally {
            $this->app['env'] = 'testing';
        }
    }
}
