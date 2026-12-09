---
title: Infrastructure screens
description: Edges, Service pools, DNS primary, and System DNS identity in the admin panel. What each shows, the actions on it, and how a change reaches the servers.
pageClass: cdnf-wide
---

# Infrastructure screens

The **Infrastructure** group of the admin menu shows the platform's servers as
the control plane sees them. These screens record what each server should do and
show what it reports. They never log in to a server: Fleet installs and removes
hosts, and each server pulls its configuration from the control plane.

## Edges

**Where:** **Infrastructure → Edges**, at `/admin/edges`.
**Who:** administrators.

<Screenshot name="admin-edges" alt="The Edges list in the admin panel, showing each PoP with its status, location, heartbeat, serving state, and version drift." caption="Edges. One row per point of presence." />

An edge is one point of presence: a host that serves traffic through up to
eight cells. The list shows each edge's **Status**, **Location**, when the
**Control last heard** from it, whether other PoPs see it **Serving**, its
**Cells**, and **Version drift** between the versions it runs and the ones it
should run.

| Column | Healthy looks like |
| --- | --- |
| **Status** | *Active* |
| **Control last heard** | Seconds or a minute ago. An edge that stops sending heartbeats becomes stale and is taken out of new placements |
| **Serving** | *Serving*: other PoPs reach it. *Not serving* or *Unknown* needs a look, whatever the heartbeat says |
| **Version drift** | None |

**Reconcile all domains**, above the list, queues a rebuild of every domain's
edge configuration. Use it after a platform-wide change that did not start one
by itself; follow it under **Operations**.

### An edge's page

Select an edge to open it.

<Screenshot name="admin-edge-view" alt="An edge's page with live edge status, gateway readings, versions, identity expiry, and the cells and pool endpoints tables." caption="An edge's page. The tables below list its cells and the pool endpoints it publishes." />

It shows the agent and runtime versions it reports and should run, the gateway's
listeners, routes, and connections, the latest deployment rejection, the upload
scanner, and when its identity certificate expires. Below are its **Cells** and
**Pool endpoints**.

**Enrollment instructions** at the top shows how to enroll the agent of a new
edge. The **More** menu holds the actions. Each asks for confirmation:

| Action | Does | Undo |
| --- | --- | --- |
| **Drain** | Takes the edge out of new placements and moves its domains elsewhere, target first | **Undrain** |
| **Disable** | Stops using the edge | **Enable** |
| **Rotate identity** | Issues a new bootstrap token, shown once, for a host that must enroll again | Enroll the agent with the new token |
| **Remove** | Deletes the edge row and its cells, once the edge is drained and disabled. Retire the host itself with Fleet | None |

**How you know a change took effect:** the edge's **Status** changes, and on a
domain moved off a drained edge the **Latest change** card no longer lists it.
Procedures: [Edges and placement](../../guides/edges.md).

## Service pools

**Where:** **Infrastructure → Service pools**, at `/admin/edge-pools`.
**Who:** administrators.

<Screenshot name="admin-edge-pools" alt="The Service pools list with each pool's kind, routing mode, cells, status, and profiles." caption="Service pools. A domain is placed on one pool, and the pool's cells serve it." />

The page title reads **Edge Pools**. A pool is a set of cells, one or more on
each edge, that serve the domains placed on it. Its kind is *shared*,
*reserved*, *quarantine*, or *dedicated*. Choose **New edge pool** to add one,
or open a pool to edit it. The **Route state** column reads *ready* (every
service endpoint is ready), *degraded* (some are), *unavailable* (none is, or
the pool has none), *disabled*, or *withdrawn*.

<Screenshot name="admin-edge-pool-edit" alt="A service pool's edit page with its name, kind, replicas per edge, minimum ready cells, routing mode, anycast addresses, cache and compression profiles, and managed WAF and upload scanning switches." caption="A pool's settings. The name becomes a runtime name and cannot change once cells exist." />

| Setting | Means |
| --- | --- |
| **Kind** | *Shared* for normal service, *Reserved* for controlled capacity, *Dedicated* for single-tenant isolation, *Quarantine* for risky traffic only |
| **Replicas per edge** | Cells of this pool on each edge: normally one; up to three for reserved or dedicated pools |
| **Minimum ready cells** | Ready cells an edge needs before DNS publishes the pool on that edge |
| **Maximum domains per cell** | Placement stops adding domains to a cell that holds this many and uses another cell |
| **Routing mode** | *Geo-Unicast* (per-edge addresses) or *Simple Anycast* (one address pair, **Anycast IPv4** and **Anycast IPv6**, that every attached edge binds). CDNFoundry never announces BGP routes; your network does |
| **Cache profile**, **Compression profile** | Per-cell cache ceilings and the compression level. Changing either reconciles the domains on the pool |
| **Offer managed WAF protection**, **Offer upload scanning** | Whether domains on this pool may turn these on. Neither turns anything on for a domain |

The **More** menu has **Maintenance** and **End maintenance**, **Disable** and
**Enable**, **Withdraw** and **Restore** (take the pool's routing out of the
platform DNS, or put it back), and **Delete**. Enabling a pool provisions its cells in the background.
Procedures: [Multi-cell pools](../../operations/multi-cell-pools.md) and
[Pool service endpoints](../../operations/pool-service-endpoints.md).

## DNS primary

**Where:** **Infrastructure → DNS primary**, at `/admin/dns-clusters`.
**Who:** administrators.

<Screenshot name="admin-dns-clusters" alt="The DNS primary list with the cluster's name, location, enabled state, and health." caption="DNS primary. The hidden PowerDNS server that holds the master copy of every zone." />

The DNS primary is the private PowerDNS server that holds every zone. DNS nodes
copy zones from it; the public only ever reaches DNSdist on the nodes. The page
title reads **DNS Primaries**; **New DNS primary** adds one by hand. The list
also shows **Last health at** and **Last reconciled revision**. Open the row to
edit it.

<Screenshot name="admin-dns-cluster-edit" alt="The DNS primary edit page with the API URL, transfer endpoint, API key, server ID, nameservers, zone capacity, and operational notes." caption="The DNS primary's connection settings and the nameservers it publishes." />

| Field | Means |
| --- | --- |
| **API URL** | The private PowerDNS API address, for example `http://pdns-primary:8081` |
| **Transfer endpoint** | The address and port DNS nodes pull zones from |
| **API key** | The PowerDNS API key. Shown only as set or not set |
| **Server ID** | Normally `localhost` |
| **Nameservers** | The names published for zones on this cluster, at least two |
| **Zone capacity** | How many zones it may hold |
| **Enabled**, **Health** | Whether new zones go here, and the latest health check |

On the edit page, **Test connection** checks the API URL and key; enable the
primary only after the test succeeds. **Reconcile all zones**, above the list,
sends every zone to the DNS nodes again.

A domain can verify only while at least one enabled DNS primary is healthy.
Procedures: [DNS nodes](../../operations/dns-nodes.md) and
[First domain](../../getting-started/first-domain.md#register-the-dns-primary-first).

## System DNS identity

**Where:** **Infrastructure → System DNS identity**, at
`/admin/system-dns-identity`.
**Who:** administrators.

<Screenshot name="admin-system-dns-identity" alt="The System DNS identity page with the platform domain, SOA values, the platform nameservers with their glue addresses, and the customer nameserver pairs." caption="System DNS identity: the platform's own zone and the nameserver pairs customers delegate to." />

This page sets the platform's own DNS: the **Platform domain** and **Proxy
hostname**, the **Nameservers** with their **IPv4** and **IPv6** glue (**Add
nameserver** adds one), the **Customer nameserver pairs** that new domains are
delegated to (**Add pair** adds one), the **Hidden primary**, and the SOA values
(**SOA primary**, **SOA mailbox**, **SOA refresh**, **SOA retry**, **SOA
expire**, **SOA minimum TTL**, **Default TTL**).

1. Change the values.
2. Choose **Validate and preview**. A review window shows the result, with a
   **Before you save** warning; nothing is saved yet. **Return to editing**
   goes back.
3. Choose **Save DNS identity and queue update**. The platform zone is then
   rebuilt and sent to every DNS node in the background.
4. Check the update under **Operations**, then query a DNS node for the platform
   zone's SOA to see the new serial.

Offer at least two customer pairs: every competing claim on a name needs a pair
different from the current delegation. Changing the platform domain or the
nameservers changes what every customer must set at their registrar, so plan it
as a migration. See [First domain](../../getting-started/first-domain.md) and
[Nameserver pairs](../../guides/domains.md#nameserver-pairs).
