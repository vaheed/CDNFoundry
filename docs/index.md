---
layout: home
title: Self-hosted private CDN software
description: Run your own CDN with authoritative DNS, edge delivery, TLS, caching, security, and analytics on servers you control.
keywords: private CDN software, self-hosted CDN, ISP CDN, on-premises CDN, authoritative DNS, edge caching, PowerDNS, DNSdist, OpenResty, Laravel CDN
hero:
  text: Open-source<br>CDN, DNS, WAF<br>for your own servers
  tagline: Free under the Apache 2.0 license. DNS, HTTPS delivery, caching, and analytics stay on servers you control.
  actions:
    - theme: brand
      text: Choose your starting point
      link: /getting-started/
    - theme: alt
      text: Read how it works
      link: /concepts/how-cdnfoundry-works
---

<div class="vp-doc cdnf-home">

## Choose where you are

<CardGrid>
<Card title="Try it locally" link="/getting-started/try-locally">One machine with Docker: serve a test hostname and check DNS and HTTPS.</Card>
<Card title="Deploy to production" link="/deployment/">Pick guided Fleet or a manual install, then verify before customer traffic.</Card>
<Card title="Manage my domain" link="/handbook/domain-user/">The Domain User handbook: every screen of the domain panel, and your first domain start to finish.</Card>
<Card title="Administer the platform" link="/handbook/admin/">The Admin handbook: every admin screen, what it changes, and how to tell it worked.</Card>
<Card title="Read Grafana" link="/handbook/grafana">Using Grafana, then a page for each of the 35 dashboards and every panel on it.</Card>
<Card title="Troubleshoot an incident" link="/troubleshooting/">Alerts, symptoms, and the controls that contain a problem.</Card>
</CardGrid>

Also: [every tool and how to open it](getting-started/whats-in-the-box.md),
[whether a private CDN fits your network](getting-started/private-cdn-design.md),
the [reference](reference/index.md), and
[how to contribute](contributing/index.md).

## What it does

| Area | What you get |
| --- | --- |
| Control plane | One web application with an admin panel, a domain-user panel, and a token API. |
| DNS | A public DNS front end (DNSdist) in front of private PowerDNS. Records can be DNS-only, proxied, or Geo-DNS. |
| Edge | A fixed number of OpenResty cells on each point of presence (PoP). A bad change never replaces the last working one. |
| TLS | Managed certificates (DNS-01) and uploaded certificates. Private keys are encrypted at rest. |
| Request rules | [Redirects, URL rewrites, headers, and cache overrides](guides/request-rules.md), with typed conditions and presets. |
| Cache and security | URL purge and full purge, per-client limits, and a managed web application firewall (WAF). |
| Analytics | Logs and usage in ClickHouse, and Grafana dashboards for operators. |

## Run it your way

CDNFoundry runs on your servers, and you choose where each PoP goes. The CDNFoundry team offers
paid support when you want help; email <cdnfoundry@gmail.com>. Community help is available through
[GitHub issues](https://github.com/CDNFoundry/CDNFoundry/issues).

Every security control works within set resource limits. For attacks larger than your uplink, add
protection from your network provider. The [FAQ](getting-started/faq.md) and the
[private CDN design guide](getting-started/private-cdn-design.md) explain how to plan for both.

## Support CDNFoundry

Help keep CDNFoundry independent, open source, and actively maintained.

| Sponsorship tier | Description | Amount |
| --- | --- | ---: |
| **Buy Me a Beer** | Show your appreciation. | [$10](https://nowpayments.io/payment/?iid=6197093183) |
| **Support Development** | Support ongoing updates and maintenance. | [$100](https://nowpayments.io/payment/?iid=4356260277) |
| **Sponsor a Feature** | Propose and fund a new feature. | [$1,000](https://nowpayments.io/payment/?iid=5697188206) |

*Feature sponsorship is subject to technical review and roadmap alignment.*

</div>
