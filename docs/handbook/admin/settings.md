---
title: Settings screens
description: Platform settings, Assistant settings, platform notification channels, and First-run setup in the admin panel.
pageClass: cdnf-wide
---

# Settings screens

The **Settings** group of the admin menu holds the settings that apply to the
whole platform. Every change is checked against its limits, saved in the
control database, and written to the audit log.

## Platform settings

**Where:** **Settings → Platform settings**, at `/admin/platform-settings`.
**Who:** administrators.

<Screenshot name="admin-platform-settings" alt="The Platform settings page with its groups of typed fields, each with its default shown beside it." caption="Platform settings. Each field shows its default and refuses a value outside its limits." />

The page lists its groups on the left (**Setting categories**): Display,
Operations and recovery, Telemetry retention and privacy, Observability links,
Domain monitoring, DNS lifecycle, Configuration history, Notifications, Request
logs, Log push, API rate limits, Edge runtime, Origin destination safety,
Active origin monitoring, Public response headers, and Proxy defaults. **Search
settings** finds a field by name.

1. Change the fields you need. A value outside its limits is refused, with the
   allowed range under the field.
2. Choose **Save changes** at the bottom. It stays disabled until you change
   something, and it saves every group you changed at once.
3. Check that it took effect:
   - **Edge runtime**, **Origin destination safety**, **Proxy defaults**, and
     **Public response headers** start one platform-wide edge reconcile. Follow it under **Operations**; it is done
     when it succeeds and the domains' **Latest change** cards are *Live*.
   - Every other group applies to the next request or the next scheduled run.
     Nothing is rewritten.

Some settings switch whole screens on or off for domain users: **Request logs**
shows the **Request logs** page, **Log push** shows the **Log push** tab, and
domain-user channels under **Notifications** show the **Notifications** page.
Every field, its default, its limits, and its effect:
[Platform settings reference](../../reference/platform-settings.md).

## Assistant settings

**Where:** **Settings → Assistant settings**, at `/admin/assistant-settings`.
**Who:** administrators.

<Screenshot name="admin-assistant-settings" alt="The Assistant settings page with the endpoint, model, private address, API key, enable switches, and Test saved connection." caption="Assistant settings. The assistant stays off until a connection test passes and you enable it." />

1. Enter the **Endpoint URL** of an OpenAI-compatible service and the **Model**.
   For a private service, add its address in **Private IP address**.
2. Enter the **API key** and choose **Save changes**.
3. Choose **Test saved connection** and wait for **Connection verified**.
4. Turn on **Enable assistant**, then **Allow administrators**, **Allow domain
   users**, or both. A public endpoint also needs **Allow the public endpoint to
   process assistant context**. Save.

The **Assistant** menu entry appears for the roles you allowed. Changing the
endpoint stops the assistant answering until the new one passes the test. CDNFoundry ships no
model. What is sent and how much it may use:
[Assistant](../../guides/assistant.md#turn-it-on).

## Notifications

**Where:** **Settings → Notifications**, at `/admin/notifications`.
**Who:** administrators.

<Screenshot name="admin-notifications" alt="The administrator Notifications page with the form to add a Telegram, Discord, Slack, or webhook channel and the list of platform channels." caption="Platform channels receive every alert and every domain event." />

A platform channel receives every Alertmanager alert and every domain event for
all domains. Administrators can also add a generic **Webhook**; copy its signing secret
from the channel to check the messages. Add a channel, choose **Send test**, and check the message
arrives. Domain users add their own channels for their own domains when the
platform allows it. Details: [Notifications](../../guides/notifications.md).

## First-run setup

**Where:** **Settings → First-run setup**, at `/admin/first-run-setup`.
**Who:** the first administrator, on a fresh install only.

The page is offered while the platform is untouched: one user, no domains, no
edges, and nothing changed. It walks through the first settings, each with its
default beside it. Finishing or skipping it, or any other change to the system,
removes it from the menu for good; every setting stays editable under
**Platform settings**.

This handbook has no screenshot of it: the test stack the screenshots come from
already holds domains and edges, so the page is never offered there. See
[Installation](../../getting-started/installation.md).
