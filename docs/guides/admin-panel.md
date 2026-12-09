---
title: Admin panel tour
description: Every screen of the administrator panel, what it shows, what you can do there, and which guide explains it in depth.
---

# Admin panel tour

The admin panel is where administrators run the platform. This page walks
through every screen in the menu, in the order you see it.

**You need:** an administrator account and the address
`https://<control host>/admin/login`. Domain users cannot sign in here. They use
the [domain panel](domain-panel.md).

<Screenshot name="admin-overview" alt="The admin panel Overview page, and the menu on the left with four screens at the top and four collapsible groups." />

The menu has four screens at the top and four collapsible groups. The group that holds the page you are on
opens by itself. Press `Ctrl+K` (or `⌘K`) at any time to search for a domain, user, edge, or page.

| Where | Screens |
| --- | --- |
| Top of the menu | [Overview](#overview), [Domains](#domains), [Operations](#operations), [Assistant](#assistant) |
| [Monitoring](#monitoring) | Traffic analytics, Request logs, Live operational logs |
| [Infrastructure](#infrastructure) | Edges, Service pools, DNS primary, System DNS identity |
| [Security and access](#security-and-access) | Users, Platform rulesets, Security updates, API tokens, Audit logs |
| [Settings](#settings) | Platform settings, Assistant settings, Notifications, First-run setup |

## Top of the menu

### Overview

Your first screen. It shows platform health, traffic for a time range, and a table
of edges with their state, heartbeat, revision, and current issue. Narrow it with
the **Time range**, **Domain**, and **Edge** filters. Turn on **Compare previous
period** to see change against the period before.

Use it every day to check that nothing needs attention. For a deeper look, open
[Grafana](../operations/grafana-by-team.md). See also
[Operations dashboard](../operations/laravel-operations-dashboard.md).

### Domains

<Screenshot name="admin-domains" alt="The administrator Domains list across accounts, captured with generated test domains." />

All domains on the platform. Open one to see the same domain page that its owner
sees, plus the users assigned to it. See [Domains](domains.md) and
[the domain panel tour](domain-panel.md#a-domain-page).

### Operations

<Screenshot name="admin-operations" alt="The Operations list with queued, running, failed, and succeeded operation states in the seeded test stack." />

Every background job the platform has run. Each row shows the operation ID, who
requested it, its state, and any error. When you save a change and the panel says
it was queued, this is where you watch it finish.

| To | Use |
| --- | --- |
| See the failures that count against health | The **Unresolved failures** filter |
| Run a failed operation again, for supported types | **Retry** on the row |
| Stop a failure counting without fixing it | **Acknowledge** on the row, **Acknowledge failures** for selected rows, or **Acknowledge all failures** |

Fix the cause before you retry or acknowledge. See
[what each state means](../concepts/revisions-and-operations.md#failed-operations)
and [when old rows are deleted](../concepts/revisions-and-operations.md#operation-cleanup).

### Assistant

Ask about the documentation, a domain, or platform health. It appears only when
**Enable assistant** and **Allow administrators** are both on. See
[Assistant](assistant.md#ask).

## Monitoring

### Traffic analytics

Charts and tables built from telemetry: traffic, response time percentiles,
status codes, cache, and errors, for all domains or one (**Domain**, optional). The **Rebuild usage**
action recalculates usage totals from raw data if they look wrong. See
[Analytics](analytics.md).

### Request logs

Search the individual requests to one domain or all domains, with typed filters and an outcome chart. Open a
request to see every stored field, including the edge, cell and region names that domain users never see. **Export**
saves the current window as CSV or NDJSON in a background job. The page can be turned off in **Platform settings**.
See [Request logs](logs.md).

### Live operational logs

Appears as **Live operational logs**. It opens Grafana's log explorer for live log lines. It appears only after an
administrator sets the Grafana address in **Platform settings**.

## Infrastructure

### Edges

Each row is a PoP (one edge host). It shows status, location, last heartbeat,
agent and version, cells, and version drift. Open an edge to:

- see its cells and assign or unassign a service pool to each;
- see its pool endpoints, which are the service addresses it publishes;
- choose **Rotate identity** to revoke its identity and issue a new enrollment
  token;
- read the **Enrollment instructions** for a new edge.

**Reconcile all domains** on the list queues a refresh of every domain's edge
configuration. See [Edges and placement](edges.md).

### Service pools

A pool is a group of cells that serve the same kind of traffic. This screen lists
pools and lets you set, for each: its **Routing**, **Cache** and **Compression**
profiles, the **Managed WAF** level, the minimum number of ready cells, replicas
per edge, and maintenance. Open a pool to see its edge cells. See
[Multi-cell pools](../operations/multi-cell-pools.md).

### DNS primary

The hidden PowerDNS server that holds every zone. You register it with its API URL
and key, then use **Test connection**. Enable it only when the test succeeds.
**Reconcile all zones** re-sends every zone. See [DNS nodes](../operations/dns-nodes.md).

### System DNS identity

The public face of your DNS: the platform domain, the two or more nameservers
with their addresses, the SOA timers and TTLs, the proxy hostname, and the
customer nameserver pairs. A save shows a review window first, and nothing
changes until you confirm with **Save DNS identity and queue update**. See
[Domains](domains.md#nameserver-pairs) and [DNS](dns.md).

## Security and access

### Users

Create and manage accounts. A user is an administrator or a domain user. Set the
name, email, and password, and use **Disable access** or **Enable access** on a
user. A disabled user cannot sign in. See [Users and access](users-and-access.md).

### Platform rulesets

Create administrator-owned firewall and rate-limit rules that apply to all
domains or a selected list. These rules run before domain firewall rules.
Domain owners see the applied ruleset names and descriptions, not their rules.
See [Platform rulesets](security.md#platform-rulesets) for configuration,
permissions, limits, and rollout verification.

### Security updates

Ask for a newer managed WAF or upload scanner image and watch its state. The
panel only records the request; an operator deploys it with Fleet, which reports the image, the signed manifest and
how each host ended up. Open a row to see the deployment detail and the newest upstream releases. See
[Security updates](../operations/security-updates.md).

### API tokens

Your own tokens for the [API](../reference/api/index.md). A token is shown once,
when you create it. You can limit a token to some domains and give it an expiry.

### Audit logs

A record of who did what and when: the actor, the subject, the time, and the IP
address. Use it to answer "who changed this?".

## Settings

### Platform settings

Product policy that is not an environment variable, in groups such as display, operations,
telemetry, observability, DNS lifecycle, revision history, rate limits, edge
runtime, origin safety, and proxy defaults. Each group saves with
its own button and is audited. See [Platform settings](../reference/platform-settings.md).

### Assistant settings

The endpoint, model, role switches, and limits of the optional assistant. Test
the saved connection here before you enable it. See
[Turn on the assistant](assistant.md#turn-it-on).

### Notifications

Platform channels for Telegram, Discord, Slack, and signed webhooks. They receive every
alert and every domain event. See [Notifications](notifications.md).

### First-run setup

A short wizard that appears only on a fresh install that has one administrator.
It walks through the platform settings and shows every default. After you finish
or skip it, it disappears.

## Where to go next

- **New to the platform?** [What is in CDNFoundry](../getting-started/whats-in-the-box.md)
- **Adding your first customer?** [Users and access](users-and-access.md)
- **Something is slow or failing?** [Troubleshoot by symptom](../troubleshooting/by-symptom.md)
