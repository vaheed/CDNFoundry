---
title: System architecture
description: See CDNFoundry component boundaries, state ownership, and failure isolation.
---

# System architecture

CDNFoundry is one Laravel application (the control plane) surrounded by
separate DNS, edge, and monitoring services. PostgreSQL stores the desired
state. You can rebuild everything else: PowerDNS data, signed edge artifacts,
runtime snapshots, cache contents, ClickHouse events, and aggregates.

Laravel never writes to a DNS node. It writes zones to one hidden PowerDNS
primary that runs beside it on the control host and answers no public query.
Each DNS node runs a PowerDNS secondary that pulls those zones itself over
TSIG-signed transfers, and DNSdist answers the public query in front of it.

```mermaid
flowchart LR
    subgraph Management["Management plane (control host)"]
      UI["Panels + API"] --> App["Laravel + workers"]
      App --> State[("PostgreSQL + Valkey")]
      EdgeControl["edge-control"] --> App
      Primary["Hidden PowerDNS primary"]
    end

    subgraph Runtime["Traffic planes"]
      Secondary["PowerDNS secondary"] --> DNS["DNSdist"]
      Agent["Edge agent"] --> Edge["Gateway + bounded cells"]
    end

    subgraph Operations["Observability plane"]
      Collect["Vector + exporters"] --> Stores["ClickHouse + Prometheus + Loki"]
      Stores --> Grafana["Grafana"]
    end

    Agent -->|"outbound mTLS"| EdgeControl
    App -->|"revisioned reconciliation"| Primary
    Primary -->|"TSIG-signed AXFR, node pulls"| Secondary
    DNS -. "telemetry" .-> Collect
    Edge -. "telemetry" .-> Collect
    State -. "sanitized metadata" .-> Grafana
```

## DNS namespaces and addresses

| Namespace or address | Owner and purpose | CDNFoundry PowerDNS? |
| --- | --- | --- |
| `control.<operator-zone>`, `edge-control.<operator-zone>`, `telemetry.<operator-zone>`, `grafana.<operator-zone>` | Independent external DNS provider; management and recovery reachability | Never |
| `ns1.<platform-zone>`, `ns2.<platform-zone>` and glue | Parent/registrar delegation to public DNSdist addresses | Served by DNSdist from derived PowerDNS state after bootstrap |
| Enrolled customer zones | PostgreSQL desired state reconciled into private PowerDNS databases | Yes |
| Edge pool service addresses | Public HTTP and HTTPS addresses that platform and customer DNS return | Stored as platform desired state |
| Private PowerDNS, PostgreSQL, Valkey, ClickHouse, and agent or status addresses | Host or private service networks | No public DNS needed |

::: danger Avoid a DNS bootstrap loop
Management names must resolve while CDNFoundry DNS is empty, degraded, or being
restored. If you host them in the platform's own PowerDNS, the control plane can
become unreachable exactly when you need it to repair DNS.
:::

| Plane | Components | Responsibility |
| --- | --- | --- |
| Management | Laravel, Filament, Horizon, scheduler | Authorization, validation, desired state, operations, reconciliation |
| Durable control data | PostgreSQL, Valkey | Desired state, audit, operation records, queues, sessions, cache |
| Authoritative DNS | Hidden PowerDNS primary and its PostgreSQL on the control host; a PowerDNS secondary and DNSdist on each DNS node | Public DNS ingress and private authoritative answers from transferred zones |
| Edge HTTP | Edge agent, edge gateway, bounded OpenResty cells | Artifact activation, destination/Host/SNI routing, TLS selection, proxying, cache, security |
| Observability | Vector, host log collectors, ClickHouse, Loki, Prometheus, Alertmanager, Grafana | Bounded event delivery, analytics, operational logs, metrics, alerts, read-only operator diagnosis |
| Notifications | `notifier`, `log-pusher` | The only senders to chat, webhook and customer log endpoints, each on its own queue lane |
| Infrastructure operations | Fleet (CLI and a local web page on the operator host) | Hosts, roles, signed digest-pinned releases, certificates, backups and HA. Fleet never edits domains, DNS records, pools, TLS, WAF or users; those stay in the panels and PostgreSQL |

Only three things belong on public ingress: DNSdist, the edge-gateway service
listeners, and the reverse proxy for the browser and API. Edge control uses
mutual TLS. The production Caddy configuration restricts the telemetry gateway
by source address, and the DNS primary's transfer port 5300 refuses unsigned
transfers and admits only DNS node addresses. Keep these private: databases, Valkey,
ClickHouse, raw metrics, Grafana port 3000, and PowerDNS itself. For remote
Grafana access, use an authenticated HTTPS proxy or a trusted tunnel that you
run.

## Architectural decisions

### PostgreSQL owns intent

The control database stores what the operator asked for, who may change it,
which revision is current, and whether each derived target acknowledged it.
You can rebuild PowerDNS tables, artifacts, active edge directories, cache
objects, and analytics aggregates.

### Reconciliation owns side effects

Controllers and Filament actions authorize, validate, and commit desired state.
They do not call PowerDNS, ACME, an edge, an origin, or ClickHouse to finish a
request. Background jobs do that work. A job is unique per target, so repeated
changes coalesce. Jobs skip obsolete revisions, validate candidates, activate
them in one step, and record receipts.

### Data planes remain autonomous

An outage of Laravel, PostgreSQL, Valkey, ClickHouse, or Vector does not stop
DNS answers or HTTP requests that are already configured. DNSdist and OpenResty
work from their own private runtime state. The edge agent keeps the active and
previous snapshots.

### Observability is read-only and downstream

Grafana reads Prometheus, ClickHouse telemetry, and a sanitized PostgreSQL view,
each through a separate account with minimal rights. It cannot change desired
state or ingest traffic. The provisioned dashboards are read-only views for
diagnosis. A dashboard or datasource failure does not affect serving or
reconciliation.

### Scale uses bounded shared units

Domains are data inside shared DNS and OpenResty runtimes. You scale by adding
workers, DNS capacity, telemetry capacity, edge nodes, and cells. A normal
domain never gets its own container, daemon, timer, cache directory, or reload.

::: warning Boundary test
A feature must not need Laravel, PostgreSQL, ClickHouse, or an external API
while it answers a visitor's DNS or HTTP request.
:::

## Failure isolation

| Failure | Existing traffic | Management/recovery |
| --- | --- | --- |
| Laravel or PostgreSQL unavailable | DNS and HTTP continue from active runtime | UI, mutations, and reconciliation pause |
| One DNS node fails | The other nodes keep answering their transferred zones | The failed node keeps its last valid zone and transfers again when it returns |
| The hidden PowerDNS primary fails | Every DNS node keeps answering from the zones it already holds | New zone revisions wait; nothing is removed |
| Invalid edge artifact | The active cell keeps serving | CDNFoundry rejects the candidate and records the failure |
| ClickHouse or Vector unavailable | DNS and HTTP continue | Analytics becomes partial or unavailable |
| Grafana or Prometheus unavailable | DNS and HTTP continue | Dashboards or alert rules stop working; the source data is unchanged |
| Origin unavailable | Cache and stale policy may serve eligible objects | Origin health and errors show in monitoring |

Next, read [Components](components.md), [Data flows](data-flows.md), and
[Data model](data-model.md). Before allocating production hosts, compare the
[Production reference architectures](production-reference-architectures.md).
