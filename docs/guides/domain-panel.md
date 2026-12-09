---
title: Domain panel tour
description: Every screen of the domain-user panel, how to read a domain page, and where each task lives.
---

# Domain panel tour

The domain panel is where you manage your own domains. You see only the domains
an administrator assigned to you.

**You need:** a domain-user account and the address
`https://<control host>/app/login`. Administrators sign in at `/admin/login`
instead. See the [admin panel tour](admin-panel.md).

<Screenshot name="app-domains" alt="The Domains list in the domain panel." />

The menu has four screens, in three groups: Domains, Observe and Account. Two more appear when an administrator turns on notification channels or the assistant.

| Screen | Use it to |
| --- | --- |
| [Domains](#domains) | List your domains and open one to manage it |
| [Analytics and logs](#analytics-and-logs) | See traffic, response time, cache, and errors for a domain |
| [Request logs](#request-logs) | Search and export the individual requests to a domain |
| [API tokens](#api-tokens) | Create tokens to use the API from scripts |
| [Log push](log-push.md) | On a domain page: send that domain's logs to your own endpoint |
| [Notifications](notifications.md) | Send events for your domains to Telegram, Discord, or Slack |
| [Assistant](assistant.md#ask) | Ask about documentation, a domain's health, or its traffic; also opened with **Ask assistant** on a domain page |

## Domains

The list shows each domain with its status, nameservers, record count, and last
change. Choose **Add domain** to add one. See [Domains](domains.md) for the steps
from adding it to serving traffic.

### A domain page

<Screenshot name="app-domain-overview" alt="A domain Overview with the latest change, delegation, DNS, delivery, TLS, cache, and security sections from the seeded test stack." />

Open a domain to see its page. It has an **Overview** and tabs for the work:

| Tab | What it holds | Read |
| --- | --- | --- |
| **Overview** | Cards for Latest change, Delegation, DNS, Delivery, TLS, Cache, and Security | This page |
| **DNS records** | Your records, with proxy, origin, health-check, backup-origin, and Geo-DNS settings | [DNS](dns.md), [Proxy and origins](proxy-and-origins.md), [Geo-DNS](geo-dns.md) |
| **Firewall** | Typed rules and their named IP lists, with rate limits and presets | [Security](security.md#firewall-rules) |
| **Rules** | Redirects, URL rewrites, header rules, and cache rules decided at the edge, one tab each, with presets such as HTTP to HTTPS, security headers, and longer caching for static files | [Request rules guide](request-rules.md) |
| **Security events** | Mitigated requests, rule matches, reasons, and investigation filters | [Security events](security.md#security-events) |
| **Scripts and connections** | Browser-reported resources, newly observed resources, and approval actions when client-side security is enabled | [Client-side security](security.md#client-side-security) |
| **History** | Operator actions and automatic changes, including security-state changes; filter by source to distinguish them | [Security state](security.md#security-state), [Operations](../concepts/revisions-and-operations.md) |
| **Log push** | Destinations, delivery state, and tests when domain-user log push is enabled by an administrator | [Log push](log-push.md) |
| **WAF exclusions** | Shown only when the domain still has exclusions saved before they were disabled. They have no effect; delete them | [Managed WAF](managed-waf.md) |

The **Overview** tab is a set of sections. Each shows its facts and, on its title row, the buttons that change them, so an
action sits next to what it changes and appears only once. Values are plain text and flat grey tags; actions are raised
buttons with an icon.

| Section | Shows | Actions |
| --- | --- | --- |
| **Latest change** | Whether the latest change is live ([below](#is-my-change-live)). Shown once the nameservers are verified | None |
| **Delegation** | The nameservers to set, verification, and registration expiry | **Verify nameservers** (at the top while unverified) |
| **DNS deployment** | Each DNS cluster's desired and active zone revision | **Reconcile**, **Import zone**, **Export zone** |
| **Delivery** | Placement, pool, cells, revisions, and proxy settings | **Proxy settings**, **Maintenance**, **Roll back**, **Move service pool** (administrators) |
| **Protection** | Under attack mode, security state, profile, limits, WAF, and each detection, on or off | **Edit** or **Set up** on each row; **Quarantine** and **Return to normal** (administrators) |
| **TLS** | Certificate mode, names, expiry, and fingerprint | **Mode**, **Upload certificate**, **Renew**, **Reissue**, **Remove custom certificate** |
| **Cache** | The cache policy and purge epoch. Lifetimes and bypasses for some paths or files are cache rules on the **Rules** tab | **Settings**, **Purge**, **Development mode** |

A detection (security alert, credential check, sensitive data, AI protection, API schema, client-side security) is turned off
from its own sheet with **Turn off**. It cannot be turned off while a firewall rule uses one of its fields; change or delete
those rules first. **Custom** in **TLS mode** can be chosen only once a valid custom certificate is uploaded.

The page updates itself after every change you make. While a change is still
deploying, it checks again every 5 seconds until the deployment finishes, so you
never need to reload it.

### Is my change live?

**Latest change** answers this without opening operations or logs.

| Row | Meaning |
| --- | --- |
| **Status** | *Live*, *Pending*, *Failed*, *Waiting for activation*, *Disabled*, or *Deprovisioning* |
| **Revision** | The revision you asked for and the newest one known to be served |
| **DNS**, **Edges**, **Certificate** | Each step the change needs. A step the domain does not need is left out |
| **Failing step** | The first step that failed. The last working version stays in service |
| **Next step** | What to do. *No action needed* means wait |

Administrators also see which edges have not acknowledged the change. The same
answer is available from the API as
[delivery status](../reference/api/index.md#delivery-status).

A change can be pending after its operation succeeded: the platform does not wait
for a slow edge before serving through the others. The card keeps listing that
edge as pending until it catches up. Reload the page to see edges that catch up
after the deployment finished.

### What you can do from a domain page

At the top right, **Under attack mode** turns on the temporary protections described in
[Incident response](incident-response.md). **More actions** holds the rare actions that concern the whole domain:
**Activate**, **Disable**, and **Delete domain** ([Domains](domains.md)).

Actions that change a live service show a confirmation first, and long ones
start a background operation you can follow.

## Analytics and logs

Choose **Select domain** and pick one of your domains. Nothing loads until you do.
You then see a summary and time series, status codes and cache outcomes,
countries, hostnames, top URL paths, origin health, compression savings, and DNS
queries for that domain. Turn on **Compare previous period** to see the change, and click a row or a chart point
to narrow the whole page to it. The page also explains the origin and cache outcome for the domain. See
[Analytics](analytics.md).

## Request logs

Search the individual requests to a domain with typed filters, read the outcome chart, open a request to see
every field you may see, and export the current window as CSV or NDJSON. An administrator can turn the page off in
platform settings. See [Request logs](logs.md).

## API tokens

Create a token with a name and a lifetime. You can limit it to some of your
domains. The token value is shown once, so copy it when you create it. See the
[API reference](../reference/api/index.md).

## Where to go next

- **First time?** [First domain](../getting-started/first-domain.md)
- **Something not working?** [Troubleshoot by symptom](../troubleshooting/by-symptom.md)

Domain deep links use stable tab keys: `?relation=firewall`,
`?relation=scripts`, and `?relation=log-push`.
Scripts appears after enabling Client-side security. Administrators can inspect
Log push even when delivery is disabled; domain users need the platform permission
or an existing destination. Unverified domains expose only DNS, history, and users
(the Users tab is administrator-only).
