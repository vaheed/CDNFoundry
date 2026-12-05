---
title: External security review, scope and evidence pack
description: What an independent reviewer is given, what is in scope, and which evidence already exists. The review itself is an owner and external task and has not happened.
---

# External security review, scope and evidence pack

**Status: not performed.** An agent cannot do an independent review. This page prepares it. The release is blocked on it
for any claim of "externally reviewed"; it does not block internal qualification.

## Scope

| Area | In scope | Evidence that exists |
| --- | --- | --- |
| Management plane | Panel and API authorization (administrator versus assigned user), sessions, API tokens, idempotency, secrets display | Policy and permission feature tests under `core/tests`; browser suite |
| Data plane | Cell request path: limits, WAF ordering, request rules after security stages, origin destination validation, header normalization, cache key and purge isolation between domains | `tests/e2e` cell scripts; [limits](../reference/limits.md); [request rules record](request-rules-qualification-2026-11-21.md) |
| DNS | DNSdist as the only public endpoint, no open recursion, zone validation | `tests/e2e` DNS scripts |
| TLS | DNS-01 issuance, key storage and encryption, certificate selection | TLS feature tests and e2e |
| Operations | Docker socket proxy allowlist, Fleet release signing and vault, management network access, backups | `tests/e2e/docker_socket_proxy.py`; [staging observation](staging-observation-2026-12-05b.md) |
| Supply chain | Digest-pinned images, release manifest signature | `tests/supply_chain`, `make supply-chain-check` |

## Out of scope

Volumetric denial of service (the uplink is the limit), physical and hosting-provider security, and anything on production.

## What the reviewer needs from the owner

A disposable fleet deployed from a signed release candidate, generated test credentials, the architecture and limits pages,
the findings backlog with fixes, and permission to run active tests against that fleet only.

## Known findings the reviewer starts from

The stock socket proxy on release 2.2.2 returns container inspection (fixed in the checkout, not yet deployed); the
per-client limiter refusals were not recorded in 2.2.2 and the request duration was not enforced (fixed in the checkout);
WebSocket frames through a cell reset the connection in a local harness (open). See the
[5 December staging record](staging-qualification-2026-12-05.md).
