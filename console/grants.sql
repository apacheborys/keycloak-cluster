-- The stand console's read-only role (TDD-008 §4.2). Idempotent: `make console` applies it on every start, as the
-- database owner, to each database the console reads. Only the columns below are granted, so the columns that can
-- hold user data (representation, details_json, payload) cannot be read.
-- psql variables: pw (the role's password), db (this database).

SELECT format('CREATE ROLE stand_console LOGIN PASSWORD %L', :'pw')
WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'stand_console') \gexec
SELECT format('ALTER ROLE stand_console LOGIN PASSWORD %L', :'pw') \gexec
SELECT format('GRANT CONNECT ON DATABASE %I TO stand_console', :'db') \gexec
GRANT USAGE ON SCHEMA public TO stand_console;

DO $$
DECLARE
    grant_spec record;
BEGIN
    FOR grant_spec IN
        SELECT * FROM (VALUES
            ('realm', 'id, name'),
            ('admin_event_entity', 'id, admin_event_time, realm_id, operation_type, resource_type, resource_path'),
            ('event_entity', 'id, event_time, realm_id, type, user_id'),
            ('evd_outbox', 'id, realm_id, status, attempts, last_error, created_at'),
            ('keycloak_received_events', 'realm, event_id, type, occurred_at, received_count'),
            ('keycloak_user_copies', 'keycloak_id, realm, username, deleted, source, updated_at')
        ) AS t (tbl, cols)
    LOOP
        -- A table that does not exist yet (an app not migrated) is skipped; the next `make console` grants it.
        IF to_regclass('public.' || grant_spec.tbl) IS NOT NULL THEN
            EXECUTE format('GRANT SELECT (%s) ON public.%I TO stand_console', grant_spec.cols, grant_spec.tbl);
        END IF;
    END LOOP;
END
$$;

-- The realms' delivery settings (keycloak-event-delivery keeps them as a component). A view, owned by the database
-- owner, gives the role the transport and the targets but not http.secret, which sits in the same table.
DO $$
BEGIN
    IF to_regclass('public.component_config') IS NOT NULL THEN
        CREATE SCHEMA IF NOT EXISTS stand_console;
        CREATE OR REPLACE VIEW stand_console.delivery AS
            SELECT r.name AS realm, cc.name, cc.value
            FROM component_config cc
            JOIN component c ON c.id = cc.component_id
            JOIN realm r ON r.id = c.realm_id
            WHERE c.name = 'Event delivery'
              AND cc.name IN ('enabled', 'transport', 'http.url', 'aws-sqs.queueUrl', 'gcp-pubsub.topic');
        GRANT USAGE ON SCHEMA stand_console TO stand_console;
        GRANT SELECT ON stand_console.delivery TO stand_console;
    END IF;
END
$$;
