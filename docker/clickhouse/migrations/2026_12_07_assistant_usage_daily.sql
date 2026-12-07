-- One platform-wide snapshot per completed UTC day. FINAL selects the latest revision.
CREATE TABLE IF NOT EXISTS cdnf.assistant_usage_daily (
    day Date,
    observed_at DateTime64(6, 'UTC'),
    connection_tests UInt64,
    replies UInt64,
    tokens_reserved UInt64,
    succeeded UInt64,
    failed UInt64,
    cancelled UInt64
) ENGINE = ReplacingMergeTree(observed_at)
PARTITION BY toYYYYMM(day)
ORDER BY day
TTL day + INTERVAL 180 DAY DELETE;
