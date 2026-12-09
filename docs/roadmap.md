---
title: CDNFoundry roadmap
description: Owner-admitted features and fixes that are open, in progress or done.
---

# CDNFoundry roadmap

This page tracks owner-approved features and fixes. Work happens on the `dev` branch in bounded increments. Nothing is
built until the owner admits it here; the rules in `AGENTS.md` still apply to every item.

The closed security and analytics programme (managed WAF, SafeUpload, administrator-requested security updates,
analytics and observability) is kept as a
[programme record](operations/security-and-analytics-programme-record.md). Its history also stays in git.

## How an item is written

Add one section per admitted item, using this shape, and keep it short:

| Field | Content |
| --- | --- |
| Id | `FIX-n` for a fix, `FEAT-n` for a feature. Ids are never reused. |
| Requirement | What must be true when it is done, in one or two sentences. |
| Durable state | Tables, settings or files that change, and how it rolls back. |
| Bounds and permissions | Limits, who may use it, and what it must not touch. |
| Tests | The unit, e2e, and browser specs that prove it. |
| Docs | The pages that must be updated. |

## Status

An item is `open`, `in progress`, `blocked` (say on what) or `done` (say the commit range and which tests ran).
Record implementation, documentation, automated and runtime qualification, and browser results separately.

## Open fixes

None admitted.

## Open features

None admitted.

## Done

Nothing yet on this roadmap. See the [programme record](operations/security-and-analytics-programme-record.md) for
earlier work.

## Deferred scope

Moved from the previous roadmap, still not admitted:

- Machine learning detection, until a candidate passes the
  [thresholds](operations/security-acceptance-thresholds.md) in a new owner-admitted proposal.
- Scheduled or automatic security updates, and previewing an update in the panel.
- Bot scoring, shared reputation enforcement and an interactive CAPTCHA.
- Origin shield, HTTP/3, and a rewrite of the documentation site or of all dashboards.
