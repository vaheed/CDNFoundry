<!-- The written guide for the cdnf-incident dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

One place for an incident: firing alerts, alert state over the range, requests and errors, the PoPs and hostnames affected, and related error logs.

## Reader

On-call engineers during an incident. Choose the time range around the incident first.

## Questions

- When did the alert start and stop?
- Did requests or 5xx change at the same time?
- Which PoPs and hostnames were affected?
- What did services log as errors then?

## Variables

The extra **Alert** variable lists alert names from Prometheus (all but the `Watchdog` heartbeat). Only **Alert state** filters by it: pick one alert to see when it fired, or keep **All** to see every alert.

## Empty panels

**Alert state** shows nothing when no alert fired in the range. **Related error logs** shows **No data** when no service logged an error or critical line; check that Loki receives logs (see [Data stores](data-stores.md)) before reading that as quiet.

## Investigate

**Observation:** an incident ticket gives 09:10 to 09:40.

1. Set the time range to 09:00 to 09:50.
2. **Alert state** shows which alerts fired and when; **Requests and errors** shows whether clients saw errors.
3. **Affected PoPs** shows where 5xx started; **Affected domains** lists the hostnames.
4. Read **Related error logs** from the start time and open a request ID in [Request trace](request-trace.md).

**Conclusion it supports:** a timeline of alert, error rate, place, and log lines for the incident report.
