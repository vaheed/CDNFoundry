---
title: Security and compliance evidence
description: How CDNFoundry controls map to SOC 2 and ISO 27001, what evidence each one has, and which parts the operator owns.
---

# Security and compliance evidence

Use this page when your auditor, security team, or customer asks how CDNFoundry
supports your SOC 2, ISO 27001, or GDPR programme. It lists each control the
product gives you, where the evidence is, and what your own team still has to do.

SOC 2 and ISO 27001 certify an organisation, not a piece of software. When you run
CDNFoundry, it becomes part of your own scope. Your auditor checks how you
operate it. This page gives them what they need about the software.

## Shared responsibility

| CDNFoundry provides | You provide |
| --- | --- |
| Access control, two-step sign-in, scoped API tokens, and an audit log | Named accounts, access reviews, and removing departed users |
| Encryption of private keys and credentials in the database | Safe storage of `APP_KEY`, signing keys, and the backup password |
| Scheduled, checked backups with retention | A storage location, restore tests, and a recovery plan |
| Signed, scanned images with SBOMs and provenance | Verifying releases before you deploy them |
| Telemetry redaction and bounded retention | Retention periods that match your own policy |
| A private vulnerability reporting channel and security releases | Applying security releases on time |

Hosts, networks, physical security, and the hosting provider stay with you. See
[Deployment hardening](hardening.md).

## Control mapping

The control IDs refer to the SOC 2 Trust Services Criteria (2017, revised 2022) and to ISO/IEC 27001:2022 Annex A.
Check them against the standard your auditor uses.

| Area | SOC 2 | ISO 27001 | What CDNFoundry does | Evidence |
| --- | --- | --- | --- | --- |
| Access control | CC6.1, CC6.3 | 5.15, 5.18, 8.3 | Administrators and domain users are separate roles. A domain user sees only assigned domains. Browser sessions and API tokens go through the same policies. | [Security model](index.md#who-can-do-what), [Users and access](../guides/users-and-access.md) |
| Authentication | CC6.1, CC6.2 | 5.17, 8.5 | Passwords need at least 12 characters with mixed case and a number. Administrators can enrol two-step sign-in with an authenticator app. Sign-in attempts are limited per account and per address. | [Two-step sign-in](../guides/users-and-access.md#two-step-sign-in-for-administrators) |
| API credentials | CC6.1, CC6.6 | 5.17, 8.5 | Each token has an ability (`read`, `dns`, or `purge`) and a domain scope. Tokens expire after 90 days by default and at most 365. Only a hash is stored, and the token is shown once. | [API tokens](../guides/users-and-access.md#api-tokens) |
| Audit logging | CC7.2, CC7.3 | 8.15, 8.16 | Every sign-in, change, and administrator action is recorded with actor, action, subject, and IP address. The log is read-only in the panel. Records are kept for `audit_retention_days`, 365 days by default. | [Audit logs](../handbook/admin/security-and-access.md#audit-logs), [Platform settings](../reference/platform-settings.md) |
| Encryption at rest | CC6.1, CC6.7 | 8.24 | TLS private keys, ACME account keys, DNS API keys, TSIG secrets, two-step secrets, and recovery codes are encrypted with the application key. An edge receives a TLS key sealed to its own identity. | [Private keys](index.md#private-keys) |
| Encryption in transit | CC6.7 | 8.20, 8.24 | Edge agents use short-lived mutual TLS client certificates. Internal services stay on private networks. | [Security model](index.md) |
| Change management | CC8.1 | 8.32 | Every runtime change is written as desired state with a revision, then applied by a background job that validates it and keeps the previous valid state if it fails. Fleet deploys only signed, digest-pinned releases. | [Fleet rollouts](../operations/fleet-rollouts.md) |
| Software supply chain | CC8.1, CC9.2 | 5.19, 5.21, 8.30 | CI signs every image, attaches an SPDX SBOM and SLSA provenance, and scans it. Upstream images are pinned by digest. Dependency updates are automated. | [Software supply-chain verification](../operations/software-supply-chain.md) |
| Vulnerability management | CC7.1 | 8.8 | Reports go through private GitHub Security Advisories. Fixes ship as signed security releases. The project holds the OpenSSF Best Practices passing badge and publishes an OpenSSF Scorecard result. | [Report a vulnerability](reporting.md), [Security updates](../operations/security-updates.md) |
| Monitoring and alerting | CC7.2 | 8.16 | Prometheus alerts cover service health, backups, certificates, and the telemetry pipeline. Grafana shows access and audit activity. | [Alerts](../reference/alerts.md), [Monitoring](../operations/monitoring.md) |
| Backup and recovery | A1.2, A1.3 | 8.13, 5.30 | The scheduler keeps 14 daily, 8 weekly, and 6 monthly snapshots and checks repository integrity every week. An alert fires when the newest verified backup is too old. | [Backup and recovery](../operations/backup-and-recovery.md) |
| Hardening | CC6.6, CC6.8 | 8.9, 8.20 | Containers drop all capabilities, set `no-new-privileges`, and have memory limits. A CI policy check rejects privileged services and Docker socket mounts. | [Deployment hardening](hardening.md#containers-and-images) |
| Incident response | CC7.4, CC7.5 | 5.24, 5.26 | Runbooks and emergency mode give a documented response path. | [Incident response](../guides/incident-response.md), [Runbooks](../operations/runbooks.md) |

## Personal data and GDPR

CDNFoundry runs on your servers, so you are the controller of the data it
processes. Telemetry leaves your fleet only through a destination you turn on, such
as a log push destination or the panel assistant's model provider. See
[What leaves the platform](../guides/assistant.md#data).

- **Minimisation.** Vector removes authorization headers, cookies, and request
  bodies from telemetry. Edge events also lose the query string and the referrer.
  See [Telemetry schema](../reference/telemetry-schema.md).
- **Retention.** Security events are kept for `security_event_retention_days`, 30
  days by default. Telemetry retention is set in ClickHouse. Audit records follow
  `audit_retention_days`. See [Platform settings](../reference/platform-settings.md).
- **Access.** Domain users see only the logs and analytics of their own domains.

Client IP addresses in logs and analytics are personal data in most cases. Record
them in your records of processing and set retention to match your policy.

## Independent review

An independent security review has a published scope and evidence pack. See
[External security review scope](../operations/external-security-review-scope.md).
When the review is done, its report and the list of fixes will be linked here.

CDNFoundry holds the OpenSSF Best Practices **passing** badge. The answers and
evidence for each criterion are public at
[bestpractices.dev](https://www.bestpractices.dev/projects/18072).

The OpenSSF Scorecard result for the repository is public at
[scorecard.dev](https://scorecard.dev/viewer/?uri=github.com/CDNFoundry/CDNFoundry).
A workflow updates it every week and after each merge to `main`.

## Support and accountability

The CDNFoundry team offers paid support, including help with security questions
from your auditor. See [Get help](https://github.com/CDNFoundry/CDNFoundry/blob/main/SUPPORT.md).

## Check that it worked

Give your auditor this page and the linked evidence. For each row, they should be
able to open the linked page and see the control described, and you should be able
to show it on your own deployment: for example, the **Audit logs** page, a backup
in the **Backups** health component, or a verified image signature.
