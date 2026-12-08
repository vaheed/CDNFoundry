---
title: Try CDNFoundry locally
description: Start the development stack from a clean checkout, serve one disposable hostname from a sample origin, and check DNS and HTTPS on your own machine.
---

# Try CDNFoundry locally

You will serve `www.shop.test` from a sample origin through two local edges, then
check DNS and HTTPS from your machine. No registrar, public domain, or server is
involved.

::: warning What this proves, and what it does not
The domain is verified with **Force verify (local test)**, which skips the
delegation check. A pass shows that the local stack publishes DNS, issues a test
certificate, and proxies a request. It is not evidence of public DNS, a public
certificate, or production readiness.
:::

::: info Verification status of this page
The control-plane commands in steps 2 and 3 were run against a throwaway
database. The sequence as a whole has been reviewed against the Compose file,
the code, and the end-to-end tests, but not run from start to finish. If a step
behaves differently, please
[report it](https://github.com/vaheed/CDNFoundry/issues).
:::

**You need:** Docker Engine with the Compose plugin, GNU Make, Git, Python 3,
`curl`, `dig`, and a Bash shell, with the [development ports](installation.md#what-you-need)
free. Allow several gigabytes of memory.

::: danger One development stack per machine
`compose.dev.yml` uses fixed networks, ports, and one fixed container name. You
cannot run a second copy beside an existing `cdnfoundry-dev` stack. If you
already have one that holds work you care about, do not use it for this page.
:::

## 1. Start the stack

```sh
git clone https://github.com/vaheed/CDNFoundry.git cdnfoundry
cd cdnfoundry
make dev-control-up
make dev-migrate
make dev-up
make dev-pdns-migrate
make dev-clickhouse-migrate
curl --fail http://localhost:8080/api/ready
```

The first build takes a long time.

**Expected result:** the last command answers with status `ready`.

**If it fails:** run `docker compose -f compose.dev.yml ps` and read the logs of
the service that is not running, with
`docker compose -f compose.dev.yml logs <service>`. A port that is already in use
stops `make dev-up`.

## 2. Create the administrator and the DNS setup

Create your sign-in. The command asks for a password of at least 12 characters,
twice.

```sh
docker compose -f compose.dev.yml exec core \
  php artisan cdnf:admin:create --name="Lab Administrator" --email="admin@example.test"
```

Register the hidden DNS primary and give the platform its DNS identity:

```sh
docker compose -f compose.dev.yml exec -e PDNS_API_KEY=pdns-dev-api-key core \
  php artisan cdnf:dns:register-primary --transfer-endpoint=172.28.30.10:5300 \
  --nameserver=ns1.cdnf.test --nameserver=ns2.cdnf.test

docker compose -f compose.dev.yml exec core php artisan cdnf:dns:identity:seed \
  '{"platform_domain":"cdnf.test","proxy_hostname":"proxy.cdnf.test","nameservers":[{"hostname":"ns1.cdnf.test","ipv4":"192.31.196.53"},{"hostname":"ns2.cdnf.test","ipv4":"192.31.196.54"}],"soa_primary":"ns1.cdnf.test","soa_mailbox":"hostmaster.cdnf.test","soa_refresh":3600,"soa_retry":600,"soa_expire":604800,"soa_minimum_ttl":60,"default_ttl":60}'
```

The API key is the fixed development value from `compose.dev.yml`.

The `192.31.196.x` addresses here and below are placeholders. The platform
refuses private and documentation ranges for addresses it publishes, so the lab
cannot use them. Nothing on your machine answers at these addresses, and you
connect to the local gateway instead.

**Expected result:** sign in at `http://localhost:8080/admin`.
**Operate → Operations** shows the cluster test and the DNS identity update as
succeeded.

## 3. Enroll the two edges

```sh
cp .env.dev.example .env.dev && chmod 600 .env.dev
for side in a b; do
  if [ "$side" = a ]; then country=DE; address=192.31.196.10; else country=NL; address=192.31.196.11; fi
  docker compose -f compose.dev.yml exec -T core php artisan cdnf:edges:enroll "dev-pop-$side" \
    --country="$country" --continent=EU --ipv4="$address" | tail -n 1 |
  SIDE="$side" python3 -c '
import json, os, pathlib, re, sys
edge = json.load(sys.stdin); side = os.environ["SIDE"].upper(); path = pathlib.Path(".env.dev"); text = path.read_text()
for key, value in (("ID", edge["edge_id"]), ("BOOTSTRAP_TOKEN", edge["bootstrap_token"])):
    text = re.sub(rf"^CDNF_DEV_EDGE_{side}_{key}=.*$", f"CDNF_DEV_EDGE_{side}_{key}={value}", text, flags=re.M)
path.write_text(text)'
done
make dev-edge-up
make dev-edge-status
```

**Expected result:** within a few minutes both edges show a fresh heartbeat in
**Infrastructure → Edges**. Then delete the two bootstrap token values from
`.env.dev`; they work once.

**If it fails:** `docker compose -f compose.dev.yml logs --tail 50 edge-agent-a`.
Enrollment refuses a name that already exists. Use **Rotate identity** on the
edge page to get a new token.

## 4. Add a domain and a proxied hostname

Sign in to the API and keep the token in this shell:

```sh
read -r -s -p 'Administrator password: ' LAB_PASSWORD; echo
TOKEN=$(LAB_PASSWORD="$LAB_PASSWORD" python3 -c 'import json,os; print(json.dumps({"email":"admin@example.test","password":os.environ["LAB_PASSWORD"],"device_name":"lab"}))' |
  curl --fail -sS http://localhost:8080/api/auth/login -H 'Content-Type: application/json' --data-binary @- |
  python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["token"])')
unset LAB_PASSWORD
api() { curl --fail-with-body -sS "http://localhost:8080$1" -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "${@:2}"; }
post() { api "$1" -H 'Content-Type: application/json' -H "Idempotency-Key: $(python3 -c 'import uuid; print(uuid.uuid4())')" -d "$2"; }
```

Create the domain and force-verify it:

```sh
DOMAIN_ID=$(post /api/domains '{"name":"shop.test"}' | python3 -c 'import json,sys; print(json.load(sys.stdin)["data"]["id"])')
post "/api/admin/domains/$DOMAIN_ID/force-verify" '{}'
```

The sample origin is the `origin-http` container. Its address is private, so
allow exactly that one address as an origin:

```sh
ORIGIN_IP=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' \
  "$(docker compose -f compose.dev.yml ps -q origin-http)")
docker compose -f compose.dev.yml exec core php artisan cdnf:platform:settings:set \
  origin_safety "{\"private_origin_allowlist\":[\"$ORIGIN_IP/32\"]}"
```

Add the proxied record:

```sh
post "/api/domains/$DOMAIN_ID/dns/records" "{\"type\":\"A\",\"name\":\"www\",\"ttl\":60,\"mode\":\"proxied\",
  \"origin\":{\"host\":\"$ORIGIN_IP\",\"port\":80,\"scheme\":\"http\",\"host_header\":\"www.shop.test\",
  \"sni\":null,\"verify_tls\":false,\"connect_timeout_ms\":1000,\"response_timeout_ms\":5000,\"retry_count\":0}}"
```

**Expected result:** the domain is **Active** in the admin panel, and its
operations succeed one after another. Proxying a hostname also starts a
certificate order with Pebble, the test certificate authority in the stack.

**If it fails:** force-verify needs a healthy DNS primary (step 2). A refused
origin means the allowed address does not match `$ORIGIN_IP`.

## 5. Check DNS and HTTPS

Ask the local DNS front end:

```sh
dig +short @127.0.0.1 -p 1053 www.shop.test A
dig +short +tcp @127.0.0.1 -p 1053 www.shop.test A
```

**Expected result:** both print `192.31.196.10` or `192.31.196.11`, the
advertised address of a local edge.

Wait until the certificate is active:

```sh
api "/api/domains/$DOMAIN_ID/tls/status"
```

**Expected result:** `active_certificate` is not null and `latest_order.status`
is `succeeded`.

Then request the page through each edge gateway. The first command saves the
root certificate that Pebble issues from. It changes on every Pebble restart.

```sh
docker compose -f compose.dev.yml exec -T core curl -sk https://pebble:15000/roots/0 > lab-ca.pem
for edge in a:172.28.10.10 b:172.28.20.10; do
  docker run --rm --network "container:$(docker compose -f compose.dev.yml ps -q "edge-gateway-${edge%%:*}")" \
    -v "$PWD/lab-ca.pem:/ca.pem:ro" curlimages/curl:8.16.0 --noproxy '*' -sS -i --cacert /ca.pem \
    --resolve "www.shop.test:443:${edge#*:}" https://www.shop.test/
  echo
done
```

**Expected result:** each edge answers `200` with the body
`{"origin":"http","host":"www.shop.test"}` and a `cdnf-cache-status` header.
`curl` verified the certificate against the lab root.

**If it fails:**

| You see | Check |
| --- | --- |
| No DNS answer or `REFUSED` | The edge agents are running: they configure the DNS node to pull zones |
| `421` or a dropped TLS handshake | The edge has not activated the revision yet. Read **Operate → Operations** and the domain page |
| Certificate error | Fetch `lab-ca.pem` again, and check the TLS status above |
| `502` | `$ORIGIN_IP` is still the address of `origin-http`; it can change when the container is recreated |

## 6. Clean up

Delete the lab domain and withdraw the origin exception:

```sh
api "/api/domains/$DOMAIN_ID" -X DELETE -H "Idempotency-Key: $(python3 -c 'import uuid; print(uuid.uuid4())')"
docker compose -f compose.dev.yml exec core php artisan cdnf:platform:settings:set \
  origin_safety '{"private_origin_allowlist":[]}'
rm lab-ca.pem
make dev-down
```

**Expected result:** the containers stop. The domain retires after the normal
delay. The named volumes, with the database, edge identities, and caches, are
kept, so `make dev-up` brings the lab back.

Do not add `-v` to a Compose `down`: it deletes every volume of the stack.

## Next

- [Add a real domain](first-domain.md) with its own nameservers.
- [Choose a production installation](../deployment/index.md).
