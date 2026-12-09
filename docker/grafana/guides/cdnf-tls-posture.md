<!-- The written guide for the cdnf-tls-posture dashboard. scripts/ci/generate_grafana_reference.py merges it into docs/reference/grafana/. -->

## Purpose

TLS health: handshake failures by reason and protocol, the protocol and cipher mix, certificates by expiry, and managed certificate (ACME) order failures.

## Reader

The SOC and platform administrators.

## Questions

- How many TLS handshakes fail, and why?
- Which TLS versions and ciphers do clients use?
- Which certificates expire soon?
- Did managed certificate orders fail, and with what error?

## Empty panels

The handshake failure charts always cover the last 24 hours. **Protocol mix** and **Cipher mix** use the hourly rollup. **Expiring in 14 days** shows `0` when nothing expires soon. **ACME fail** and **Slowest issuance** are Prometheus gauges; **Not reporting** means the control plane is not scraped. **Recent ACME failures** with **No data** is the healthy case.

## Investigate

**Observation:** **Expiring in 14 days** shows 1 and **ACME fail** shows 1.

1. **Certificates by expiry** names the domain and the expiry date.
2. **Recent ACME failures** shows the order error, for example a failed DNS-01 validation.
3. Open the domain in the admin panel and read the **TLS** section of its **Overview** tab: **Managed order** and **ACME failure** show the same error.
4. Fix the cause (usually delegation) and choose **Renew** in the TLS section's menu. Follow the [ACME failure runbook](../../operations/runbooks.md#acme-failure).

**Conclusion it supports:** the edge keeps serving the current certificate until it expires; a failed renewal is urgent only as the expiry approaches.
