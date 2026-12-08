---
title: Security updates
description: Ask for an update of the managed WAF or the upload scanner in the Admin panel, and deploy it with Fleet, which reports the result back.
---

# Security updates

An administrator asks for an update in the Admin panel. An operator deploys it with Fleet. The panel never deploys: it has
no access to a host, a container, or a signing key.

This page is about security components: the managed WAF (ModSecurity and the OWASP rules) and the upload scanner. Each can
be updated on its own: only that component's image changes, and the platform stays on the release it runs. The platform
itself is upgraded only with Fleet and its Compose files, and cannot be requested here.

Virus signatures need no update: each scanner downloads them itself once a day (see
[Upload scanning](../guides/upload-scanning.md#signatures)).

## What the panel can and cannot do {#safety}

The panel only writes a request: a component, a note, and who asked. Someone who takes over an administrator account can
create or cancel requests, but cannot choose an image, start a deployment, or reach a host. An operator decides in Fleet,
which verifies the release signature as it does for every upgrade.

Letting the panel deploy by itself would need host access or signing keys in the control plane, so a stolen administrator
session could run code on every edge. It does not do that.

## Ask for an update {#request}

Open **Operate → Security updates**. **Running now** shows what the fleet reports: the platform release, the managed WAF
rules and how many cells match them, the scanner version, and the age of the oldest virus signatures.

Choose **Request update**, pick what you want updated, and add a note for the operator. A component can have one
unfinished request at a time. A waiting request can be cancelled.

## Deploy it {#deploy}

You need the new image of the component, pinned by digest, from the same repository the running one comes from:

| Component | Image | Where a newer one comes from |
| --- | --- | --- |
| Upload scanner | `clamav/clamav` | the ClamAV project's published images |
| Managed WAF | `ghcr.io/vaheed/cdnfoundry-edge-runtime` | the edge runtime built from the **running** release with newer `MODSECURITY_COMMIT` or `OWASP_CRS_COMMIT` build arguments |

On the machine that runs Fleet, with the running release checked out:

```bash
cdnfoundry-fleet updates
cdnfoundry-fleet upgrade --request REQUEST_ID --image REPOSITORY@sha256:DIGEST
```

`upgrade` shows the plan and asks for confirmation. Only the image you named changes, and only edge hosts are touched.
Fleet signs the new manifest with its own key, rolls the hosts in order, and checks each one. Without a request, use
`upgrade --component managed_waf --image ...`; a WAF update made that way is reported as
[a different rule set](runbooks.md) until the next platform release, because the control plane was not told.

::: warning
The managed WAF image also holds the edge code. Build it from the running release's tag, or you change more than the WAF.
The build fails if a rule the panel can tune is missing from the new rule set. Rules the new set adds are enforced, but
they are not listed for tuning until a platform release updates the catalogue. No published job builds these images yet.
:::

A later platform upgrade returns every component to the versions that release ships.

The request then shows what Fleet reported:

| Status | Meaning |
| --- | --- |
| Waiting for Fleet | Nobody has deployed it yet |
| Deploying | Fleet is upgrading; the release and the digest of its manifest are recorded |
| Deployed | Every host passed its checks |
| Failed | The upgrade stopped; Fleet returned the hosts it had changed to the previous release |
| Rejected | The operator declined it, with a reason |
| Rolled back | The fleet was returned to the previous release |

To decline a request, or to undo a deployed one:

```bash
cdnfoundry-fleet updates reject REQUEST_ID --reason "Waiting for the maintenance window"
cdnfoundry-fleet rollback --request REQUEST_ID
```

If Fleet cannot deliver a result to the control node, it says so and changes nothing else. The request then stays
**Deploying**, and the [`UpdateDeploymentStalled`](runbooks.md#update-failed) alert fires after four hours.

The same list and actions are at `/api/admin/updates` for administrators.

## Not covered {#limits}

The panel does not check upstream projects for new versions, download releases, schedule a deployment, or update on its
own. Fleet web does not link an upgrade to a request yet; use the command line for that.
