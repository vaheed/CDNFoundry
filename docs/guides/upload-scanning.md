---
title: Upload scanning
description: Scan files uploaded to chosen paths with a local ClamAV scanner before they reach the origin, in Observe or Block mode.
---

# Upload scanning

The edge can scan files sent to paths you name, with a ClamAV scanner on the same host, before the request reaches your
server. It is off for every domain until someone turns it on. Files are not stored or logged.

## Prepare the platform {#prepare}

1. In Fleet, turn the scanner on and deploy:

   ```bash
   cdnfoundry-fleet configure-upload-scanner --mode enabled
   ```

   Or choose **Upload scanner** in the Fleet web settings. Each edge host then runs one scanner. It uses about 1 GiB of
   memory for its signatures and about 2 GiB while a new database loads, so that scanning does not stop; its limit is
   3 GiB (`UPLOAD_SCANNER_MEMORY`). Do not set the limit below 2.5 GiB.
2. In the Admin panel, edit a shared service pool and turn on **Offer upload scanning**. Do this only when every edge of
   the pool runs the scanner. A pool that domains depend on cannot stop offering it.

The scanner publishes no port. Cells reach it through a Unix socket that only the containers of that host share.

## Turn it on for a domain {#domain}

On the domain's overview, open **Upload scanning** and choose a mode:

| Mode | What happens |
| --- | --- |
| Off | Nothing is inspected |
| Observe | Every upload is forwarded. What would be refused is recorded as a security event |
| Block | Infected files, files your policy denies, and uploads that cannot be scanned are refused |

Name between one and ten paths. Each applies to that path and everything below it, for the methods you choose (`POST`,
`PUT`, `PATCH`). Ordinary form uploads (`multipart/form-data`) need nothing more. Turn on **Body is the file** for an
endpoint that receives one file as the whole request body.

The same settings are available at [`/api/domains/{domain}/safe-upload`](../reference/api/endpoints.md).

## Limits and file types {#limits}

| Setting | Range | Default |
| --- | --- | --- |
| Files in one request | 1 to 50 | 10 |
| Largest file and largest upload | up to 8 MiB | 8 MiB |
| Refused extensions | up to 100 | common program and server-script extensions |
| Only these extensions | up to 100 | empty: any extension not refused |
| Refuse programs | on or off | on |

Two checks need no setting. Every extension of a name is compared with the refused list, so `shell.php.jpg` is refused
for `php`. A file named `png`, `jpg`, `jpeg`, `gif`, `pdf`, `zip`, `docx`, `xlsx`, `pptx`, or `gz` must begin as that format
does; other extensions are not checked against their content.

An edge cell does not buffer more than 8 MiB of a request body, so larger uploads cannot be scanned.

## What gets refused in Block mode {#refusals}

| Status | Reason | Cause |
| --- | --- | --- |
| 403 | `upload_blocked` | The scanner found a threat, or the file breaks your policy |
| 415 | `upload_unsupported` | The upload cannot be judged: a compressed request body, a malformed multipart body, a part of a resumable or chunked upload, an archive that is encrypted or past the scanner's limits, or a zip that declares it expands to more than 100 times its size (once past 4 MiB) |
| 503 | `upload_scan_unavailable` | The scanner is stopped, busy, or too slow |

A cell runs at most 8 scans at once, and 4 for one domain. A request without a file is forwarded even when the scanner is
down.

## Measured cost {#cost}

On one 32-CPU development host on 8 December 2026, with a 1 CPU cell, the scanner at its production limits (1 CPU, 3 GiB)
and 1 MiB multipart uploads:

- **One at a time:** scanning added 45 and 63 ms to the 95th percentile in two runs of 200 uploads each. In the second
  run it was 96 ms with scanning and 33 ms without.
- **Many at once,** spread over 20 domains, 200 uploads at each level:

| Uploads in flight | Scanned per second | Latency p50 / p95 / p99 | Cell CPU | Scanner CPU | Refused as busy |
| ---: | ---: | --- | ---: | ---: | ---: |
| 1 | 8.6 | 74 / 88 / 125 ms | 0.34 | 0.37 | 0 |
| 4 | 21 | 147 / 224 / 274 ms | 0.73 | 0.98 | 0 |
| 8 | 20 | 356 / 501 / 630 ms | 0.68 | 1.00 | 0 |
| 16 | 19 | 531 / 716 / 765 ms | 0.90 | 1.00 | 131 |

The scanner's one CPU is the limit: about 20 uploads of 1 MiB per second for each edge host. Beyond 8 scans at once the
cell refuses the extra upload. Raise `UPLOAD_SCANNER_CPUS` if you need more; the effect of more CPUs was not measured.
Cell memory peaked at 116 MiB. The scanner peaked at 2.0 GiB while reloading its signatures and refused no upload during
the reload. Your hardware, file sizes and file types will differ. `tests/e2e/safe_upload_performance.py` repeats the
measurement.

## What is not covered {#coverage}

- Files split across several requests, such as resumable protocols and object-storage multipart uploads, cannot be judged
  one request at a time. Block mode refuses them on protected paths.
- A file inside a JSON or XML body, for example base64 text, is not extracted.
- A clean verdict means no known signature matched. It does not prove a file is harmless.

## Health and signature updates {#signatures}

Each scanner checks the ClamAV update servers once a day and keeps its database in the `upload-scanner-signatures`
volume. There is no shared mirror for the fleet yet. The update servers can refuse an address (`403`) and impose a
cool-down of a day. The updater is then started again every hour and downloads once the cool-down has ended. Until it
succeeds, scanning uses the signatures the scanner already has.

For an edge whose pool offers upload scanning, **Admin → Edges → the edge** shows **Upload scanner** (Ready, Unavailable,
or Not reported), when the **Virus signatures** in use were published, and the **Scanner version**. The edge reports this
with its heartbeat, up to a minute after a change. Two alerts follow it:

| Alert | Raised when | Effect on uploads meanwhile |
| --- | --- | --- |
| [`UploadScannerUnavailable`](../operations/runbooks.md#upload-scanner-unavailable) | the scanner has not answered for 5 minutes | Block mode refuses them with `503`; Observe forwards them |
| [`UploadScannerSignaturesStale`](../operations/runbooks.md#upload-signatures-stale) | the signatures are more than three days old | Scanning continues with the old signatures |

## When something runs out {#exhaustion}

| Limit | What happens |
| --- | --- |
| Scan slots (8 per cell, 4 per domain) | The extra upload is refused at once with `503` in Block mode |
| The scanner does not answer in time | `503` after at most 15 seconds for each file |
| The cell's temporary storage for request bodies (64 MiB) | `500`; nothing reaches the origin, in any mode |

A cell removes the temporary copy of a request body when the request ends, including when the client disconnects. The
storage is held in memory, so a restart empties it.

## Try it on a development stack

The development Compose file has the same scanner behind a profile. It needs about 2 GiB of memory:

```bash
docker compose -f compose.dev.yml --profile upload-scanner up -d upload-scanner
```
