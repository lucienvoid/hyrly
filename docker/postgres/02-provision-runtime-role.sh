#!/usr/bin/env bash
set -euo pipefail

# Idempotently provision the restricted HYRLY PostgreSQL runtime role and apply
# least-privilege grants across both development and testing databases.
# Password is supplied via stdin SQL (never passed in psql argv).

OWNER_ROLE="${POSTGRES_USER:-hyrly}"
RUNTIME_ROLE="${DB_RUNTIME_USERNAME:-hyrly_app}"
RUNTIME_PASS="${DB_RUNTIME_PASSWORD:?DB_RUNTIME_PASSWORD must be provided via environment}"
DEV_DB="${POSTGRES_DB:-hyrly}"
TEST_DB="${DB_TESTING_DATABASE:-hyrly_testing}"

if [[ ! "$OWNER_ROLE" =~ ^[a-z_][a-z0-9_]*$ ]] || [[ ! "$RUNTIME_ROLE" =~ ^[a-z_][a-z0-9_]*$ ]]; then
  echo "Invalid role identifier." >&2
  exit 1
fi

if [[ "$OWNER_ROLE" == "$RUNTIME_ROLE" ]]; then
  echo "Runtime role must differ from migration/owner role." >&2
  exit 1
fi

# Escape single quotes for SQL literal without exposing the secret in argv.
ESCAPED_PASS="${RUNTIME_PASS//\'/\'\'}"

psql -v ON_ERROR_STOP=1 -U "$OWNER_ROLE" -d postgres <<SQL
DO \$\$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '${RUNTIME_ROLE}') THEN
    EXECUTE 'CREATE ROLE "${RUNTIME_ROLE}" WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD ''${ESCAPED_PASS}''';
  ELSE
    EXECUTE 'ALTER ROLE "${RUNTIME_ROLE}" WITH LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS PASSWORD ''${ESCAPED_PASS}''';
  END IF;
END \$\$;
SQL

for TARGET_DB in "$DEV_DB" "$TEST_DB"; do
  EXISTS="$(psql -tAc "SELECT 1 FROM pg_database WHERE datname = '${TARGET_DB}'" -U "$OWNER_ROLE" -d postgres)"
  if [[ "$EXISTS" != "1" ]]; then
    continue
  fi

  psql -v ON_ERROR_STOP=1 -U "$OWNER_ROLE" -d "$TARGET_DB" <<SQL
REVOKE ALL ON DATABASE "${TARGET_DB}" FROM PUBLIC;
GRANT CONNECT ON DATABASE "${TARGET_DB}" TO "${RUNTIME_ROLE}";

REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO "${RUNTIME_ROLE}";

-- Default privileges for future tables created by the migration owner role.
-- Future append-only or seeded catalog tables must explicitly narrow grants.
ALTER DEFAULT PRIVILEGES FOR ROLE "${OWNER_ROLE}" IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO "${RUNTIME_ROLE}";
ALTER DEFAULT PRIVILEGES FOR ROLE "${OWNER_ROLE}" IN SCHEMA public
  REVOKE TRUNCATE, REFERENCES, TRIGGER ON TABLES FROM "${RUNTIME_ROLE}";
ALTER DEFAULT PRIVILEGES FOR ROLE "${OWNER_ROLE}" IN SCHEMA public
  GRANT USAGE, SELECT ON SEQUENCES TO "${RUNTIME_ROLE}";

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO "${RUNTIME_ROLE}";
REVOKE TRUNCATE, REFERENCES, TRIGGER ON ALL TABLES IN SCHEMA public FROM "${RUNTIME_ROLE}";
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO "${RUNTIME_ROLE}";

DO \$\$
BEGIN
  IF to_regclass('public.migrations') IS NOT NULL THEN
    EXECUTE 'REVOKE ALL ON TABLE public.migrations FROM "${RUNTIME_ROLE}"';
  END IF;
  IF to_regclass('public.migrations_id_seq') IS NOT NULL THEN
    EXECUTE 'REVOKE ALL ON SEQUENCE public.migrations_id_seq FROM "${RUNTIME_ROLE}"';
  END IF;
  IF to_regclass('public.roles') IS NOT NULL THEN
    EXECUTE 'REVOKE INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER ON TABLE public.roles FROM "${RUNTIME_ROLE}"';
    EXECUTE 'GRANT SELECT ON TABLE public.roles TO "${RUNTIME_ROLE}"';
  END IF;
  IF to_regclass('public.roles_id_seq') IS NOT NULL THEN
    EXECUTE 'REVOKE ALL ON SEQUENCE public.roles_id_seq FROM "${RUNTIME_ROLE}"';
  END IF;
  IF to_regclass('public.audit_logs') IS NOT NULL THEN
    EXECUTE 'REVOKE UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER ON TABLE public.audit_logs FROM "${RUNTIME_ROLE}"';
    EXECUTE 'GRANT SELECT, INSERT ON TABLE public.audit_logs TO "${RUNTIME_ROLE}"';
  END IF;
END \$\$;
SQL
done

echo "Provisioned restricted runtime role '${RUNTIME_ROLE}' cleanly."
