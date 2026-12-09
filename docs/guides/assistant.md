---
title: Assistant
description: Turn the panel assistant on, ask it about documentation, domains, or platform health, and know what leaves the platform.
---

# Assistant

The assistant is an optional page in both panels. It answers short questions
from the installed documentation and from current figures that your account may
already see. It uses one OpenAI-compatible endpoint that an administrator
configures. CDNFoundry ships no model and has no default endpoint.

The assistant arrived in 2.4.0 and is visible on deployed platforms from 2.4.1.
It was qualified on a development stack. Production fleet qualification is still
open, so read the
[development qualification results](../operations/assistant-development-qualification.md)
before you rely on it.

## Turn it on {#turn-it-on}

**Role:** administrator. **You need:** an HTTPS endpoint that implements
`POST /chat/completions`, a model name, and an API key if the endpoint wants one.
A public endpoint always needs a key.

<div class="steps">

1. Open **Governance → Assistant settings**.
2. Enter **Endpoint URL** with its version path, such as `https://models.example.com/v1`,
   and the **Model**. For a private service, enter its RFC1918 or IPv6
   unique-local address in **Private IP address**. Leave the field blank for a
   public endpoint.
3. Enter the **API key** and choose **Save changes**.
4. Choose **Test saved connection** and wait for **Connection verified**. The
   test sends a fixed prompt and no domain data.
5. Turn on **Enable assistant** and then **Allow administrators**, **Allow domain
   users**, or both. For a public endpoint, also turn on **Allow the public
   endpoint to process assistant context**. Save.

</div>

**Expected result:** accounts with an enabled role see **Account → Assistant**.

**If the menu item is missing,** check these in order:

- **Enable assistant** and the switch for that account's role are both on.
- A public endpoint has the sharing switch on.
- The endpoint was not changed after the last test.
- The account is not disabled, and you are not viewing the panel as another user.
- The platform runs 2.4.1 or later.

**Undo:** turn off **Enable assistant** and save. The page disappears for
everyone. To change the endpoint, model, key, or timeout, turn it off first,
save the change, test again, and turn it back on.

Request, token, and timeout limits are listed with their defaults in
[Platform settings](../reference/platform-settings.md#assistant-provider). With
the default budget of 100,000 tokens a day, each reply reserves 12,288, so the
whole platform gets about eight replies a day. Raise **Daily token budget** if
more people use it.

## Ask a question {#ask}

**Role:** administrator or domain user.

<div class="steps">

1. Open **Account → Assistant**, or choose **Ask assistant** on a domain page to
   start with that domain selected.
2. Read **Session context** on the right. Before you ask anything it shows the
   current status of the selected domain (status, certificate, origin, cache,
   security, and DNS record count), or for an administrator the published health
   of each platform service. A warning list above the conversation names anything
   that needs attention. This panel reads the same figures the assistant can read
   and sends nothing to the model provider.
3. Choose a **Topic**. Domain topics need a **Domain**.
4. Choose one of the three suggested questions to send it at once, or type a
   question of up to 240 characters and press Enter or choose **Send question**.
   Shift+Enter adds a line.

</div>

**Expected result:** the reply shows **Reply queued**, then **Preparing reply**,
then the answer. The answer is checked in full first and then appears a few
characters at a time. It is not streamed from the model, so nothing unchecked
is ever shown. Reopening a conversation shows its replies at once, and the
reveal is skipped when your system asks for reduced motion. You can write in English or Persian.

| Topic | What it can answer from | Who |
| --- | --- | --- |
| **Documentation** | Excerpts from the installed guides and reference | Everyone. Your role decides which pages. |
| **Domain health** | Verification, deployed revision, certificate expiry, cache and compression, DNS summaries, origin health, security settings, log push, notifications | Anyone with access to that domain. Only the first 20 DNS records are summarized. |
| **Domain traffic** | Request, DNS, cache, origin error, and security totals for the last 24 complete UTC hours | Anyone with access to that domain. Without ClickHouse, the reply uses partial hourly accounting totals. |
| **Platform health** | Published health categories, edge and DNS counts, pressured edges, drift, failed operations, backup status, and traffic totals across all domains for this and the previous 24 hours | Administrators only. An out-of-date health snapshot is not used. |

The assistant works from totals. It cannot trace one request or name the root
cause of a failure. Check a suggested cause with the
[incident guide](incident-response.md) or the [logs](analytics.md).

## Changes it can make {#changes}

On a verified, **Active** domain that you may update, the page offers two
changes. Neither runs from a typed question. Each one needs a preview and then
a confirmation.

| Change | Steps | Undo |
| --- | --- | --- |
| Purge the whole cache | **Preview full cache purge**, then **Confirm full cache purge** | None. The cache refills from your origin. |
| Add a rule that logs requests under a path | **Preview monitoring rule**, then **Confirm monitoring rule** | Delete the rule on the domain's **Firewall** tab. |

A preview expires after five minutes, and also when the domain, its cache, or the
assistant settings change. Make a new preview. The page shows whether the change
has reached the edges. A saved rule whose delivery is unconfirmed is not yet
serving.

## What leaves the platform {#data}

The configured endpoint receives:

- fixed instructions and a short task description built by CDNFoundry;
- documentation excerpts, or a bounded summary of the topic's figures;
- for a few vague phrases, such as a slow or unavailable upstream, one fixed
  phrase and the topic, to decide whether the question is in scope.

It does not receive the text you typed, earlier answers, domain names, DNS record
names or values, origin addresses, raw logs, or credentials. Certificate-expiry
questions are answered without calling the model. Platform health figures
include edge IDs and totals across all domains.

With a public endpoint, this data goes to a third party. That is why it needs the
separate sharing switch. The label on that switch mentions questions; the current
release does not send the question text.

Questions and answers stay encrypted in the control database. Each account keeps
up to 20 conversations of 12 turns. **Delete conversation** removes one. A daily
job removes conversations with no activity for 30 days, up to 100 a day.

## Troubleshooting {#troubleshooting}

| You see | Cause | Do |
| --- | --- | --- |
| **Connection test failed** | Wrong URL, key, or model, a certificate that does not match the host name, a redirect, or a private address that does not match | Fix the setting, save, test again |
| **Connection test queued** that never finishes | The `assistant` queue is not being worked | Check Horizon and the control logs |
| **The assistant is at capacity** | A daily request or token budget is used up, or 10 replies are already waiting | Wait, or raise the limit |
| **Wait for your current reply to finish before asking again** | A reply in this conversation is still pending | Wait, or cancel the reply |
| **You have 20 conversations** | You reached the limit | Open **History**, choose a conversation, and delete it |
| **This conversation has reached 12 questions** | The conversation is full | Choose **New conversation** |
| **Ask a CDNFoundry question for the selected topic** | The question does not fit the topic | Change the topic, or use the example |
| **Select the domain named in your question** | The question names a domain other than the selected one | Choose that domain first |
| **The configured model did not respond** | The endpoint failed or took longer than the timeout | Choose **Edit and retry**, then test the connection |
| **Current data for this topic is unavailable** | The figures are missing or out of date | Check [monitoring](../operations/monitoring.md), then try later |
| **Name the CDNFoundry resource or behavior** | The question did not match the topic | Use the suggested example as a pattern |

## Related

- [Platform settings](../reference/platform-settings.md#assistant-provider): fields, limits, and qualification commands.
- [Admin panel tour](admin-panel.md) and [Domain panel tour](domain-panel.md).
