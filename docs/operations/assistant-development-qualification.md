---
title: Assistant development qualification
description: Development evidence for assistant access, provider compatibility, recovery, and serving continuity.
---

# Assistant development qualification

The assistant was qualified on development on 7 December 2026. Runtime and
browser checks started from `ccb26558`; the development report catalog repair
was committed as `19f3566e`. Fixtures used synthetic domains and accounts.
PostgreSQL and ClickHouse had no pending development migrations after the
repair. The assistant's
operator workflow, capability matrix, privacy controls and request limits are
documented in the [platform settings reference](../reference/platform-settings.md#conversation-qualification).

## Evidence

| Area | Development result |
| --- | --- |
| Configured model | The development OpenAI-compatible provider passed connection probes, an evidence-backed DNS-01 documentation reply, and a classified origin-health reply through the actual Laravel queue. The conversations used a disposable database and Valkey. |
| Private transport and queue | `python3 tests/e2e/assistant_provider.py --queue` passed five HTTPS transport cases and three queued conversations. The classifier received the fixed diagnostic phrase and topic. Redirects, invalid certificates and oversize responses failed closed. |
| Tenant traffic and storage | `python3 tests/e2e/assistant_traffic_outage.py` passed scoped aggregates, revoked access, outage fallback, bounded daily usage rollups, reader and writer grants, and recovery. It used disposable PostgreSQL and ClickHouse. |
| Authorization and scope | The assistant PHP tests cover both roles, impersonation, tenant isolation, revoked access, stale or replayed proposals, unsafe inputs and outputs, budget limits, cancellation, and history expiry. |
| Application tests | The full in-memory SQLite suite passed 1,110 tests after correcting the dataset inventory and queue contract. After the catalog repair, 56 focused tests passed, including the missing-catalog regression. PHPStan and the Compose checks passed on the completed development qualification. |
| Assistant panels | Playwright passed 13 conversation checks and five settings checks across desktop and phone in both themes, with six project-specific skips. The fixtures covered endpoint configuration, accessibility, visual snapshots, scoped history, action confirmation and removal of the selected monitoring rule. |
| Live platform health | The development database lacked the report catalog from the consolidated base schema. An additive migration restored it. The live administrator health tool returned all seven categories after the repair, and a regression test verified health remains available while the optional catalog is absent. |

## Development serving check

A disposable OpenResty cell reused the development edge image with local image ID
`sha256:9fa909bc48fa56b4df519313df956d4caa0016841544e75cbe5f4510d4235cee`.
One synthetic cache-hit hostname received HTTP and HTTPS GETs from two local
clients at a 50 ms interval per client. The baseline ran for eight seconds.
The second sample ran for approximately 58 seconds while the HTTPS and Valkey
fixture started and ran its queued conversations.

| Protocol | Baseline requests | Baseline p95 | Requests during assistant workload | Workload p95 | Errors |
| --- | ---: | ---: | ---: | ---: | ---: |
| HTTP | 144 | 10.118 ms | 1,062 | 9.180 ms | 0 |
| HTTPS | 119 | 27.809 ms | 878 | 23.918 ms | 0 |

This single-cell canary measured coexistence with a short assistant workload.
The [production qualification procedure](production-qualification.md) covers
release-level load, remote CI, signed staging deployment, and external traffic
checks. Those checks require evidence from their respective environments.
