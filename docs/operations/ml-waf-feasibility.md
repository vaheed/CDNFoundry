---
title: Machine learning WAF feasibility
description: What reading the open-appsec sources settles about the go or no-go questions, what still needs a build and a run, and the findings that change later stages.
---

# Machine learning WAF feasibility

**Status: no decision yet, 8 December 2026.** The source review and the build check are done. The agent has not been run, so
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

## Build check {#build}

The Attachment at `4c88f638` compiles against the nginx 1.31.1 source bundled with OpenResty 1.31.1.1, on the pinned Alpine
image, in a container with no network. It produces one module and three libraries. The upstream configure script was not
used: it downloads nginx with certificate checking turned off.

The module loads in the cell image beside the Lua, ModSecurity and Brotli modules, the cell starts, and the managed WAF
still blocks the test attack. This was a few requests, not the runtime qualification; module order, internal redirects and
reloads are not tested yet.

## Findings that change later stages

- **It fails open until the agent has configured it.** The compiled default verdict is accept; the setting that can make it
  refuse is read from a file the agent writes. With no agent, every request was forwarded and nothing was logged. A blocking
  mode needs its own check that the agent is configured, or a patch to the module.
- **It is on for every request once loaded.** The switch is an nginx directive per server or location, so a cell must turn it
  off globally and choose it by location. The cell's single data-driven server block needs a design for that.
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
