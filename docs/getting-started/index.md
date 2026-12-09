---
title: CDNFoundry overview
description: What CDNFoundry provides, who it is for, and which page to read first.
---

# CDNFoundry overview

CDNFoundry is a private CDN you run on your own servers. It answers DNS for your
domains, proxies and caches HTTP and HTTPS traffic, manages TLS certificates,
applies security limits, and records telemetry. You control the hardware, the
network, and the data.

::: info Serving and management are separate
The control plane (a Laravel web application) stores what you asked for. DNS and
HTTP requests never pass through it. If the control plane is down, you cannot
change anything, but DNS and edges keep serving the last state they activated.
:::

## Who uses it

There are two web panels. Both use the same permission rules as the API.

- `/admin` is for active users whose type is `admin`.
- `/app` is for active domain users. It shows only the domains assigned to them.

API clients sign in with Laravel Sanctum bearer tokens.

See [What is in CDNFoundry](whats-in-the-box.md) for every tool and how to open it, and [Your path through the docs](journeys.md) for a reading order by role.

## Start with what you want to do

| I want to | Start here | You need | You finish with |
| --- | --- | --- | --- |
| **Try it locally** | [Try CDNFoundry locally](try-locally.md) | One machine with Docker | A test hostname served over DNS and HTTPS on your machine |
| **Deploy to production** | [Choose an installation method](../deployment/index.md#choose-a-path) | Three or more Linux servers and two domains | A fleet that passes [verify and hand over](../deployment/verify-and-handoff.md) |
| **Manage my domain** | [Domains](../guides/domains.md) | A domain-user account and registrar access | Your domain served through the CDN |
| **Troubleshoot an incident** | [During an incident](../troubleshooting/index.md#incident) | Panel access | The failing stage found, or traffic contained |

## Choose your path

If you are reading for a role rather than a task:

| You are | Start here | Then read |
| --- | --- | --- |
| New to CDNs | [CDN fundamentals](../concepts/cdn-fundamentals.md) | [How CDNFoundry works](../concepts/how-cdnfoundry-works.md), then [Desired state](../concepts/desired-state.md) |
| A developer or contributor | [Development installation](installation.md) | [Developer setup](../development/index.md) and [Testing](../development/testing.md) |
| A hosting provider or ISP architect | [Private CDN design](private-cdn-design.md) | [Production reference architectures](../architecture/production-reference-architectures.md) |
| An administrator | [Admin handbook](../handbook/admin/index.md) | [Using CDNFoundry](using-cdnfoundry.md), then [Operations](../operations/index.md) |
| A domain owner | [Domain User handbook](../handbook/domain-user/index.md) | [Domains](../guides/domains.md), then [DNS](../guides/dns.md) |
| An operator reading dashboards | [Using Grafana](../handbook/grafana.md) | [Grafana dashboards reference](../reference/grafana-dashboards.md) |
| An API integrator | [API conventions](../reference/api/index.md) | [Endpoint catalog](../reference/api/endpoints.md) and [Errors](../reference/api/errors.md) |

## What is not included

The product does not include Kubernetes orchestration, billing, reseller
hierarchies, a plugin system, GraphQL, HTTP/3, private-origin tunnels, or
automatic failover between regions. This site documents only behavior that
exists and has tests. See the [feature guides](../guides/index.md).
