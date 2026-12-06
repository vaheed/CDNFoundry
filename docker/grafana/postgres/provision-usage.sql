\set ON_ERROR_STOP on

-- The usage database holds only usage history. Grafana gets one read-only role here, the same name it has on the control database,
-- and may read the one view the usage store defines for its panels.
SELECT format('CREATE ROLE cdnf_grafana LOGIN PASSWORD %L', :'grafana_password')
WHERE NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'cdnf_grafana') \gexec

-- On a server that already holds the role (control and usage on one managed server, provisioned first with another account), the role keeps
-- its password and settings unless this account may manage it: a superuser, or an account with ADMIN OPTION on the role.
SELECT format('ALTER ROLE cdnf_grafana %s', setting) FROM (VALUES
    (format('PASSWORD %L', :'grafana_password')),
    ('SET default_transaction_read_only = on'),
    ('SET statement_timeout = ''30s'''),
    ('SET lock_timeout = ''2s'''),
    ('SET idle_in_transaction_session_timeout = ''30s''')
) AS settings(setting)
WHERE (SELECT rolsuper FROM pg_roles WHERE rolname = current_user)
   OR EXISTS (SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.roleid JOIN pg_roles u ON u.oid = m.member
              WHERE r.rolname = 'cdnf_grafana' AND u.rolname = current_user AND m.admin_option) \gexec

SELECT format('REVOKE ALL ON DATABASE %I FROM cdnf_grafana', current_database()) \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO cdnf_grafana', current_database()) \gexec
GRANT USAGE ON SCHEMA public TO cdnf_grafana;
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM cdnf_grafana;
SELECT 'GRANT SELECT ON TABLE grafana_usage_rollups TO cdnf_grafana'
WHERE to_regclass('public.grafana_usage_rollups') IS NOT NULL \gexec
