---
title: Overview, operations, and assistant
description: The admin Overview page, the Operations list with retry and acknowledge, and the administrator assistant.
pageClass: cdnf-wide
---

# Overview, operations, and assistant

The three screens at the top of the admin menu, after **Domains**.

## Overview

**Where:** menu **Overview**, at `/admin`. It is the page you land on after
sign-in.
**Who:** administrators.

<Screenshot name="admin-overview" alt="The admin Overview with the service status banner, the KPI tiles, the platform inventory, and the traffic chart." caption="The Overview answers three questions: is the platform healthy, is traffic flowing, and what needs attention." />

Read it from the top:

1. **The status banner** says whether the platform is *healthy*, *degraded*,
   *critical*, *stale* (healthy, but the traffic data is late), or *unknown*. It
   is never *healthy* by default: a check that cannot answer, or traffic data
   that is missing, makes it *unknown*.
2. **The filter bar** sets the **Time range** (last hour, 6 hours, 24 hours, or
   7 days; 24 hours by default), one **Domain**, and one **Edge**.
3. **The KPI tiles**: requests, cache hit ratio, errors, and healthy PoPs, each
   compared with the period before.
4. **Platform inventory**: domains, proxied hostnames, certificates, ready cells,
   and WAF-protected domains.
5. **Traffic and egress** and **Errors and origin latency** charts, from hourly
   aggregates.
6. **Active conditions**: what needs attention now, such as unresolved failed
   operations, stale heartbeats, or DNS drift. Each links to the page where you
   fix it.
7. **Operations timeline**, **Edge health**, data freshness, cache efficiency,
   DNS health, and queue health.

Charts and KPIs use complete hourly aggregates, so a short range is not more
precise than an hour. When the analytics database is unavailable, those parts
say the query failed and the rest of the page loads. Every block, its source,
and its limits: [Laravel operations dashboard](../../operations/laravel-operations-dashboard.md).

## Operations

**Where:** menu **Operations**, at `/admin/operations`.
**Who:** administrators. Domain users follow their own operations through each
domain's **Latest change** card.

<Screenshot name="admin-operations" alt="The Operations list with queued, running, failed, and succeeded operations, their type, domain, requester, and timing." caption="Operations. Every background job the platform runs for a change has one row here." />

Each row is one background job: a DNS reconcile, an edge deployment, a
certificate order, a purge, a nameserver check. The columns show its **Operation
ID**, **Type**, **Domain**, **Status**, who **Requested by**, **Attempts**, timing,
and **Error**.

| Status | Means |
| --- | --- |
| *pending* | Queued, not started |
| *running* | A worker is on it |
| *succeeded* | Done |
| *failed* | Gave up after its retries. The last valid state is still serving |

Filter by **Status**, **Type**, requester, or **Unresolved failures**: failures
that no later success, acknowledgement, or retry has dealt with. Unresolved
failures are what the Overview and the Grafana alerts count.

**When an operation failed:**

1. Read **Error** on the row.
2. Fix the cause: an unhealthy DNS primary, an edge that rejects its bundle, an
   origin that cannot be reached.
3. Choose **Retry** on the row. Retry is offered only for types that support it,
   and clears any acknowledgement.
4. If the failure needs no fix, for example it concerned a customer's own origin,
   choose **Acknowledge** instead. It stops counting but stays in the list, and
   the audit log records who acknowledged it.

Select several rows and choose **Acknowledge failures** to acknowledge them
together. Details: [Revisions and operations](../../concepts/revisions-and-operations.md#failed-operations).

## Assistant

**Where:** menu **Assistant**, at `/admin/assistant`, or **Ask assistant** on a
domain page.
**Who:** administrators, when **Assistant settings** enables it for
administrators. It is hidden while you are logged in as another user.

<Screenshot name="admin-assistant" alt="The administrator Assistant page with an empty conversation, suggested questions, the Question box, and Session context with Domain, Topic, and Platform health." caption="Session context shows Platform health beside the conversation. The test stack has no health figures, so it says the status is unavailable." />

Ask about the documentation, a domain's health, or the platform's condition.
The assistant reads only what your account may already see and changes nothing;
it links to the page where you act. Set it up in
[Assistant settings](settings.md#assistant-settings); what it sends to the model
provider: [Assistant](../../guides/assistant.md).
