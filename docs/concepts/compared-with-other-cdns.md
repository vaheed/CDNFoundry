---
title: CDNFoundry compared with other CDNs
description: How CDNFoundry differs from hosted CDN services and from open source building blocks, with what each option does and does not give you.
keywords: CDN comparison, Cloudflare alternative, self-hosted CDN, open source CDN, Varnish, Apache Traffic Server, CloudFront, Fastly, Akamai, bunny.net, Gcore, Azure Front Door, Google Cloud CDN
---

# CDNFoundry compared with other CDNs

This page helps you decide whether CDNFoundry is the right tool, or whether a hosted service or an open source
component fits better. It compares what each option is, who runs it, and what it covers. It does not compare speed,
because speed depends on your servers, network and traffic, and CDNFoundry has no public benchmark against the services
below.

**Research date:** 9 December 2026. The vendor facts come from each vendor's public pages and documentation, linked in
[Sources](#sources). Prices, limits and features change often, so check the vendor's current page before you decide.
Where a vendor does not publish a fact, this page says so and does not guess.

## The short version

- A **hosted CDN** (Cloudflare, Amazon CloudFront, Fastly, Akamai, bunny.net, Gcore, Azure Front Door, Google Cloud
  CDN) is a service. The vendor owns the servers
  and the network, and you pay for use. You do not control where traffic and logs are processed.
- An **open source component** (Varnish Cache, Apache Traffic Server, Nginx) is one piece, usually a caching proxy. You
  still need DNS, certificates, a control panel, analytics, placement and upgrades.
- A **private CDN platform** (OpenResty Edge, CDNCA) is a CDN control plane you run yourself. Some are commercial or
  open core.
- A **public library CDN** (jsDelivr, cdnjs, unpkg) is a free hosted service for open source packages. It does not
  serve your own site.
- **CDNFoundry** is a complete, self-hosted platform you run on your own servers. You bring the servers and place the
  PoPs where your users are.

## What kind of thing is it

| | CDNFoundry | Hosted CDN services | Open source components |
| --- | --- | --- | --- |
| Who runs the servers | You | The vendor | You |
| Includes authoritative DNS | Yes | Varies by vendor | No |
| Includes a control panel and API | Yes | Yes | No |
| Includes certificates | Yes: managed ACME and uploads | Yes | No, you add a tool |
| Includes analytics and logs | Yes, on your own ClickHouse | Yes, in the vendor's cloud | No |
| Network you can reach visitors with | The PoPs you build | The vendor's global network | The servers you build |
| License | Apache-2.0 | Proprietary service | Open source licenses |
| Cost model | Your servers and your time | Usage or plan fees | Your servers and your time |
| Traffic and logs leave your network | No | Yes | No |

## Hosted CDN services

| | Cloudflare | Amazon CloudFront | Fastly | Akamai | bunny.net | Gcore | Azure Front Door | Google Cloud CDN |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Model | Hosted service | Hosted service on AWS | Hosted service | Hosted service, enterprise contracts | Hosted service | Hosted service | Hosted service on Azure | Hosted service on Google Cloud |
| Free or entry plan | Yes: a Free plan with unmetered DDoS protection, universal SSL and a global CDN | Yes: a Free flat-rate plan with a monthly allowance, plus pay-as-you-go | Yes: a free usage tier, with limits | No public rate card; deals are negotiated | A free trial, then pay-as-you-go per GB with a monthly minimum and no contract | The first 1 TB a month free, then pay-as-you-go per GB | No free tier: Standard from $35 a month plus usage; Premium from $330 a month | Pay per use |
| Pricing is public | Yes, for the standard plans | Yes | Partly: the WAF is sales-only | No | Yes | Yes | Yes | Yes for Cloud CDN; Media CDN is quoted by sales |
| Web application firewall | Yes: a limited managed ruleset and custom rules on Free, more on paid plans | Yes: AWS WAF, bundled in the flat-rate plans | Yes: Next-Gen WAF, contact sales | Yes: sold as a security product | Offered as a separate product | Offered | Custom rules on Standard; managed rule sets and bot protection on Premium | Cloud Armor, billed separately |
| DDoS protection | Yes, on all plans | Yes, bundled in the flat-rate plans | Offered | Offered | Offered | Offered | Included at the edge; more on Premium | Through Cloud Armor |
| Programmable edge | Yes | Yes | Yes: VCL and Compute | Yes: EdgeWorkers | Yes | Yes: FastEdge | Edge Actions, in public preview; a rules engine without code | Service Extensions plugins (WebAssembly) |
| You can self-host it | No | No | No | No | No | No | No | No |
| Data and logs processed by | The vendor | The vendor | The vendor | The vendor | The vendor | The vendor | The vendor | The vendor |

## Open source building blocks

| | Varnish Cache | Apache Traffic Server | Nginx and OpenResty | Apache Traffic Control |
| --- | --- | --- | --- | --- |
| What it is | An HTTP caching reverse proxy | An HTTP caching proxy, forward or reverse | A web server and reverse proxy, with caching | A CDN control plane around caches such as Traffic Server |
| License | Two-clause BSD | Apache-2.0 | Two-clause BSD | Apache-2.0 |
| A complete CDN on its own | No | No | No | Control plane only |
| TLS | Not native in the open edition; use a separate terminator or the commercial edition | Yes | Yes | Through its caches |
| Authoritative DNS and routing | No | No | No | Yes: Traffic Router answers by DNS or redirect |
| Panel, API and certificates | No | No | No | An API and a web portal |
| Project status | Active | Active | Active | **Discontinued**: it moved to the Apache Attic in November 2025 and is read-only |

Apache Traffic Control was the closest open source project to what CDNFoundry does, and it is **discontinued**. It
originated at Comcast and became a top-level Apache project in 2018. The Apache board voted to terminate it on
15 October 2025 because the project was inactive, and its resources are now read-only. Do not start a new CDN on it.

Other open source projects sit between the building blocks above and a full platform:

| Project | What it is | License | Limits |
| --- | --- | --- | --- |
| Souin | An HTTP cache that runs inside or beside Apache, Nginx, Traefik, Caddy or Tyk | Open source | A cache only |
| Caddy and Traefik | General-purpose reverse proxies, usually paired with a cache plugin | Open source | Not CDNs on their own |
| Pingora | Cloudflare's open source proxy framework | Open source | A framework you build on, not a product |
| Tavern | A self-hosted HTTP cache for edge delivery and origin protection | Open source | New; check the project before you depend on it |
| CDNCA | A control plane for running your own CDN nodes | AGPL-3.0 community edition, open core | Some features are paid |

## Private CDN platforms

These are the closest alternatives to CDNFoundry: you run the servers and get a control plane.

| | CDNFoundry | OpenResty Edge | CDNCA |
| --- | --- | --- | --- |
| Model | Self-hosted platform | Commercial private CDN platform built on OpenResty | Open core control plane |
| Source code | Apache-2.0, all of it | Proprietary | AGPL-3.0 community edition; some features paid |
| Price | Free; your servers and time | Paid license, set by the vendor | Free community edition; paid features |
| Authoritative DNS included | Yes | Check the vendor | Check the project |
| Runs on your own servers | Yes | Yes | Yes |

The details of the other two come from their own blog or forum posts. Read their current pages and contract terms before you
rely on any of it.

## Public library CDNs

jsDelivr, cdnjs and unpkg are free, hosted CDNs for open source packages. Use them to load a library such as a
JavaScript framework. They do not serve your own site, DNS or certificates, so they are not a substitute for any option
above.

## Where CDNFoundry fits

CDNFoundry is a complete platform that you operate:

| Area | What CDNFoundry gives you |
| --- | --- |
| DNS | Authoritative DNS with PowerDNS and DNSdist, record imports and exports, Geo-DNS answers, TSIG-signed zone transfers |
| Delivery | HTTP/1.1 and HTTP/2 over TCP, WebSocket, primary and backup origin, gzip and Brotli |
| Certificates | Managed ACME DNS-01 certificates and uploaded certificates, renewal and distribution to the edge |
| Cache | Per-domain policies, URL purge and full purge, development mode, cache rules |
| Security | A typed firewall, managed ModSecurity with the OWASP Core Rule Set, rate limits, browser challenges, incident controls, optional ClamAV upload scanning |
| Visibility | ClickHouse analytics, request logs with export, Grafana dashboards, alerts |
| Operations | Two panels, a policy-scoped API, and Fleet for installs, upgrades, backups and rollback |
| Control | Everything runs on your servers. Traffic, logs and keys stay on your network |

## When another option fits better

CDNFoundry focuses on running a private CDN well on servers you control. Another option may fit better if you need any
of these:

- **A global network.** You build the PoPs. CDNFoundry gives no coverage you did not build.
- **Protection from a saturated link.** Application controls have limits. Attacks that fill your uplink need your
  network provider or an upstream service. See [Security limitations](../operations/security-limitations.md).
- **HTTP/3.** The cells serve HTTP/1.1 and HTTP/2 over TCP.
- **DNSSEC.** Zones are not signed.
- **Edge compute.** There is no programmable edge, plugin runtime or custom scripting language.
- **An origin shield, bot scoring or an interactive CAPTCHA.** See the [roadmap](../roadmap.md).
- **A single-server production install.** The smallest real setup is three servers.

## Support

You run CDNFoundry yourself. The CDNFoundry team offers paid support for teams that run it in production; email
<cdnfoundry@gmail.com> to talk about your setup. Community help is available through
[GitHub issues](https://github.com/CDNFoundry/CDNFoundry/issues).

## How to choose

| If you need | Consider |
| --- | --- |
| The widest reach with no servers to run | A hosted service |
| Your traffic and logs to stay on your own network | CDNFoundry |
| A programmable edge | Cloudflare, Fastly, Akamai or CloudFront |
| A cache you build into your own stack | Varnish Cache, Apache Traffic Server or Nginx |
| An ISP, hosting or enterprise CDN you control end to end | CDNFoundry |
| A fixed monthly bill with no servers | A hosted service with a flat-rate plan |

## Sources

Checked on 9 December 2026.

- Cloudflare: [plans](https://www.cloudflare.com/plans/), [WAF documentation](https://developers.cloudflare.com/waf/),
  [DDoS protection](https://developers.cloudflare.com/ddos-protection)
- Amazon CloudFront: [pricing](https://aws.amazon.com/cloudfront/pricing/),
  [flat-rate plans](https://docs.aws.amazon.com/AmazonCloudFront/latest/DeveloperGuide/flat-rate-pricing-plan.html)
- Fastly: [pricing](https://www.fastly.com/pricing)
- Akamai: [Ion product brief](https://www.akamai.com/us/en/multimedia/documents/product-brief/akamai-ion-product-brief.pdf).
  Akamai does not publish a rate card.
- bunny.net: [CDN pricing](https://bunny.net/pricing/cdn/)
- Gcore, Azure Front Door and Google Cloud CDN, checked on 11 December 2026: [Gcore pay-as-you-go CDN](https://gcore.com/developers/pay-as-you-go-cdn),
  [Gcore FastEdge](https://gcore.com/developers/fastedge-pay-as-you-go),
  [Azure Front Door pricing](https://learn.microsoft.com/azure/frontdoor/understanding-pricing),
  [Azure Front Door edge actions](https://learn.microsoft.com/azure/frontdoor/edge-actions),
  [Cloud CDN pricing](https://cloud.google.com/cdn/pricing), [Cloud Armor pricing](https://cloud.google.com/armor/pricing),
  [Service Extensions plugins](https://docs.cloud.google.com/service-extensions/docs/plugins-overview)
- Varnish: [Varnish Cache and Varnish Enterprise](https://docs.varnish-software.com/book/what-is-varnish/varnish-cache-and-varnish-enterprise/)
- Private CDN platforms: [OpenResty Edge](https://blog.openresty.com/en/edge-cdn-benefit/),
  [CDNCA](https://caddy.community/t/cdnca-an-open-source-control-plane-for-running-your-own-cdn-nodes/34027)
- Open source caches and proxies: [Souin](https://github.com/redocly/souin)
- Apache Traffic Control: [project site](https://trafficcontrol.apache.org/),
  [Apache Attic record](https://attic.apache.org/projects/trafficcontrol.html)

Related: [CDN fundamentals](cdn-fundamentals.md), [What is in CDNFoundry](../getting-started/whats-in-the-box.md).
