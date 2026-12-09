---
title: Architecture data flows
description: Follow a DNS query, an HTTP request, a configuration change, an edge enrollment, a certificate, and telemetry through CDNFoundry, and see which part touches Laravel.
---

# Architecture data flows

This page follows ten flows from start to end. Read it to learn which service
handles each step, and which flows never touch the control plane (the Laravel
application and its PostgreSQL database). Terms are in the
[glossary](../reference/glossary.md).

Two rules hold in every flow. Serving traffic never waits on Laravel. Changes
reach DNS and edges through the control plane, never by hand.

## Authoritative DNS

```mermaid
sequenceDiagram
    box Internet
      participant R as Recursive resolver
    end
    box DNS host
      participant D as DNSdist
      participant P as PowerDNS secondary
      participant M as Local MMDB
      participant V as Vector
    end
    R->>D: UDP/TCP query
    D->>P: Private backend query
    opt Geo-DNS record
      P->>M: Local country/continent lookup
      M-->>P: Classification
    end
    P-->>D: Authoritative response
    D-->>R: Response
    D-->>V: Best-effort dnstap
```

1. A resolver (the DNS server that answers for end users) sends a UDP or TCP query to DNSdist.
2. DNSdist picks the first available private PowerDNS backend.
3. PowerDNS answers from its own local zone data. That node is a secondary: it pulled the
   zone from the hidden primary on the control host over a TSIG-signed transfer. It does not
   query the control plane, the primary, or any other node while it answers.
4. For a Geo-DNS record, PowerDNS looks up the client in a local GeoIP file (MMDB). It also uses the EDNS Client Subnet when the resolver sends one.
5. After answering, DNSdist sends a best-effort dnstap event (a DNS query log record) to Vector.

Laravel is not in this path. Only DNSdist is public. PowerDNS stays on a private network.

## Customer HTTP and HTTPS

```mermaid
sequenceDiagram
    box Internet
      participant C as Client
      participant O as Validated origin
    end
    box Edge cell
      participant E as OpenResty
      participant Cache as Bounded cache
      participant V as Vector
    end
    participant G as Edge gateway
    C->>G: HTTP/HTTPS connection
    G->>E: Route by SNI or Host, send trusted PROXY metadata
    E->>E: Select domain, certificate, client IP, security policy
    E->>E: Enforce security, then evaluate request rules
    alt Redirect rule matches
      E-->>C: Redirect response without origin access
    else Continue serving
      E->>Cache: Deterministic cache-key lookup
      alt Cache hit
        Cache-->>E: Cached response
      else Miss or bypass
        E->>O: Bounded upstream request
        O-->>E: Origin response
        E->>Cache: Admit only when policy permits
      end
      E-->>C: Normalized response
    end
    E-->>V: Redacted best-effort event
```

1. DNS returns the address of a pool endpoint that is ready to accept traffic.
2. The gateway selects an assigned cell using TLS SNI or the HTTP Host header.
   It passes connection metadata using PROXY protocol. The cell trusts that
   metadata only from configured gateway networks.
3. OpenResty selects a certificate from local runtime data. It rejects unknown
   hosts and mismatches between the TLS SNI and HTTP host.
4. Lua enforces method, header and body bounds, identifies the client using the
   trusted-proxy policy, and evaluates detections, firewall rules, rate limits,
   the managed WAF decision, challenges, and request/concurrency limits. The
   domain HTTPS redirect and maintenance response precede request rules.
5. Request rules run as redirects, rewrites, headers, then cache rules. A
   redirect ends processing. Otherwise an eligible cache hit is answered
   locally; a miss or bypass uses the hostname's validated origin policy,
   including configured failover. Cache keys and URL purges use the original
   visitor URL even when the upstream URL was rewritten.
6. OpenResty sends an access event straight to Vector.

Laravel and ClickHouse take no part in the serving decision.

The sequence above summarizes the serving path; a redirect ends before cache
lookup. See [Request rules](../reference/request-rules.md#when-rules-run) and
[Firewall evaluation order](../reference/security-rules.md#order)
for the individual rule stages.

## Runtime mutation

```mermaid
flowchart LR
    subgraph Commit["Commit desired state"]
      Request["Authorized mutation"] --> Validate["Typed validation"] --> Tx["State + revision + audit"]
      Tx --> Job["Unique job"]
    end
    subgraph Candidate["Build candidate"]
      Job --> Fresh{"Latest revision?"}
      Fresh -- No --> Skip["Skip obsolete"]
      Fresh -- Yes --> Render["Render"] --> Check["Checksum + validate"]
    end
    subgraph Activation["Activate safely"]
      Check --> Activate["Atomic activation"] --> Verify["Verify + acknowledge"] --> Receipt["Result"]
      Check -- Invalid --> Preserve["Keep active state"]
      Activate -- Failed --> Preserve
    end
```

1. The API or an admin or domain panel action checks permission, validates the input, and saves the new desired state.
2. In the same database transaction, CDNFoundry raises the revision number and writes an audit event.
3. After the commit, one unique job renders DNS record sets or an edge snapshot (the full runtime configuration of an edge). The render is deterministic.
4. The target validates the candidate and activates it. For DNS the target is the hidden
   PowerDNS primary beside Laravel on the control host, reached over its private API; the DNS
   nodes then pull the raised serial themselves over TSIG-signed transfers. For HTTP the target
   is an edge agent, which pulls its artifact over its own outbound control connection.
5. Deployment rows, tasks, and the operation record that the target acknowledged the revision, or that it failed.

A job that finds a newer revision skips its work. A candidate that fails validation or activation never replaces the active state, so the previous valid state keeps serving. The HTTP request that started the change returns before any of this runs; the caller follows the operation ID.

See [Desired state](../concepts/desired-state.md) for failure behaviour.

## Edge enrollment and sync

1. An administrator creates the edge in the admin panel and receives a one-time token.
2. The edge agent opens an outbound connection to `EDGE_CONTROL_URL`. It creates a private key and sends a certificate signing request (CSR). The CSR common name must be the edge UUID.
3. Edge control validates the token and signs a short-lived identity certificate.
4. Every later request must present that certificate and its serial number (mutual TLS).
5. The agent polls for tasks. It fetches the manifest, or a full recovery snapshot when it needs one.
6. The agent compiles one immutable runtime generation and verifies it against its exact manifest. It then writes the directory durably and switches the shared `current` pointer in one atomic step. The gateway and the cells therefore read the same generation, not separately replaced JSON files.
7. The agent acknowledges only after the readers report the committed generation.
8. Heartbeats report the sequence, the generation, listener readiness, cell capacity, origin health, and bounded security summaries.

Laravel and its workers never start a connection to an edge host. They commit desired state, artifacts, and durable tasks. The agent pulls these over its outbound control connection and posts the results. An edge therefore needs no inbound address for control traffic.

## Pool routing

A pool is a group of edges that serve the same domains. Two routing modes exist.

- **Geo-Unicast** stores a different address pair (IPv4 and IPv6) on each edge and pool endpoint. DNS answers with country, continent, or global fallback data.
- **Simple Anycast** stores one address pair on the pool. Every attached, ready edge receives the same address. DNS publishes that pair while at least one endpoint is ready.

For Anycast, the operator or network provider alone advertises and withdraws the BGP routes and keeps the route evidence. CDNFoundry holds no router credential and has no command path to a router. See [Simple Anycast](../operations/simple-anycast.md).

## Managed TLS

```mermaid
sequenceDiagram
    box Control plane
      participant CP as Control worker
      participant DNS as Desired DNS
    end
    box Fleet and external systems
      participant PDNS as Hidden PowerDNS primary
      participant CA as ACME CA
      participant Edge as Edge agents
    end
    CP->>DNS: Add bounded DNS-01 TXT
    DNS->>PDNS: Reconcile revision
    PDNS-->>CP: Required acknowledgements
    CP->>CA: Validate and finalize
    CA-->>CP: Certificate chain
    CP->>CP: Validate and encrypt private key
    CP->>Edge: Publish signed edge revision
    Edge-->>CP: Activate and acknowledge
    CP->>DNS: Remove challenge in later revision
```

1. An active domain with verified nameservers gains its first proxied hostname.
2. A bounded certificate job creates or reuses the ACME account. ACME is the protocol certificate authorities (CAs) use to issue certificates automatically.
3. The job adds DNS-01 challenge TXT records to the desired DNS state, and the normal DNS flow publishes them.
4. The job tells the CA to validate only after the primary acknowledges the revision, so the DNS nodes can transfer the challenge record before the CA looks for it.
5. CDNFoundry validates the returned key and chain, encrypts and stores the private key, and includes the certificate in a new edge revision.
6. A later DNS revision removes the challenge records.

DNS-only domains never create certificate orders.

## Telemetry

OpenResty sends JSON access logs to Vector. DNSdist sends dnstap events. Vector removes authorization headers, cookies, request bodies, and query strings, limits field length, and writes to ClickHouse.

The analytics API accepts a raw-log range of at most 24 hours and an aggregate range of at most 90 days. Raw events stay in ClickHouse for 7 days by default (an administrator can set 1 to 30 days). Usage rollups are finalized into compact PostgreSQL rows.

::: info Independence rule
Telemetry is downstream of serving. Bounded buffers may sacrifice telemetry
when exhausted, but telemetry backpressure must never enter DNS or HTTP paths.
:::

## Usage counters

The analytics path above can lose events when a buffer is full. A second, much smaller path counts requests without
ClickHouse and adds no network call to a request.

1. Each cell counts requests per domain in fixed keys and closes UTC-aligned five-minute buckets.
2. The edge agent pulls the closed buckets from every cell and keeps them in a durable journal.
3. The agent reports them to the control plane over the same outbound mutual-TLS channel it already uses.
4. The control plane keeps one ledger row per cell generation and adds each bucket into the hourly usage row's `counted_*` columns. A report that arrives twice changes nothing, a late one fills its gap, and a bucket the agent never received is recorded as an explicit lost marker.
5. `cdnf:usage:reconcile` compares the counters with the analytics values for each ended hour and records the result on the row.

Cells and agents keep counting when the control plane is down. See [Two measurements of one hour](../guides/analytics.md#two-measurements-of-one-hour) for the states and the limits of this path.

## Origin checks

Active origin monitoring is optional. A domain's origin is checked by a few representative edges, never by every edge.

1. The scheduler creates an `edge.origin_test` operation for a domain and chooses representative edges from its placement.
2. Each chosen edge receives a signed task through its normal poll, with a lease of at most 60 seconds.
3. The edge agent re-resolves the hostname, validates every address against the approved set, and hands the probe to the `origin-probe` worker over a local Unix socket.
4. The worker connects once, never follows a redirect, and returns a bounded result. The agent returns it as a receipt.
5. The control plane records the result as the origin's health. A failed check is confirmed by one other edge before the origin is shown as degraded, and an unavailable worker never establishes an origin failure.

The agent pauses probes when a cell reaches 80 percent of its CPU quota or connection limit, so checks never take serving headroom.

## Alerts and notifications

1. Prometheus evaluates the alert rules and sends firing and resolved alerts to Alertmanager.
2. Alertmanager groups them and posts each group to a private receiver in the control plane, authenticated with the monitoring token. The receiver reads and writes no database rows. It queues one message for the platform channels.
3. The always-firing `Watchdog` alert is recorded as a heartbeat and never sent.
4. The `notifier` worker is the only sender to Telegram, Discord, Slack and webhooks. A slow or failing provider never delays another lane.

Domain events (for example an origin failure) use the same `notifier` lane, addressed to the domain's own channels. See [Notifications](../guides/notifications.md).

## Operator observability

```mermaid
flowchart LR
    subgraph Collect["Collect"]
      Vector["Traffic Vector"] -->|"local, or HTTPS through the telemetry gateway"| ClickHouse[("ClickHouse")]
      HostCollectors["Host log collectors"] -->|"local, or HTTPS through the telemetry gateway"| Loki[("Loki")]
      Prometheus["Prometheus"] -->|"scrapes"| Exporters["Exporters + /metrics"]
      Prometheus --> Alertmanager["Alertmanager"] --> Notifier["Control receiver + notifier"]
    end
    subgraph Query["Read-only query layer"]
      Grafana["Grafana"] --> Prometheus
      Grafana --> ClickHouse
      Grafana --> PostgreSQL[("Sanitized PostgreSQL")]
      Grafana --> Loki
    end
    subgraph Access["Operator access"]
      Operator["Operations user"] -->|"authenticated HTTPS"| Grafana
    end
```

Grafana shows the operator what the platform is doing. Its dashboards are provisioned from the repository in role-based folders (see [Grafana dashboards](../operations/grafana.md)). They read from four sources:

- **Prometheus** gives current health, alerts, capacity, infrastructure, and gateway metrics.
- **ClickHouse** gives traffic panels, queried by numeric domain ID.
- **PostgreSQL** (a sanitized, read-only view) fills the domain selector from non-deleted domains.
- **Loki** gives normalized, redacted operational logs and live tail. HTTP access logs and DNS queries stay only in ClickHouse.

Each data source account is read-only and bounded on its own. Grafana does not carry telemetry in, does not call Laravel for a panel, and takes no part in a customer request.
