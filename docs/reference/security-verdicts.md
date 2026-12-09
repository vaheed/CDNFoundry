---
title: Security inspection verdicts
description: The seven verdicts every inspection engine reports, and how the managed WAF's logged fields map to them. Unknown is never clean.
---

# Security inspection verdicts

Every inspection engine reports one of seven verdicts. The machine-readable contract is
`core/resources/contracts/security-verdicts.json`, version 1. A new engine maps its own results onto it and never adds a
second meaning to a verdict.

| Verdict | Meaning |
| --- | --- |
| `allowed` | The configured inspection finished and found nothing. The only verdict that means clean |
| `detected` | It finished, found something, and did not block |
| `blocked` | The request was refused because of what was found |
| `skipped` | No inspection was configured, or a rule switched it off |
| `unsupported` | The input cannot be inspected: too large, encoded, or an unread format |
| `timed_out` | The engine did not answer within its time limit |
| `failed` | The inspection did not complete: unreadable input or an engine fault |

When several apply, the first in this order wins: `blocked`, `failed`, `timed_out`, `unsupported`, `detected`, `allowed`,
`skipped`.

## Upload scanning {#upload-scanning}

The scanner reports `allowed`, `blocked`, `unsupported`, `timed_out`, or `failed` for each inspected request. In Block mode
only `allowed` is forwarded. In Observe mode every upload is forwarded and the other verdicts are recorded as
`upload_detected`, `upload_unsupported`, or `upload_scan_unavailable` security events. Every inspected request also logs
`upload_verdict`, `upload_reason`, and `upload_engine` (see [Telemetry schema](telemetry-schema.md)).

## Managed WAF

The cell logs `waf_action` and `waf_body_limit` (see [Telemetry schema](telemetry-schema.md)).

| Logged | Verdict |
| --- | --- |
| `waf_action=block` | `blocked` |
| `waf_action=off` | `skipped` |
| `waf_body_limit=exceeded` or `unsupported_enc` | `unsupported` |
| `waf_body_limit=unreadable` or `scoring_failed` | `failed` |
| `waf_action=pass` or `monitor`, matched rules | `detected` |
| `waf_action=pass` or `monitor`, no matched rules, body `inspected` or `no_body` | `allowed` |

`scoring_failed` is `failed` even though the cell then inspects the request inline: the configured inspection, with its
tuning, did not run. The managed WAF reports no `timed_out` today; a scoring pass that does not answer is `scoring_failed`.
