---
title: "API walkthrough: change to serving state"
description: Create a token limited to one domain, purge a cached file, follow the operation, and confirm on the edge that the change is serving.
---

# API walkthrough: change to serving state

You will create a token that can only read and purge one domain, purge one file,
follow the work to the end, and then check the edge itself. The same shape
applies to other changes: accept, follow, verify.

**Role:** domain owner or administrator.
**You need:** `curl`, Python 3, an active domain with a proxied hostname, a
cacheable file on it ([how to pick one](../../deployment/verify-and-handoff.md#cache)),
and the address of one edge.

```sh
export CDNF_URL=https://control.example.com
export DOMAIN_ID=42
export FILE_URL=https://www.example.com/app.css
export EDGE_ADDRESS=EDGE_ADDRESS
```

## 1. Create a scoped token

The token needs two abilities: `purge` to purge, and `read` to poll the operation.
The **API tokens** page in the panels gives a token one ability, so create this one
through the API with a full-access token:

```sh
curl --fail-with-body -sS "$CDNF_URL/api/me/tokens" \
  -H "Authorization: Bearer $CDNF_FULL_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $(uuidgen)" \
  -d "{\"name\":\"purge-job\",\"abilities\":[\"read\",\"purge\"],\"domain_ids\":[$DOMAIN_ID],\"expires_in_days\":7}"
```

**Expected result:** `201` with `data.token`. It is shown once. Put it in
`CDNF_TOKEN`.

A limited token cannot call administrator endpoints or manage tokens. A call
outside its scope returns `403 token_scope_exceeded`.

## 2. Make the change

```sh
KEY=$(uuidgen)
RESPONSE=$(curl --fail-with-body -sS "$CDNF_URL/api/domains/$DOMAIN_ID/cache/purge" \
  -H "Authorization: Bearer $CDNF_TOKEN" -H "Content-Type: application/json" \
  -H "Idempotency-Key: $KEY" -d "{\"type\":\"urls\",\"urls\":[\"$FILE_URL\"]}")
PURGE_ID=$(printf '%s' "$RESPONSE" | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["id"])')
OPERATION_ID=$(printf '%s' "$RESPONSE" | python3 -c 'import json,sys; print(json.load(sys.stdin)["operation_id"])')
```

**Expected result:** `202`. The work is recorded, not done. If the request times
out, repeat it with the same `KEY` and the same body.

## 3. Follow the operation

```sh
curl --fail-with-body -sS "$CDNF_URL/api/operations/$OPERATION_ID" -H "Authorization: Bearer $CDNF_TOKEN"
curl --fail-with-body -sS "$CDNF_URL/api/domains/$DOMAIN_ID/cache/purges/$PURGE_ID" -H "Authorization: Bearer $CDNF_TOKEN"
```

Repeat every few seconds, with a limit of your choosing, until the status is
`succeeded` or `failed`.

**Expected result:** the operation and the purge are `succeeded`, and `edges`
lists each edge with `succeeded`. An empty `edges` list means no edge was
eligible, so nothing was purged anywhere.

**If it fails:** read the operation's error and the failing edge's result. A
purge that stays `running` waits for an edge that is not collecting tasks; check
its heartbeat. See [Cache and purge](../../guides/cache.md).

## 4. Verify what is served

```sh
for attempt in 1 2 3; do
  curl -sS -o /dev/null -D - --resolve "$(echo "$FILE_URL" | cut -d/ -f3):443:$EDGE_ADDRESS" "$FILE_URL" |
    grep -i cdnf-cache-status
done
```

**Expected result:** the first request is a `MISS`, which shows the old copy is
gone, and a later one is a `HIT`. Check each edge address. If you changed the
public header prefix, look for your header name.

## Clean up

Revoke the token: **API tokens** in the panel, or
`DELETE /api/me/tokens/{token}` with a full-access token. A purge itself cannot
be undone; the cache fills again from your origin.
