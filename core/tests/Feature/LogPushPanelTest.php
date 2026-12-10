<?php

namespace Tests\Feature;

use App\Filament\Domain\Resources\Domains\Pages\ViewDomain;
use App\Filament\Domain\Resources\Domains\RelationManagers\LogPushRelationManager;
use App\Models\Domain;
use App\Models\LogPushDestination;
use App\Models\SystemSetting;
use App\Models\User;
use App\Support\PlatformSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LogPushPanelTest extends TestCase
{
    use RefreshDatabase;

    private function switchOn(bool $on): void
    {
        $row = SystemSetting::query()->findOrFail('log_push');
        $row->update(['values' => [...$row->values, 'domain_user_log_push' => $on]]);
        app()->forgetInstance(PlatformSettings::class);
    }

    public function test_administrators_can_find_log_push_settings_on_an_empty_verified_domain_while_disabled(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->admin()->create();
        $domain = Domain::query()->create(['name' => 'admin-review.example', 'display_name' => 'Review', 'revision' => 1, 'lifecycle_state' => 'active', 'nameservers_verified_at' => now()]);
        $this->actingAs($admin);
        $this->switchOn(false);

        $this->assertTrue(LogPushRelationManager::canViewForRecord($domain, ViewDomain::class));
        $this->assertArrayHasKey('log-push', Livewire::test(ViewDomain::class, ['record' => $domain->id])->instance()->getRelationManagers());
        Livewire::test(LogPushRelationManager::class, ['ownerRecord' => $domain, 'pageClass' => ViewDomain::class])
            ->assertSee('No log push destinations')->assertSee('Enable Log push in Platform settings')
            ->assertTableActionVisible('logPushSettings')->assertTableActionHidden('addDestination');

        $this->actingAs(User::factory()->create());
        $this->assertFalse(LogPushRelationManager::canViewForRecord($domain, ViewDomain::class));
    }

    public function test_a_destination_that_missed_late_rows_says_so_for_a_day(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'missed-push.example', 'display_name' => 'Missed', 'revision' => 1, 'lifecycle_state' => 'active']);
        $domain->users()->attach($user->id);
        $this->actingAs($user);
        $this->switchOn(true);
        $destination = new LogPushDestination(['domain_id' => $domain->id, 'kind' => 'https', 'name' => 'SIEM', 'datasets' => ['http_requests'], 'destination_hint' => 'x', 'status' => 'active', 'cursors' => [],
            'missed_rows' => 1234, 'last_gap_at' => now()->subHour()]);
        $destination->storeSecrets(['url' => 'https://93.184.216.34/ingest', 'auth' => 'hmac', 'signing_secret' => 'signing-secret']);
        $destination->save();

        Livewire::test(LogPushRelationManager::class, ['ownerRecord' => $domain, 'pageClass' => ViewDomain::class])
            ->assertSee('Rows missed')->assertSee('1,234 rows reached the log store too late to send.');

        $destination->forceFill(['last_gap_at' => now()->subDays(2)])->save();
        Livewire::test(LogPushRelationManager::class, ['ownerRecord' => $domain, 'pageClass' => ViewDomain::class])
            ->assertDontSee('Rows missed')->assertSee('Active');
    }

    public function test_the_tab_follows_the_switch_and_a_user_adds_and_removes_a_destination(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'panel-push.example', 'display_name' => 'Panel', 'revision' => 1, 'lifecycle_state' => 'active']);
        $domain->users()->attach($user->id);
        $this->actingAs($user);
        $this->assertFalse(LogPushRelationManager::canViewForRecord($domain, ViewDomain::class));

        $this->switchOn(true);
        $this->assertTrue(LogPushRelationManager::canViewForRecord($domain, ViewDomain::class));
        Livewire::test(LogPushRelationManager::class, ['ownerRecord' => $domain, 'pageClass' => ViewDomain::class])
            ->callTableAction('addDestination', data: ['name' => 'SIEM', 'kind' => 'https', 'datasets' => ['http_requests'], 'url' => 'https://93.184.216.34/ingest', 'auth' => 'bearer', 'bearer_token' => 'token-1234567890'])
            ->assertHasNoTableActionErrors()->assertSee('SIEM');
        $destination = LogPushDestination::query()->firstOrFail();
        $this->assertSame($domain->id, $destination->domain_id);

        // A refused address is reported on its field, and nothing is saved.
        Livewire::test(LogPushRelationManager::class, ['ownerRecord' => $domain, 'pageClass' => ViewDomain::class])
            ->callTableAction('addDestination', data: ['name' => 'Loopback', 'kind' => 'https', 'datasets' => ['http_requests'], 'url' => 'https://127.0.0.1/ingest', 'auth' => 'hmac'])
            ->assertHasTableActionErrors(['url']);
        $this->assertSame(1, LogPushDestination::query()->count());

        // Switching off keeps the destination and the tab, and hides the actions that would start work.
        $this->switchOn(false);
        $this->assertTrue(LogPushRelationManager::canViewForRecord($domain, ViewDomain::class));
        Livewire::test(LogPushRelationManager::class, ['ownerRecord' => $domain, 'pageClass' => ViewDomain::class])->assertTableActionHidden('addDestination');
        Livewire::test(LogPushRelationManager::class, ['ownerRecord' => $domain, 'pageClass' => ViewDomain::class])->callTableAction('delete', $destination);
        $this->assertSame(0, LogPushDestination::query()->count());
    }
}
