-- Usage counts what the cell counters count: allowed client requests. The general hourly rollup also counts blocked requests
-- and any other non-TLS event (an origin probe written by a Vector still running an older pipeline), so usage built from it
-- disagreed with the counters by exactly those events. This rollup keeps only allowed requests.
CREATE TABLE IF NOT EXISTS cdnf.edge_usage_hourly
(
    interval_start DateTime('UTC'),
    domain_id UInt64,
    requests UInt64,
    bytes_in UInt64,
    bytes_out UInt64,
    cache_hits UInt64
)
ENGINE = SummingMergeTree
PARTITION BY toYYYYMM(interval_start)
ORDER BY (domain_id, interval_start)
TTL interval_start + INTERVAL 400 DAY DELETE;

-- The first hour the rollup holds in full. The view starts empty, so the hour it is created in is partial: usage of an earlier
-- hour is still read from edge_hourly, and nothing is backfilled, so no event is counted twice or estimated.
CREATE TABLE IF NOT EXISTS cdnf.edge_usage_hourly_start
(
    starts_at DateTime('UTC')
)
ENGINE = MergeTree
ORDER BY tuple();

CREATE MATERIALIZED VIEW IF NOT EXISTS cdnf.edge_usage_hourly_mv TO cdnf.edge_usage_hourly DEFINER = cdnf SQL SECURITY DEFINER AS
SELECT toStartOfHour(occurred_at) AS interval_start, domain_id, count() AS requests, sum(bytes_in) AS bytes_in,
       sum(bytes_sent) AS bytes_out, countIf(cache_status = 'HIT') AS cache_hits
FROM cdnf.edge_events
WHERE event_type = 'request' AND security_action = 'allow'
GROUP BY interval_start, domain_id;

-- Recorded after the view exists, so every event of the recorded hour reaches the rollup.
INSERT INTO cdnf.edge_usage_hourly_start
SELECT toStartOfHour(now('UTC')) + INTERVAL 1 HOUR
WHERE (SELECT count() FROM cdnf.edge_usage_hourly_start) = 0;
