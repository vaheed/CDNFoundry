ALTER TABLE cdnf.edge_events
    ADD COLUMN IF NOT EXISTS waf_engine LowCardinality(String) DEFAULT '' AFTER waf_exclusion_id,
    ADD COLUMN IF NOT EXISTS upload_verdict LowCardinality(String) DEFAULT '' AFTER waf_engine,
    ADD COLUMN IF NOT EXISTS upload_reason LowCardinality(String) DEFAULT '' AFTER upload_verdict,
    ADD COLUMN IF NOT EXISTS upload_engine LowCardinality(String) DEFAULT '' AFTER upload_reason;
