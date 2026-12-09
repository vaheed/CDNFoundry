---
title: Security acceptance thresholds
description: The numbers a new inspection engine must meet before it may block or ship, the versioned corpora they are measured on, and who may change them.
---

# Security acceptance thresholds

**Version 1, 8 December 2026.** Every engine in the [roadmap](../roadmap.md) is judged against these numbers. Changing a
number needs the owner's approval and a reason recorded in the table at the end. A failed threshold is never lowered to make
a test pass.

## Corpora

| Corpus | Version |
| --- | --- |
| Attacks | OWASP CRS regression stages at commit `e03a4f6dabc7`, digest `980a5cca4272` |
| Evasions | `evasions-1`, `tests/e2e/fixtures/waf-evasion-corpus.json` |
| Benign | `clean-1`, seed `20261125`, digest `22518b0e1794` |
| Held out for a learned model | A second benign and attack set, generated with a different seed, never used while learning or tuning |

All are synthetic. They show coverage, not the accuracy a real site will see. The reference values are the
[WAF verification baseline](waf-verification-baseline.md).

No learned model is admitted today. Its rows are the bar a new proposal has to meet; see the
[machine learning record](ml-waf-feasibility.md).

**Injection categories** are CRS 930 to 934 and 941 to 944. Protocol, method, scanner and multipart rules (911 to 922) are
checks a learned model is not expected to replace; the native safeguards and the managed WAF keep them.

## Detection

| Mode | Must meet |
| --- | --- |
| Managed WAF | `waf_baseline.py compare` passes: no fall in detection or rise in clean blocks beyond 0.5 points |
| A learned model may block | At least 90% of in-scope injection stages blocked; at most 0.5% of ordinary benign requests blocked; at most 5% of hard negatives blocked; the attack in every framing evasion case (query, form, JSON, multipart, chunked, HTTP/2) blocked |
| Hybrid may enforce both | Detection at least that of the managed WAF alone; clean blocks at most 0.5 points above it |

## Cost

Measured with the managed WAF at Recommended as the comparison, on the same host, one CPU per cell, at a fixed 100 requests
per second so that latency is not queueing.

| Measure | Limit |
| --- | --- |
| Added CPU per cached GET | 2 ms |
| Added CPU per 4 KiB body | 10 ms |
| Added latency, P95 and P99 | 25 ms and 50 ms |
| Added cell memory | 256 MiB |
| Engine agent memory per edge | 1 GiB |
| Feature present but disabled | CPU per request within 3% of today |

## Uploads

| Measure | Limit |
| --- | --- |
| EICAR and the prohibited-format fixtures in Block mode | None reaches the origin |
| Benign fixtures | None blocked |
| Added P95 latency for a 1 MiB upload | 250 ms |
| Scanner memory, including a signature reload | Within its container limit with no restart |

## Changes

| Version | Change | Reason | Approved by |
| --- | --- | --- | --- |
| 1 | First set | Set before engine work, from the 2026-11-26 baseline | Owner, 8 December 2026 |
