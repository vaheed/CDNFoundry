---
title: Domain tabs
description: The tabs of a domain page in the domain panel. DNS records, Firewall, Rules, Security events, Scripts and connections, History, Log push, and WAF exclusions.
pageClass: cdnf-wide
---

# Domain tabs

**Where:** **Domains**, open a domain, then a tab under the page title.
**Who:** every user assigned to the domain, and administrators.

Each tab has its own address, so you can bookmark or share it:
`/app/domains/<number>?relation=<key>`. The keys are listed with each tab.
Before the nameservers are verified, only **DNS records** and **History** are
shown.

| Tab | Key | Shown | Holds |
| --- | --- | --- | --- |
| [DNS records](#dns-records) | `dns` | Always | Records, proxy, origins, health checks, Geo-DNS |
| [Firewall](#firewall) | `firewall` | Verified domains | Firewall rules and named IP lists |
| [Rules](#rules) | `rules` | Verified domains | Redirects, URL rewrites, header rules, cache rules |
| [Security events](#security-events) | `events` | Verified domains | Requests the protections acted on |
| [Scripts and connections](#scripts-and-connections) | `scripts` | Once client-side security is set up | Resources browsers report loading |
| [History](#history) | `history` | Always | Every change to the domain, by whom |
| [Log push](#log-push) | `log-push` | When the platform allows log push, or the domain already has a destination | Destinations for this domain's logs |
| [WAF exclusions](#waf-exclusions) | `exclusions` | Only while old exclusions remain | Exclusions saved before they were retired |

Administrators also see a **Users** tab. See the
[Admin handbook](../admin/domains.md#assign-users-to-a-domain).

## DNS records

<Screenshot name="app-dns-records" alt="The DNS records tab of a test domain, listing records with their type, name, value, TTL, proxy status, and origin health." caption="DNS records. A proxied record shows its origin's health." />

| Column | What it shows |
| --- | --- |
| **Type**, **Name**, **Content** | The record. Names are shown relative to the domain |
| **TTL** | Seconds resolvers may cache the answer |
| **Proxy status** | The record's mode. *DNS only*: the platform answers with your value. *Proxied*: the platform answers with its edges, which forward HTTP traffic to your origin. *Geo-DNS*: the answer depends on the visitor's country or continent |
| **Origin** | The latest health result for a proxied record's origin |
| **DNS route** | Hidden by default. For a proxied record, what the platform publishes: managed A and AAAA answers at the apex, or a CNAME to the service pool for a subdomain. *Waiting for service-pool placement* until the domain is placed |

**Add a record:** choose **Add record**, pick the type, fill in the name and
value, and choose **Create**. Set **Mode** to *Proxied* on an A, AAAA, or CNAME
record and give the **Origin server**, or to *Geo-DNS* to answer by location.
Both modes are offered only once the nameservers are verified.

<Screenshot name="app-dns-record-form" alt="The Add record sheet with fields for type, name, value, TTL, and proxy status." caption="Add record. The fields change with the record type and the proxy status." />

Each row's menu holds **Test origin**, **Test backup**, **Origin health**,
**Preview** (for Geo-DNS answers), and **Delete**.

After you save, the **Latest change** card on the Overview counts DNS targets
as they take the new zone. A new proxied hostname also gets a certificate,
shown in the **TLS** card. Procedures: [DNS](../../guides/dns.md),
[Proxy and origins](../../guides/proxy-and-origins.md), and
[Geo-DNS](../../guides/geo-dns.md).

## Firewall

<Screenshot name="app-firewall-rules" alt="The Firewall tab with firewall rules and, below them, named IP lists, in the seeded test stack." caption="Firewall. Rules run in order; IP lists are named sets the rules refer to." />

The tab has two tables. **Firewall rules** match requests by typed fields
(path, country, ASN, IP list, header, and more) and block, challenge, log, or
allow them, with optional rate limits. **IP lists** are named sets of addresses
and networks that rules use. Presets cover common needs. Procedure:
[Firewall rules](../../guides/security.md#firewall-rules).

A rule takes effect on the edges after the deployment shown in **Latest
change**. Check its effect on the **Security events** tab.

## Rules

<Screenshot name="app-request-rules" alt="The Rules tab with Redirects selected, listing ordered redirect rules with their action and state." caption="Rules. The buttons above the table switch between redirects, rewrites, headers, and cache rules." />

The edges apply these rules before your origin sees a request. The buttons above
the table switch between **Redirects**, URL rewrites, header rules, and cache
rules. Rules run in their listed order: use **Move up** and **Move down** to
change it. **Presets** add common rules, such as HTTP to HTTPS or longer caching
for static files. Procedure: [Request rules](../../guides/request-rules.md).

## Security events

<Screenshot name="app-security-events" alt="The Security events tab listing mitigated requests with time, action, rule, path, country, ASN, and request ID." caption="Security events. Each row is a request a protection acted on." />

Each row is one request that a firewall rule, the WAF, a limit, or another
protection acted on, with the **Time**, **Action**, **Rule**, **Path**,
**Country**, **ASN**, and **Request ID**. Filter by action, rule, path,
country, ASN, or user agent.

- **Trace** on a row shows the whole request.
- **Create exception** lets a request like this one through next time.
- **Create rule** starts a firewall rule from the row's values.
- **Attack episodes** and **Possible false positives** group the events.

Events come from the analytics store. If it is unavailable, the tab says so and
the rest of the page keeps working. Procedure:
[Security events](../../guides/security.md#security-events).

## Scripts and connections

Shown once you set up **Client-side** on the **Protection** card. It lists the
scripts and connections your visitors' browsers report, marks the ones seen for
the first time, and lets you approve them. Procedure:
[Client-side security](../../guides/security.md#client-side-security).

## History

<Screenshot name="app-history" alt="The History tab listing events with when, by whom, event name, and detail." caption="History. Filter by source to tell your own changes from automatic ones." />

Every change to the domain, with **When**, **By**, **Event**, and **Detail**,
including automatic changes such as security-state changes and nameserver
checks. Filter by **Source** to separate people from the platform.

## Log push

Shown when the platform allows domain users to push logs, or when the domain
already has a destination. **Add destination** sends this domain's request logs
to your own HTTPS endpoint or storage bucket; **Send test** checks it. Procedure:
[Log push](../../guides/log-push.md).

## WAF exclusions

Shown only while the domain still has exclusions saved before exclusions were
retired. They have no effect: the edge ignores them. Delete them, and use the
**Observe** protection level for a false positive. See
[Managed WAF](../../guides/managed-waf.md).
