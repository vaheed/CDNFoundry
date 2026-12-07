<?php

namespace App\Console\Commands;

use App\Ai\AssistantBudget;
use App\Models\Operation;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class PublishAssistantUsage extends Command
{
    /** Shorter than the minimum operation retention, including around the prune schedule. */
    private const LOOKBACK_DAYS = 6;

    protected $signature = 'cdnf:assistant:publish-usage';

    protected $description = 'Publish recent completed UTC days of platform-wide assistant usage to ClickHouse';

    public function handle(): int
    {
        $configuration = config('services.clickhouse');
        if (blank($configuration['zones_password'])) {
            return self::SUCCESS;
        }

        $observedAt = now('UTC');
        $until = $observedAt->copy()->startOfDay();
        $days = Operation::query()
            ->where('created_at', '>=', $until->copy()->subDays(self::LOOKBACK_DAYS))
            ->where('created_at', '<', $until)
            // Literal predicates let PostgreSQL use the two existing partial budget indexes.
            ->whereRaw("(type = 'assistant_connection_test' OR type = 'assistant_reply')")
            ->selectRaw("date(created_at) as day, type,
                CASE WHEN status = 'failed' AND error = 'assistant_cancelled' THEN 'cancelled' ELSE status END as outcome,
                count(*) as total")
            ->groupBy('day', 'type', 'outcome')
            ->get()
            ->groupBy('day');

        if ($days->isEmpty()) {
            return self::SUCCESS;
        }

        $body = $days->map(function ($counts, string $day) use ($observedAt): string {
            $tests = (int) $counts->where('type', AssistantBudget::CONNECTION_TEST)->sum('total');
            $replies = (int) $counts->where('type', AssistantBudget::REPLY)->sum('total');

            return json_encode([
                'day' => $day,
                'observed_at' => $observedAt->format('Y-m-d H:i:s.u'),
                'connection_tests' => $tests,
                'replies' => $replies,
                'tokens_reserved' => $tests * AssistantBudget::TEST_TOKENS + $replies * AssistantBudget::REPLY_TOKENS,
                'succeeded' => (int) $counts->where('outcome', 'succeeded')->sum('total'),
                'failed' => (int) $counts->where('outcome', 'failed')->sum('total'),
                'cancelled' => (int) $counts->where('outcome', 'cancelled')->sum('total'),
            ], JSON_THROW_ON_ERROR);
        })->implode("\n");

        try {
            $response = Http::baseUrl(rtrim($configuration['url'], '/'))
                ->withBasicAuth($configuration['zones_username'], $configuration['zones_password'])
                ->connectTimeout(1)->timeout(4)
                ->withBody($body, 'application/x-ndjson')
                ->post('/?'.http_build_query([
                    'database' => $configuration['database'],
                    'query' => 'INSERT INTO assistant_usage_daily FORMAT JSONEachRow',
                ]));
        } catch (ConnectionException) {
            $this->error('ClickHouse is unavailable.');

            return self::FAILURE;
        }
        if (! $response->successful()) {
            $this->error('ClickHouse refused the assistant usage rollup.');

            return self::FAILURE;
        }

        $this->info("Published assistant usage for {$days->count()} completed UTC days.");

        return self::SUCCESS;
    }
}
