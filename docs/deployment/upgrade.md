---
title: Upgrade and rollback
description: Upgrade a running CDNFoundry fleet to a new release with Fleet or by hand, in a safe order with a backup first, and know when to roll back or restore.
---

# Upgrade and rollback

This page shows how to move a running fleet to a new release, check it, and go back if needed.

**Role:** the operator who holds the Fleet vault, or root on each host.

**You need:** a working fleet, your checkout on the target release tag (`git fetch --tags && git checkout vX.Y.Z`), and a verified off-host backup.

::: danger Compatibility with installations before 2.x
There is no in-place upgrade from 1.x or 0.x. Install a fresh 2.x fleet using the
[production quick start](production-quick-start.md). Do not point 2.x images at
a legacy database or volumes. The [v2.0.0 release notes](../operations/releases/v2.0.0.md)
record the original compatibility boundary. This page covers updates within 2.x.
:::

::: danger Keep durable state
Never remove named volumes. Never regenerate encryption keys or certificate authority keys. Never run a destructive database refresh. Roll images back only when no incompatible migration ran.
:::

## Before the change

1. Pin the current and the target immutable image references. Verify the target [release evidence](../operations/software-supply-chain.md#verify-a-release).
2. Create an encrypted off-host control backup and verify that it restores.
3. Keep copies of `.env.prod`, `APP_KEY`, the artifact signing key, both private certificate authority keys, the listener identities, the Restic password, and any custom TLS material you hold outside CDNFoundry. Recovery needs all of them, not only PostgreSQL.
4. Validate the target Compose file and every generated node bundle.
5. Read the release's migrations. Changes to fields used by both versions must be expand-then-contract. Laravel and PowerDNS migrations are separate and explicit.

**Check:** you can name the backup snapshot and the previous release you would return to.

## Order

The order preserves serving capacity. Running edge and DNS runtimes retain
their last valid configuration when a replacement fails validation. Host or
network loss and expired certificates can still interrupt service; keep enough
healthy targets available while changing one host at a time.

**Fleet** decides the order:

1. **Images on every host.** Pre-pull runs on all hosts that will change, side by
   side, and checks each digest. While any one of them still lacks its images, no
   host is uploaded to or restarted.
2. **One host at a time:** DNS hosts, combined DNS and edge hosts, edges, the
   usage database host, control (a standby first, then a planned switchover, then
   the old active node), then monitoring. The first changed host acts as the
   canary: if it fails its health gate, the roll stops.

**By hand,** without Fleet, follow the order in
[manual Compose upgrade](manual-compose.md#upgrade): images on every host first,
then control migrations, then one DNS host or edge at a time.

Afterwards, verify health, readiness, the operations list, and the acceptance
checks below.

<DocTabs :labels="['Fleet CLI', 'Fleet web', 'Manual Compose']">
<template #tab-1>

Show the plan first. It changes nothing.

```sh
./scripts/cdnfoundry-fleet upgrade --plan-only
```

The output lists the profile, whether the release holds an irreversible migration, each image and config that changes, and the steps for each node. Then apply it. Fleet asks you to confirm (or pass `--yes`):

```sh
./scripts/cdnfoundry-fleet upgrade
```

Fleet builds the release from your checkout and the published images, verifies its signature, then pre-pulls, uploads, validates, activates, and health-checks the nodes in the [order above](#order). Nodes whose images and configs do not change are not restarted. If you sign releases yourself, pass `--manifest FILE` (and `--key-file` for a key other than the trusted one).

**Expected result:** every step ends `ok` and Fleet records the new release. If activation or the health gate fails, that node returns to its previous bundle, the roll stops, and the previous release stays on record. Fix the cause and [run it again](#rerun).

</template>
<template #tab-2>

Open **Upgrade** in the local Fleet web page (`cdnfoundry-fleet web`, bound to `127.0.0.1`). Choose **Show the plan for vX**. Follow the page to apply the plan.

**Expected result:** the page shows the new running release.

</template>
<template #tab-3>

Without Fleet, follow the upgrade steps in [manual Docker Compose deployment](manual-compose.md#upgrade). In short: set the same `CDNF_RELEASE` on every host, run `config --quiet` and `pull`, run the `migrate` service on control, run `pdns-migrate` where `pdns-db` runs, then replace and verify one host at a time.

</template>
</DocTabs>

## Run a stopped upgrade again {#rerun}

Run the same command, or apply the same plan in Fleet web. Fleet keeps a journal
of finished steps.

- A failed image pull changes no host. The rerun pulls what is missing, and the
  other hosts still wait until every host has its images.
- A host that passed its health gate and was not rolled back stays finished. It
  is not upgraded again.
- The host that failed runs all its steps again. When the release forbids mixed
  versions, the hosts that were rolled back with it run again too.
- A dropped SSH connection resumes after the last finished step.
- Progress is discarded when the plan or any rendered bundle changed since the
  failed run: another target release, a different set of steps, or changed
  configuration, for example after you edit a node. Every step then runs again.

This is the behavior from 2.4.1. The details are in
[parallel preparation](../operations/fleet-engine.md#parallel-preparation).

## Upgrade notes for integrations {#integrations}

Check these if scripts or receivers outside CDNFoundry read its output and you
are coming from a release older than 2.3.0.

- **Log push:** batches are now plain newline-delimited JSON
  (`application/x-ndjson`) with no `Content-Encoding`. A receiver that always
  decompressed the body must stop. The HTTPS signature covers the body as sent.
  S3 object keys now use the domain's hostname. See
  [delivery format](../guides/log-push.md).
- **Usage CSV export:** the columns identify the domain by hostname (`domain`),
  and the file is named `usage-<hostname>.csv`. The JSON export still returns
  `domain_id`. Match on the field your script uses. See
  [usage exports](../guides/analytics.md#usage-rollups).

## From 2.5.0 to 2.5.1 {#from-2-5-0}

- **Edge host resources:** production defaults rise to 1 CPU for each cell, 1 CPU and 1 GiB for the edge agent, and
  2 CPUs and 1 GiB for the edge gateway. Check [hardware requirements](../operations/hardware-requirements.md), or set
  the variables in [configuration](../reference/configuration.md) before the rollout.
- **Database:** three Laravel migrations add a missed row count and late row settings for Log Push, and allow one
  unfinished export per user. Three ClickHouse migrations add the served domain of DNS events, the arrival time of raw
  events and an hourly usage table; run them with telemetry, as in [Order](#order). All only add.
- **Fleet:** upgrade the Fleet checkout first. It restarts or reloads services whose mounted files changed, including
  ClickHouse user grants.
- **Totals:** a range now counts every whole UTC hour it touches, so a total can differ from the one 2.5.0 showed.

## From 2.6.2 to 2.6.3 {#from-2-6-2}

- **Fleet:** upgrade the Fleet checkout first, then roll out the release as usual.
- **Database:** one control database migration adds `disk_minimum_free_percent` (15) to the telemetry settings. A
  ClickHouse migration drops the system log tables that `system-logs.xml` turns off and the copies ClickHouse renamed
  during earlier upgrades. Nothing reads them; on a fleet that ran older releases this frees disk space.
- **ClickHouse accounts:** the control-plane writer (`cdnf_zones`) gains read access to disk space and part sizes, and
  may drop partitions of the telemetry tables and of ClickHouse's own logs. No password changes.
- **Behavior:** when free space on the ClickHouse disk is under the minimum, the oldest telemetry is dropped. Check
  free space on the ClickHouse host before the upgrade: a disk already under 15 percent free loses its oldest telemetry
  within five minutes of the upgrade. Raise or lower the minimum in **Platform settings**, under Telemetry retention
  and privacy. See [Telemetry disk budget](../operations/runbooks.md#telemetry-disk-budget).
- **Usage:** hourly rows built before the upgrade that show `corrected` only because DNS queries were added keep that
  status. New hours become `reconciled` when the counters agree.

## From 2.6.1 to 2.6.2 {#from-2-6-1}

- **Fleet:** upgrade the Fleet checkout first, then roll out the release as usual.
- **Database:** no migration is new.
- **Runtime:** no setting, endpoint or runtime behavior changes. The release exists to publish the 2.6.1 code under a
  signed tag that GitHub verifies; check it with `git tag -v v2.6.2` after `git fetch --tags`.

## From 2.6.0 to 2.6.1 {#from-2-6-0}

- **Fleet:** upgrade the Fleet checkout first, then roll out the release as usual.
- **Database:** no migration is new.
- **API:** no endpoint, field or error code changes. The OpenAPI contract now describes more of each operation, so a
  client generated from it gains summaries, tags and typed fields.

## From 2.5.2 to 2.6.0 {#from-2-5-2}

- **Fleet:** update the Fleet checkout first, from the new address. An existing clone follows the redirect; to set the
  address, run `git remote set-url origin https://github.com/CDNFoundry/CDNFoundry.git`.
- **Images:** the release images come from `ghcr.io/cdnfoundry/cdnfoundry-*`. Every CDNFoundry image reference
  changes, so the upgrade recreates each service that runs one: the control services, the edge cells, agent and gateway,
  and the GeoIP updater on every host. DNSdist, PowerDNS and the other upstream images keep running.
- **Hosts:** each host must reach `ghcr.io` as before. No login is needed; the images are public.
- **Rollback:** rolling back to 2.5.2 or older uses that release's images at their original name, which stay published.
  See [Image registry](../operations/software-supply-chain.md#image-registry).
- **Manual Compose installs:** set the `CDNF_*_IMAGE` values to the new name with the digests of the release manifest.
- **Database:** no migration is new.

## From 2.5.1 to 2.5.2 {#from-2-5-1}

- **Fleet:** upgrade the Fleet checkout first. The fixes to the upgrade itself come from the checkout, not from the images.
- **Restarts:** the first upgrade with 2.5.2 has no record of what each service loaded, so it restarts or reloads every
  service with mounted files once, DNS included. Change one DNS node at a time and keep the other one answering. See
  [Fleet engine](../operations/fleet-engine.md).
- **Host settings:** the upgrade applies the host network settings on every host, edge hosts included.
- **DNSdist:** the image changes to 2.1.4 for a security advisory.
- **Database:** no migration is new.
- **Upload scanner:** a scanner whose signature updater stopped on 2.5.1 starts it again with the new Compose file. The
  update servers can still refuse it during their cool-down period.

## From 2.4 to 2.5 {#from-2-4}

- **Database:** Laravel migrations add upload scanning settings, update requests and upstream release records. One
  ClickHouse migration adds inspection fields to edge events; run it with telemetry, as in [Order](#order). All only add.
- **Nothing turns on by itself.** The upload scanner starts only after you enable it, and no domain scans uploads until
  someone chooses a mode. See [Upload scanning](../guides/upload-scanning.md#prepare).
- **Component updates do not carry over:** a platform upgrade runs the images that release ships, even if a newer WAF or
  scanner image was deployed before it. See [Security updates](../operations/security-updates.md).

## Check it worked

- `/api/health` and `/api/ready` on the control host answer.
- The administrator health page and Horizon show no failed components or queues.
- Every edge reports a fresh heartbeat and an acknowledged runtime generation.
- `dig` against each DNS host returns your zone's SOA record.
- A proxied test domain answers over HTTPS.

## Rollback

Roll back only if the new release ran no incompatible (irreversible) migration.

<DocTabs :labels="['Fleet CLI', 'Fleet web', 'Manual Compose']">
<template #tab-1>

```sh
./scripts/cdnfoundry-fleet rollback
```

Fleet returns the fleet to the previous release and config. Repeat `--node NAME` to roll back only some nodes. If the running release holds an irreversible migration, Fleet refuses and tells you to restore from backup.

</template>
<template #tab-2>

Open **Rollback** and choose **Roll the whole fleet back**. Type `ROLLBACK` to confirm. If the release holds an irreversible migration, the page says to restore from backup instead.

</template>
<template #tab-3>

Set `CDNF_RELEASE` back to the previous value on each host and recreate the services, one host at a time.

</template>
</DocTabs>

If an incompatible migration ran, restore from the verified backup (see [backup and recovery](../operations/backup-and-recovery.md)) or ship a forward fix. Edge hosts keep serving the last valid runtime generation throughout.
