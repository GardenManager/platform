#!/bin/sh
# Creates the databases and roles named in SERVICE_DATABASES and TEST_DATABASES, or brings them back in line:
# role attributes, settings and memberships, and the privileges on the databases, their public schema,
# the owner's default privileges and the large-object functions. Tables and functions of the migrations are left alone.
# Every statement is idempotent: postgres-init runs it at every start.

set -eu

: "${SERVICE_DATABASES:?}" "${TEST_DATABASES?}" "${ROLE_PASSWORD:?}"

admin() {
    PGOPTIONS='-c client_min_messages=error' psql --no-psqlrc --quiet --set=ON_ERROR_STOP=1 "$@"
}

# <prefix>_owner, _app and _system; only _system bypasses row-level security.
ensure_roles() {
    admin --dbname=postgres --single-transaction --set=prefix="$1" --set=password="$ROLE_PASSWORD" <<'SQL'
CREATE TEMPORARY TABLE service_role ON COMMIT DROP AS
    SELECT :'prefix' || suffix AS name, suffix = '_system' AS bypass
    FROM unnest(ARRAY['_owner', '_app', '_system']) AS suffix;
SELECT format('CREATE ROLE %I', name) FROM service_role
WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = name)
\gexec
SELECT format(
    'ALTER ROLE %I LOGIN INHERIT NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION %s'
        ' CONNECTION LIMIT -1 VALID UNTIL %L PASSWORD %L',
    name, CASE WHEN bypass THEN 'BYPASSRLS' ELSE 'NOBYPASSRLS' END, 'infinity', :'password'
)
FROM service_role
\gexec
SELECT format('ALTER ROLE %I%s RESET ALL', rolname,
    CASE WHEN setdatabase = 0 THEN '' ELSE format(' IN DATABASE %I', datname) END)
FROM pg_db_role_setting
JOIN pg_roles ON pg_roles.oid = setrole
LEFT JOIN pg_database ON pg_database.oid = setdatabase
WHERE rolname IN (SELECT name FROM service_role)
\gexec
SELECT format('REVOKE %I FROM %I GRANTED BY %I CASCADE',
    pg_get_userbyid(roleid), pg_get_userbyid(member), pg_get_userbyid(grantor))
FROM pg_auth_members
WHERE pg_get_userbyid(member) IN (SELECT name FROM service_role)
    OR pg_get_userbyid(roleid) IN (SELECT name FROM service_role)
\gexec
SQL
}

# reset_database <database>: no privileges on it but its owner's, run in the postgres database.
RESET_DATABASE=$(cat <<'SQL'
SELECT DISTINCT format('REVOKE ALL ON DATABASE %I FROM %s CASCADE', datname,
    CASE acl.grantee WHEN 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(acl.grantee)) END)
FROM pg_database, aclexplode(datacl) AS acl
WHERE datname = :'db' AND acl.grantee <> datdba
\gexec
REVOKE ALL ON DATABASE :"db" FROM PUBLIC CASCADE;
SQL
)

# <database> belongs to <prefix>_owner, and only the roles of <prefix> connect to it.
ensure_database() {
    admin --dbname=postgres --set=db="$1" --set=owner="${2}_owner" <<'SQL'
SELECT format('CREATE DATABASE %I OWNER %I', :'db', :'owner')
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = :'db')
\gexec
SQL
    admin --dbname=postgres --single-transaction --set=db="$1" --set=prefix="$2" <<SQL
\\set owner :prefix '_owner'
\\set app :prefix '_app'
\\set system :prefix '_system'
ALTER DATABASE :"db" OWNER TO :"owner";
$RESET_DATABASE
GRANT ALL ON DATABASE :"db" TO :"owner";
GRANT CONNECT ON DATABASE :"db" TO :"app", :"system";
SQL
    admin --dbname="$1" --single-transaction --set=prefix="$2" <<'SQL'
\set owner :prefix '_owner'
\set app :prefix '_app'
\set system :prefix '_system'
ALTER SCHEMA public OWNER TO pg_database_owner;
SELECT DISTINCT format('REVOKE ALL ON SCHEMA public FROM %s CASCADE',
    CASE acl.grantee WHEN 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(acl.grantee)) END)
FROM pg_namespace, aclexplode(nspacl) AS acl
WHERE nspname = 'public' AND acl.grantee <> nspowner
\gexec
REVOKE ALL ON SCHEMA public FROM PUBLIC CASCADE;
GRANT USAGE ON SCHEMA public TO :"app", :"system";
SELECT DISTINCT format('ALTER DEFAULT PRIVILEGES FOR ROLE %I%s REVOKE ALL ON %s FROM %s CASCADE',
    :'owner',
    CASE defaclnamespace WHEN 0 THEN '' ELSE ' IN SCHEMA ' || quote_ident(nspname) END,
    CASE defaclobjtype
        WHEN 'r' THEN 'TABLES' WHEN 'S' THEN 'SEQUENCES' WHEN 'f' THEN 'FUNCTIONS'
        WHEN 'T' THEN 'TYPES' WHEN 'n' THEN 'SCHEMAS' WHEN 'L' THEN 'LARGE OBJECTS'
    END,
    CASE acl.grantee WHEN 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(acl.grantee)) END)
FROM pg_default_acl
LEFT JOIN pg_namespace ON pg_namespace.oid = defaclnamespace
CROSS JOIN LATERAL aclexplode(defaclacl) AS acl
WHERE defaclrole = :'owner'::regrole AND acl.grantee <> defaclrole
\gexec
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO :"app", :"system";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO :"app", :"system";
ALTER DEFAULT PRIVILEGES FOR ROLE :"owner" REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
SELECT DISTINCT format('REVOKE ALL ON FUNCTION %s FROM %s CASCADE', pg_proc.oid::regprocedure,
    CASE acl.grantee WHEN 0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(acl.grantee)) END)
FROM pg_proc
CROSS JOIN LATERAL aclexplode(coalesce(proacl, acldefault('f', proowner))) AS acl
WHERE pg_proc.oid IN ('lo_creat(integer)'::regprocedure, 'lo_create(oid)'::regprocedure,
        'lo_from_bytea(oid, bytea)'::regprocedure)
    AND acl.grantee <> proowner
\gexec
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

refuse() {
    echo "postgres-init: '$1' $2" >&2
    exit 1
}

# Role names are cut at 63 bytes; <name>_system must stay below.
set -f
for name in $SERVICE_DATABASES $TEST_DATABASES; do
    case $name in
        [a-z]*[!a-z0-9_]* | [!a-z]*) refuse "$name" 'is not lowercase letters, digits and underscores, starting with a letter' ;;
        postgres | template0 | template1) refuse "$name" 'is a database of PostgreSQL itself' ;;
    esac
    case " $SERVICE_DATABASES $TEST_DATABASES " in
        *" ${name}_test "*) refuse "${name}_test" "is also the test database of '$name'" ;;
    esac
    if [ "${#name}" -gt 56 ]; then
        refuse "$name" 'is longer than 56 characters'
    fi
done

for database in postgres template1; do
    admin --dbname=postgres --single-transaction --set=db="$database" <<SQL
$RESET_DATABASE
SQL
done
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
