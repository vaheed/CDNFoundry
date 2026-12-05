#!/bin/sh
set -eu

: "${GRAFANA_POSTGRES_PASSWORD:?GRAFANA_POSTGRES_PASSWORD is required}"
# A database reached over verified TLS trusts the supplied CA file, or the system roots without one.
trust() {
    if [ -n "${1:-}" ]; then export PGSSLROOTCERT="$1"; else
        case "${PGSSLMODE:-}" in verify-ca|verify-full) export PGSSLROOTCERT=system ;; esac
    fi
}
trust "${GRAFANA_POSTGRES_SSLROOTCERT:-}"
psql --set=grafana_password="$GRAFANA_POSTGRES_PASSWORD" --file=/provision/provision.sql
# A dedicated usage database holds the usage rollups, and Grafana's usage panels read the view the usage store defines there.
if [ -n "${GRAFANA_USAGE_PROVISION_HOST:-}" ]; then
    PGHOST="$GRAFANA_USAGE_PROVISION_HOST" PGPORT="${GRAFANA_USAGE_PROVISION_PORT:-5432}" PGDATABASE="$GRAFANA_USAGE_PROVISION_DATABASE" \
        PGUSER="$GRAFANA_USAGE_PROVISION_USER" PGPASSWORD="${GRAFANA_USAGE_PROVISION_PASSWORD:-}" PGSSLMODE="${GRAFANA_USAGE_PROVISION_SSLMODE:-verify-full}" \
        sh -c 'if [ -n "${GRAFANA_USAGE_POSTGRES_SSLROOTCERT:-}" ]; then export PGSSLROOTCERT="$GRAFANA_USAGE_POSTGRES_SSLROOTCERT"; else export PGSSLROOTCERT=system; fi; exec psql --set=grafana_password="$GRAFANA_POSTGRES_PASSWORD" --file=/provision/provision-usage.sql'
fi
