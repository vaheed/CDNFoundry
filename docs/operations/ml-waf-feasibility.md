---
title: Machine learning WAF feasibility
description: What was tested before machine learning was removed from the roadmap, the measured results, and what a new proposal would have to show.
---

# Machine learning WAF feasibility

**Decision: not admitted, 8 December 2026.** Nothing tested passes the [thresholds](security-acceptance-thresholds.md), and
none comes close to replacing the managed WAF. The owner removed the machine learning, adaptive learning and distributed
learning stages from the [roadmap](../roadmap.md). CDNFoundry ships no ML mode.

## Results {#results}

The same generated traffic went to every candidate: the OWASP CRS injection tests and the `clean-1` corpus. "Wrongly flagged"
is the share of ordinary clean requests. A development host and generated traffic show coverage, not the accuracy a real site
will see.

| Candidate | Injection tests caught | Wrongly flagged | CPU per request | Notes |
| --- | ---: | ---: | --- | --- |
| Managed WAF, Recommended | 98% | 0% of GET and POST | about 3 ms | Reference. PUT, PATCH and DELETE are [blocked by the method rule](waf-verification-baseline.md) |
| open-appsec, confidence `critical` | 32% | 0.14% | not measured | |
| open-appsec, confidence `high` (default) | 49% | 4.9% | not measured | |
| open-appsec, confidence `medium` | 62% | 6.8% | not measured | |
| `cssupport/mobilebert-sql-injection-detect` | 41% of SQL injection tests | 5.2% | 168 ms | SQL injection only |
| `Fizcko/argus_sentinel` | 46% | 19% | 0.9 ms | Flags a plain `GET /` as a scanner. Counting injection labels only: 34% caught, 9.5% wrongly flagged |
| `khasinski/ai-bouncer` | 97% | 84% | 1.4 ms | Flags almost everything, including `GET /` as SQL injection. Its request handling was rebuilt in Python from the gem source |

Sample sizes differ: open-appsec ran every third paranoia level 1 stage (690) and 2,900 clean requests at each level, plus a
full run at the default level (3,717 stages and 10,300 clean requests). The Hugging Face models ran the paranoia level 1
stages; the SQL model and `ai-bouncer` used a fifth of the clean corpus.

A second set of 200 attacks written separately from the CRS tests gave the managed WAF 157, open-appsec 139 to 146, and
`argus_sentinel` 177 (with 69 of 124 harmless snippets flagged).

open-appsec caught 23 of those 200 that the managed WAF missed, at its strictest setting. Eighteen were payloads in a
non-standard request header, which the CRS injection rules do not inspect. Together the two engines flagged 31 of 124
harmless snippets, against 7 for the managed WAF alone.

Not tested: open-appsec after weeks of learning from live traffic, and its Advanced model, which needs a vendor portal
account and has separate licence terms.

## open-appsec in this runtime

Sources: `openappsec/attachment` at `4c88f638` and `openappsec/openappsec` at `c737e255`.

- The published agent waits to register with the vendor's cloud and never inspects without it. A one-file patch that skips
  registration made it load a local policy and block on a network with no route out. The patch is not kept in this repository.
- The Attachment compiles against the nginx source bundled with OpenResty 1.31.1.1. An earlier note here said the module
  loaded in the cell; that was wrong, because the test image never added its `load_module` line.
- **It fails open.** With the agent stopped, attacks passed with status 200.
- On a clean start the module often tried to connect before the inspection service existed and did not recover until the
  cell was recreated.
- The free model is one 1.7 MB file. In the public repository it last changed in October 2023.
- Distributed learning needs more services than the contract allows.

## A new proposal {#reopen}

It needs the owner's decision and, measured on the fixed corpora, at least 90% of injection tests blocked with at most 0.5%
of ordinary requests wrongly blocked, a refusal rather than a pass when the engine is down, no cloud connection, and a
licence that allows shipping the model.
