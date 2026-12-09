---
title: Admin handbook
description: Start here if you administer a CDNFoundry platform. Sign in, find every admin screen, and know which one to open for each task.
pageClass: cdnf-wide
---

# Admin handbook

This handbook is for platform administrators: the people who manage every
domain and account, the edges and DNS servers as the control plane sees them,
security policy, and platform settings. An administrator is any account whose
type is **Admin**.

The admin panel does not install servers, change releases, or take backups.
That is [Fleet](../../operations/fleet-web.md), which runs on the operator's
own machine. The panel records what the platform should do; Fleet and the
background workers make it happen.

## Sign in

Open `https://<control host>/admin/login` and sign in. When two-step sign-in is
on, enter the code from your authenticator app as well. A domain user who signs
in here is refused; domain users work at `/app`.

## Find your way around

<Screenshot name="admin-overview" alt="The admin panel Overview, with the menu on the left: Overview, Domains, Operations, and Assistant at the top, then four collapsed groups." caption="The Overview. The four screens used every day are at the top of the menu; everything else is in four groups." />

The menu keeps the four everyday screens at the top. The other screens are in
four groups that start collapsed; the group of the page you are on opens by
itself. Press `Ctrl+K` (`Cmd+K` on a Mac) on any page to search for a domain,
user, edge, or page.

<Screenshot name="admin-menu" alt="The admin menu with all four groups expanded: Monitoring, Infrastructure, Security and access, and Settings, with every entry." caption="Every entry of the admin menu, with the groups opened." :width="260" :height="836" />

| Menu entry | Group | Shown | Use it to | Page |
| --- | --- | --- | --- | --- |
| **Overview** | Top | Always | See platform health and what needs attention | [Overview, operations, and assistant](overview-and-operations.md#overview) |
| **Domains** | Top | Always | Manage every domain, its owners, and admin-only actions | [Domains](domains.md) |
| **Operations** | Top | Always | Follow, retry, and acknowledge background work | [Overview, operations, and assistant](overview-and-operations.md#operations) |
| **Assistant** | Top | When the assistant is on for administrators | Ask about the platform and its domains | [Overview, operations, and assistant](overview-and-operations.md#assistant) |
| **Traffic analytics** | Monitoring | Always | Platform-wide traffic, usage, and rebuilds | [Monitoring](monitoring.md#traffic-analytics) |
| **Request logs** | Monitoring | When request logs are on | Search requests across every domain | [Monitoring](monitoring.md#request-logs) |
| **Live operational logs** | Monitoring | When a Grafana Explore address is configured | Open service logs in Grafana, in a new tab | [Monitoring](monitoring.md#live-operational-logs) |
| **Edges** | Infrastructure | Always | Edge status, cells, versions, drain, and enable | [Infrastructure](infrastructure.md#edges) |
| **Service pools** | Infrastructure | Always | Pools of cells that serve domains, their routing and profiles | [Infrastructure](infrastructure.md#service-pools) |
| **DNS primary** | Infrastructure | Always | The hidden PowerDNS primary and its health | [Infrastructure](infrastructure.md#dns-primary) |
| **System DNS identity** | Infrastructure | Always | The platform domain, its nameservers, and the customer nameserver pairs | [Infrastructure](infrastructure.md#system-dns-identity) |
| **Users** | Security and access | Always | Accounts, types, disabling, and Login as | [Security and access](security-and-access.md#users) |
| **Platform rulesets** | Security and access | Always | Firewall rules that apply across domains | [Security and access](security-and-access.md#platform-rulesets) |
| **Security updates** | Security and access | Always | Ask for a security update that Fleet then verifies and deploys | [Security and access](security-and-access.md#security-updates) |
| **API tokens** | Security and access | Always | Your own tokens, including admin abilities | [Security and access](security-and-access.md#api-tokens) |
| **Audit logs** | Security and access | Always | Who changed what, and when | [Security and access](security-and-access.md#audit-logs) |
| **Platform settings** | Settings | Always | Every platform-wide setting | [Settings](settings.md#platform-settings) |
| **Assistant settings** | Settings | Always | Connect and enable the assistant | [Settings](settings.md#assistant-settings) |
| **Notifications** | Settings | Always | Platform channels for alerts and every domain event | [Settings](settings.md#notifications) |
| **First-run setup** | Settings | Only on a fresh install, until finished or skipped | Walk through the first settings | [Settings](settings.md#first-run-setup) |

## Your first day

1. **Check the Overview.** Every card should be healthy. See
   [Overview](overview-and-operations.md#overview).
2. **Check DNS.** Under **Infrastructure → DNS primary**, the primary should be
   enabled and healthy, and **System DNS identity** should list at least two
   customer nameserver pairs. Without them no domain can verify. See
   [First domain](../../getting-started/first-domain.md).
3. **Check the edges.** Under **Infrastructure → Edges**, every edge you expect
   should be *Active* with a recent heartbeat. See [Edges](infrastructure.md#edges).
4. **Create the accounts.** Under **Security and access → Users**, create the
   domain users, then assign their domains. See [Users](security-and-access.md#users).
5. **Set up notifications.** Add a platform channel so alerts reach you. See
   [Notifications](settings.md#notifications).
6. **Read Grafana.** The panel shows desired state and recent results; Grafana
   shows what the platform is doing over time. See [Using Grafana](../grafana.md).

## How admin changes take effect

Every change you save writes the new desired state, raises a revision, and
starts one background operation. The panel never waits for a server:

- **Operations** lists each operation with its status: *pending*, *running*,
  *succeeded*, or *failed*.
- A domain's **Latest change** card says when its change is live on DNS, every
  edge, and the certificate. Administrators also see which edges have not
  acknowledged it.
- A failed step keeps the last valid version serving. Fix the cause, then use
  **Retry** on the operation.

See [Revisions and operations](../../concepts/revisions-and-operations.md).

## What the panel never does

- It never opens SSH, the Docker socket, or a shell on a server.
- It never holds Fleet's signing keys or deploys a release.
- It never sends DNS, HTTP traffic, security decisions, or raw telemetry
  through itself: those stay on the DNS servers and edges.

When the analytics database is unavailable, every page still opens; only the
parts that need analytics say the data is unavailable.
