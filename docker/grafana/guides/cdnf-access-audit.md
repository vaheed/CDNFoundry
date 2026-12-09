<!-- The written guide for the cdnf-access-audit dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

Who signs in and changes things: successful and failed sign-ins, administrator sign-ins from new networks, API token use, and audit entries for settings, domains, and security rules.

## Reader

The SOC.

## Questions

- Are failed sign-ins rising?
- Did an administrator sign in from a network not used in 30 days?
- Which API token abilities are used, and how much?
- Who changed platform settings, domains, or security rules, and when?

## Empty panels

The sign-in stats are Prometheus counters from the control plane; `0` is a real zero and **Not reporting** means the control plane is not scraped. **Recent sign-ins** masks addresses to /24 or /48. **Audit entries per hour** always covers the last 7 days.

## Investigate

**Observation:** **New-network admin sign-ins** shows 1.

1. **Recent sign-ins** shows the account and masked network.
2. **Settings and rule changes** shows what that account changed after signing in.
3. Confirm with the administrator. If it was not them, disable the account in the admin panel (**Security and access → Users**) and review the audit log there.
4. Follow the [administrator login from a new network runbook](../../operations/runbooks.md#admin-login-from-new-network).
