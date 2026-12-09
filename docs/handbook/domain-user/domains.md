---
title: Domains list and onboarding
description: The Domains list in the domain panel, adding a domain, and following it from Pending verification to Active.
pageClass: cdnf-wide
---

# Domains list and onboarding

**Where:** menu **Domains**, at `/app/domains`.
**Who:** every domain user. You see the domains you added and the domains an
administrator assigned to you, and no others.

<Screenshot name="app-domains" alt="The Domains list in the domain panel, with columns for name, status, nameservers, registration expiry, record count, and last change." caption="The Domains list. Select a row to open the domain." />

## Read the list

| Column | What it shows |
| --- | --- |
| **Name** | The domain. Select it to open the [domain page](domain-page.md). |
| **Status** | *Pending verification*, *Active*, *Disabled*, or *Deprovisioning* (being removed). Green means Active. |
| **Nameservers** | *Verified* once the registrar points the domain at the platform, *Pending* before. |
| **Expires** | When the registration at your registrar runs out, read from the registry about once a week. Orange inside the warning window, red at 7 days or fewer. *Unknown* when the registry publishes no expiry. |
| **Records** | How many DNS records the domain has. |
| **Revision** | The settings version number. Hidden by default: show it from the column menu at the top right of the table. |
| **Last change** | When the domain's settings last changed. |

Search by name with the box above the table. The filter button narrows the list
to **Verified** or **Pending verification** nameservers. With no domains, the
list says **No domains yet**.

## Add a domain

1. Choose **Add domain** at the top right. A panel slides in from the right.

   <Screenshot name="app-add-domain" alt="The Add domain panel slid in over the Domains list, with the Domain field filled in with handbook-demo.example." caption="Add domain asks only for the name. No origin is needed for DNS-only use." />

2. Type the domain, for example `example.com`. An internationalized name such as
   `münchen.de` is accepted and stored in its Punycode form.
3. Choose **Add domain**. The domain page opens with the domain in *Pending
   verification*.

The panel refuses the name, and says why under the field, when:

- you already manage or have claimed that name;
- you already have 20 domains waiting for verification;
- the name belongs to the platform itself;
- the name was removed recently and is still in its reclaim cooldown.

Someone else holding the name does not block you. Your claim gets its own pair
of nameservers, and only delegating the name to that pair proves it is yours.
See [Competing claims](../../guides/domains.md#competing-claims-and-takeover).

## Verify the nameservers

A new domain opens on its **Overview** with a **Delegation** card.

<Screenshot name="app-domain-pending" alt="A newly added domain in Pending verification, with the Delegation card listing its nameservers, claim status, claim expiry, and next check, and a Verify nameservers button." caption="A new domain. Until the nameservers are verified, the page shows only delegation, DNS records, and history." />

1. Wait for **Nameservers** in the **Delegation** card to list two names. Until
   then it reads *Assigned after the platform reads your delegation*. A
   background worker reserves the pair for your claim; reload the page to see it.
2. At your registrar (or in the parent zone, for a subdomain) replace the
   nameservers with exactly those two names. Remove any other nameserver and
   any old DS record.
3. Choose **Verify nameservers** at the top, or wait. The platform checks by
   itself 1, 2, 5, 10, 15, and 30 minutes after each attempt, then hourly for a
   day, then every six hours.

| Delegation row | What it tells you |
| --- | --- |
| **Claim** | `awaiting_assignment` (no pair yet), `pending_delegation` (set the names at your registrar), `owner` (verified), `expired` (the 7 days ran out), `superseded` (another claim won) |
| **Claim expires** | When an unverified claim lapses, 7 days after you added it |
| **Last check** and **Check error** | The result of the latest check, and why it failed |
| **Checked** and **Next check** | When the platform last looked and when it looks again |
| **Seen at registrar** | The nameservers the parent zone publishes, when they do not match |

**How you know it worked:** **Status** at the top of the page changes from
*Pending verification* to *Active*, **Nameservers** in the list reads
*Verified*, and you get a notification if you set up a
[channel](account.md#notifications). The other tabs and the delivery, TLS,
cache, and protection cards appear.

**If it does not verify:** ask the parent zone directly, for example
`dig NS example.com @<a parent nameserver>`; it must return exactly your two
names. See [Delegation never verifies](../../troubleshooting/dns.md#delegation-never-verifies).

Until verification you can add DNS records, but they are not published and
proxied or Geo-DNS records are refused. Right after verification the zone
publishes every saved record.

## After activation

An active domain is checked again every 12 hours. If the registrar shows
different nameservers on three checks in a row, an hour apart, the domain goes
back to *Pending verification* with a "nameservers changed" notice. Its records
and settings stay in place. Set the assigned nameservers again and it activates
by itself.

To stop serving a domain, or remove it, use **More actions** on the domain page.
See [Domain-wide actions](domain-page.md#domain-wide-actions).

## Related

- [Domains guide](../../guides/domains.md): the full lifecycle, limits, and API
  calls.
- [A domain page](domain-page.md): what the page shows after activation.
