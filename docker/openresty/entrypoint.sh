#!/bin/sh
set -eu

if [ "${EDGE_REQUIRE_MEMORY_TLS:-false}" = true ]; then
    [ "$(wc -l < /proc/swaps)" -le 1 ] || {
        echo 'edge hosts must disable swap for memory-backed TLS keys' >&2
        exit 1
    }
    [ "$(stat -f -c %T /run/edge/tls.key)" = tmpfs ] || {
        echo 'edge bootstrap private key must reside on tmpfs' >&2
        exit 1
    }
    [ "$(stat -f -c %T /var/lib/cdnfoundry/runtime)" = tmpfs ] || {
        echo 'edge runtime must reside on tmpfs' >&2
        exit 1
    }
fi

# PROXY protocol headers are trusted only from these networks (the gateway's).
# With none configured, no peer is trusted and every client keeps the address of
# the connection that reached the cell.
trust=/var/lib/nginx/tmp/real-ip-trust.conf
: > "$trust"
for cidr in $(printf '%s' "${EDGE_PROXY_PROTOCOL_TRUSTED_CIDRS:-}" | tr ',' ' '); do
    case "$cidr" in
        *[!0-9a-fA-F:./]*) echo "EDGE_PROXY_PROTOCOL_TRUSTED_CIDRS contains an invalid network: $cidr" >&2; exit 1 ;;
    esac
    printf 'set_real_ip_from %s;\n' "$cidr" >> "$trust"
done

# Size the worker count from the CPU limit the container really has (cgroup v2, then v1),
# not from the host's cores. One worker per started CPU, at least one, at most eight.
cpu_limit() {
    if [ -r /sys/fs/cgroup/cpu.max ]; then
        read -r quota period < /sys/fs/cgroup/cpu.max || return 0
        [ "$quota" != max ] && [ "${period:-0}" -gt 0 ] && echo $(( (quota + period - 1) / period ))
    elif [ -r /sys/fs/cgroup/cpu/cpu.cfs_quota_us ]; then
        quota=$(cat /sys/fs/cgroup/cpu/cpu.cfs_quota_us)
        period=$(cat /sys/fs/cgroup/cpu/cpu.cfs_period_us)
        [ "$quota" -gt 0 ] && [ "$period" -gt 0 ] && echo $(( (quota + period - 1) / period ))
    fi
    return 0
}
workers=$(cpu_limit)
[ -n "${workers:-}" ] || workers=$(nproc)
[ "$workers" -ge 1 ] || workers=1
[ "$workers" -le 8 ] || workers=8
printf 'worker_processes %s;\n' "$workers" > /var/lib/nginx/tmp/worker-processes.conf

# The cache areas share EDGE_CACHE_MAX_SIZE (for example 200g) in the default
# proportions 256 MiB : 1 GiB : 4 GiB : 8 GiB. Unset, they keep exactly those sizes.
# Key memory grows with each area but stops at a fixed ceiling, because it is shared
# memory that counts against the cell's memory limit. min_free is free space kept on
# the file system, so it does not scale.
cache_paths=/var/lib/nginx/tmp/cache-paths.conf
default_cache_mib=13568
cache_mib=$default_cache_mib
if [ -n "${EDGE_CACHE_MAX_SIZE:-}" ]; then
    case "$EDGE_CACHE_MAX_SIZE" in
        *[!0-9mgtMGT]*|[!0-9]*|*[mgtMGT]?*) echo "EDGE_CACHE_MAX_SIZE must be a whole number with m, g or t, for example 200g" >&2; exit 1 ;;
    esac
    number=${EDGE_CACHE_MAX_SIZE%[mgtMGT]}
    case "$EDGE_CACHE_MAX_SIZE" in
        *[mM]) cache_mib=$number ;;
        *[gG]) cache_mib=$((number * 1024)) ;;
        *[tT]) cache_mib=$((number * 1048576)) ;;
        *) echo "EDGE_CACHE_MAX_SIZE needs a unit: m, g or t" >&2; exit 1 ;;
    esac
    if [ "$cache_mib" -lt 1024 ] || [ "$cache_mib" -gt 67108864 ]; then
        echo "EDGE_CACHE_MAX_SIZE must be between 1g and 64t" >&2
        exit 1
    fi
fi
cache_area() {
    # name, default size MiB, default keys MiB, keys ceiling MiB, inactive, min_free MiB
    size=$(( $2 * cache_mib / default_cache_mib ))
    [ "$size" -ge 16 ] || size=16
    keys=$(( $3 * cache_mib / default_cache_mib ))
    [ "$keys" -ge 1 ] || keys=1
    [ "$keys" -le "$4" ] || keys=$4
    printf '    proxy_cache_path /var/cache/nginx/content/%s levels=1:2 keys_zone=cache_%s:%sm max_size=%sm inactive=%s min_free=%sm use_temp_path=off;\n' \
        "$1" "$1" "$keys" "$size" "$5" "$6"
}
{
    cache_area small 256 8 32 30m 32
    cache_area standard 1024 16 128 1h 64
    cache_area large 4096 32 64 6h 256
    cache_area streaming 8192 32 64 24h 512
} > "$cache_paths"

mkdir -p \
    /var/cache/nginx/tmp \
    /var/cache/nginx/content/small \
    /var/cache/nginx/content/standard \
    /var/cache/nginx/content/large \
    /var/cache/nginx/content/streaming
chown -R cdnf:cdnf /var/cache/nginx

if [ "${1:-}" = /usr/local/openresty/bin/openresty ] && [ -f /usr/lib/libjemalloc.so.2 ]; then
    # ModSecurity allocates and copies strings for every rule it evaluates. With musl's allocator that was about a third of
    # a WAF request's CPU; jemalloc served the same requests with about 30 % less CPU and about 30 MiB less memory per cell.
    export LD_PRELOAD=/usr/lib/libjemalloc.so.2
fi

config=/usr/local/openresty/nginx/conf/nginx.conf
syslog_access_log='^[[:space:]]*access_log syslog:server=vector:9000,'
stdout_access_log='    access_log /dev/stdout edge_json buffer=64k flush=1s;'
case "${EDGE_ACCESS_LOG_STDOUT:-false}" in
    true|false) ;;
    *) echo 'EDGE_ACCESS_LOG_STDOUT must be true or false' >&2; exit 1 ;;
esac

if [ "${1:-}" = /usr/local/openresty/bin/openresty ] && ! getent hosts vector >/dev/null 2>&1; then
    # OpenResty resolves syslog destinations while loading its configuration.
    # Keep serving from the bounded Docker stdout log if Vector is unavailable
    # during startup; a telemetry outage must not make every cell unavailable.
    fallback_config=/var/lib/nginx/tmp/nginx-without-syslog.conf
    awk -v pattern="$syslog_access_log" -v line="$stdout_access_log" '$0 ~ pattern { print line; next } { print }' \
        "$config" > "$fallback_config"
    echo 'Vector DNS unavailable; serving with bounded stdout telemetry only' >&2
    exec "$@" -c "$fallback_config"
fi

if [ "${1:-}" = /usr/local/openresty/bin/openresty ] && [ "${EDGE_ACCESS_LOG_STDOUT:-false}" = true ]; then
    # A local copy of every access-log line on the container log, for qualification and diagnosis. It costs dockerd CPU on
    # every request, so it is off unless asked for.
    stdout_config=/var/lib/nginx/tmp/nginx-with-stdout-log.conf
    awk -v pattern="$syslog_access_log" -v line="$stdout_access_log" '{ print } $0 ~ pattern { print line }' \
        "$config" > "$stdout_config"
    exec "$@" -c "$stdout_config"
fi

exec "$@"
