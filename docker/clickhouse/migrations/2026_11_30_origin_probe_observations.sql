CREATE TABLE IF NOT EXISTS cdnf.origin_probe_observations
(
    observed_at DateTime64(3, 'UTC'),
    observation_version UInt64,
    probe_expires_at DateTime('UTC'),
    domain_id UInt64,
    record_id UInt64,
    probe_id UUID,
    edge_id UUID,
    origin_role LowCardinality(String),
    signal LowCardinality(String),
    probe_group LowCardinality(String),
    origin_checksum FixedString(64),
    address_family UInt8,
    status LowCardinality(String),
    failure_reason LowCardinality(String),
    latency_ms Nullable(UInt32),
    http_status Nullable(UInt16)
)
ENGINE = ReplacingMergeTree(observation_version)
PARTITION BY toYYYYMM(probe_expires_at)
ORDER BY (domain_id, probe_id)
TTL observed_at + INTERVAL 7 DAY DELETE;
