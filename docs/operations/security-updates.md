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

Open **Security and access → Security updates**. **Running now** shows what the fleet reports: the platform release, the managed WAF
rules and how many cells match them, the scanner version, and the age of the oldest virus signatures. **Newest upstream
releases** shows what [Fleet last found](#check). **What an update must match** lists what an image has to satisfy before
a host takes it. The panel cannot prove that in advance: [each host checks it](#preflight).

Choose **Request update**, pick what you want updated, and add a note for the operator. A component can have one
unfinished request at a time. A waiting request can be cancelled.

## Check for new releases {#check}

```bash
cdnfoundry-fleet updates check
```

Fleet asks the OWASP CRS, ModSecurity and ClamAV projects for their newest release and records the answer. The panel then
shows each version, whether the fleet runs it, when it was published, and a link to the project's release notes. The
command prints the commit or image digest of each release.

The control plane never contacts these projects. Fleet reads only fixed addresses on GitHub and Docker Hub, and neither
Fleet nor the panel follows a link taken from an answer. Run the command when you want fresh information; nothing runs it
for you.

## Deploy it {#deploy}

You need the new image of the component, pinned by digest, from the same repository the running one comes from:

| Component | Image | Where a newer one comes from |
| --- | --- | --- |
| Upload scanner | `clamav/clamav` | the ClamAV project's published images |
| Managed WAF | `ghcr.io/cdnfoundry/cdnfoundry-edge-runtime` | the **Component images** workflow, run with the running release tag and the two commits from `updates check` |

On the machine that runs Fleet, with the running release checked out:

```bash
cdnfoundry-fleet updates
cdnfoundry-fleet upgrade --request REQUEST_ID --image REPOSITORY@sha256:DIGEST
```

`upgrade` shows the plan and asks for confirmation. Only the image you named changes, and only edge hosts are touched.
Fleet signs the new manifest with its own key, rolls the hosts in order, and checks each one. Without a request, use
`upgrade --component managed_waf --image ...`; a WAF update made that way is reported as
[a different rule set](runbooks.md) until the next platform release, because the control plane was not told.

To update only the rules, give the workflow the running ModSecurity commit and the new CRS commit. The workflow publishes
the image only after the WAF tests pass on a real cell, detection does not fall, clean requests are not blocked more, and
the image scan passes. It attaches a software bill of materials and signs the image. Its summary shows the digest to give
Fleet.

### What each host checks first {#preflight}

Before a host replaces a serving container, Fleet runs the new image there with no network and stops the update if:

- the managed WAF image was not built from the running release;
- the rule set, rule engine or scanner engine is older than the one running;
- a rule that the panel can tune is missing;
- the cell configuration does not load with the new engine and rules.

Rules that a new set adds are enforced, but are not listed for tuning until a platform release updates the catalogue.

### Try one host first {#canary}

Without `--canary`, Fleet updates one host at a time and stops at the first host that fails its health check. To look at
the new version for as long as you like before the rest change:

```bash
cdnfoundry-fleet upgrade --request REQUEST_ID --image REPOSITORY@sha256:DIGEST --canary HOST
cdnfoundry-fleet upgrade --request REQUEST_ID --image REPOSITORY@sha256:DIGEST
```

The first command updates only `HOST` and stops. The second promotes the same image to the other hosts. To give up
instead, run `cdnfoundry-fleet rollback --canary --request REQUEST_ID`. While a canary is held, Fleet refuses any other
upgrade and a whole-fleet rollback. Do not run `apply-config` during that time: it would return the host to the recorded
images.

### Hosts without registry access {#offline}

On a machine that can reach the registry, save the image under a tag, then copy the file to the Fleet machine:

```bash
docker pull REPOSITORY@sha256:DIGEST
docker tag REPOSITORY@sha256:DIGEST REPOSITORY:offline
docker save -o component.tar REPOSITORY:offline
```

```bash
cdnfoundry-fleet upgrade --component upload_scanner --image REPOSITORY@sha256:DIGEST --image-archive component.tar
```

Fleet loads the archive on each host and still requires the exact digest, so an altered or wrong file is refused. The
hosts need Docker's containerd image store, which keeps the digest of a loaded image. Without it the update stops before
any container changes.

A later platform upgrade returns every component to the versions that release ships.

The request then shows what Fleet reported. **Deployment** lists the image, the signed manifest and how each host ended up:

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

The panel does not download releases, schedule a deployment, or update on its own. Fleet web does not link an upgrade to a
request yet; use the command line for that.
