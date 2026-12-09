<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Support\AnalyticsStore;
use App\Support\Notifications\EventPublisher;
use App\Support\PlatformSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class NotifyTrafficJumps extends Command
{
    protected $signature = 'cdnf:notifications:traffic-jumps';

    protected $description = 'Send one notification for each domain whose server errors or P95 response time jumped over the last five minutes, and none again while the condition lasts';

    /** The last five minutes are judged against the hour before them. */
    public const WINDOW_MINUTES = 5;

    public const BASELINE_MINUTES = 60;

    /** A condition ends after this long without being seen again, so a later jump notifies again. */
    public const QUIET_MINUTES = 15;

    public function handle(AnalyticsStore $store, PlatformSettings $settings): int
    {
        $to = CarbonImmutable::now('UTC')->startOfMinute();
        $split = $to->subMinutes(self::WINDOW_MINUTES);
        $errorMinimum = $settings->integer('notifications', 'server_error_min_requests');
        $timeMinimum = $settings->integer('notifications', 'response_time_min_requests');
        try {
            $rows = $store->trafficJumpsByDomain($split->subMinutes(self::BASELINE_MINUTES), $split, $to, min($errorMinimum, $timeMinimum));
        } catch (Throwable $exception) {
            $this->warn('Telemetry is unavailable: '.$exception->getMessage());

            return self::SUCCESS;
        }
        $errorPercent = $settings->integer('notifications', 'server_error_percent');
        $jumpPercent = $settings->integer('notifications', 'response_time_jump_percent');
        $minimumMs = $settings->integer('notifications', 'response_time_min_ms');
        $domains = Domain::query()->whereKey(array_map(fn (array $row): int => (int) $row['domain_id'], $rows))->get()->keyBy('id');
        foreach ($rows as $row) {
            $domain = $domains->get((int) $row['domain_id']);
            if ($domain === null) {
                continue;
            }
            $requests = (int) $row['window_requests'];
            $share = 100 * (int) $row['window_errors_5xx'] / max(1, $requests);
            $baseShare = 100 * (int) $row['base_errors_5xx'] / max(1, (int) $row['base_requests']);
            $errorsJumped = $requests >= $errorMinimum && (int) $row['window_errors_5xx'] > 0 && $share >= $errorPercent && $share >= 2 * $baseShare;
            $this->raise($errorsJumped, "notify:server-errors:{$domain->id}", 'server.errors_high', $domain, "Server errors for {$domain->name}",
                sprintf('%d%% of %s requests answered with a 5xx status in the last five minutes, against %d%% in the hour before.', round($share), number_format($requests), round($baseShare)));

            $p95 = $row['p95_ms'];
            $baseP95 = $row['base_p95_ms'];
            $slowed = $p95 !== null && $baseP95 !== null && (int) $row['window_timed_requests'] >= $timeMinimum && (int) $row['base_timed_requests'] >= $timeMinimum
                && $p95 >= $minimumMs && $p95 >= $baseP95 * (1 + $jumpPercent / 100);
            $this->raise($slowed, "notify:response-time:{$domain->id}", 'response_time.high', $domain, "Response time for {$domain->name}",
                $slowed ? "The P95 response time is {$p95} ms over the last five minutes, against {$baseP95} ms in the hour before." : '');
        }

        return self::SUCCESS;
    }

    /** One notification when a condition starts. Every run that still sees it renews the marker, so it ends after a quiet spell. */
    private function raise(bool $condition, string $marker, string $event, Domain $domain, string $title, string $body): void
    {
        if (! $condition) {
            return;
        }
        $started = Cache::add($marker, 1, now()->addMinutes(self::QUIET_MINUTES));
        if (! $started) {
            Cache::put($marker, 1, now()->addMinutes(self::QUIET_MINUTES));

            return;
        }
        EventPublisher::publish($event, $domain, $title, $body);
    }
}
