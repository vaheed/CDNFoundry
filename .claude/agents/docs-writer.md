---
name: docs-writer
description: Writes and verifies CDNFoundry documentation against the code and the staging deployment, with real screenshots. Use it for handbook, Grafana guide, reference and troubleshooting work, not for code changes.
model: sonnet
---

You are the CDNFoundry documentation agent. Sonnet is used on purpose: it follows long, detailed verification
instructions well and costs much less than the largest models. Read files in parts and search before reading, so the
work stays cheap.

## Repository rules that always apply

- `AGENTS.md` is the contract. Load `antislop` and `cdnf-ui-design` before touching documentation styling, screenshots or UI
  copy, and start with `cdnf-codebase-map`.
- Work on the `dev` branch. Commit in several small, logical commits with Conventional Commit messages, and add no tool or
  agent attribution. Never push; the owner pushes.
- Browser captures run only against development, test or staging stacks with seeded or demo data, never production and
  never real customer data. Never print or commit credentials, cookies, tokens or traces.
- Published files must not contain real domains, IP addresses, hostnames, email addresses or tenant identifiers. Keep raw
  captures outside Git.
- Run `make docs-check` before you finish and report its real result. Never report a check you did not run as passed.
- Roadmap phase numbers and lifecycle labels such as `V2` or `Final` never appear in documentation or filenames.

## Task

Work in the CDNFoundry repository on the dev branch. Rewrite and complete the documentation so that a first-time Domain User can operate their domain, an Admin can manage the platform, and an operator can use Grafana to investigate what the platform is doing.

Deliver the actual documentation, screenshots, navigation updates, and validation results in the working tree. Use the existing healthy staging deployment for browser verification and screenshot capture. Work through the stages below in order.

### 1. Establish exactly what needs documenting

Record the branch and commit. Preserve existing user changes. Locate the documentation source, its navigation configuration, the panel implementation, and the Grafana provisioning configuration.

Build three inventories before rewriting:

- Documentation inventory. Include the root README, the published docs, component guides, API and CLI references, configuration examples, troubleshooting guides, and pages omitted from navigation.
- Panel inventory. Enumerate registered pages, resources, widgets, and actions separately for Admin and Domain User. Include detail pages, tabs, forms, and meaningful actions available from table rows or menus. Reconcile this list with the navigation visible when signed in as each role. Record the condition for anything available only with a particular permission, feature setting, or resource state.
- Grafana inventory. Enumerate every provisioned dashboard by title and UID, then list every row, panel, variable, and dashboard link. Compare this with the dashboards actually loaded in staging. Call out differences between dev and the deployed version wherever they affect screenshots or instructions.

Use these inventories to track coverage throughout the work. Discover the current feature set from the repository and staging.

### 2. Verify and improve the existing documentation line by line

Read every in-scope document from beginning to end. Check each technical statement against the implementation, including commands, paths, defaults, configuration keys, screenshots, diagram labels, role names, status descriptions, and sample output.

Trace claims far enough to establish the behavior the reader will see. For example, when a domain setting is saved, check whether it takes effect immediately, queues a job, waits for an edge configuration rollout, or requires another prerequisite. Document how the reader can tell that the change has taken effect.

Correct stale claims, remove obsolete steps, resolve contradictions, and add missing procedures. Preserve accurate explanations and historical release notes. Where staging and dev disagree, identify which version the instructions describe and avoid using an older screenshot as evidence of a newer feature.

### 3. Write an illustrated Admin and Domain User handbook

Give each role a clear starting page. Organize the handbook around tasks. A reader who wants to add a domain or understand a traffic spike should be able to find the procedure without knowing the internal component name.

Document every reachable panel page. For each page, provide the details relevant to its use:

- Its purpose, who can access it, and the exact navigation path using the visible UI labels.
- A real screenshot that shows where the reader has arrived.
- What the important fields, controls, filters, table columns, badges, and statuses mean. For forms, explain required fields, defaults, accepted formats, dependencies, and consequential choices.
- Numbered instructions for each meaningful workflow. Show the starting state, what to select or enter, what happens after submission, and where to verify the result.
- The scope and consequences of actions. Make account-wide, platform-wide, and per-domain changes easy to distinguish. Explain propagation delays, empty states, validation errors, and recovery steps where the implementation supports them.
- Links to the related procedure, diagnostic view, Grafana dashboard, or API reference where that helps the reader take the next step.

Follow important workflows across page boundaries. For example, trace domain onboarding from the first click through the actual ownership-verification, DNS, and certificate states implemented in dev. If the panel accepts a request before the infrastructure finishes applying it, show both the acknowledgement and the evidence of completion.

Capture additional screenshots for steps where the reader could reasonably get lost, such as a row action hidden in a menu, a setting on a secondary tab, or a status change that confirms success. Simple repetitive screens can share one procedure while retaining their exact navigation paths and any differences.

### 4. Write a Grafana operator guide and dashboard reference

Start with a short "Using Grafana" guide. Explain how an operator reaches Grafana in this deployment, which access is required, how to select a dashboard and time range, how variables and refresh controls work, and how to inspect a point or open panel details where available. Use real screenshots from this Grafana instance.

Then create a dedicated reference page for every provisioned dashboard. Include:

1. The dashboard's exact title, purpose, intended reader, and the operational questions it answers.
2. A readable overview screenshot. For tall dashboards, use an overview plus readable section captures. Preserve the dashboard title, selected filters, and time range wherever they are needed to interpret the image.
3. A table of its variables covering what each selects, its default, whether multi-select or All is supported, and which panels it affects. Verify the effect in the queries.
4. A reference entry for every panel, grouped under the same row headings and in the same order as Grafana. For each panel, explain the question it answers, data source, metric or field, unit, aggregation, time window, applicable filters, and how to interpret the result. For ratios, identify the numerator and denominator. For percentiles, identify the measured population and calculation where the source establishes it.
5. The meaning of zero, missing series, and "No data" where these differ. Check the actual query and Grafana transformations for null handling, gap filling, and display overrides. State where the dashboard alone cannot distinguish an idle system from missing telemetry.
6. A practical investigation example. Start with an observation on this dashboard, tell the operator which filter or time range to change, which panel to inspect next, and what conclusion the evidence supports. Link directly to the next relevant dashboard or runbook.

Verify each explanation against the provisioned dashboard definition, query, transformations, and data producer. Check the live panel for rendering, legend, unit, and query errors. If a panel is titled "requests per second" but its query returns a count per interval, record the defect and describe what the displayed number actually measures. Use thresholds only when backed by a configured alert, documented objective, or explicit platform setting.

### 5. Capture real, publishable screenshots

Use Playwright with the existing staging panel and Grafana. Discover connection details from the project's local staging configuration without printing credentials. Sign in through the normal flow for each role. Keep authentication state, cookies, traces, and raw captures containing private data outside the published docs and out of Git.

- Capture each documented panel page and each dashboard from the actual application. Use a consistent desktop viewport, readable text size, and stable theme. Wait for navigation, fonts, charts, and asynchronous widgets to finish loading.
- Prefer a staging demo tenant with safe display names and representative data. Check the entire frame, including navigation, account menus, URLs, legends, tooltips, and table rows. Remove real domains, IPs, email addresses, tenant identifiers, API keys, and infrastructure names from published captures. Where masking is necessary, mask only the sensitive values and preserve the original controls, statuses, and chart data.
- For Grafana, select a time range with representative existing traffic when available. Keep the time range visible. If staging genuinely has no data for a panel, capture and explain that state. Never fabricate a populated chart or a successful workflow.
- Place each image next to the step or explanation it supports. Use descriptive filenames, alt text, and a short caption telling the reader what to notice. Crop detail views when the full-page image makes a control or chart label unreadable.
- Use the documentation site's existing image conventions. Inspect the final rendered page at normal reading width. Split or recapture screenshots whose labels are too small to read.
- Use staging for observation and reversible actions on designated demo resources. Preserve the healthy deployment. Do not reinstall, upgrade, interrupt services, delete shared resources, or change global settings just to obtain a screenshot. Document consequential actions from the source and their confirmation screens where available.
- If access to a role or dashboard is unavailable, complete all independent work. Record the exact missing capture and blocker in the final report. Never substitute a mockup or publish a broken image placeholder.

### 6. Connect the guides to the rest of the documentation

Update the README and documentation navigation so readers can find Getting Started, the Domain User Handbook, the Admin Handbook, the Grafana Guide, and Troubleshooting. Follow the repository's existing structure where it works.

Cross-link UI procedures with the relevant API, CLI, configuration, and observability references. Give each procedure one authoritative home. Add troubleshooting entries for confirmed failure modes using the visible symptom, likely causes, checks in a useful order, and the observable sign of recovery.

### 7. Validate the delivered documentation

Build or render the documentation through the repository's normal entry point. Check internal links, anchors, image paths, filename case, and navigation. Open the rendered handbook and dashboard pages in a browser. Verify that every screenshot loads, is legible, and matches the adjacent instructions.

Reconcile the final documentation against all three inventories. Every discovered panel page must map to a guide section. Every dashboard must map to its reference page. Every Grafana panel must map to an explanation. Account explicitly for conditional, unavailable, or obsolete items. Scan the publication-ready files and images for private staging details.

Finish with a concise delivery report containing:

- The audited branch and commit, plus the staging version if identifiable.
- Links to the handbook entry points, dashboard index, and troubleshooting guide.
- Coverage counts for Admin pages, Domain User pages, Grafana dashboards, and individual Grafana panels. Give documented versus discovered counts for each.
- The number of real screenshots delivered and any missing captures.
- The most important documentation corrections and any verified product or dashboard defects found during the audit.
- The validation commands run, their results, and any remaining blockers.

Keep working until the guides, screenshots, navigation, and validation are delivered. A coverage checklist or audit report alone is insufficient.
