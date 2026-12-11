---
title: Using Grafana
description: Reach CDNFoundry's Grafana, pick a dashboard, set the time range and filters, refresh, and inspect a panel to see where a number comes from.
---

# Using Grafana

Grafana shows what the platform is doing: traffic, errors, latency, security
events, fleet state, and the control plane's own health. It only reads. It
never changes a domain, a setting, or a runtime, so nothing you click here can
break the platform. To change something, use the [admin panel](admin/index.md)
or [Fleet](../operations/fleet-web.md).

This page covers the controls every dashboard shares. Each dashboard has its own
page in the [Grafana dashboards reference](../reference/grafana-dashboards.md),
with every panel explained in order.

## Reach Grafana

Grafana listens on `127.0.0.1:3000` on the observability host and is never
published directly. Your platform reaches it in one of two ways:

- **Through the platform's authenticated HTTPS proxy.** Open the address your
  operators gave you and sign in.
- **Through an SSH tunnel.** On your own machine run
  `ssh -L 3000:127.0.0.1:3000 <your account>@<observability host>`, then open
  `http://127.0.0.1:3000`.

Sign in with your Grafana account. Grafana has no sign-up page and no anonymous
access, so an operator creates your account and adds it to a team. The team
decides which folders you see and which dashboard opens first:

| Team | Opens on | Sees |
| --- | --- | --- |
| `platform-admin` | Control plane | every folder |
| `noc` | Now | Overview, NOC, On-call and SLO, Samples |
| `soc` | Security overview | Overview, SOC, On-call and SLO, Samples |
| `support` | Domain overview | Overview, Domains, Samples |
| `business` | Usage and billing | Overview, Business and capacity, Samples |

[Grafana by team](../operations/grafana-by-team.md) suggests where each team
starts and which dashboards it uses most.

## Find a dashboard

Open the menu at the top left and choose **Dashboards**. Dashboards sit in
numbered folders, one per audience. Open a folder to see its dashboards, or
press `Ctrl+K` (`Cmd+K` on a Mac) and type part of a dashboard's name.

<Screenshot name="grafana-browse" alt="The Grafana Dashboards page with the 10 NOC folder open, listing its ten dashboards." caption="The 10 NOC folder. Every folder name starts with a number so the folders keep one order." :width="1280" :height="800" />

Every dashboard has three links under its filters:

- **Parent: Now** returns to **Now**, the dashboard that says what is wrong
  right now.
- **Siblings** lists the other dashboards in the same folder.
- **Runbook** opens the runbook section for that dashboard.

The [dashboards reference](../reference/grafana-dashboards.md) lists every
dashboard with the question it answers, so you can pick one before you open
Grafana.

## Set the time range

The time picker at the top right sets the range for every panel on the
dashboard. Open it and pick a quick range such as **Last 24 hours**, or type an
absolute range in **From** and **To** and choose **Apply time range**.

<Screenshot name="grafana-time-range" alt="The Global traffic dashboard with the time picker open, showing the absolute From and To fields and the list of quick ranges." caption="The time picker on Global traffic. The arrows beside it move the range back or forward, and the magnifier zooms out." :width="1280" :height="800" />

- The arrows on each side of the picker move the range back or forward by half
  its length, and the magnifier doubles it.
- Drag across a graph to zoom into that stretch of time.
- Each dashboard opens on its own default range, listed at the top of its
  reference page. All but two open on the last 6 hours.

Some panels do not follow the range. A panel's **Window** line in the reference
says what it covers, for example "always the last 24h" or "the calendar month so
far". Ranges also change which stored data a panel can read:

- **Up to 48 hours, starting in the last 48 hours:** traffic panels read the
  one-minute rollup.
- **Longer ranges, or a range that starts earlier:** traffic panels read the
  hourly rollup, then the daily one, so a line has fewer, wider points. A short
  range from last week therefore still shows its traffic.
- **Older than 7 days:** raw events, and the panels that list single requests,
  are gone. [Platform settings](../reference/platform-settings.md#retention-tiers)
  sets each retention.

## Filter with variables

The boxes under the dashboard title are variables. Most dashboards share seven,
in one order: **Environment**, **Region**, **PoP**, **Edge**, **Pool**,
**Domain**, and **Hostname**. Open one to pick one or more values.

<Screenshot name="grafana-variable" alt="The PoP variable open on Global traffic, with All selected and the seeded PoPs dev, seed-fra, seed-iad, and seed-sin listed." caption="The PoP variable. All sums every PoP; tick one or more PoPs to narrow every panel that follows this filter." :width="1280" :height="800" />

- **All** sums every value. With PoP set to All, a request rate is the rate of
  the whole platform.
- A panel follows only the variables its query uses. Each panel's **Filters**
  line in the reference names them, and its description in Grafana says which it
  ignores. For example, a fleet count does not narrow when you pick a hostname.
- **Environment** does not filter any query today: one Grafana serves one
  environment.
- Some dashboards add their own variables, such as **Request ID** on Request
  trace or **Rule** on WAF. Their reference pages describe them.

The address bar keeps the range and every variable, so a copied link opens the
same view for a colleague.

## Refresh and annotations

The **Refresh** button reloads every panel. The list beside it sets automatic
refresh; each dashboard starts with its own interval, 10 or 30 seconds for most.
**Logs explorer** starts with automatic refresh off.

The switches under the variables turn annotations on or off. An annotation marks
an event on every graph:

- **Fleet rollouts**, **Artifact publishes**, **Purges**, and **Settings
  changes** draw a dashed line when the event happened.
- **Emergency mode** and **Critical alerts** shade the stretch of time the mode
  was on or the alert was firing.

A graph tinted red across part of its width is inside a critical alert, not
showing an error of its own. Turn **Critical alerts** off to see the lines
plainly. The switch lasts until you reload the dashboard.

The screenshots in this handbook and on the dashboard pages were taken with
**Critical alerts** off. They come from a development stack with seeded test
traffic. That stack always has critical alerts firing, because parts of the
serving stack do not run there, so with the switch on every graph would be red
from end to end.

## Read a panel

Hover a panel and select the menu at its top right.

<Screenshot name="grafana-panel-menu" alt="The Edge p95 panel menu open on Global traffic, listing View, Share, Inspect, and More." caption="The panel menu. View opens the panel alone; Inspect shows its data and query." :width="1280" :height="800" />

- **View** (`v`) fills the screen with one panel. Press `Esc` to return.
- **Share** makes a link to the panel at the current range and filters.
- **Inspect** (`i`) opens the panel's data, its query statistics, the query
  itself, and its JSON.
- The `i` symbol next to a panel title shows the panel's description: what it
  measures and which filters it ignores.

**Explore**, Grafana's free-form query screen, appears only for accounts with
Grafana's Editor role. Team viewers do not see it.

## Inspect where a number comes from

Inspect shows the rows behind a panel, before Grafana draws them. Use it when a
value looks wrong, or to copy the numbers into a report.

<Screenshot name="grafana-inspect" alt="The Inspect drawer for the Edge p95 panel, on the Data tab, with a Download CSV button and the formatted values." caption="Inspect on Edge p95. The Data tab shows the values as the panel formats them; Query shows what was sent and how long it took." :width="1280" :height="800" />

1. Hover the panel and press `i`, or choose **Inspect** from the panel menu.
2. **Data** lists the values. Open **Data options** and turn off **Formatted
   data** to see raw numbers instead of units and empty-state words such as
   **No requests**.
3. **Query** shows the request sent to the data source and its response time.
4. **Download CSV** saves the rows.
5. Close the drawer with the cross at its top right.

## Empty panels: zero, missing, and No data

A panel whose query succeeded but returned nothing shows a word in place of a
number. A query that failed shows a red error mark in the panel corner instead.
The word tells you which source came back empty:

| Panel shows | Means | Is it idle? |
| --- | --- | --- |
| `0` | The query returned a zero. | Yes, for counts and rates read from ClickHouse rollups. |
| **No traffic** | A request, byte, or bit rate returned nothing. | Cannot tell. An idle PoP stops exporting its rate, so idle and missing telemetry look the same. |
| **Not reporting** | No Prometheus series matched. | No. Nothing exports this metric for the chosen filters. |
| **No matching records** | A ClickHouse or control-database query returned no rows. | Usually: nothing that matches happened in the range. |
| **No matching log lines**, or **No data** on a log panel | Loki returned no lines. | Usually: nothing that matches was logged. |
| **No data** on a table | The query returned no rows. | Usually: nothing matches. |
| Another phrase, such as **No requests** or **No report yet** | The panel's own wording for an empty result. | The panel's reference entry says. |

Graphs join their points across short gaps, so a one-minute outage of
telemetry does not show as a gap. When you need to know whether data is missing
rather than idle, check [Telemetry pipeline](../reference/grafana/telemetry-pipeline.md)
and [Telemetry integrity](../reference/grafana/telemetry-integrity.md). Each
dashboard's reference page ends with what empty means for its own panels.

## Start an investigation

1. Open **Now**. Its sentence and firing-alert table say what is wrong.
2. Select an alert in the table. Its dashboard opens at the time the alert
   started.
3. Narrow with **PoP** or **Domain** until one line stands out.
4. Follow the data links: a request ID opens **Request trace**, a domain opens
   **Domain overview**, and a PoP opens **PoP detail**.
5. Open **Runbook** from the dashboard links for the fix.

Each dashboard's reference page ends with a worked example under
**Investigate with this dashboard**.

## Related

- [Grafana dashboards reference](../reference/grafana-dashboards.md): every
  dashboard and panel.
- [Grafana by team](../operations/grafana-by-team.md): where each team starts.
- [Grafana operations](../operations/grafana.md): install, accounts, alerts,
  and provisioning.
- [Runbooks](../operations/runbooks.md): what to do when an alert fires.
- [Troubleshoot telemetry](../troubleshooting/telemetry.md): empty panels,
  missing events, and stale usage.
