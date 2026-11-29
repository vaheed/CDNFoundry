<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Models\User;
use App\Support\SecurityRuleData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SeedDevelopmentReview extends Command
{
    protected $signature = 'cdnf:development:review {--user-id= : Optional existing domain user} {--inspect : List existing fixtures without changing them} {--remove : Remove only these review fixtures}';

    protected $description = 'Create labelled development review domains without routing or certificates';

    public const DOMAINS = ['review-populated.invalid', 'review-empty.invalid'];

    public const LABEL = 'Development review fixture';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Review fixtures require APP_ENV=local.');

            return self::FAILURE;
        }
        $user = $this->option('user-id') ? User::query()->where('type', 'user')->findOrFail($this->option('user-id')) : null;
        $domains = DB::transaction(function () use ($user): array {
            $result = [];
            foreach (self::DOMAINS as $name) {
                $domain = Domain::withTrashed()->where('name', $name)->lockForUpdate()->first();
                if ($domain !== null && ($domain->display_name !== self::LABEL || $domain->dnsRecords()->exists() || $domain->edgeCells()->exists() || $domain->edgePlacement()->exists() || $domain->tlsCertificates()->exists())) {
                    throw new RuntimeException('A review name is already in use or has serving configuration. No fixtures changed.');
                }
                if ($this->option('inspect') || $this->option('remove')) {
                    if ($domain !== null) {
                        $result[] = ['id' => $domain->id, 'name' => $name];
                        if ($this->option('remove')) {
                            $domain->forceDelete();
                        }
                    }

                    continue;
                }
                $domain ??= Domain::query()->create([
                    'name' => $name, 'display_name' => self::LABEL, 'revision' => 1,
                    'lifecycle_state' => 'active', 'nameservers_verified_at' => now(), 'tls_mode' => 'disabled',
                    'client_security' => ['maximum_reports_per_minute' => 120, 'baseline_minutes' => 60, 'enabled_at' => now()->subDay()->toIso8601String()],
                ]);
                if ($domain->trashed()) {
                    $domain->restore();
                }
                if ($user !== null) {
                    $domain->users()->syncWithoutDetaching([$user->id]);
                }
                if ($name === self::DOMAINS[0]) {
                    $domain->ipLists()->updateOrCreate(['name' => 'review-office'], [
                        'description' => self::LABEL, 'entries' => ['192.0.2.0/24', '2001:db8::/48'], 'entry_count' => 2,
                    ]);
                    $conditions = [['field' => 'client_ip_list', 'operator' => 'equals', 'value' => 'review-office']];
                    $domain->securityRules()->updateOrCreate(['name' => self::LABEL], [
                        'enabled' => true, 'action' => 'log', 'priority' => 10, 'conditions' => $conditions,
                        'fingerprint' => SecurityRuleData::fingerprint($conditions, 'log', null),
                    ]);
                    $domain->clientScriptSightings()->updateOrCreate(['kind' => 'script', 'page_path' => '/review', 'resource' => 'https://scripts.review.invalid/review.js'], [
                        'first_seen_at' => now()->subMinutes(10), 'last_seen_at' => now(), 'source' => 'reported',
                    ]);
                }
                $result[] = ['id' => $domain->id, 'name' => $name, 'url' => '/admin/domains/'.$domain->id.'?relation=events'];
            }

            return $result;
        });
        $this->line(json_encode($domains, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
