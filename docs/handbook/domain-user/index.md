---
title: Domain User handbook
description: Start here if you manage your own domains in CDNFoundry. Sign in, find your way around the domain panel, and put your first domain online.
pageClass: cdnf-wide
---

# Domain User handbook

This handbook is for people who manage their own domains on a CDNFoundry
platform. You see only the domains an administrator gave you, or the ones you
added yourself, and nothing about the platform's servers.

## Sign in

Open `https://<control host>/app/login`, the address your platform operator
gave you, and sign in with your email address and password. Administrators sign
in at `/admin/login` instead and use the [Admin handbook](../admin/index.md). An
administrator who opens `/app` is sent to the admin panel.

Too many wrong passwords lock the form for a short while: the page says how many
seconds to wait. A disabled account cannot sign in, and its API tokens stop
working.

## Find your way around

<Screenshot name="app-home" alt="The Dashboard after sign-in with the traffic line, Needs attention, and Your domains, and the menu on the left grouped into Domains, Observe, and Account." caption="The Dashboard after sign-in. The test stack has no analytics, so its traffic line says the figures are unavailable." />

The menu on the left starts with **Dashboard**, then has three groups. Some entries appear only when the
platform turns their feature on, so your menu can be shorter than this list.

| Menu entry | Group | Shown | Use it to | Page |
| --- | --- | --- | --- | --- |
| **Dashboard** | Top | Always | See the last 24 hours of traffic, what needs your action, and each domain's state | [Dashboard](#dashboard) |
| **Domains** | Domains | Always | List your domains, add one, and open one to manage it | [Domains](domains.md) |
| **Analytics and logs** | Observe | Always | See traffic, errors, cache, and latency for a domain | [Analytics and request logs](analytics-and-logs.md#analytics) |
| **Request logs** | Observe | When the platform enables request logs | Search single requests and export them | [Analytics and request logs](analytics-and-logs.md#request-logs) |
| **API tokens** | Account | Always | Create tokens for scripts and the API | [Your account](account.md#api-tokens) |
| **Notifications** | Account | When the platform lets domain users add channels | Send events for your domains to chat | [Your account](account.md#notifications) |
| **Assistant** | Account | When an administrator turns it on for domain users | Ask questions about your domains | [Your account](account.md#assistant) |

Press `Ctrl+K` (`Cmd+K` on a Mac) on any page to search your domains. The
round button with your initials at the top right opens your profile, the
theme buttons, and **Sign out**. The domain
page itself, with its tabs, is described in [A domain page](domain-page.md) and
[Domain tabs](domain-tabs.md).

## Dashboard

**Where:** menu **Dashboard**, at `/app`. It is the page you land on after
sign-in.

From the top it shows:

1. The traffic of all your domains over the last 24 hours. When analytics do
   not answer, it reads **Traffic figures are unavailable**; your domains keep
   serving.
2. **Needs attention**: one line per thing you should act on, such as
   nameservers that are not verified, a failing log push destination, or new
   scripts to review. Each line names the domain and what to open.
3. **Your domains**: each domain with its status, records, proxied records,
   firewall, certificate expiry, and requests in the last 24 hours. **All
   domains** opens the full list.

With no domain yet, the page offers **Start serving a domain** instead.

## Your first domain, start to finish

Each step links to the page that shows its screen.

1. **Add the domain.** On **Domains**, choose **Add domain** and type the name.
   See [Add a domain](domains.md#add-a-domain).
2. **Set the nameservers.** Copy the two nameservers the domain page shows to
   your registrar. See [Verify the nameservers](domains.md#verify-the-nameservers).
3. **Wait for verification.** The platform checks by itself and activates the
   domain when the registrar's change is visible. The status changes from
   *Pending verification* to *Active*.
4. **Add DNS records.** Copy your existing records, or import a zone file. See
   [DNS records](domain-tabs.md#dns-records).
5. **Proxy a hostname.** Turn on the proxy for a record and give it an origin.
   The platform then issues a certificate for that name. See
   [Proxy and origins](../../guides/proxy-and-origins.md).
6. **Check that the change is live.** The **Latest change** card on the domain
   page says *Live* when DNS, the edges, and the certificate all serve your
   newest settings. See [Is my change live?](domain-page.md#is-my-change-live).
7. **Watch the traffic.** Open **Analytics and logs**. See
   [Analytics](analytics-and-logs.md#analytics).

## How a change reaches the internet

Nothing you save in the panel waits for the servers. Saving records the new
settings and starts a background deployment:

1. The panel saves your change and raises the domain's revision number by one.
2. A background job builds the new DNS zone or edge configuration, checks it,
   and sends it to every server that needs it.
3. Each server switches to the new version only after it validates it. A version
   that fails validation never replaces the working one.
4. The domain page shows the result in **Latest change**. While a deployment is
   running, the page checks again every 5 seconds by itself.

If a step fails, the last working version keeps serving and **Latest change**
names the failing step. See [Revisions and operations](../../concepts/revisions-and-operations.md)
for the details.

## When something goes wrong

- [Troubleshoot by symptom](../../troubleshooting/by-symptom.md): the domain
  does not resolve, the certificate is not issued, the cache is not hit, a change
  does not show up.
- [Incident response](../../guides/incident-response.md): your site is under
  attack.
- Ask your platform administrator about anything that concerns the servers, the
  platform's settings, or another account.
