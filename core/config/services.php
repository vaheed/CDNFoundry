<?php

return [
    'clickhouse' => [
        'url' => env('CLICKHOUSE_URL', 'http://clickhouse:8123'),
        'database' => env('CLICKHOUSE_DATABASE', 'cdnf'),
        'username' => env('CLICKHOUSE_USER', 'cdnf'),
        'password' => env('CLICKHOUSE_PASSWORD', ''),
        // The account that publishes the served-zone list; it can insert into one table.
        'zones_username' => 'cdnf_zones',
        'zones_password' => env('CLICKHOUSE_ZONES_PASSWORD', ''),
        'connect_timeout' => 1.0,
        'timeout' => 4.0,
        'max_execution_time' => 3,
        'max_memory_usage' => 134217728,
        'max_rows_to_read' => 10000000,
        'max_result_rows' => 10001,
    ],
    'geoip' => [
        'database' => env('GEOIP_DATABASE', '/mmdb/GeoLite2-City.mmdb'),
        'stale_hours' => (int) env('MMDB_STALE_HOURS', 48),
    ],
    'vector' => ['metrics_url' => env('VECTOR_METRICS_URL', 'http://vector:9598/metrics')],
    'metrics' => ['token' => '', 'token_file' => env('METRICS_TOKEN_FILE')],
    'backups' => [
        'repository' => env('RESTIC_REPOSITORY', ''), 'password_file' => env('RESTIC_PASSWORD_FILE', ''),
        'access_key' => env('BACKUP_ACCESS_KEY_ID', ''), 'secret_key' => env('BACKUP_SECRET_ACCESS_KEY', ''),
        'region' => env('BACKUP_DEFAULT_REGION', 'us-east-1'),
        // True only in the one-off maintenance container that restores a backup.
        'restore_allowed' => filter_var(env('BACKUP_RESTORE_ALLOWED', false), FILTER_VALIDATE_BOOL),
        // Snapshots kept by the daily prune: one per day, week, and month for this many of each.
        'keep_daily' => max(1, (int) env('BACKUP_KEEP_DAILY', 14)), 'keep_weekly' => max(0, (int) env('BACKUP_KEEP_WEEKLY', 8)), 'keep_monthly' => max(0, (int) env('BACKUP_KEEP_MONTHLY', 6)),
    ],
    'alertmanager' => ['url' => env('ALERTMANAGER_URL', 'http://alertmanager:9093')],
    // The notifier's provider base address, honored only outside production so qualification can use a fake receiver.
    'notifier' => ['test_provider_url' => env('NOTIFIER_TEST_PROVIDER_URL')],
    // A CA file for qualification against a fake receiver with a private certificate. It is never honored in production.
    'log_push' => ['test_ca_file' => env('LOG_PUSH_TEST_CA_FILE')],
    'prometheus' => ['url' => env('PROMETHEUS_URL', 'http://prometheus:9090')],
    'loki' => ['url' => env('LOKI_URL', 'http://loki:3100')],
    'grafana' => ['explore_url' => env('GRAFANA_EXPLORE_URL')],
    'acme' => [
        'enabled' => filter_var(env('ACME_ENABLED', false), FILTER_VALIDATE_BOOL),
        'verify_tls' => filter_var(env('ACME_VERIFY_TLS', true), FILTER_VALIDATE_BOOL),
        'directory_url' => env('ACME_DIRECTORY_URL', 'https://acme-v02.api.letsencrypt.org/directory'),
        'contact_email' => env('ACME_CONTACT_EMAIL'),
        'order_budget_per_hour' => (int) env('ACME_ORDER_BUDGET_PER_HOUR', 20),
        'initial_jitter_seconds' => (int) env('ACME_INITIAL_JITTER_SECONDS', 300),
        'dns_ttl' => (int) env('ACME_DNS_TTL', 30),
        'dns_probe_server' => env('ACME_DNS_PROBE_SERVER'),
        'challenge_lifetime_minutes' => (int) env('ACME_CHALLENGE_LIFETIME_MINUTES', 30),
        'renew_before_days' => (int) env('ACME_RENEW_BEFORE_DAYS', 30),
        'expiry_alert_days' => (int) env('TLS_EXPIRY_ALERT_DAYS', 14),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
