---
title: Machine learning WAF feasibility
description: What reading the open-appsec sources settles about the go or no-go questions, what still needs a build and a run, and the findings that change later stages.
---

# Machine learning WAF feasibility

**Decision: no-go, 8 December 2026.** Without a route to the internet, the agent as shipped never started inspecting: it waits
until it has registered with the vendor's cloud. The [roadmap](../roadmap.md) makes a needed cloud connection a no-go, so the
machine learning, adaptive learning and distributed learning stages are closed as not admitted and no ML mode ships. The
owner can reopen the decision; [what would change it](#reopen) is below.

Sources reviewed: `openappsec/attachment` at `4c88f638` and `openappsec/openappsec` at `c737e255`.

## No-go questions

| Question | What the sources show | Still to prove |
| --- | --- | --- |
| Can the Attachment be built against the pinned runtime? | It is a dynamic Nginx module with documented Alpine build steps for an existing Nginx | Yes in the [build check](#build). Module order, internal redirects and reloads were not tested |
| Does the agent need a cloud connection? | The documentation says `--standalone` runs with a local policy and no token. The agent can upgrade itself unless started with `--no-upgrade` | **Yes in the [run check](#run)** |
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

## Run check {#run}

Agent image `ghcr.io/openappsec/agent@sha256:e8f2ef2b33a6` (version 1.1.38, open source), started with
`--standalone --no-upgrade` on a Docker network with no route out, sharing an IPC namespace with one cell. Host IPC was not
needed for the containers to start.

- The orchestrator loops on `Orchestration not started yet. Status: Failed to register agent with the Fog` and records no
  update attempt. The source agrees: it registers before it checks for any update, and standalone mode uses the same
  registration as cloud-managed mode.
- The local policy was never loaded, the inspection service never ran, and SQL injection and cross-site scripting requests
  through the cell were forwarded with no log line.
- Its installer prints: `in order for the agent to remain active and effective it must connect to the Fog/Cloud at least
  every 45 days`.
- The installer has an offline mode that the container image does not offer. Setting it by hand skipped registration, but
  that mode reads an already compiled policy instead of the local policy file, and inspection still did not start.

The model shipped in the image reports itself as `Simple model V1.0`. Detection, cost and thresholds were not measured,
because no request was ever inspected.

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

## What would change the decision {#reopen}

- An upstream-supported way to run from a local policy with no registration and no periodic cloud connection, with that
  statement removed or explained, or
- the owner accepting a vendor cloud connection, which contradicts the programme's licensing rule today.

Not tried: compiling the offline policy format ourselves, which has no documented contract, and a run with internet access,
which would register this development host with the vendor.
