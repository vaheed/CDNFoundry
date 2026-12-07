#!/usr/bin/env bash
# Uses the configured development model with synthetic data on a disposable browser stack.
set -euo pipefail

browser_repo_root="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$browser_repo_root"

export CDNF_BROWSER_ADMIN_PASSWORD="$(openssl rand -hex 18)"
export CDNF_BROWSER_USER_PASSWORD="$(openssl rand -hex 18)"
export CDNF_BROWSER_ASSISTANT=true
export CDNF_BROWSER_ASSISTANT_LIVE=true
export CDNF_BROWSER_BASE_URL=http://127.0.0.1:18087
override=$(mktemp)

cat > "$override" <<'YAML'
services:
  browser-app:
    image: cdnfoundry-dev-browser-app
    container_name: cdnf-ux-live-browser
    ports: !override ["127.0.0.1:18087:8000"]
    environment:
      APP_URL: http://127.0.0.1:18087
      REDIS_HOST: cdnf-ux-live-valkey
      REDIS_PASSWORD: "null"
      REDIS_URL: ""
      CDNF_BROWSER_ASSISTANT_LIVE: "true"
    volumes:
      - ./docs:/docs:ro
      - ./VERSION:/VERSION:ro
YAML

compose=(docker compose -p cdnf-ux-live -f compose.dev.yml -f compose.browser.yml -f "$override")
cleanup() {
  cd "$browser_repo_root"
  docker rm -f cdnf-ux-live-valkey >/dev/null 2>&1 || true
  "${compose[@]}" rm -sf browser-app >/dev/null 2>&1 || true
  docker network rm cdnf-ux-live_default >/dev/null 2>&1 || true
  rm -f "$override"
}
trap cleanup EXIT

if [[ "${1:-}" == '--reuse-image' ]]; then
  shift
  "${compose[@]}" up -d --no-deps --no-build browser-app
else
  make dev-assets
  "${compose[@]}" up -d --no-deps --build browser-app
fi
valkey_image=$(python3 -c 'import sys; sys.path.insert(0, "tests/e2e"); from assistant_live_provider import VALKEY; print(VALKEY)')
docker run --rm -d --name cdnf-ux-live-valkey --network cdnf-ux-live_default --tmpfs /data "$valkey_image" >/dev/null
for attempt in $(seq 1 50); do
  if curl -fsS -o /dev/null "$CDNF_BROWSER_BASE_URL/admin/login" 2>/dev/null; then break; fi
  sleep 2
done
curl -fsS -o /dev/null "$CDNF_BROWSER_BASE_URL/admin/login"

python3 - <<'PY'
import json
import subprocess
import sys

query = '$setting = App\\Models\\AssistantSetting::query()->findOrFail(1); echo json_encode([$setting->endpoint_url, $setting->model, $setting->credential, $setting->endpoint_address], JSON_THROW_ON_ERROR);'
configuration = subprocess.run(
    ['docker', 'compose', '-f', 'compose.dev.yml', 'exec', '-T', 'core', 'php', 'artisan', 'tinker', '--execute='+query],
    text=True, capture_output=True, timeout=30,
)
if configuration.returncode:
    sys.exit('Could not read development provider configuration.')
try:
    credentials = json.loads(configuration.stdout)
except (ValueError, TypeError):
    sys.exit('Could not decode development provider configuration.')

seed = r"""
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('local') || config('database.default') !== 'sqlite'
    || config('database.connections.sqlite.database') !== '/tmp/browser.sqlite'
    || config('database.redis.default.host') !== 'cdnf-ux-live-valkey') {
    exit(91);
}
[$url, $model, $key, $address] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$endpoint = App\Ai\AssistantProviderEndpoint::fromUrl($url, $address);
App\Models\AssistantSetting::query()->findOrFail(1)->forceFill([
    'provider' => $endpoint->storageMode(), 'model' => $model, 'credential' => $key,
    'endpoint_url' => $endpoint->url, 'endpoint_address' => $address, 'endpoint_fingerprint' => $endpoint->fingerprint(),
    'enabled' => true, 'admin_enabled' => true, 'domain_enabled' => true, 'external_sharing' => true,
    'timeout_seconds' => 30, 'daily_requests' => 100, 'daily_user_requests' => 15, 'daily_tokens' => 300000,
])->save();
Illuminate\Support\Facades\Cache::put(App\Support\SystemHealth::PUBLIC_CACHE_KEY, [
    'checked_at' => now()->toIso8601String(),
    'groups' => [
        ['key' => 'dns', 'status' => 'outage'],
        ['key' => 'edge', 'status' => 'degraded'],
        ['key' => 'tls', 'status' => 'operational'],
    ],
], 150);
"""
result = subprocess.run(['docker', 'exec', '-i', 'cdnf-ux-live-browser', 'php', '-r', seed],
                        input=json.dumps(credentials), capture_output=True, text=True, timeout=30)
if result.returncode:
    sys.exit(f'Disposable provider setup failed with exit {result.returncode}.')
PY

docker exec -d cdnf-ux-live-browser php artisan queue:work redis --queue=assistant --sleep=1 --tries=1 --timeout=45
cd tests/browser
[ -d node_modules ] || npm ci --no-audit --no-fund
npx playwright install chromium
npx playwright test assistant-live.spec.ts --project light-desktop --output test-results/assistant-live "$@"
