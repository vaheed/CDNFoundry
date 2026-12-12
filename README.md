# CDNFoundry

[![CI](https://github.com/CDNFoundry/CDNFoundry/actions/workflows/ci.yml/badge.svg)](https://github.com/CDNFoundry/CDNFoundry/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/CDNFoundry/CDNFoundry?display_name=tag)](https://github.com/CDNFoundry/CDNFoundry/releases)
[![OpenSSF Best Practices](https://www.bestpractices.dev/projects/18072/badge)](https://www.bestpractices.dev/projects/18072)
[![License: Apache-2.0](https://img.shields.io/badge/license-Apache--2.0-0f6f8f.svg)](LICENSE)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777bb4.svg)](core/composer.json)
[![Go 1.24+](https://img.shields.io/badge/Go-1.24%2B-00add8.svg)](edge-agent/go.mod)
[![Documentation website](https://img.shields.io/badge/docs-VitePress-1c9a7d.svg)](https://cdnfoundry.github.io/CDNFoundry/)

CDNFoundry is an open-source, self-hosted CDN, authoritative DNS, and WAF platform.
Run it on your own servers to deliver content closer to your visitors. Authoritative DNS, HTTPS delivery, certificates, cache, and logs stay on
infrastructure you control. The optional panel assistant uses an endpoint you configure. It is for ISPs, hosting providers, enterprises, and
anyone who must keep traffic and data on their own network.

Website: <https://cdnfoundry.github.io/>. Documentation: <https://cdnfoundry.github.io/CDNFoundry/>. Release images:
`ghcr.io/cdnfoundry/cdnfoundry-*`.

## What you get

| Tool | What it is for |
| --- | --- |
| **Admin panel** | Run the platform: pools, PoPs, DNS, users, settings, audit, and removal of retired edges |
| **Domain panel** | Customers manage their domains: DNS, origins, TLS, cache, security, analytics |
| **Assistant** | Ask about documentation, platform health, or assigned domains, including their traffic and certificates; it keeps a session context and a history of past questions |
| **API** | Automate domain and platform operations with policy-scoped tokens, described by an OpenAPI 3.1 contract and a browsable API reference |
| **Fleet CLI and Fleet web** | Install, upgrade, back up, and roll back hosts over SSH, from the command line or a local web page |
| **Grafana** | Dashboards in role-based folders for operations, security, support, and business, with alerts and runbooks |
| **DNS and edge runtime** | DNSdist and PowerDNS for DNS, and bounded OpenResty cells for HTTP and HTTPS, with cache, purge, WAF, and compression |

## Delivery features

- **DNS:** authoritative records, imports and exports, and Geo-DNS answers.
- **HTTPS:** managed ACME DNS-01 and uploaded certificates, renewal, and edge distribution.
- **Cache:** domain policies, development mode, URL and full purges, gzip and Brotli.
- **Request rules:** redirects, URL rewrites, request and response header changes, and cache overrides with presets.
- **Security:** typed firewall rules, managed ModSecurity/OWASP CRS WAF, connection limits, and incident controls. Rate limits count in sliding windows by address, cookie, query value, ASN, country, or a two-part key, can count only failed responses, and can be shared across the cells that serve a domain. Browser challenges use keys issued by the control plane, so a token solved on one cell is accepted on every cell that serves the domain; keys rotate and can be revoked. Difficulty adapts to the client's recent behavior within a cap, and under attack mode lets each domain choose the paths and methods that skip the challenge. Challenge verification works on GET-only domains.
- **Upload scanning (optional, off by default):** a ClamAV scanner on each edge host checks files sent to the paths a domain names, in Observe or Block mode, before they reach the origin. Each body is limited to 8 MiB.
- **Security updates:** an administrator asks for a newer managed WAF or scanner in the panel; an operator deploys it with Fleet, one canary host first if wanted. The panel never deploys.
- **Geolocation:** signed IPFire country and ASN data refreshed daily, with custom MMDB sources supported.
- **Visibility:** domain analytics with response time percentiles (P50, P95, P99), a previous-period comparison, click-to-filter, and a cache and origin diagnosis. A Request logs page searches individual requests with typed filters and exports them as CSV or NDJSON in a background job; an administrator can turn it off. Alerts fire on jumps in server errors and response time. Redacted logs, revision acknowledgements, and operation status complete the picture.
- **Data placement:** usage history and the control database can each run in the fleet or on a PostgreSQL server you operate.
- **Bounded storage:** telemetry expires by retention, and when the ClickHouse disk runs low the oldest telemetry is dropped first, so telemetry gives up space before other data does.

Application controls have resource limits. Protect the uplink through your
network provider when an attack exceeds its capacity. See the
[security guide](https://cdnfoundry.github.io/CDNFoundry/guides/security) and what the
[security features do not cover](docs/operations/security-limitations.md).

## See the product

Open a domain to review its DNS, origin, TLS, cache, and security settings.

![An open domain with its status and configuration sections in the domain panel, using seeded test data.](docs/public/screenshots/light/app-domain-overview.png#gh-light-mode-only)
![An open domain with its status and configuration sections in the domain panel, using seeded test data.](docs/public/screenshots/dark/app-domain-overview.png#gh-dark-mode-only)

The [Domain User handbook](https://cdnfoundry.github.io/CDNFoundry/handbook/domain-user/)
and the [Admin handbook](https://cdnfoundry.github.io/CDNFoundry/handbook/admin/) walk
through every screen, and [Using Grafana](https://cdnfoundry.github.io/CDNFoundry/handbook/grafana)
leads into a page for each dashboard. The documentation site shows real captures
in light and dark themes with generated test data.

## How it works

```mermaid
flowchart LR
    Operator["Panels or API"] --> Control["Laravel control plane"]
    Control --> State[("PostgreSQL desired state")]
    Control --> Workers["Background workers"]
    Workers --> Primary["Hidden PowerDNS primary"]
    Workers --> Agent["Edge agents"] --> Cells["OpenResty cells"]
    Secondary["PowerDNS secondary"] -->|"TSIG-signed AXFR"| Primary
    Resolver["DNS resolver"] --> DNSdist["Public DNSdist"] --> Secondary
    Visitor["HTTP or HTTPS visitor"] --> Gateway["Edge gateway"] --> Cells
    Cells --> Origin["Validated origin"]
    Cells -.-> Vector["Vector"] --> Analytics[("ClickHouse")]
    DNSdist -.-> Vector
```

A CDN caches content at points of presence (PoPs) while your origin hosts the
application. The control plane stores desired state and publishes validated
revisions asynchronously. It writes zones to one hidden PowerDNS primary beside
it on the control host, never to a DNS node; each node runs a secondary that
pulls the raised serial itself over a TSIG-signed transfer, and DNSdist answers
the public query in front of it. DNS and HTTP traffic use local runtime state and
keep serving through a control-plane outage. An invalid replacement keeps the last
valid configuration active. Fleet maintains infrastructure; domains and traffic
policy stay in the panels and API.

Read [the four flows](https://cdnfoundry.github.io/CDNFoundry/concepts/the-four-flows)
for the DNS, HTTP, configuration, and telemetry paths.

## How it compares

| | CDNFoundry | Hosted CDNs (Cloudflare, CloudFront, Fastly, Akamai, bunny.net, Gcore, Azure Front Door, Google Cloud CDN) | Open source caches (Varnish, Traffic Server, Nginx, Caddy) | Private CDN platforms (OpenResty Edge, CDNCA) |
| --- | --- | --- | --- | --- |
| A complete CDN: DNS, panel, API, certificates, analytics | Yes | Yes | No, caching components | A control plane; DNS and the rest vary |
| Runs on your own servers | Yes | No | Yes | Yes |
| Source code | Apache-2.0, all of it | Closed | Open source | Closed, or open core |
| Traffic and logs stay on your network | Yes | No | Yes | Yes |
| Free to use | Yes | Free plans with limits | Yes | Paid or paid features |
| Points of presence | Yours, in the regions you choose | The vendor's network | Yours | Yours |

Apache Traffic Control, the best-known open source CDN control plane, was discontinued in 2025. CDNFoundry gives you the
control and the privacy, and you supply the servers. Read the
[full comparison](https://cdnfoundry.github.io/CDNFoundry/concepts/compared-with-other-cdns), including when another option fits better, and its sources.

## Start here

| I want to | Start here |
| --- | --- |
| **Try it locally** on one machine | [Try CDNFoundry locally](https://cdnfoundry.github.io/CDNFoundry/getting-started/try-locally) |
| **Deploy to production** | [Choose an installation method](https://cdnfoundry.github.io/CDNFoundry/deployment/), then [verify and hand over](https://cdnfoundry.github.io/CDNFoundry/deployment/verify-and-handoff) |
| **Manage my domain** | [Domains](https://cdnfoundry.github.io/CDNFoundry/guides/domains) |
| **Troubleshoot an incident** | [Troubleshooting](https://cdnfoundry.github.io/CDNFoundry/troubleshooting/) |

## Pick your setup

| You want | Servers | Start here |
| --- | --- | --- |
| To try it | 1 machine with Docker | [Try it locally](https://cdnfoundry.github.io/CDNFoundry/getting-started/try-locally) |
| A first real CDN | 3: one control node and two PoPs | [Choose an installation method](https://cdnfoundry.github.io/CDNFoundry/deployment/) |
| More regions and traffic | 3 to about 10, added one at a time | [Scaling](https://cdnfoundry.github.io/CDNFoundry/operations/scaling) |
| A control plane that survives a lost host | Any layout plus a standby | [High availability](https://cdnfoundry.github.io/CDNFoundry/operations/control-plane-high-availability) |
| A large or multi-region network | 15 or more | [Multi-region quick start](https://cdnfoundry.github.io/CDNFoundry/deployment/production-quick-start-multi-region) |

There is no single-server production install. See
[Choose your installation](https://cdnfoundry.github.io/CDNFoundry/deployment/choose-installation)
for all options, including installing by hand without Fleet. Before sending customer
traffic, [qualify your own fleet](https://cdnfoundry.github.io/CDNFoundry/operations/production-qualification)
and practice [backup and recovery](https://cdnfoundry.github.io/CDNFoundry/operations/backup-and-recovery).
Use the [hardware requirements](docs/operations/hardware-requirements.md)
as a starting point, then measure your own workload.

## Install with Fleet web

Fleet web is a local page that installs and manages your hosts. It runs on your own
computer (Windows, macOS, or Linux). Install Git, OpenSSH, and Python first
(Python 3.10 to 3.13; 3.12 or 3.13 is recommended).

![A rolling upgrade in Fleet web: per-host steps from prepull to gate, with a live, filterable log.](docs/public/screenshots/light/fleet-rolling-upgrade.png#gh-light-mode-only)
![A rolling upgrade in Fleet web: per-host steps from prepull to gate, with a live, filterable log.](docs/public/screenshots/dark/fleet-rolling-upgrade.png#gh-dark-mode-only)

```sh
git clone https://github.com/CDNFoundry/CDNFoundry.git
cd CDNFoundry
python3 scripts/fleet-web.py      # Windows: py scripts\fleet-web.py
```

The first run creates a private Python environment and installs what Fleet needs, then
opens `http://127.0.0.1:8765` in your browser. Everything else happens in the browser: the
page asks you to choose the vault passphrase, enter your domains, release, and hosts, and it
lets you review the plan and deploy a signed release with digest-pinned images from `ghcr.io/cdnfoundry`. On later runs it asks for the passphrase to unlock. Use `--port 9000` to pick another port. Fleet web listens on your own machine only; to
use it on a remote workstation, open an SSH tunnel.

Fleet restores edge runtime keys into memory before Docker starts after a host reboot. To install boot
recovery on an existing fleet and start stopped containers from its current release, update this checkout
and run `python3 scripts/cdnfoundry-fleet recover` with your existing vault. See
[Fleet recovery](docs/operations/fleet-engine.md#recover-after-a-host-reboot) for requirements and checks.

Run the script from the repository root, or by its full path. Do not run files inside
`scripts/cdnfoundry_fleet/` directly: they are a Python package, not scripts.

A guided install has already registered the DNS primary, seeded the platform DNS identity, and enrolled the edges. Create
the first administrator, then [verify and hand over](https://cdnfoundry.github.io/CDNFoundry/deployment/verify-and-handoff).
The [Fleet web guide](https://cdnfoundry.github.io/CDNFoundry/operations/fleet-web) covers the rest. To install from bundles
you copy and start yourself, use the [production quick start](https://cdnfoundry.github.io/CDNFoundry/deployment/production-quick-start) instead.

## Read the docs

The [documentation](https://cdnfoundry.github.io/CDNFoundry/) is organized by what you want to do.

- **New here?** [What is in CDNFoundry](https://cdnfoundry.github.io/CDNFoundry/getting-started/whats-in-the-box) and [Your path through the docs](https://cdnfoundry.github.io/CDNFoundry/getting-started/journeys).
- **Installing?** [Production guide](https://cdnfoundry.github.io/CDNFoundry/deployment/production-guide).
- **Using a domain?** [Domain User handbook](https://cdnfoundry.github.io/CDNFoundry/handbook/domain-user/).
- **Configuring the Assistant?** [Assistant guide](https://cdnfoundry.github.io/CDNFoundry/guides/assistant).
- **Running the platform?** [Admin handbook](https://cdnfoundry.github.io/CDNFoundry/handbook/admin/), [Fleet web guide](https://cdnfoundry.github.io/CDNFoundry/operations/fleet-web).
- **Reading Grafana?** [Using Grafana](https://cdnfoundry.github.io/CDNFoundry/handbook/grafana), the [dashboards reference](https://cdnfoundry.github.io/CDNFoundry/reference/grafana-dashboards), and [Grafana by team](https://cdnfoundry.github.io/CDNFoundry/operations/grafana-by-team).
- **Something broke?** [Troubleshoot by symptom](https://cdnfoundry.github.io/CDNFoundry/troubleshooting/by-symptom) and the [alert reference](https://cdnfoundry.github.io/CDNFoundry/reference/alerts).

- **Investigating traffic?** [Analytics](https://cdnfoundry.github.io/CDNFoundry/guides/analytics) and [Request logs](https://cdnfoundry.github.io/CDNFoundry/guides/logs).
- **Scanning uploads or updating security components?** [Upload scanning](https://cdnfoundry.github.io/CDNFoundry/guides/upload-scanning) and [Security updates](https://cdnfoundry.github.io/CDNFoundry/operations/security-updates).
- **Changing request behavior?** [Request rules](docs/guides/request-rules.md): redirects, rewrites, headers, and cache rules.
- **Automating or developing?** [API reference](https://cdnfoundry.github.io/CDNFoundry/reference/api/explorer), [API conventions](https://cdnfoundry.github.io/CDNFoundry/reference/api/), [developer setup](https://cdnfoundry.github.io/CDNFoundry/development/), and [testing](https://cdnfoundry.github.io/CDNFoundry/development/testing).

Version-specific compatibility belongs in the
[upgrade guide](https://cdnfoundry.github.io/CDNFoundry/deployment/upgrade) and
[release notes](https://cdnfoundry.github.io/CDNFoundry/operations/releases/).

## Report a bug or contribute

Found a bug or have a question? [Open an issue](https://github.com/CDNFoundry/CDNFoundry/issues). Include reproducible steps and sanitized diagnostics.

To change the code, read [AGENTS.md](AGENTS.md) and [CONTRIBUTING.md](CONTRIBUTING.md) first. Report
security problems as described in [SECURITY.md](SECURITY.md). Follow the
[code of conduct](CODE_OF_CONDUCT.md). For paid support, or anything that does not fit an issue, email <cdnfoundry@gmail.com>.

## Support CDNFoundry

Help keep CDNFoundry independent, open source, and actively maintained.

| Sponsorship tier | Description | Amount |
| --- | --- | ---: |
| **Buy Me a Beer** | Show your appreciation. | [$10](https://nowpayments.io/payment/?iid=6197093183) |
| **Support Development** | Support ongoing updates and maintenance. | [$100](https://nowpayments.io/payment/?iid=4356260277) |
| **Sponsor a Feature** | Propose and fund a new feature. | [$1,000](https://nowpayments.io/payment/?iid=5697188206) |

*Feature sponsorship is subject to technical review and roadmap alignment.*

## License

CDNFoundry is licensed under [Apache-2.0](LICENSE).
