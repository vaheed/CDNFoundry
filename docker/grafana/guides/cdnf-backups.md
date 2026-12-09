<!-- The written guide for the cdnf-backups dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Backups of the control plane: age and size of the newest verified backup, failures, the backup component's health, and the backup history.

## Reader

Platform administrators.

## Questions

- How old is the newest verified backup?
- Did a backup fail in the last week?
- Are the repository check and the restore preflight passing?

## Empty panels

**Last backup age** and **Last backup size** read the control database. With no recorded backup they show **No matching records**: treat that as no backup at all. **Backups healthy** reads a Prometheus gauge; **Not reporting** means the control plane is not scraped. **Backup size** always covers the last 30 days.

## Investigate

**Observation:** **Last backup age** is above 36 hours.

1. **Recent backups** shows the last attempts and their result.
2. **Backups healthy** at 0 with a recent failure names the step that failed.
3. Run the backup with Fleet and read its output; see [Backup and recovery](../../operations/backup-and-recovery.md).
4. Follow the [control backup stale runbook](../../operations/runbooks.md#backup-stale).
