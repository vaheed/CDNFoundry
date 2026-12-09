---
title: Handbooks
description: Where to start in CDNFoundry, by role. The Domain User handbook, the Admin handbook, and Using Grafana.
---

# Handbooks

CDNFoundry has three places you work in. Each handbook walks through its
screens in the order you meet them, with a screenshot of each, what it shows,
who can open it, and what happens after you act.

| You are | You work in | Start here |
| --- | --- | --- |
| A domain owner or a member of a customer team | The domain panel at `/app` | [Domain User handbook](domain-user/index.md) |
| A platform administrator | The admin panel at `/admin` | [Admin handbook](admin/index.md) |
| An operator watching the platform | Grafana | [Using Grafana](grafana.md) |

The handbooks describe screens. The [guides](../guides/index.md) hold the full
procedure for each feature, such as [DNS](../guides/dns.md) or
[TLS](../guides/tls.md), and the handbooks link to them instead of repeating
them. Servers, releases, and backups live in [Fleet](../operations/fleet-web.md),
not in either panel.

## How the screenshots were taken

Every screenshot comes from a disposable test stack with generated data, taken
by the browser suite for this release in both light and dark themes. Domain
names end in `.example` or `.test`, and addresses come from ranges reserved for
documentation. Your own screens show your own data, but the layout, labels, and
buttons are the same. Select a screenshot to open it at full size.
