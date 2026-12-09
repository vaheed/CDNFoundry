---
title: A domain page
description: The Overview of a domain in the domain panel, its cards and buttons, how to tell a change is live, and the domain-wide actions.
pageClass: cdnf-wide
---

# A domain page

**Where:** **Domains**, then select a domain. The address is
`/app/domains/<number>`.
**Who:** every user assigned to the domain, and administrators.

A domain page has the **Overview** and a row of tabs. This page covers the
Overview and the buttons at the top. The tabs are described in
[Domain tabs](domain-tabs.md).

<Screenshot name="app-domain-overview" alt="A verified domain's Overview, with the Latest change, Delegation, DNS deployment, and Delivery cards on the left and Protection, TLS, and Cache cards on the right." caption="The Overview of an active domain. Each card's buttons sit on its title row." />

## The cards

Each card shows facts, and on its title row the buttons that change them. A
button appears only once, next to what it changes. Before the nameservers are
verified, the page shows only **Delegation** and **DNS deployment**: nothing is
delivered, protected, or cached yet.

| Card | Shows | Buttons | Full procedure |
| --- | --- | --- | --- |
| **Latest change** | Whether your newest settings are live ([below](#is-my-change-live)) | None | [Revisions and operations](../../concepts/revisions-and-operations.md) |
| **Delegation** | Nameservers, verification, claim, checks, registration expiry | **Verify nameservers** (at the top while unverified) | [Domains list and onboarding](domains.md#verify-the-nameservers) |
| **DNS deployment** | Each DNS cluster's desired and active zone revision | **Reconcile**, **Import zone**, **Export zone** | [DNS](../../guides/dns.md) |
| **Delivery** | Placement, revisions, proxy settings, last failure | **Proxy settings**, **Maintenance**, and in a menu **Roll back** | [Proxy and origins](../../guides/proxy-and-origins.md) |
| **Protection** | Under attack mode, security state, profile, limits, WAF, upload scanning, each detection, recent events | **Edit** or **Set up** on each row | [Security](../../guides/security.md), [Managed WAF](../../guides/managed-waf.md), [Upload scanning](../../guides/upload-scanning.md) |
| **TLS** | Mode, certificate status, names, expiry, fingerprint, managed order | **Mode**, **Upload certificate**, and in a menu **Renew**, **Reissue**, **Remove custom certificate** | [TLS](../../guides/tls.md) |
| **Cache** | Cache policy, purge epoch, development mode | **Settings**, **Explain**, **Purge**, **Development mode** | [Cache](../../guides/cache.md) |

A button opens a sheet that slides in from the right. Nothing changes until you
choose the sheet's save button; **Cancel** or `Esc` closes it without a change.
Actions that interrupt traffic ask you to confirm first.

### Example: purge the cache

<Screenshot name="app-cache-purge" alt="The Purge cache sheet open over a domain page, offering to purge everything or a list of URLs." caption="Purge cache. Everything takes effect as one step; a URL list takes up to 100 URLs, one per line." />

1. On the **Cache** card, choose **Purge**.
2. Choose everything, or list up to 100 URLs, one per line.
3. Choose **Purge cache**.

Purging everything raises the **Purge epoch** on the card by one: the edges
treat everything cached before as stale. A URL purge removes those URLs only.
Either way the edges keep serving, then fetch fresh copies from your origin.
See [Cache](../../guides/cache.md#purge) for limits and the API.

### Example: choose the TLS mode

<Screenshot name="app-tls-mode" alt="The TLS mode sheet open over a domain page, with the mode choices." caption="TLS mode. Custom can be chosen only after a valid certificate is uploaded." />

The platform issues a certificate by itself when a hostname is first proxied.
Choose **Mode** on the **TLS** card to change how certificates are chosen. See
[TLS](../../guides/tls.md) for each mode and what happens on renewal.

## Is my change live?

<Screenshot name="app-latest-change" alt="The Latest change card with Status Live, the desired and applied revision, and the DNS, Edges, and Certificate steps." caption="The Latest change card. Live means DNS, the edges, and the certificate all serve the newest revision." :width="546" :height="226" />

| Row | Meaning |
| --- | --- |
| **Status** | *Live*, *Pending*, *Failed*, *Waiting for activation*, *Disabled*, or *Deprovisioning* |
| **Revision** | The revision you asked for (*Desired*) and the newest one known to be served (*Applied*) |
| **DNS**, **Edges**, **Certificate** | Each step the change needs, with progress such as "3 of 4 edges updated". A step the domain does not need is left out |
| **Failing step** | The first step that failed. The last working version stays in service |
| **Error** | Why it failed, when the card can say |
| **Next step** | What to do. *No action needed* means wait |

While a deployment runs, the page checks again every 5 seconds by itself. A
change can stay *Pending* after its deployment finished, because the platform
does not wait for a slow edge before serving through the others; the card keeps
counting that edge until it catches up. Reload the page to see it.

The same answer is in the API as
[delivery status](../../reference/api/index.md#delivery-status).

## The buttons at the top

| Button | Shown | Does |
| --- | --- | --- |
| **Verify nameservers** | While the domain is unverified | Checks the delegation now instead of waiting for the next scheduled check |
| **Under attack mode** | On a verified domain | Turns on stricter temporary protection for a set time. While it is on the button reads **End under attack mode** |
| **Ask assistant** | When the assistant is on for you | Opens the [assistant](account.md#assistant) about this domain |
| **More actions** | Always | Opens the menu of domain-wide actions below |

<Screenshot name="app-under-attack" alt="The Under attack mode sheet open over a domain page." caption="Under attack mode. It ends by itself when its time runs out." />

See [Incident response](../../guides/incident-response.md) for when to use
under attack mode and what it changes.

## Domain-wide actions

<Screenshot name="app-domain-more-actions" alt="The More actions menu open on a domain page, listing Reconcile authoritative DNS, Import zone, Export zone, Disable, and Delete domain." caption="More actions on a domain user's page. Administrators see more entries." />

| Action | Does | Undo |
| --- | --- | --- |
| **Reconcile authoritative DNS** | Sends the zone to the DNS servers again, for a zone that drifted | Not needed |
| **Import zone**, **Export zone** | Load records from a zone file, or download them | Delete the imported records |
| **Activate** | Turns a disabled, verified domain back on | **Disable** |
| **Disable** | Stops serving the domain. DNS keeps the last valid zone for the platform's deprovisioning delay | **Activate** |
| **Delete domain** | Starts removing the domain in the background. The name stays reserved for a cooldown before anyone can claim it again | None |

Delete asks for confirmation and states the delay before the zone is removed.
Change the nameservers at your registrar first if the site must stay online
elsewhere. See [Disable and delete](../../guides/domains.md#disable-and-delete).
