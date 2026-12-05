#!/bin/sh
set -eu

: "${GRAFANA_POSTGRES_PASSWORD:?GRAFANA_POSTGRES_PASSWORD is required}"
# A remote control database is reached over verified TLS: with a supplied CA file that file is the trust root, otherwise the system roots.
if [ -n "${GRAFANA_POSTGRES_SSLROOTCERT:-}" ]; then
    export PGSSLROOTCERT="$GRAFANA_POSTGRES_SSLROOTCERT"
else
    case "${PGSSLMODE:-}" in verify-ca|verify-full) export PGSSLROOTCERT=system ;; esac
fi
exec psql --set=grafana_password="$GRAFANA_POSTGRES_PASSWORD" --file=/provision/provision.sql
