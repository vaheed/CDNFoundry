---
title: Development review fixtures
description: Persistent, labelled review data for the local development stack.
---

# Development review fixtures

Run `python3 scripts/development-review` against the local development Compose
stack. It creates **Development review fixture** domains and prints admin links
to Security events, Firewall and Scripts. It never creates DNS records, pool
assignments, edge endpoints, certificates or healthy routing claims. The `.invalid`
names cannot serve real visitors. PostgreSQL and named volumes are preserved.

The populated domain has an IPv4/IPv6 IP list, a logging rule, a script to review,
an attack episode and a possible false-positive candidate. The empty domain has
no investigation events. Both enable Client-side security so Scripts is visible.
To view them in the domain panel too, pass `--user-id=<existing-domain-user-id>`;
no account or password is created. The administrator can also assign that user
from the domain's Users tab.

On a normal domain, open **Client-side security** from its overview, enable it,
and save. The **Scripts and connections** tab then appears. Browser reports fill
it; enabling the feature alone does not invent scripts. IP lists are inside
**Firewall**. Administrators can always inspect Log push on verified domains;
domain users see it when its platform permission is enabled or a destination exists.

Synthetic ClickHouse telemetry is labelled `CDNFoundry development review fixture`.
It ages out of the 24-hour investigation window. Run the same command to refresh
it: it replaces telemetry and aggregates only for the two dedicated fixture IDs,
then inserts 25 synthetic blocks and a subsequent challenge solve. Normal serving
telemetry is unaffected. If ClickHouse is unavailable, the command fails and leaves
the labelled domains available; rerun after recovery.

Run `python3 scripts/development-review --remove` to remove the dedicated telemetry
and fixture domains. It refuses a name collision or fixture with DNS records,
edge assignments or certificates. Do not add real configuration to these domains.
The lower-level Artisan command manages relational fixtures only; use the Python
command for refresh and cleanup so telemetry is handled too. Both creation and
cleanup require the core application to report `APP_ENV=local`.
