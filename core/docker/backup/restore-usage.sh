#!/bin/sh
# Restores the dedicated usage database from its own snapshot: the newest one, or the one named. It reads the USAGE_DB_* settings and never
# touches the control database. The usage tables must hold no rows; the restore replaces the tables themselves, so a run over live
# history is refused rather than merged.
set -eu
requested="${1:-latest}"
case "$requested" in latest) ;; *[!a-f0-9]*|'') exit 64 ;; esac
: "${USAGE_DB_HOST:?USAGE_DB_HOST is required}"
export PGHOST="$USAGE_DB_HOST" PGPORT="${USAGE_DB_PORT:-5432}" PGDATABASE="${USAGE_DB_DATABASE:-cdnfoundry_usage}" PGUSER="${USAGE_DB_USERNAME:-cdnfoundry_usage}"
export PGPASSWORD="${USAGE_DB_PASSWORD:-}" PGSSLMODE="${USAGE_DB_SSLMODE:-verify-full}"
if [ -n "${USAGE_DB_SSLROOTCERT:-}" ]; then export PGSSLROOTCERT="$USAGE_DB_SSLROOTCERT"; fi
if [ "$requested" = latest ]; then
    snapshot_id="$(restic snapshots --tag cdnfoundry-usage --latest 1 --json | grep -o '"short_id":"[a-f0-9]*"' | tail -n 1 | sed 's/.*:"\(.*\)"/\1/')"
    [ -n "$snapshot_id" ] || { echo "no usage snapshot exists" >&2; exit 1; }
else
    restic snapshots --tag cdnfoundry-usage --json | grep -q "\"short_id\":\"$requested\"" || { echo "snapshot $requested is not a usage snapshot" >&2; exit 1; }
    snapshot_id="$requested"
fi
rows="$(psql -Atc "SELECT CASE WHEN to_regclass('public.usage_rollups') IS NULL THEN 0 ELSE (SELECT count(*) FROM public.usage_rollups) END")"
[ "$rows" = 0 ] || { echo "usage_rollups already holds $rows rows; refusing to restore over it" >&2; exit 1; }
restic dump "$snapshot_id" usage.pgdump | pg_restore --clean --if-exists --no-owner --no-privileges --exit-on-error --dbname="$PGDATABASE"
echo "restored usage snapshot $snapshot_id"
