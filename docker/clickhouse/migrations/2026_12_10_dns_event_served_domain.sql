-- The domain of the longest served zone that contains the query name, from the same dictionary the DNS rollup uses, stored
-- with each event when it is inserted. DNSdist's events carry no domain id, so without it a domain's raw DNS events could only
-- be found by name. Parts stored before this column existed compute it when read, from today's dictionary.
ALTER TABLE cdnf.dns_events
    ADD COLUMN IF NOT EXISTS served_domain_id UInt64 MATERIALIZED dictGetOrDefault('cdnf.served_zone_dictionary', 'domain_id', tuple(arrayFirst(candidate -> dictHas('cdnf.served_zone_dictionary', tuple(candidate)), arrayMap(position -> arrayStringConcat(arraySlice(splitByChar('.', lower(trimRight(qname, '.'))), position), '.'), range(1, length(splitByChar('.', lower(trimRight(qname, '.')))) + 1)))), toUInt64(0));
ALTER TABLE cdnf.dns_events
    ADD INDEX IF NOT EXISTS served_domain served_domain_id TYPE set(256) GRANULARITY 4;
