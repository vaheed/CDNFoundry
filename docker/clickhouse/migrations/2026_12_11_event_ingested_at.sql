-- When each raw event became readable, set by ClickHouse as the row is inserted. Log Push reads late rows by it: an event can
-- arrive long after its occurred_at (Vector resends its disk buffer after a ClickHouse outage). Rows stored before this column
-- existed are given the time of this migration, so they read as ingested once instead of at every read.
SET allow_nondeterministic_mutations = 1;
SET mutations_sync = 2;
ALTER TABLE cdnf.edge_events ADD COLUMN IF NOT EXISTS ingested_at DateTime64(3, 'UTC') DEFAULT now64(3, 'UTC');
ALTER TABLE cdnf.edge_events MATERIALIZE COLUMN ingested_at;
ALTER TABLE cdnf.dns_events ADD COLUMN IF NOT EXISTS ingested_at DateTime64(3, 'UTC') DEFAULT now64(3, 'UTC');
ALTER TABLE cdnf.dns_events MATERIALIZE COLUMN ingested_at;
