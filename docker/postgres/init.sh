#!/bin/sh
# Creates the databases and roles named in SERVICE_DATABASES and TEST_DATABASES, or brings them back in line.
# Every statement is idempotent: postgres-init runs it at every start.

set -eu

: "${SERVICE_DATABASES:?}" "${TEST_DATABASES?}" "${ROLE_PASSWORD:?}"

admin() { psql --no-psqlrc --quiet --set=ON_ERROR_STOP=1 "$@"; }

# <prefix>_owner, _app and _system; only _system bypasses row-level security.
ensure_roles() {
    admin --dbname=postgres --set=prefix="$1" --set=password="$ROLE_PASSWORD" <<'SQL'
SELECT format('CREATE ROLE %I', :'prefix' || suffix)
FROM unnest(ARRAY['_owner', '_app', '_system']) AS suffix
WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = :'prefix' || suffix)
\gexec
SELECT format(
    'ALTER ROLE %I LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION %s PASSWORD %L',
    :'prefix' || suffix,
    CASE suffix WHEN '_system' THEN 'BYPASSRLS' ELSE 'NOBYPASSRLS' END,
    :'password'
)
FROM unnest(ARRAY['_owner', '_app', '_system']) AS suffix
\gexec
SQL
}

# <database> belongs to <prefix>_owner, and only the roles of <prefix> connect to it.
ensure_database() {
    admin --dbname=postgres --set=db="$1" --set=prefix="$2" <<'SQL'
\set owner :prefix '_owner'
\set app :prefix '_app'
\set system :prefix '_system'
SELECT format('CREATE DATABASE %I OWNER %I', :'db', :'owner')
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = :'db')
\gexec
ALTER DATABASE :"db" OWNER TO :"owner";
REVOKE ALL ON DATABASE :"db" FROM PUBLIC;
SELECT DISTINCT format('REVOKE ALL ON DATABASE %I FROM %I', :'db', pg_get_userbyid(acl.grantee))
FROM pg_database, aclexplode(datacl) AS acl
WHERE datname = :'db' AND acl.grantee NOT IN (0, datdba)
    AND pg_get_userbyid(acl.grantee) NOT IN (:'app', :'system')
\gexec
GRANT CONNECT ON DATABASE :"db" TO :"app", :"system";
SQL
    # Never grants on existing tables or functions: their grants belong to the migrations.
    admin --dbname="$1" --set=prefix="$2" <<'SQL'
\set owner :prefix '_owner'
\set app :prefix '_app'
\set system :prefix '_system'
REVOKE ALL ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO :"app", :"system";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"app", :"system";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO :"app", :"system";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
SQL
}

tries=0
until pg_isready --quiet; do
    tries=$((tries + 1))
    if [ "$tries" -ge 60 ]; then
        echo "postgres-init: PostgreSQL at $PGHOST does not accept connections" >&2
        exit 1
    fi
    sleep 1
done

# Role names are cut at 63 bytes; <name>_system must stay below.
set -f
for name in $SERVICE_DATABASES $TEST_DATABASES; do
    case $name in
        [a-z]*[!a-z0-9_]* | [!a-z]*)
            echo "postgres-init: '$name' is not a valid name: lowercase letters, digits and underscores, starting with a letter" >&2
            exit 1
            ;;
    esac
    if [ "${#name}" -gt 56 ]; then
        echo "postgres-init: '$name' is longer than 56 characters" >&2
        exit 1
    fi
done

admin --dbname=postgres --command='REVOKE ALL ON DATABASE postgres, template1 FROM PUBLIC'
for name in $SERVICE_DATABASES; do
    ensure_roles "$name"
    ensure_database "$name" "$name"
    ensure_database "${name}_test" "$name"
done
for name in $TEST_DATABASES; do
    ensure_roles "$name"
    ensure_database "${name}_test" "$name"
done

echo "postgres-init: databases and roles of $SERVICE_DATABASES $TEST_DATABASES are in place"
