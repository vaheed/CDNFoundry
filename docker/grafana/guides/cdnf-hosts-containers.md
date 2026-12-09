<!-- The written guide for the cdnf-hosts-containers dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

The hosts under the platform: which are up, CPU, memory, disk, network, clock offset, uptime, and kernel out-of-memory kills.

## Reader

Platform administrators.

## Questions

- Is every host's exporter answering?
- Is any host short of CPU, memory, or disk?
- Did a host restart or kill processes for memory?
- Is any host's clock off?

## Empty panels

All panels read the node exporter on each host. **Hosts down** counts exporters that do not answer; a host that was never added as a target does not appear at all. **Containers** is a text panel: per-container metrics need an exporter that is not deployed, so no panel claims them.

## Investigate

**Observation:** **Disk** for one host rises above 85 percent.

1. Identify the host in the legend.
2. If it is a PoP host, check **Cache fill by cell** on [Cache](cache.md); cache volumes are bounded, so growth elsewhere is logs or images.
3. If it is the monitoring host, check **Loki retention run** and **ClickHouse disk used** on [Data stores](data-stores.md).
4. Follow the [host filesystem pressure runbook](../../operations/runbooks.md#host-filesystem-pressure).
