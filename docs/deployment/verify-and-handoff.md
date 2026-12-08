---
title: Verify and hand over
description: One checklist for every installation method that separates healthy processes from a fleet that is ready for customers.
---

# Verify and hand over

Run this after any installation: guided Fleet, manual bundles, or manual Compose.
Healthy containers are the first check, not the last. A fleet is ready for
customers when DNS answers from both PoPs, HTTPS works from outside, caching
works, alerts reach someone, and a restore has been tried.

**Role:** the operator with host access and a platform administrator.
**You need:** a test domain that is not the platform domain, delegated to the
platform and **Active** ([First domain](../getting-started/first-domain.md)), one
proxied hostname with an origin you own, and a machine outside your platform
networks to test from.

## 1. Processes are healthy {#process-health}

```sh
curl --fail https://control.ops.example.com/api/health
curl --fail https://control.ops.example.com/api/ready
```

Then check every host: with Fleet, `./scripts/cdnfoundry-fleet watch --once` or
**Run check of the whole stack** in Fleet web; without Fleet,
`docker compose --env-file .env.prod ps` on each host.

**Expected result:** both URLs answer, long-running services are healthy, both
edges show fresh heartbeats under **Infrastructure → Edges**, and
**Operate → Operations** shows no
[unresolved failures](../concepts/revisions-and-operations.md#failed-operations).

**If it fails:** [Troubleshoot by symptom](../troubleshooting/by-symptom.md).

## 2. DNS answers from both PoPs {#dns}

From the outside machine, ask each DNS host by its address, over UDP and TCP.

```sh
for server in DNS_ADDRESS_1 DNS_ADDRESS_2; do
  dig +norecurse @"$server" test-domain.example SOA +short
  dig +norecurse +tcp @"$server" test-domain.example SOA +short
  dig +norecurse @"$server" www.test-domain.example A +short
done
dig test-domain.example NS +trace
```

**Expected result:** every query is answered, both hosts give the same SOA serial,
the proxied name returns edge service addresses, and the trace ends at your
nameservers. Repeat with `AAAA` if you publish IPv6.

**If it fails:** check delegation and glue at the registrar, then port 53 on both
protocols, then [DNS troubleshooting](../troubleshooting/dns.md).

## 3. HTTPS works from outside, through each PoP {#https}

```sh
for edge in EDGE_ADDRESS_1 EDGE_ADDRESS_2; do
  curl --fail -sS -o /dev/null -D - \
    --resolve www.test-domain.example:443:"$edge" https://www.test-domain.example/
done
```

**Expected result:** each edge answers with your origin's status and no
certificate warning. `--resolve` picks the PoP; certificate verification stays on.

**If it fails:** check the certificate status on the domain page, the edge's
acknowledged revision, and the origin. Never add `-k`.

## 4. Caching works {#cache}

Use a static file that you know is cacheable: your origin sends
`Cache-Control: public, max-age=300` for it, and the request carries no cookie.
Request it three times through one edge, within a minute.

```sh
for attempt in 1 2 3; do
  curl -sS -o /dev/null -D - --resolve www.test-domain.example:443:EDGE_ADDRESS_1 \
    https://www.test-domain.example/cache-test.css | grep -i cdnf-cache-status
done
```

**Expected result:** `MISS` first and `HIT` by the third request. By default an
object is stored on its second request. If you changed the public header prefix,
look for your header name.

**If it fails:** `BYPASS` on every request means the response or the request is not
cacheable, or caching or admission is turned down. See [Cache and purge](../guides/cache.md).
Then [purge the URL](../guides/cache.md) and confirm the next request is a `MISS`.

## 5. Before customer traffic {#cutover}

Do these while the fleet carries only test traffic.

| Check | How | Pass when |
| --- | --- | --- |
| Alerts reach a person | Add a platform channel and choose **Send test** ([Notifications](../guides/notifications.md)); check [alert delivery](../operations/monitoring.md#alert-delivery) | The test message arrives, and `Watchdog` is firing |
| A restore works | Take an off-host backup and [restore it](../operations/backup-and-recovery.md#restore-preflight) on an isolated host | The restored panel opens and a domain can be reconciled |
| Recovery keys are stored | Application and signing keys, certificate authority keys, backup password, Fleet vault and passphrase | A second person can find them |
| One PoP can fail | Stop one PoP in a maintenance window | DNS and HTTPS still answer, and you recorded how long it took |
| Your own qualification | [Production qualification](../operations/production-qualification.md) | The decision is recorded |

## 6. Hand over {#handover}

1. Create named administrator accounts and remove or disable bootstrap ones you
   do not need. See [Users and access](../guides/users-and-access.md).
2. Restrict the administrator panel to your
   [management networks](../operations/fleet-engine.md).
3. Tell the on-call person where the [alert reference](../reference/alerts.md),
   [runbooks](../operations/runbooks.md), and this page are.
4. Write down the release you installed and the previous one you would
   [roll back](upgrade.md#rollback) to.

**Undo:** the checks change nothing except the test purge and the PoP you stopped.
Start that PoP again and wait for a fresh heartbeat. Disable or delete the test
domain when you no longer need it.
