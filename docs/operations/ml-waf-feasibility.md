---
title: Machine learning WAF feasibility
description: What reading the open-appsec sources settles about the go or no-go questions, what still needs a build and a run, and the findings that change later stages.
---

# Machine learning WAF feasibility

**Status: no decision yet, 8 December 2026.** The source review is done. The build and run checks have not been executed, so
the machine learning, adaptive learning and distributed learning stages of the [roadmap](../roadmap.md) are not started.

Sources reviewed: `openappsec/attachment` at `4c88f638` and `openappsec/openappsec` at `c737e255`.

## No-go questions

| Question | What the sources show | Still to prove |
| --- | --- | --- |
| Can the Attachment be built against the pinned runtime? | It is a dynamic Nginx module with documented Alpine build steps for an existing Nginx | Build it against OpenResty 1.31.1.1, load it with the Lua and ModSecurity modules, and test module order, internal redirects and reloads |
| Does the agent need a cloud connection? | `--standalone` runs with a local policy and no token. The agent can upgrade itself unless started with `--no-upgrade` | Run it with no route to the internet and inspect traffic |
| Does it need unrestricted host IPC? | The documentation calls `--ipc=host` mandatory. The code uses files and shared memory under `/dev/shm` | Run agent and cell with a shared IPC namespace of their own. If only host IPC works, the answer is no-go |
| Can the model be redistributed? | The README states the Basic model is Apache 2.0. The Advanced model has separate terms and stays excluded | Check the licence of every model file and image actually shipped |
| Are the [thresholds](security-acceptance-thresholds.md) reachable? | Not answerable from sources. The project describes the Basic model as for monitoring and test use | Measure on the fixed corpora |

## Findings that change later stages

- **Learning needs more than one service.** The upstream standalone layout runs SmartSync, a shared files service, a tuning
  service and its own PostgreSQL. The contract admits one learning synchronization service. Admitting the rest, or doing
  without tuning suggestions, is an owner decision before the adaptive learning stage.
- **Failure behavior is configurable.** The module reads `is_fail_open_mode_enabled` and a verdict for the session limit.
  A blocking engine must be set to fail closed, and the setting must be tested by killing the agent.
- **The agent is several processes** under its own watchdog, installed when the container starts. That conflicts with
  running a digest-pinned image unchanged and needs review during the build check.

## What is needed to finish

Permission to build the upstream Attachment source and to run the upstream agent image on a development host, on an
isolated network with no customer data.
