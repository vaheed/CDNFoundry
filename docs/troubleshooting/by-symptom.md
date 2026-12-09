---
title: Troubleshoot by symptom
description: Start from what you see, such as a domain that does not resolve, and follow the checks in order to the fix.
---

# Troubleshoot by symptom

Find what you see below. Do the checks in order and stop at the first one that
fails. Each symptom ends with the fix and a link to the full page.

::: warning Repair desired state, not derived state
Do not edit PowerDNS rows, generated edge files, or agent state to make a
symptom go away. Fix the setting in the panel or API and let the change
activate. See [Troubleshooting](index.md).
:::

## The domain does not resolve

1. Ask the authoritative server directly: `dig @<your DNS host> example.com SOA`.
   If it answers, the zone is published and the problem is delegation.
2. Compare the nameservers shown for the domain with the public NS answer from
   two resolvers. They must match.
3. Open the domain's DNS deployment and its operation. If it is pending or
   failed, read the error.
4. If DNSdist answers SERVFAIL, check that PowerDNS is healthy and its
   migration ran.

**Fix:** correct the delegation at your registrar, or fix the error the
deployment shows and reconcile that one domain.
Details: [DNS troubleshooting](dns.md).

## The certificate is not issued

1. The domain must be active and nameserver-verified, and must have a proxied
   hostname. A DNS-only domain never gets a certificate.
2. Check that ACME is enabled and that the order budget is not used up.
3. Open the latest order and its challenge. Query the TXT record through your
   public authoritative DNS.
4. Only when DNS is correct, check access to the CA and the host clock.

**Fix:** fix DNS first, then let the order retry. Do not delete the active
certificate. Details: [TLS and cache](tls-and-cache.md).

## A PoP is not syncing

1. Look at the edge's heartbeat. A stale heartbeat means the agent cannot reach
   the control plane.
2. Check the agent container, the client certificate expiry, and edge-control
   reachability on port 8443.
3. Read the agent log for the stable rejection reason. Common ones are a bad
   signature, an expired delivery, or an incompatible version.
4. Check that the agent's runtime directory is writable and has space.

**Fix:** repair the cause the log names. The PoP keeps serving its last good
state in the meantime. Do not reset sequences or delete agent state.
Details: [Edge and origin](edge-and-origin.md).

## The cache is not hit

1. Request the same URL twice and read the `cdnf-cache-status` header (the prefix is the platform's public header prefix).
2. Check that caching is enabled for the domain and that development mode has
   not expired.
3. Check the request: method, `Authorization`, and bypass cookies.
4. Check the response: status, `Set-Cookie`, `Cache-Control`, `Vary`, and size.
5. Check the query-string setting. A changing query string is a new key.

**Fix:** change the cache setting, or change what the origin sends. Details:
[TLS and cache](tls-and-cache.md#expected-response-is-not-cached).

## HTTPS shows the wrong certificate

1. Confirm the name you request matches a hostname on the domain.
2. Check the domain's TLS mode and that a certificate is active.
3. Check that each PoP reports the latest revision.

**Fix:** activate or upload a certificate that covers the name, then wait for
the revision to reach the PoPs.
Details: [TLS and cache](tls-and-cache.md#https-serves-the-bootstrap-certificate).

## The origin test fails or the site returns an error

1. Read the stable result of the origin test. It tells DNS, unsafe address,
   connect timeout, TLS, status, and response timeout apart.
2. Check the SNI and `Host` header values separately.
3. Remember that an origin that resolves to a blocked address is rejected on
   purpose.

**Fix:** correct the origin address or its TLS settings, then test again.
Details: [Edge and origin](edge-and-origin.md#origin-test-fails).

## An upload is refused

The site answers `403`, `415` or `503` to a file upload on a domain that uses upload scanning.

1. Open the domain's security logs and read the reason: `upload_blocked`, `upload_unsupported` or
   `upload_scan_unavailable`.
2. For `503`, check **Upload scanner** on the edge in the Admin panel.
3. For `415`, check whether the client compresses the request or sends one file in several parts.

**Fix:** switch the domain to Observe while you find out why, or change the path's settings.
Details: [Upload scanning](../guides/upload-scanning.md#refusals).

## A change does not show up

For a redirect, rewrite, header, or cache-rule change, also check the domain's
**Rules** tab. Narrow exceptions must precede broader matches. Security checks,
the domain HTTPS redirect, and maintenance can end a request before those rules
run. A permanent redirect can remain in the browser after the edge rule is
removed; check with `curl` without following redirects. See
[Request rule verification](../guides/request-rules.md#check-the-deployed-result).

1. Open the operation returned when you saved. A `202` only means the work was
   queued.
2. Compare the desired revision with the revision each target reports.
3. Check the Horizon queue and failed jobs.

**Fix:** reconcile the smallest affected scope, for one domain rather than all.
Details: [Revisions and operations](../concepts/revisions-and-operations.md).

## A page, tab, or button is missing

Many screens appear only when their feature is on, so two people can see
different menus. Check the condition before you suspect a fault:

| Missing | Shown when |
| --- | --- |
| **Request logs** in either panel | **Platform settings → Request logs** is on |
| **Notifications** in the domain panel | Domain-user channels are on under **Platform settings → Notifications** |
| **Assistant**, or **Ask assistant** on a domain | **Assistant settings** enables the assistant, passes its connection test, and allows your role. It is also hidden while an administrator is logged in as you |
| **Live operational logs** in the admin panel | A Grafana Explore address is set |
| **First-run setup** in the admin panel | The install is untouched (one user, no domains, no edges, no recorded change) and setup was never finished or skipped |
| Every tab except **DNS records** and **History** on a domain | The domain's nameservers are verified |
| **Log push** tab | Domain-user log push is on, or the domain already has a destination |
| **Scripts and connections** tab | Client-side security is set up on the domain |
| **Users** tab | You are an administrator |
| **Move service pool** or **Quarantine domain** | You are an administrator and the domain has a proxied record |

**Fix:** turn the feature on in the setting named, as an administrator. The
[Admin handbook](../handbook/admin/index.md#find-your-way-around) and the
[Domain User handbook](../handbook/domain-user/index.md#find-your-way-around)
list every screen with its condition.

## A Grafana graph is tinted red

The red band is an annotation, not data: the **Critical alerts** switch shades
the time a critical alert was firing, and **Emergency mode** shades the time
emergency mode was on. Open **Now** to see which alert, or turn the switch off
under the dashboard's variables to read the lines plainly. See
[Refresh and annotations](../handbook/grafana.md#refresh-and-annotations).
