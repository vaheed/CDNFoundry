---
title: Analytics and request logs
description: The Analytics and logs page and the Request logs page of the domain panel. What each shows, how to narrow it, and what an empty or unavailable view means.
pageClass: cdnf-wide
---

# Analytics and request logs

Both pages read the traffic records the edges store in the platform's analytics
database, never your origin. They show only the domains you may see.

## Analytics

**Where:** menu **Observe → Analytics and logs**, at `/app/analytics`.
**Who:** every domain user.

<Screenshot name="app-analytics" alt="The Analytics page with the time range, the domains filter, the compare switch, the summary, and the requests and bandwidth chart." caption="Analytics. With no domain chosen, it adds up every domain assigned to you." />

The page title is **Analytics**; the menu entry is **Analytics and logs**.

1. Pick a **Time range**: **Last 24 hours** (the default), **Last 7 days**,
   **Last 30 days**, or **Custom dates**. Custom dates show **From** and **To**;
   a custom range can reach back 399 days and span at most 90 days. Totals
   count every whole UTC hour the range touches, as the line under
   **Time range** says.
2. Leave **Domains** on **All domains** to add up every domain assigned to you,
   or pick up to 5,000 of them.
3. Leave **Compare previous period** on to see each total beside the same length
   of time just before the chosen range.
4. Read the summary, then the parts below it: **Requests and bandwidth**,
   **Responses by status**, response time, **Domains**, the breakdowns
   (status codes, countries, hostnames, paths), **Cache and origin**, the
   security breakdowns, **Recent events**, and **Finalized usage**.
5. Choose a row in a status, country, hostname, or path breakdown to filter the
   whole page by it. Each filter becomes a chip above the summary; remove a
   chip, or choose **Clear all**, to undo it.
6. Choose a point on the traffic chart to narrow the range to that hour or day.
   The range then reads **Selected period**.

Not every part of the page can follow every filter. A part that cannot says so,
for example **Not narrowed by the path filter**, instead of showing unfiltered
numbers as filtered.

**Empty or unavailable:**

- No domain assigned to you yet: the summary reads **Nothing to show**.
- A period with no traffic shows zeros, and comparisons read **No comparable
  baseline** rather than an invented percentage.
- When the analytics database is unavailable, each part that needs it says
  **Analytics unavailable**. The rest of the panel, and your sites, keep working.
  Try again later.

Full description of every chart and the API: [Analytics](../../guides/analytics.md#domain-analytics).

## Request logs

**Where:** menu **Observe → Request logs**, at `/app/logs`.
**Who:** every domain user, when the platform turns request logs on. Without it
the menu entry is not shown.

<Screenshot name="app-request-logs" alt="The Request logs page with the time range, domain, filters, the outcomes chart, and the table of requests, newest first." caption="Request logs. Choose a bar in the outcomes chart to narrow the window to it." />

1. Choose a **Time range**: the last 15 minutes, hour, 6 hours, or 24 hours, or
   **Custom times**. One query covers at most 24 hours; requests are kept for 7
   days.
2. Pick a **Domain**, or keep all your domains.
3. Choose **Add filter**, then a field, an operator, and a value. All filters
   must match; you can add up to 10.
4. Read the **Outcomes** chart. Every request is in exactly one group: *Served
   from cache*, *Served by origin*, *Blocked*, or *Answered by the edge*.
5. Choose a row to see every stored field of that request. **Older** and
   **Newer** move 50 requests at a time.
6. Choose **Export**, pick the **Format** (**CSV** or **NDJSON**), and choose
   **Start export**. It exports the window and filters on the page, up to
   100,000 requests and about 64 MiB. The file appears under **Exports**, first
   as *Waiting*, then *Writing*, then with **Download** when it is ready. A file
   that reached a limit says which one, for example *stopped at the 100,000
   request limit*. Files are kept for 24 hours.

Client addresses are masked to a network, and a filter cannot uncover the
hidden part. The window ends when you opened the page; **Refresh** moves it to
now. There is no live mode: to receive requests as they happen, use
[log push](domain-tabs.md#log-push).

Filters, limits, and exports in detail: [Request logs](../../guides/logs.md).
