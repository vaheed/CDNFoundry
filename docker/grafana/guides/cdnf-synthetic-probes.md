<!-- The written guide for the cdnf-synthetic-probes dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The result and duration of every synthetic probe (HTTP, TCP, and DNS checks the blackbox exporter runs against each PoP over IPv4 and IPv6), and the soonest certificate expiry.

## Reader

The NOC, to see the platform from outside, the way a client sees it.

## Questions

- Which probes fail now, from which PoP and on which IP version?
- Did probe success or duration change over the range?
- When does the first active certificate expire?

## Empty panels

Probe panels read `probe_success` and `probe_duration_seconds` from the blackbox exporter. **Not reporting** means no probe target is configured or the exporter is not scraped; it does not mean every probe passed. **Soonest certificate** reads the certificate inventory in the control database because the probes use plain HTTP and TCP; it shows **No matching records** when no active certificate exists.

## Investigate

**Observation:** **Probes down** shows 2.

1. In **Probe results**, find the two rows with value 0 and read their PoP and IP version columns.
2. If both rows are the same PoP, check **Probe duration by PoP**: a timeout shows as a duration at the probe's limit.
3. If both rows share one IP version across PoPs, the problem is that address family, for example a missing IPv6 route.
4. Open [PoP detail](pop-detail.md) for the PoP, then follow the [synthetic probe failing runbook](../../operations/runbooks.md#synthetic-probe-failing).

**Conclusion it supports:** a probe failing from outside while internal panels look healthy is a reachability problem between clients and the PoP.
