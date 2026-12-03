<?php

namespace Tests\Feature;

use App\Enums\DomainLifecycleState;
use App\Filament\Domain\Widgets\AnalyticsUsage;
use App\Models\Domain;
use App\Models\UsageRollup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** The usage cards say what the two measurements proved: one state word per interval and one strip for the counters. */
class UsageCounterDisplayTest extends TestCase
{
    use RefreshDatabase;

    private function row(Domain $domain, int $hoursAgo, array $attributes): void
    {
        $start = CarbonImmutable::now('UTC')->startOfHour()->subHours($hoursAgo);
        UsageRollup::query()->create([...[
            'domain_id' => $domain->id, 'interval_start' => $start, 'interval_end' => $start->addHour(), 'granularity' => 'hour', 'requests' => 100, 'bytes_in' => 10, 'bytes_out' => 1000,
            'status' => 'finalized', 'source_finalized_at' => $start->addHour(), 'domain_name' => $domain->name,
        ], ...$attributes]);
    }

    public function test_each_state_word_names_what_the_measurements_proved(): void
    {
        $domain = Domain::query()->create(['name' => 'state.example', 'display_name' => 'S', 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        $make = fn (array $attributes): UsageRollup => new UsageRollup(['domain_id' => $domain->id, 'status' => 'finalized', ...$attributes]);

        $this->assertSame('Finalized', $make([])->stateBadge()['label']);
        $this->assertSame(['Reconciled', 'success'], [$make(['status' => 'reconciled'])->stateBadge()['label'], $make(['status' => 'reconciled'])->stateBadge()['tone']]);
        $this->assertSame(['Differs', 'warning'], [$make(['reconciliation' => ['state' => 'disagreed']])->stateBadge()['label'], $make(['reconciliation' => ['state' => 'disagreed']])->stateBadge()['tone']]);
        $this->assertSame('Counted', $make(['reconciliation' => ['state' => 'counted']])->stateBadge()['label']);
        $this->assertSame(['Corrected', 'warning'], [$make(['status' => 'corrected'])->stateBadge()['label'], $make(['status' => 'corrected'])->stateBadge()['tone']]);
        $this->assertSame('Corrected', $make(['status' => 'corrected', 'reconciliation' => ['state' => 'agreed']])->stateBadge()['label'], 'a corrected interval is never shown as agreeing');
    }

    public function test_the_counter_strip_counts_hours_and_intervals_and_is_absent_without_counters(): void
    {
        $user = User::factory()->create();
        $domain = Domain::query()->create(['name' => 'strip.example', 'display_name' => 'S', 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        $domain->users()->attach($user, ['created_at' => now()]);
        $other = Domain::query()->create(['name' => 'other.example', 'display_name' => 'O', 'lifecycle_state' => DomainLifecycleState::Active, 'revision' => 1, 'nameservers_verified_at' => now()]);
        $filters = ['pageFilters' => ['range' => '24h', 'domains' => [(string) $domain->id]]];
        Http::fake();

        Livewire::actingAs($user)->test(AnalyticsUsage::class, $filters)->assertDontSee('Cell counters');

        $this->row($domain, 2, ['status' => 'reconciled', 'counter_state' => 'complete', 'reconciliation' => ['state' => 'agreed']]);
        $this->row($domain, 3, ['counter_state' => 'complete', 'reconciliation' => ['state' => 'disagreed']]);
        $this->row($domain, 4, ['counter_state' => 'partial', 'reconciliation' => ['state' => 'partial']]);
        $this->row($domain, 5, ['counter_state' => 'complete', 'reconciliation' => ['state' => 'counted']]);
        $this->row($other, 2, ['counter_state' => 'complete', 'reconciliation' => ['state' => 'disagreed']]);

        Livewire::actingAs($user)->test(AnalyticsUsage::class, $filters)
            ->assertSee('Cell counters')->assertSee('3 hours covered')->assertSee('1 partial')->assertSee('1 agree with analytics')
            ->assertSee('1 differ from analytics')->assertSee('1 counted from cells')
            ->assertSee('Reconciled')->assertSee('Differs')->assertSee('Counted')
            ->assertDontSee('2 differ', false);
    }
}
