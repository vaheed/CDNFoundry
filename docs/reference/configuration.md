---
title: Configuration reference
description: Reference every CDNFoundry deployment, edge-agent, development, and documentation environment variable.
---

# Configuration reference

::: danger Environment files contain production secrets
Keep `.env.prod` mode `0600`, outside version control, and accessible only to
the owning host administrators. Share individual cross-host values through a
protected channel, never by copying the whole file.
:::

`.env.prod.example` lists every production key. Create `.env.prod` with
`scripts/generate-production-env.sh`, or copy the template. Keep it mode `0600`
and never commit it. A host needs a variable only when it runs the profile that
owns it. The **Required** column names that profile, for example `control`,
`edge agent`, or `telemetry`. Fleet writes these files for you in a managed
fleet, see the [Fleet CLI reference](fleet-cli.md).

Product policy, such as retention, rate limits, and proxy defaults, is not an
environment variable. Change it in [Platform settings](platform-settings.md).

Limits that the software enforces are listed in the [limits reference](limits.md).

## Control plane

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `APP_KEY` | control | Laravel encryption key; required, retained with backups |
| `EDGE_ARTIFACT_SIGNING_KEY` | control | Independent high-entropy Ed25519 signing seed |
| `EDGE_ARTIFACT_SIGNING_NEXT_KEY` | control | Empty except during [signing-key rotation](../operations/signing-key-rotation.md): the next seed, advertised to agents before it is used |
| `APP_URL` | control | Canonical public control-panel URL |
| `ASSISTANT_DOCUMENTATION_PATH` | image-managed | Local assistant documentation corpus. The production image bundles the guides and reference pages. Development reads the checkout. |
| `ASSISTANT_DOCUMENTATION_VERSION` | image-managed | Version returned with each documentation result. The production build supplies the release version. Development reads the checkout's `VERSION` file. |
| `CDNF_BROWSER_ASSISTANT` | disposable browser qualification | Enable the seeded assistant conversation fixture with `true`. Production ignores this setting. |
| `SESSION_SECURE_COOKIE` | HTTPS control | Secure-cookie flag; production default `true` |
| `CONTROL_BIND` | control | Host publication for web; default `127.0.0.1:8080` |
| `CONTROL_HOSTNAME` | control | Public browser/API hostname in independent management DNS |
| `MANAGEMENT_NETWORKS` | control | Space-separated CIDRs allowed to reach the administrator panel, the administrator API, Horizon, the metrics endpoint, and Grafana. Everyone else gets a bare `403`; `/app`, the customer API, and the status page stay open. Empty restricts nothing. Fleet writes it from `management_networks` plus the fleet's node addresses. Read from `generated/allowlists/`, written by Fleet or by `scripts/write-allowlists.sh`; see [Manual Compose](../deployment/manual-compose.md). |
| `MANAGEMENT_NETWORKS_FILE` | control | Path of the file that holds the management networks inside the control containers (`/run/allowlists/management-networks.txt`). The control plane reads it on every request, so an updated list applies at once. Set by Compose; do not change it |
| `CORS_ALLOWED_ORIGINS` | control | Space-separated browser origins allowed to call the API. Empty allows none; there is no wildcard |
| `CONTENT_SECURITY_POLICY` | control | `enforce` (default), `report-only`, or `off` for the panels' and API's `Content-Security-Policy` |
| `SECURITY_RATE_LIMIT_RULES` | control | Most rate-limit rules one domain may hold (default 20, hard ceiling 50) |
| `SECURITY_RULE_LIST_VALUES` | control | Most values in one rule list (default 100, hard ceiling 100) |
| `TELEMETRY_HOSTNAME` | control/telemetry | Public telemetry-ingest hostname in independent management DNS |
| `CONTROL_PUBLIC_IPV4_ALLOWLIST` | gateways | Exact control/worker sources allowed through the control and telemetry gateways. Read from `generated/allowlists/`, written by Fleet or by `scripts/write-allowlists.sh`; see [Manual Compose](../deployment/manual-compose.md). |
| `CONTROL_PUBLIC_IPV6_ALLOWLIST` | gateways | Optional IPv6 control/worker sources for the same gateways. Read from `generated/allowlists/`, written by Fleet or by `scripts/write-allowlists.sh`; see [Manual Compose](../deployment/manual-compose.md). |
| `EDGE_PUBLIC_IPV6_ALLOWLIST` | telemetry gateway | Optional IPv6 edge sources allowed to submit telemetry. Read from `generated/allowlists/`, written by Fleet or by `scripts/write-allowlists.sh`; see [Manual Compose](../deployment/manual-compose.md). |
| `LOG_SOURCE_IPV6_ALLOWLIST` | telemetry gateway | Optional IPv6 node sources allowed to submit operational logs. Read from `generated/allowlists/`, written by Fleet or by `scripts/write-allowlists.sh`; see [Manual Compose](../deployment/manual-compose.md). |
| `EDGE_PUBLIC_IPV4_ALLOWLIST` | telemetry gateway | Exact edge/Vector ingestion sources. Read from `generated/allowlists/`, written by Fleet or by `scripts/write-allowlists.sh`; see [Manual Compose](../deployment/manual-compose.md). |
| `CONTROL_DB_PASSWORD` | local control DB | PostgreSQL password for database `cdnf` |
| `REDIS_PASSWORD` | local Valkey | Required Valkey password |
| `VALKEY_CONFIG_FILE` | local Valkey | Configuration file holding `requirepass`, mounted at `/run/secrets/valkey.conf`; the fleet generator writes it (and adds `masterauth` and `replicaof` on a standby) |
| `REDIS_CACHE_HOST` | control | Host of the separate eviction-enabled cache Valkey; default `cache` |
| `REDIS_CACHE_PORT` | control | Port of the cache Valkey; default `6379` |
| `REDIS_CACHE_URL` | control | Full URL of an external cache Valkey; empty uses the host and port |
| `DB_URL` | external DB | Full PostgreSQL URL; empty uses individual DB fields |
| `DB_HOST` | control | Default `control-db` |
| `DB_PORT` | control | Default `5432` |
| `DB_SSLMODE` | control | Default `prefer`; use verified TLS across hosts. Fleet sets `verify-full` for a [remote control database](../operations/remote-databases.md) |
| `DB_DATABASE`, `DB_USERNAME` | control | Default `cdnf` |
| `DB_CA_FILE` | control | Host path of that CA file inside the bundle; Fleet sets it, default the fleet CA |
| `USAGE_DB_CA_FILE` | control | Host path of the CA file for the usage database; Fleet sets it, default the fleet CA |
| `GRAFANA_USAGE_POSTGRES_HOST`, `GRAFANA_USAGE_POSTGRES_PORT`, `GRAFANA_USAGE_POSTGRES_DATABASE`, `GRAFANA_USAGE_POSTGRES_SSLMODE`, `GRAFANA_USAGE_POSTGRES_SSLROOTCERT` | control, monitoring | The server Grafana's usage panels read. The control database unless usage has its own server; Fleet sets them |
| `GRAFANA_USAGE_PROVISION_HOST`, `GRAFANA_USAGE_PROVISION_PORT`, `GRAFANA_USAGE_PROVISION_DATABASE`, `GRAFANA_USAGE_PROVISION_USER`, `GRAFANA_USAGE_PROVISION_PASSWORD`, `GRAFANA_USAGE_PROVISION_SSLMODE` | control, monitoring | Where the provisioning step creates Grafana's read-only role on a dedicated usage database; empty host skips it. Fleet sets them |
| `GRAFANA_POSTGRES_SSLROOTCERT` | control, monitoring | Path of the CA file Grafana and its provisioning step use for a remote control database; empty uses the system roots. Fleet sets it |
| `DB_SSLROOTCERT` | control | Path to the CA that signed a remote control database's certificate, mounted at `/run/secrets/control-db-ca.crt` |
| `USAGE_DB_HOST` | control | Empty keeps usage on the control database. Set it to move usage to a [dedicated usage database](../operations/usage-database.md) |
| `USAGE_DB_PORT` | control | Default `5432` |
| `USAGE_DB_DATABASE` | control | Default `cdnfoundry_usage` |
| `USAGE_DB_USERNAME` | control | Default `cdnfoundry_usage` |
| `USAGE_DB_PASSWORD` | control | Secret. With the Fleet `usage` role, the usage node's secret `usage-db-password` |
| `USAGE_DB_SSLMODE` | control | Default `prefer` in the application and `verify-full` in the production Compose file |
| `USAGE_DB_SSLROOTCERT` | control | Path to the CA that signed the usage server's certificate. With the Fleet `usage` role it is the fleet CA, mounted at `/run/secrets/usage-db-ca.crt` |
| `USAGE_DB_CONNECT_TIMEOUT` | control | Seconds to wait when connecting. Default `2` |
| `REDIS_URL` | external Valkey | Full URL; empty uses host and port |
| `REDIS_HOST` | control | Default `redis` |
| `REDIS_PORT` | control | Default `6379` |
| `EDGE_IDENTITY_VALIDITY_DAYS` | optional control | Lifetime of an edge identity certificate in days, 2 to 3650; default `365`. Agents renew at two thirds of it |
| `EDGE_PROXY_SECRET_FILE` | control | File holding one nginx line, `fastcgi_param HTTP_X_EDGE_PROXY_SECRET "<64 hex>";` (root:`www-data` mode `0640`). edge-control's nginx includes it and PHP reads the secret from it; the fleet installer writes it as `secrets/edge-proxy-secret.conf` |
| `FPM_NETWORK_SUBNET` | control | Subnet of the private network shared by core, `web`, and `edge-control`. PHP-FPM listens only on core's address there |
| `TRUSTED_PROXIES` | control | Comma-separated addresses or CIDRs whose forwarded headers Laravel trusts; default is loopback and the private ranges |
| `METRICS_TOKEN_FILE` | control/telemetry | Absolute root:`www-data` mode-`0640` bearer-token file shared with Prometheus group `82` |

The Compose file fixes `APP_ENV=production`, `APP_DEBUG=false`,
`DB_CONNECTION=pgsql`, database/user `cdnf`, `CACHE_STORE=redis`,
`SESSION_DRIVER=redis`, `QUEUE_CONNECTION=redis`, `REDIS_CLIENT=predis`,
`CLICKHOUSE_DATABASE=cdnf`, `CLICKHOUSE_USER=cdnf_reader`, and
`GEOIP_DATABASE=/mmdb/GeoLite2-City.mmdb`.

## Backup (optional)

Leave `RESTIC_REPOSITORY`, `RESTIC_PASSWORD_FILE`, and both credential values
empty to disable the built-in backup integration. The control plane still
starts, while backup creation returns an explicit unavailable error and backup
health remains degraded. The supported generator path uses S3-compatible
object storage; other Restic backends need their own credential/mount wiring.

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `RESTIC_REPOSITORY` | optional control | Restic storage location, such as `s3:https://endpoint/bucket/prefix`; empty disables built-in backups |
| `RESTIC_PASSWORD_FILE` | configured backup | Absolute file containing the separate Restic encryption password |
| `BACKUP_ACCESS_KEY_ID` | configured S3 backup | Bucket/prefix-scoped access key |
| `BACKUP_SECRET_ACCESS_KEY` | configured S3 backup | Bucket/prefix-scoped secret |
| `BACKUP_DEFAULT_REGION` | S3 repository | Default `us-east-1` |
| `BACKUP_KEEP_DAILY` | configured backup | Daily snapshots kept by the prune; default 14 |
| `BACKUP_KEEP_WEEKLY` | configured backup | Weekly snapshots kept by the prune; default 8 |
| `BACKUP_KEEP_MONTHLY` | configured backup | Monthly snapshots kept by the prune; default 6 |
| `BACKUP_RESTORE_ALLOWED` | restore executor | Must be true in explicit maintenance context; default false |

## Managed TLS

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `ACME_ENABLED` | control | Compose sets true |
| `ACME_CONTACT_EMAIL` | control | ACME account contact |
| `ACME_DIRECTORY_URL` | control | Let's Encrypt production directory by default |
| `ACME_ORDER_BUDGET_PER_HOUR` | control | New-order ceiling; default `20` |
| `TLS_UPLOAD_TRUST_FILE` | control | Optional PEM bundle of root certificates that replaces the system store when validating uploaded certificate chains. Leave empty to trust the operating system roots; set it for a private PKI. `compose.prod.yml` passes the variable to the containers but does not mount a file. Add a read-only mount of the bundle with a Compose override, and set the variable to the path inside the container. |
| `ACME_VERIFY_TLS` | optional | Verify ACME directory TLS; default true, false only for local Pebble |
| `ACME_RENEW_BEFORE_DAYS` | optional | Renewal window; default `30` |
| `ACME_DNS_TTL` | optional | Challenge TTL; default `30` seconds |
| `ACME_DNS_PROBE_SERVER` | optional | Direct DNSdist probe hostname for test or private installations; production defaults to each enabled cluster's nameservers |
| `ACME_CHALLENGE_LIFETIME_MINUTES` | optional | Challenge expiry; default `30` |
| `ACME_INITIAL_JITTER_SECONDS` | optional | Initial spread; default `300` |
| `TLS_EXPIRY_ALERT_DAYS` | optional | Administrator expiry warning; default `14` |

## Managed WAF

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `WAF_RULESET_VERSION` | optional control-plane label | Immutable WAF runtime identifier recorded in signed snapshots and telemetry; default `owasp-crs/4.30.0-modsecurity/3.0.17`. Change it only with the matching pinned edge image rollout. |

## Authoritative DNS

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `PDNS_DB_PASSWORD` | control | PowerDNS PostgreSQL password for the primary |
| `PDNS_API_KEY` | control, DNS | PowerDNS API credential: the primary's on the control host, the local node's on each DNS node |
| `DNS_BIND_V4` | DNS | DNSdist IPv4 publication; default `0.0.0.0` |
| `EDGE_GATEWAY_BINDINGS` | edge agent | Optional rollout override. When absent, the agent fetches the bounded, revisioned edge/pool endpoint candidate over mTLS; when set, this static JSON remains authoritative. |
| `EDGE_CELL_TARGETS` | edge agent | Optional development-only JSON map from stable cell names to private container HTTP/HTTPS endpoints; production host-network cells use control-plane loopback targets |
| `EDGE_GATEWAY_ADDRESSES` | edge agent | Optional development-only JSON array of at most two gateway listener IPs; never set in production |
| `EDGE_GATEWAY_ADDRESS_MAP` | production edge agent | Optional JSON object translating advertised service IPv4/IPv6 addresses to private local listeners for NAT/load-balancer hosts. Directly assigned public addresses bind without a map. Both sides use the same family; wildcard, public-to-different-public, and duplicate local values fail closed. Default `{}`. |
| `EDGE_GATEWAY_REQUIRE_ADDRESS_MAP` | production edge agent | Set `true` only when local policy requires every fetched endpoint to have an explicit translation before activation. Default `false`. |
| `EDGE_GATEWAY_STATUS_URL` | edge agent | Gateway metrics URL used for heartbeat readiness |
| `EDGE_TELEMETRY_URL` | edge agent | Local Vector HTTP source (`http://vector:8686`) that receives failed-handshake events from the gateway counters. Empty turns the report off; a failure never affects serving or heartbeats |
| `EDGE_GATEWAY_METRICS_ADDRESS` | edge gateway | Restricted metrics listener; production default `0.0.0.0:9105` |
| `GATEWAY_METRICS_ADDRESS` | edge gateway container | The listener address the container receives from `EDGE_GATEWAY_METRICS_ADDRESS`; the Compose health check calls its `/healthz` |
| `EDGE_GATEWAY_MAX_CONNECTIONS` | edge gateway | Global accepted-connection bound, `128`–`65536` (default `8192`) |
| `EDGE_GATEWAY_MAX_CONNECTIONS_PER_ADDRESS` | edge gateway | Connections one source address may hold (an IPv6 source counts per /64), `1`–`65536` (default `256`) |
| `EDGE_GATEWAY_IDLE_TIMEOUT_SECONDS` | edge gateway | A relayed connection direction with no byte for this long is closed, `5`–`3600` (default `120`) |
| `EDGE_GATEWAY_HALF_CLOSE_TIMEOUT_SECONDS` | edge gateway | After one side half-closes, the other direction is closed when it is idle this long, `1`–`600` (default `30`) |
| `EDGE_DNS_API_URL` | edge agent | Local PowerDNS API of a DNS node on this host, such as `http://pdns-auth:8081`; empty on a PoP with no DNS node |
| `EDGE_PROBE_SOCKET` | edge agent | Unix socket of the origin health-check worker, `/run/probe/probe.sock`. An empty value makes the worker unavailable. Fleet sets it when worker deployment is enabled and platform policy allows scheduled or manual checks |
| `EDGE_SCANNER_SOCKET` | cells | Unix socket of the upload scanner. Default `/run/clamav/clamd.sock` |
| `EDGE_DNS_API_KEY` | edge agent | The local node's `PDNS_API_KEY`; empty with no DNS node |

## Telemetry and GeoIP

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `CLICKHOUSE_PASSWORD` | telemetry | Password of the ClickHouse administrator `cdnf`. Only the ClickHouse container uses it, for schema and migrations |
| `CLICKHOUSE_INGEST_PASSWORD` | telemetry/edge/DNS | Password of `cdnf_ingest`, the insert-only account Vector uses. It can insert into `edge_events` and `dns_events` and nothing else |
| `CLICKHOUSE_USER` | internal | Account a service logs in to ClickHouse as. Compose fixes `cdnf_reader` for Laravel and `cdnf_ingest` for Vector. Do not set it |
| `CLICKHOUSE_READER_PASSWORD` | control query | Password of `cdnf_reader`, the read-only account Laravel uses, with server-side limits on time, rows, and memory |
| `CLICKHOUSE_ZONES_PASSWORD` | telemetry/control | Password of `cdnf_zones`, the control-plane writer. It can insert into `served_zones` and `assistant_usage_daily`. With it unset, zone and assistant usage publishing are disabled and DNS rollups use one unattributed bucket |
| `CLICKHOUSE_URL` | telemetry/control query | Local `http://clickhouse:8123` or verified external endpoint |
| `CLICKHOUSE_DATABASE` | internal/default | Database queried by Laravel; Compose fixes `cdnf` |
| `GEOIP_DATABASE` | edge runtime | MMDB file path; Compose fixes `/mmdb/GeoLite2-City.mmdb` |
| `PROMETHEUS_URL` | optional control | Default `http://prometheus:9090` |
| `LOKI_URL` | optional control | Default `http://loki:3100`. The health page checks Loki readiness here. |
| `ALERTMANAGER_URL` | optional control | Default `http://alertmanager:9093`. The health page reads the running configuration from it to report whether alerts have a receiver |
| `VECTOR_METRICS_URL` | optional control | Vector metrics probe URL when overridden |
| `MMDB_STALE_HOURS` | optional control | Health threshold; default `48` |
| `MMDB_PROVIDER` | updater | `ipfire` (default, verified with the bundled IPFire public key), `dbip-npm` (verified against the registry's SHA-512), `dbip-jsdelivr`, `dbip-official`, `ip66`, or `generic`. Production accepts a download only when it is verified: `ipfire` and `dbip-npm` verify themselves; other providers need `MMDB_EXPECTED_SHA256` or `MMDB_CHECKSUM_URL`. `generic` needs `MMDB_DOWNLOAD_URL`. IPFire supplies country, continent and ASN for IPv4/IPv6 without credentials. Custom MMDB URLs override either output independently |
| `MMDB_IPFIRE_DOWNLOAD_URL` | updater | Optional mirror of the signed IPFire download. Signature verification always uses the bundled IPFire public key |
| `MMDB_TARGET_FILE` | updater | Default `GeoLite2-City.mmdb` |
| `MMDB_DOWNLOAD_INTERVAL_SECONDS` | updater | Default `86400`, clamped to at least 300 |
| `MMDB_DOWNLOAD_RETRIES` | updater | Default `5` |
| `MMDB_EXPECTED_SHA256` | updater | Lowercase SHA-256 the download must match |
| `MMDB_CHECKSUM_URL` | updater | HTTPS URL of a published SHA-256 (first field of the first line) the download must match |
| `MMDB_REQUIRE_VERIFICATION` | updater | Production sets `true`: a download is activated only after IPFire signature verification, npm package integrity, or a configured checksum. Otherwise the previous database, or the bundled empty fallback on a first start, stays in use |
| `MMDB_DOWNLOAD_URL` | generic provider | HTTPS artifact URL; when set, it overrides the provider's URL |
| `MMDB_DOWNLOAD_HEADER` | generic provider | Optional authorization header; treat as secret |
| `MMDB_ASN_DOWNLOAD_URL`, `MMDB_ASN_EXPECTED_SHA256`, `MMDB_ASN_CHECKSUM_URL` | updater | Optional source and checksum of the autonomous-system database that edge cells use to add an ASN to each event. Blank uses IPFire ASN when `MMDB_PROVIDER=ipfire`. Custom sources require their own checksum in production. Failures retain the previous valid file; only a first-start failure leaves ASN at 0 |

Grafana telemetry variables are:

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `GRAFANA_ADMIN_USER` | telemetry | Initial administrator name; default `admin` |
| `GRAFANA_ADMIN_PASSWORD` | telemetry | High-entropy administrator password; no production default |
| `GRAFANA_BIND` | telemetry | Host bind; default `127.0.0.1:3000` |
| `GRAFANA_COOKIE_SECURE` | HTTPS telemetry | Secure-cookie flag; default `true` |
| `GRAFANA_CLICKHOUSE_PASSWORD` | telemetry | Dedicated read-only ClickHouse password; no default |
| `GRAFANA_CLICKHOUSE_HOST`, `GRAFANA_CLICKHOUSE_PORT` | telemetry | Local `clickhouse:9000` or external query endpoint |
| `GRAFANA_CLICKHOUSE_PROTOCOL`, `GRAFANA_CLICKHOUSE_SECURE` | telemetry | `native`/`false` locally; use provider-supported verified TLS externally |
| `GRAFANA_CLICKHOUSE_USER` | telemetry | Default `cdnf_grafana` |
| `GRAFANA_POSTGRES_PASSWORD` | telemetry | Dedicated read-only PostgreSQL password; no default |
| `GRAFANA_POSTGRES_HOST`, `GRAFANA_POSTGRES_PORT` | telemetry | Local `control-db:5432` or external endpoint |
| `GRAFANA_POSTGRES_DATABASE`, `GRAFANA_POSTGRES_USER` | telemetry | Defaults `cdnf`, `cdnf_grafana` |
| `GRAFANA_POSTGRES_SSLMODE` | telemetry | Default `disable` for embedded private PostgreSQL; set `require` or `verify-full` for external endpoints |
| `GRAFANA_POSTGRES_PROVISION_HOST`, `GRAFANA_POSTGRES_PROVISION_PORT` | local account provisioning | Privileged endpoint; external operators may apply the SQL separately |
| `PROMETHEUS_EDGE_TARGETS_FILE` | telemetry | Private file_sd target file; production default is empty |
| `PROMETHEUS_PROBE_TARGETS_FILE` | telemetry | Generated file_sd targets for the synthetic probes: every PoP and nameserver address, IPv4 and IPv6 |
| `PROMETHEUS_VECTOR_TARGETS_FILE` | telemetry | Generated file_sd targets for the live-counter endpoint of each PoP and DNS collector |
| `VECTOR_METRICS_BIND` | all | Where the collector publishes its live counters; generated bundles use `monitor_ipv4` or `bind_ipv4` |
| `CDNF_TELEMETRY_POP`, `CDNF_TELEMETRY_REGION` | all | The PoP and region the collector stamps on every event it collects. Fleet renders them from the node name and region; the event itself never sets them |
| `PROMETHEUS_LOG_TARGETS_FILE` | telemetry | Private file_sd targets for remote collector metrics; production default is empty |
| `PROMETHEUS_CONTROL_TARGETS_FILE` | telemetry | Generated file_sd targets for authenticated control-plane metrics |
| `PROMETHEUS_NODE_TARGETS_FILE` | telemetry | Generated file_sd targets for node-exporter metrics on every fleet host |
| `PROMETHEUS_DNS_TARGETS_FILE` | telemetry | Generated file_sd targets for DNSdist metrics on DNS hosts |
| `GRAFANA_EXPLORE_URL` | control | Optional deployment fallback for the admin-only Live Logs link. The PostgreSQL-backed **Platform settings → Observability links → Grafana Explore URL** overrides it. Laravel supplies Loki, a safe selector, and a one-hour range when the chosen URL has no query; both empty hides the link |
| `GRAFANA_HOSTNAME` | control/telemetry | Public Grafana hostname in the independently hosted operator DNS zone |
| `GRAFANA_LOKI_URL` | telemetry | Private Grafana-to-Loki endpoint; default `http://loki:3100` |
| `LOKI_RETENTION_PERIOD` | telemetry | Loki retention; production default `336h` |
| `LOKI_MAX_QUERY_LENGTH` | telemetry | Maximum query range; production default `744h`, so a dashboard set to 30 days can query logs. Retention stays `LOKI_RETENTION_PERIOD` |
| `LOKI_ENDPOINT` | logs | Collector push endpoint; use the source-restricted HTTPS telemetry gateway off-host |
| `LOG_ROLE` | logs | Stable host role: `control`, `dns`, `edge`, or `telemetry` |
| `LOG_HOST` | logs | Stable deployment host name |
| `LOG_COLLECTOR_ID` | logs | Globally unique stable collector identity |
| `LOG_AUTH_TOKEN` | logs | Secret bearer credential used by the per-host Vector collector when pushing to the source-restricted Loki gateway |
| `LOG_BUFFER_BYTES` | logs | Per-host disk-buffer bytes; production default `2147483648` |
| `LOG_METRICS_BIND` | logs | Host metrics publication; generated bundles use `monitor_ipv4` or the local `bind_ipv4`, never an advertised NAT-only address |
| `LOG_SOURCE_IPV4_ALLOWLIST` | telemetry gateway | Exact non-edge host sources allowed to push logs. Read from `generated/allowlists/`, written by Fleet or by `scripts/write-allowlists.sh`; see [Manual Compose](../deployment/manual-compose.md). |

Vector logs in as `cdnf_ingest` with `CLICKHOUSE_INGEST_PASSWORD`. A
compromised edge or DNS node can therefore write events but cannot read or drop
telemetry. There is one ingest password per fleet, not one per node.

`MMDB_DIR` is an internal override of the updater's output directory. Its default
is `/mmdb`.

### Moving an existing ClickHouse volume to the split accounts

A new volume gets the accounts and the rollup views from the shipped schema. An
existing volume needs two steps, both run once as the `cdnf` administrator:

1. Restart ClickHouse with `CLICKHOUSE_INGEST_PASSWORD`,
   `CLICKHOUSE_READER_PASSWORD`, and `CLICKHOUSE_ZONES_PASSWORD` set and
   `docker/clickhouse/users.d/telemetry.xml` mounted, as in `compose.prod.yml`.
   This creates `cdnf_ingest`, `cdnf_reader`, `cdnf_zones`, and the internal
   dictionary account.
2. Run `docker/clickhouse/migrations/2026_10_30_materialized_view_definer.sql`.
   Until then the insert-only account cannot update the hourly and daily rollup
   views, and Vector logs `Not enough privileges` and keeps events in its disk
   buffer.

Then point Vector and Laravel at the new accounts. The old shared login stays
valid for the administrator only.

Laravel containers fix `LOG_CHANNEL=stderr`, `LOG_STACK=stderr`, and the
allowlisting JSON formatter. Changing these back to a private file would bypass
the supported host collector.

## Images and host publication

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `CDNF_RELEASE` | every production host | Exact commit SHA or exact release tag |
| `CDNF_CORE_IMAGE` | production control/edge support | Immutable core image reference from the release manifest |
| `CDNF_WEB_IMAGE` | production control | Immutable web image reference from the release manifest |
| `CDNF_EDGE_CONTROL_IMAGE` | production control | Immutable edge-control ingress image reference from the release manifest |
| `CDNF_EDGE_RUNTIME_IMAGE` | production edge | Immutable OpenResty runtime image reference from the release manifest |
| `CDNF_UPLOAD_SCANNER_IMAGE` | production edge | Upload scanner image set by a component update. Default: the ClamAV image pinned in `compose.prod.yml` |
| `CDNF_EDGE_AGENT_IMAGE` | production edge | Immutable edge-agent image reference from the release manifest |
| `CDNF_EDGE_GATEWAY_IMAGE` | production edge | Immutable edge-gateway image reference from the release manifest |
| `CDNF_MMDB_UPDATER_IMAGE` | production hosts using GeoIP | Immutable MMDB updater image reference from the release manifest |
| `HOST_BIND_IPV4` | generated multi-host bundle | Local listener address; default `0.0.0.0`, independent of public/NAT DNS addresses |
| `HOST_BIND_IPV6` | generated dual-stack bundle | Local IPv6 listener; default `::`; publish only after end-to-end IPv6 qualification |
| `EDGE_RUNTIME_TLS_CERTIFICATE` | edge | Bootstrap listener certificate path |
| `EDGE_RUNTIME_TLS_PRIVATE_KEY` | edge | Bootstrap listener key path on host tmpfs; production cells reject disk-backed paths |
| `EDGE_STATE_ENCRYPTION_KEY_FILE` | edge agent | Host tmpfs path containing 32 random bytes as 64 hex characters; restores encrypted last-valid edge state without control-plane access |

## Edge control and identity

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `EDGE_CONTROL_URL` | edge agent | Public mutual-TLS control URL |
| `EDGE_CONTROL_ADDRESSES` | edge agent | Optional comma-separated seed of at most two control IP addresses, dialed in order under the `EDGE_CONTROL_URL` hostname. Control's signed address list replaces it. Empty uses the hostname's DNS answer |
| `CONTROL_NODE_NAME` | control, two-node only | This node's name as recorded in `control_plane_state.active_node`; empty on a single node |
| `CONTROL_PEER_ADDRESSES` | control, two-node only | The other control node's public addresses, asked for `/control-state` under the control hostname before this node starts; empty on a single node |
| `CONTROL_REPLICATION_BIND` | control, two-node only | This node's private address that publishes PostgreSQL (5432, 5433) and Valkey (6379) replication |
| `EDGE_CONTROL_BIND` | control | Listener publication, default `0.0.0.0:8443` |
| `EDGE_CONTROL_SERVER_CERTIFICATE` | control | Edge-control server certificate path |
| `EDGE_CONTROL_SERVER_PRIVATE_KEY` | control | Edge-control private key path |
| `EDGE_CONTROL_CA_CERTIFICATE` | edge agent | Server trust anchor |
| `EDGE_IDENTITY_CA_CERTIFICATE` | control/edge-control | Client identity CA certificate |
| `EDGE_IDENTITY_CA_PRIVATE_KEY` | core | Restricted worker-readable CA key |
| `EDGE_IDENTITY_CA_PRIVATE_KEY_PASSPHRASE` | optional core | CA-key passphrase |
| `EDGE_STATUS_TOKEN` | edge host | Separate agent-to-cell control token |
| `EDGE_ID` | first enrollment | Administrator-created edge UUID |
| `EDGE_BOOTSTRAP_TOKEN` | first enrollment | One-time secret; spent after successful identity issuance |

The edge-agent binary also accepts these internal variables:

| Variable | Default | Purpose |
| --- | --- | --- |
| `EDGE_STATE_DIR` | `/var/lib/cdnfoundry/agent` | Persistent identity, state, controls, acknowledgements |
| `EDGE_RUNTIME_DIR` | required | Active and previous compiled runtime directories |
| `EDGE_CELL_STATUS_URLS` | empty | Comma-separated internal cell endpoints |
| `EDGE_CELL_ASSIGNMENTS` | `{}` | JSON object mapping at most 32 stable `cell-NN` names to a pool name or an empty unassigned value |
| `EDGE_RUNTIME_VERSIONS` | `{}` | JSON object containing the four immutable gateway, agent, normal-cell, and WAF-cell image digests reported after a fixed installer upgrade |
| `EDGE_ONCE` | `false` | Run one sync cycle for diagnostics |

Production fixes `EDGE_CELL_ASSIGNMENTS` to eight stable slots. The OpenResty container receives `EDGE_CELL_NAME`, `EDGE_RUNTIME_FILE`, and
`EDGE_STATUS_TOKEN` from Compose. These describe a cell and are not customer
settings.

## Development-only environment

`.env.dev` supports:

| Variable | Purpose |
| --- | --- |
| `CDNF_DEV_EDGE_A_ID`, `CDNF_DEV_EDGE_B_ID` | Created edge UUIDs |
| `CDNF_DEV_EDGE_A_BOOTSTRAP_TOKEN`, `CDNF_DEV_EDGE_B_BOOTSTRAP_TOKEN` | One-time tokens |
| `CDNF_DEV_EDGE_STATUS_TOKEN` | Shared development agent/cell token |
| `CDNF_DEV_EDGE_CONTROL_BIND` | Optional host override for port 9443 |
| `POWERADMIN_ADMIN_USERNAME` | PowerAdmin diagnostic login; default `admin` |
| `POWERADMIN_ADMIN_PASSWORD` | PowerAdmin diagnostic password; development-only default |

The development Compose file contains public test credentials. Never copy them
to production.

## Documentation build

| Variable | Default | Purpose |
| --- | --- | --- |
| `DOCS_SITE_URL` | `https://cdnfoundry.github.io/CDNFoundry` | Canonical and sitemap origin |
| `DOCS_BASE` | `/CDNFoundry/` | VitePress deployment base path |

Set both when deploying the static site under a different origin or path.

## Laravel framework variables

The application retains conventional Laravel configuration keys in
`core/config/`: `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL`,
`APP_LOCALE`, `APP_FALLBACK_LOCALE`, `APP_FAKER_LOCALE`, `APP_PREVIOUS_KEYS`,
`APP_MAINTENANCE_DRIVER`, and `APP_MAINTENANCE_STORE`.

Database drivers additionally accept `DB_CONNECTION`, `DB_URL`, `DB_HOST`,
`DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_SOCKET`,
`DB_CHARSET`, `DB_COLLATION`, `DB_FOREIGN_KEYS`, `DB_ENCRYPT`,
`DB_TRUST_SERVER_CERTIFICATE`, `DB_CONNECT_TIMEOUT`, `MYSQL_ATTR_SSL_CA`, and
the documented `DB_SSLMODE`.

Cache, queue, Redis, and session drivers accept their standard keys:
`CACHE_STORE`, `CACHE_PREFIX`, `DB_CACHE_CONNECTION`, `DB_CACHE_TABLE`,
`DB_CACHE_LOCK_CONNECTION`, `DB_CACHE_LOCK_TABLE`, `DYNAMODB_CACHE_TABLE`,
`DYNAMODB_ENDPOINT`, `MEMCACHED_HOST`, `MEMCACHED_PORT`,
`MEMCACHED_USERNAME`, `MEMCACHED_PASSWORD`, `MEMCACHED_PERSISTENT_ID`,
`QUEUE_CONNECTION`, `QUEUE_FAILED_DRIVER`, `DB_QUEUE_CONNECTION`,
`DB_QUEUE_TABLE`, `DB_QUEUE`, `DB_QUEUE_RETRY_AFTER`, `BEANSTALKD_QUEUE_HOST`,
`BEANSTALKD_QUEUE`, `BEANSTALKD_QUEUE_RETRY_AFTER`, `SQS_PREFIX`, `SQS_QUEUE`,
`SQS_SUFFIX`, `REDIS_CLIENT`, `REDIS_URL`, `REDIS_HOST`, `REDIS_USERNAME`,
`REDIS_PASSWORD`, `REDIS_PORT`, `REDIS_DB`, `REDIS_CACHE_DB`, `REDIS_PREFIX`,
`REDIS_PERSISTENT`, `REDIS_CLUSTER`, `REDIS_MAX_RETRIES`,
`REDIS_BACKOFF_ALGORITHM`, `REDIS_BACKOFF_BASE`, `REDIS_BACKOFF_CAP`,
`REDIS_CONNECT_TIMEOUT`, `REDIS_READ_TIMEOUT`, `REDIS_QUEUE_CONNECTION`,
`REDIS_QUEUE`, `REDIS_QUEUE_RETRY_AFTER`, `REDIS_CACHE_CONNECTION`,
`REDIS_CACHE_LOCK_CONNECTION`, `SESSION_DRIVER`, `SESSION_LIFETIME`,
`SESSION_EXPIRE_ON_CLOSE`, `SESSION_ENCRYPT`, `SESSION_PATH`,
`SESSION_DOMAIN`, `SESSION_SECURE_COOKIE`, `SESSION_HTTP_ONLY`,
`SESSION_SAME_SITE`, `SESSION_PARTITIONED_COOKIE`, `SESSION_CONNECTION`,
`SESSION_TABLE`, and `SESSION_STORE`.

Mail/logging/storage/auth integrations retain the keys declared in their
Laravel config files: `FILESYSTEM_DISK`, `CACHE_STORAGE_DISK`,
`CACHE_STORAGE_PATH`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`,
`AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_URL`, `AWS_ENDPOINT`,
`AWS_USE_PATH_STYLE_ENDPOINT`, `MAIL_MAILER`, `MAIL_URL`, `MAIL_HOST`,
`MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME`,
`MAIL_SENDMAIL_PATH`, `MAIL_EHLO_DOMAIN`, `MAIL_FROM_ADDRESS`,
`MAIL_FROM_NAME`, `MAIL_LOG_CHANNEL`, `POSTMARK_API_KEY`,
`POSTMARK_MESSAGE_STREAM_ID`, `RESEND_API_KEY`, `SLACK_BOT_USER_OAUTH_TOKEN`,
`SLACK_BOT_USER_DEFAULT_CHANNEL`, `LOG_CHANNEL`, `LOG_STACK`, `LOG_LEVEL`,
`LOG_DAILY_DAYS`, `LOG_DEPRECATIONS_CHANNEL`, `LOG_DEPRECATIONS_TRACE`,
`LOG_STDERR_FORMATTER`, `LOG_SYSLOG_FACILITY`, `PAPERTRAIL_URL`,
`PAPERTRAIL_PORT`, `LOG_PAPERTRAIL_HANDLER`, `LOG_SLACK_WEBHOOK_URL`,
`LOG_SLACK_USERNAME`, `LOG_SLACK_EMOJI`, `AUTH_GUARD`, `AUTH_MODEL`,
`AUTH_PASSWORD_BROKER`, `AUTH_PASSWORD_RESET_TOKEN_TABLE`,
`AUTH_PASSWORD_TIMEOUT`, `SANCTUM_STATEFUL_DOMAINS`, and
`SANCTUM_TOKEN_PREFIX`.

Horizon accepts `HORIZON_NAME`, `HORIZON_DOMAIN`, and `HORIZON_PATH`. Production
Compose intentionally fixes the supported drivers and does not expose most
framework alternatives in `.env.prod.example`.

## Origin-probe qualification fixtures

These variables are set automatically by the non-browser test harness and its
child process; they are not deployment settings.

| Variable | Scope | Meaning |
| --- | --- | --- |
| `CDNF_QUALIFY_IPV6` | `tests/e2e/origin_probes.py` | Requires an isolated private IPv6 interface; a missing interface fails qualification |
| `CDNF_PROBE_FIXTURE` | Go test child process | Synthetic origin-task JSON for trusted TLS verification in a fresh process |

## Isolated purge protocol qualification

`CDNF_TEST_CELL_URL` and `CDNF_TEST_CELL_TOKEN_FILE` are test-only inputs for
`TestFullCachePurgeAgainstRunningCell`. The Python protocol runner supplies an
isolated loopback cell endpoint and a temporary synthetic token file. Never point
this fixture at a staging or production cell. These are not deployment settings.

## Other keys

| Variable | Required | Meaning and default |
| --- | --- | --- |
| `REDIS_QUEUE_RETRY_AFTER` | control | Seconds before a queued job that is still reserved is delivered again; default `3900`. It must stay above every Horizon worker timeout and every job `$timeout`. The longest is the control backup at 3700 seconds. A lower value delivers a running job a second time. `make config-check` runs `QueueTimingContractTest` to enforce this. When a worker dies without cleanup, the job is redelivered after this interval, and the scheduled repair jobs cover the gap |
| `ALERT_RECEIVER_URL` | host running Alertmanager | Optional. Where Alertmanager posts alerts; default `http://web:8080/internal/alertmanager` on the control network. Set it only for a dedicated monitoring host |
| `NOTIFIER_TEST_PROVIDER_URL` | development only | Replaces the Telegram, Discord, and Slack hosts with a fake receiver. It is ignored in production |
| `LOG_PUSH_TEST_CA_FILE` | development only | A CA file that lets the log pusher trust a fake receiver's private certificate in qualification. It is ignored in production |
| `EDGE_NETWORK_SUBNET` | edge | Subnet of the private edge network. Compose requires it |
| `EDGE_PROXY_PROTOCOL_TRUSTED_CIDRS` | cells | Networks whose PROXY protocol headers a cell honors. Production Compose sets it from `EDGE_NETWORK_SUBNET` |
| `EDGE_USAGE_COUNTERS_DISABLED` | cells | `true` stops a cell counting usage. The cell keeps serving and reports no generation. Production Compose passes it to every cell and defaults it to `false` |
| `EDGE_CELL_CPUS` | cells | CPU limit of each cell in production Compose. Default `1`. Use whole numbers: each CPU adds one nginx worker, up to eight, and a fraction only adds pauses. See [Hardware requirements](../operations/hardware-requirements.md) |
| `EDGE_CELL_MEMORY` | cells | Memory limit of each cell in production Compose. Default `512m` |
| `EDGE_CACHE_MAX_SIZE` | cells | Disk that the four cache areas of each cell share, for example `200g`, from `1g` to `64t`. Unset keeps the default sizes (13.25 GiB in all). A cell with an invalid value does not start. See [Limits](limits.md#standard-cell-resources) |
| `EDGE_AGENT_CPUS` | edge agent | CPU limit of the edge agent in production Compose. Default `1` |
| `EDGE_AGENT_MEMORY` | edge agent | Memory limit of the edge agent in production Compose. Default `1g` |
| `EDGE_GATEWAY_CPUS` | edge gateway | CPU limit of the edge gateway in production Compose. Default `2` |
| `EDGE_GATEWAY_MEMORY` | edge gateway | Memory limit of the edge gateway in production Compose. Default `1g`. Keep at least 80 KiB per connection allowed by `GATEWAY_MAX_CONNECTIONS` |
| `UPLOAD_SCANNER_MEMORY` | `upload-scanner` | Memory limit of the upload scanner. Default `3g`; the signature database alone needs about 1 GiB |
| `UPLOAD_SCANNER_CPUS` | `upload-scanner` | CPU limit of the upload scanner. Default `1` |
| `EDGE_IPV6_RATE_PREFIX` | cells | How many leading bits of an IPv6 client address a cell counts a client under, from 32 to 128. Default `64`, the same grouping the gateway uses for connection slots. A value outside the range is logged and the default applies |
| `EDGE_IPV6_EXACT_CIDRS` | cells | Comma-separated IPv6 networks (at most 64) whose clients are counted per full address, for networks that put many unrelated users behind one prefix. Default empty |
| `EDGE_CHALLENGE_BITS` | cells | Difficulty of the browser challenge's proof of work in leading zero bits, from 12 (a few thousand hashes) to 24 (millions, noticeable on a phone). Default `16`. A value outside the range is logged and the default applies. See `EDGE_CHALLENGE_MAX_BITS` for what is asked of a client that shows signs of abuse |
| `EDGE_ACCESS_LOG_STDOUT` | cells | `true` also writes every access-log line to the container log (buffered, flushed each second), for qualification and diagnosis. Default `false`: Vector is the only destination. The copy cost dockerd about half a core at 4,600 requests per second on one cell, and the operational log collector parsed every line only to drop it. A cell that cannot resolve Vector at startup writes the copy whatever this setting says |
| `EDGE_CHALLENGE_MAX_BITS` | cells | The highest difficulty the challenge asks for when a client or domain shows signs of abuse, from the base difficulty to 24. Default `17`, or `EDGE_CHALLENGE_BITS` when that is higher. At 17 bits one worker on a CPU six times slower than a desktop solves the check in about 2 seconds at the 95th percentile; each extra bit doubles that. A value below the base or above 24 is logged and the default applies |
| `EDGE_CHALLENGE_BIND_USER_AGENT` | cells | `true` also binds a challenge token to the visitor's User-Agent, so a changed browser string asks for the challenge again. Default `false`: the token follows the client key |
| `EDGE_CHALLENGE_TOKEN_REQUESTS_PER_MINUTE` | cells | The most requests one challenge token may make in a minute on one cell, from 30 to 100000. Default `600`. Past it the token gets 429 with `Retry-After` and the reason `challenge_token_limited`. A value outside the range is logged and the default applies |

### Cached IP data and custom MMDB sources

The default updater downloads [IPFire Location](https://www.ipfire.org/location/), verifies its
signature against the bundled IPFire public key, and converts it locally with MaxMind's MMDB
writer. No account, API key or request-time API is used. Checks run every 86,400 seconds.

The shared `mmdb` volume caches the signed native `IPFire.db` and complete MMDB records for
IPv4/IPv6 country, continent, ASN, organization and anycast, satellite, anonymous-proxy and
hostile-network flags. The data is attributed to IPFire and licensed
[CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/); derived MMDBs retain this
attribution in their metadata. Network flags are cached information and do not automatically
create blocking rules. Current telemetry stores country, continent and ASN, not the extra flags.

The runtime filenames remain `GeoLite2-City.mmdb` and `GeoLite2-ASN.mmdb`. IPFire supplies
country and continent but no city coordinates or timezones; the City filename is a runtime path,
not a claim that those fields exist. Set `MMDB_PROVIDER=dbip-npm` for DB-IP City, or `generic`
with `MMDB_DOWNLOAD_URL` for an operator-supplied MMDB. `MMDB_DOWNLOAD_HEADER` supports
an authenticated download, including an API key. This header is never sent to the default IPFire
source. Production custom downloads require `MMDB_EXPECTED_SHA256` or `MMDB_CHECKSUM_URL`.
A checksum may cover the downloaded archive or the enclosed MMDB, so vendor archive checksums work;
ASN overrides use the corresponding `MMDB_ASN_*` settings. Custom overrides can also be used
independently with `MMDB_PROVIDER=ipfire`.

Candidates must pass real IPv4/IPv6 MMDB lookups before atomic activation. Invalid signatures,
older signed native databases, malformed data, checksum failures and provider outages preserve
the previous files. On first start, empty bundled fallbacks are installed before downloading, so DNS can serve default
answers immediately during an outage. Conversion is bounded to four million networks, 256 MiB files, a 600-second conversion
limit, one CPU and a 1 GiB container. A pinned public key is updated only through a reviewed image release.
The bundled key comes from
the official libloc 0.9.20 release; its SHA-256 is
`c9b397a24e93db4ff71044011d836d6b74b5432aa4076c80c8b6df9d8494ba41`.

Unchanged signed input reuses a checksum-verified conversion cache tied to the converter version.
Per-file `.revision`, `.last-update` and `.fallback` sidecars identify active content, successful
checks and first-start degradation. ASN success never clears City's fallback marker or advances
its freshness timestamp. Edge workers reopen changed MMDBs within 30 seconds without restarting
and keep the previous handle on failure. PowerDNS retains its existing City-file reload mechanism.
