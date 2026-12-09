<!-- The written guide for the cdnf-dns-authoritative dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The public authoritative DNS service: queries per second, response codes, DNSdist backend health and latency, zone serial propagation, and Geo-DNS answers by region.

## Reader

The NOC, and platform administrators responsible for DNS nodes.

## Questions

- How many queries per second do the DNS nodes answer, and with which response codes?
- Are the DNSdist backends up, and how fast do they answer?
- Has every zone reached its desired serial on every DNS target?
- Which regions answer Geo-DNS queries?

## Empty panels

**Queries** and the response-code charts are Prometheus rates; **No traffic** means no query was counted or the DNS collectors are not scraped. **SERVFAIL ratio** reads the 1-minute DNS rollup, which ClickHouse keeps 48 hours, so a longer range still covers only the last 48 hours. **Cache hits in DNSdist** stays at zero by design: DNSdist runs without a packet cache. **Backends up** at `0` is an outage; **Not reporting** means DNSdist itself is not scraped.

## Investigate

**Observation:** **Serial pending age** climbs past 10 minutes.

1. In **DNS deployments pending**, see how many domains wait. One domain points at that zone; many domains point at a DNS target.
2. Check **DNSdist backend health**: a backend at 0 cannot receive zone transfers or answer.
3. In the admin panel, open **Infrastructure → DNS primary** and check the last health result, then open the domain and read **DNS deployment** on its **Overview** tab.
4. Choose **Reconcile authoritative DNS** on the domain (in **More actions**) if one zone is stuck.

**Conclusion it supports:** pending serials with healthy backends usually mean a failed reconcile job, visible in **Operations**; follow the [DNS cluster failure runbook](../../operations/runbooks.md#dns-cluster-failure).

## Panel: DNSdist latency

DNSdist reports an average, not a percentile, so one slow backend can hide behind fast ones.
