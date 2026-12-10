<?php

namespace App\Support\LogPush;

use App\Support\AnalyticsStore;
use Carbon\CarbonImmutable;

/** Reads the rows of one domain's dataset from ClickHouse with the read-only telemetry user. */
class LogRowReader
{
    public function __construct(private readonly AnalyticsStore $store) {}

    /** @return list<array<string, mixed>> */
    public function after(string $dataset, int $domainId, string $afterAt, string $afterId, CarbonImmutable $mark, int $limit): array
    {
        return $this->store->rowsAfter(LogDatasets::table($dataset), LogDatasets::condition($dataset), LogDatasets::fields($dataset), LogDatasets::domainColumn($dataset), $domainId, $afterAt, $afterId, $mark, $limit);
    }

    /**
     * @param  array{cursor_at: string, cursor_id: string, from: CarbonImmutable, previous_mark: CarbonImmutable, mark: CarbonImmutable}  $window
     * @return list<array<string, mixed>>
     */
    public function late(string $dataset, int $domainId, array $window, string $afterAt, string $afterId, int $limit): array
    {
        return $this->store->lateRows(LogDatasets::table($dataset), LogDatasets::condition($dataset), LogDatasets::fields($dataset), LogDatasets::domainColumn($dataset), $domainId, $window, $afterAt, $afterId, $limit);
    }

    /** @param  array{cursor_at: string, cursor_id: string, from: CarbonImmutable, previous_mark: CarbonImmutable, mark: CarbonImmutable}  $window */
    public function missedLate(string $dataset, int $domainId, array $window, ?string $afterAt, ?string $afterId): int
    {
        return $this->store->countMissedLateRows(LogDatasets::table($dataset), LogDatasets::condition($dataset), LogDatasets::domainColumn($dataset), $domainId, $window, $afterAt, $afterId);
    }
}
