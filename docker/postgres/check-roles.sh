#!/bin/sh
# Checks the databases and roles of init.sh from the catalog and by connecting as each role.
# Runs in the postgres-init container: sh /docker/postgres/check-roles.sh

set -u

# Added to the list, drifted by hand and repaired by init.sh, then dropped again.
ADDED=infra_check_added
TABLE=infra_check

main() {
    exec </dev/null
    set -f
    failures=0
    prefixes="$SERVICE_DATABASES $TEST_DATABASES"
    # shellcheck disable=SC2086
    other=$(first_of $prefixes)

    echo '== init.sh adds a database and repairs drift without a reset'
    run_init "init.sh adds $ADDED"
    if drift; then
        run_init 'init.sh runs again and takes the drift back'
    else
        fail "cannot introduce drift: $output"
    fi
    expect 'postgres and template1 grant nothing to other roles' 0 \
        admin --command="SELECT count(*) FROM pg_database, aclexplode(datacl) AS acl
            WHERE datname IN ('postgres', 'template1') AND acl.grantee <> datdba"

    for prefix in $prefixes $ADDED; do
        check_roles "$prefix"
        for database in $(databases_of "$prefix"); do
            check_database "$prefix" "$database"
        done
    done

    echo "== $ADDED is dropped"
    for database in $(databases_of "$ADDED"); do
        admin --command="DROP DATABASE IF EXISTS $database" >/dev/null
    done
    for suffix in owner app system; do
        admin --command="DROP ROLE IF EXISTS ${ADDED}_$suffix" >/dev/null
    done

    if [ "$failures" -gt 0 ]; then
        echo "== $failures check(s) failed"
        exit 1
    fi
    echo '== all checks passed'
}

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }

first_of() { echo "$1"; }

run_init() {
    if output=$(SERVICE_DATABASES="$SERVICE_DATABASES $ADDED" sh /docker/postgres/init.sh 2>&1); then
        ok "$1"
    else
        fail "$1: $output"
    fi
}

# Grants, attributes and settings on the roles and databases of $ADDED that init.sh has to take back.
drift() {
    output=$(admin --command="GRANT CREATE, TEMPORARY ON DATABASE $ADDED TO ${ADDED}_app WITH GRANT OPTION") &&
        output=$(as "${ADDED}_app" "$ADDED" "GRANT TEMPORARY ON DATABASE $ADDED TO ${other}_app") &&
        output=$(admin \
            --command="ALTER ROLE ${ADDED}_app BYPASSRLS CONNECTION LIMIT 0 VALID UNTIL '2001-01-01'" \
            --command="ALTER ROLE ${ADDED}_app SET work_mem = '1MB'" \
            --command="GRANT ${ADDED}_owner TO ${ADDED}_system" \
            --command="GRANT pg_read_all_settings TO ${ADDED}_app" \
            --command="GRANT CONNECT ON DATABASE $ADDED TO PUBLIC, ${other}_app" \
            --command="GRANT CONNECT ON DATABASE postgres TO ${ADDED}_system" \
            --command="GRANT CONNECT ON DATABASE template1 TO ${ADDED}_owner") &&
        output=$(psql_at --dbname="$ADDED" \
            --command="GRANT CREATE ON SCHEMA public TO ${ADDED}_system" \
            --command="ALTER SCHEMA public OWNER TO ${ADDED}_app" \
            --command="ALTER DEFAULT PRIVILEGES FOR ROLE ${ADDED}_owner GRANT EXECUTE ON FUNCTIONS TO PUBLIC" \
            --command="ALTER DEFAULT PRIVILEGES FOR ROLE ${ADDED}_owner IN SCHEMA public GRANT ALL ON TABLES TO ${ADDED}_app" \
            --command="GRANT EXECUTE ON FUNCTION lo_create(oid) TO ${ADDED}_app")
}

# A service has a database and a test twin; a test-only name has the twin alone.
databases_of() {
    case " $TEST_DATABASES " in
        *" $1 "*) echo "${1}_test" ;;
        *) echo "$1 ${1}_test" ;;
    esac
}

psql_at() {
    PGOPTIONS='-c client_min_messages=warning' \
        psql --no-psqlrc --quiet --set=ON_ERROR_STOP=1 --tuples-only --no-align "$@" 2>&1
}
admin() { psql_at --dbname=postgres "$@"; }

# as <role> <database> <sql>: over TCP with the role's password.
as() { PGPASSWORD=$ROLE_PASSWORD psql_at --username="$1" --dbname="$2" --command="$3"; }

# The privileges an ACL column grants, as "<grantee>:<privilege>[+grant]" in a fixed order.
acl_entries() {
    echo "SELECT string_agg(entry, ' ' ORDER BY entry COLLATE \"C\") FROM (
        SELECT format('%s:%s%s', CASE acl.grantee WHEN 0 THEN 'PUBLIC' ELSE pg_get_userbyid(acl.grantee) END,
            acl.privilege_type, CASE WHEN acl.is_grantable THEN '+grant' ELSE '' END) AS entry
        FROM $1, aclexplode($2) AS acl WHERE $3) AS entries"
}

# sorted <entry>...: the entries in the order of acl_entries.
sorted() { printf '%s\n' "$@" | LC_ALL=C sort | tr '\n' ' ' | sed 's/ $//'; }

# expect <description> <expected output> <command>...
expect() {
    description=$1 expected=$2
    shift 2
    if ! actual=$("$@"); then
        fail "$description: $actual"
    elif [ "$actual" = "$expected" ]; then
        ok "$description"
    else
        fail "$description: got '$actual', expected '$expected'"
    fi
}

# deny <description> <command>...: the command fails for lack of a privilege, not for another reason.
deny() {
    description=$1
    shift
    if output=$("$@"); then
        fail "$description: it succeeded"
    else
        case $output in
            *'permission denied'* | *'must be owner'*) ok "$description" ;;
            *) fail "$description: failed for another reason: $output" ;;
        esac
    fi
}

check_roles() {
    echo "== roles of $1"
    for suffix in owner app system; do
        bypass=f
        [ "$suffix" = system ] && bypass=t
        expect "${1}_$suffix logs in without limits, is no superuser, creates no databases or roles, bypassrls=$bypass" \
            "t|t|f|f|f|f|-1|infinity|$bypass" \
            admin --command="SELECT rolcanlogin, rolinherit, rolsuper, rolcreatedb, rolcreaterole, rolreplication,
                rolconnlimit, rolvaliduntil, rolbypassrls FROM pg_roles WHERE rolname = '${1}_$suffix'"
        for database in postgres template1; do
            deny "${1}_$suffix cannot connect to $database" as "${1}_$suffix" "$database" 'SELECT 1'
        done
    done
    expect "the roles of $1 have no memberships and no settings" 0 \
        admin --command="SELECT (SELECT count(*) FROM pg_auth_members
                WHERE pg_get_userbyid(member) ~ '^${1}_(owner|app|system)\$'
                    OR pg_get_userbyid(roleid) ~ '^${1}_(owner|app|system)\$')
            + (SELECT count(*) FROM pg_db_role_setting WHERE pg_get_userbyid(setrole) ~ '^${1}_(owner|app|system)\$')"
    own=$(databases_of "$1")
    if output=$(PGPASSWORD=wrong psql_at --username="${1}_app" --dbname="${own%% *}" --command='SELECT 1'); then
        fail "${1}_app logs in with a wrong password"
    else
        case $output in
            *'password authentication failed'*) ok "${1}_app needs its password over TCP" ;;
            *) fail "${1}_app with a wrong password failed for another reason: $output" ;;
        esac
    fi
}

check_database() {
    prefix=$1 database=$2
    owner=${prefix}_owner app=${prefix}_app system=${prefix}_system
    intruder=${other}_app
    [ "$prefix" = "$other" ] && intruder=${ADDED}_app
    echo "== $database"

    expect "$database belongs to $owner, which alone has more than CONNECT on it" \
        "$owner $(sorted "$app:CONNECT" "$owner:CONNECT" "$owner:CREATE" "$owner:TEMPORARY" "$system:CONNECT")" \
        admin --command="SELECT pg_get_userbyid(datdba) || ' ' || ($(acl_entries pg_database datacl "datname = '$database'"))
            FROM pg_database WHERE datname = '$database'"
    expect "only $app, $owner and $system may connect to $database" "$app $owner $system" \
        admin --command="SELECT string_agg(rolname, ' ' ORDER BY rolname) FROM pg_roles
            WHERE rolcanlogin AND NOT rolsuper AND has_database_privilege(oid, '$database', 'CONNECT')"
    deny "$intruder cannot connect to $database" as "$intruder" "$database" 'SELECT 1'
    expect "the public schema belongs to the database owner, and $app and $system only use it" \
        "pg_database_owner $(sorted "$app:USAGE" "$system:USAGE" pg_database_owner:CREATE pg_database_owner:USAGE)" \
        as "$owner" "$database" "SELECT pg_get_userbyid(nspowner) || ' ' || ($(acl_entries pg_namespace nspacl "nspname = 'public'"))
            FROM pg_namespace WHERE nspname = 'public'"

    expect "$owner creates a table and owns it" "$owner" \
        as "$owner" "$database" "DROP TABLE IF EXISTS $TABLE; DROP SEQUENCE IF EXISTS ${TABLE}_seq;
            DROP FUNCTION IF EXISTS ${TABLE}_fn();
            CREATE TABLE $TABLE (id integer PRIMARY KEY, note text); CREATE SEQUENCE ${TABLE}_seq;
            CREATE FUNCTION ${TABLE}_fn() RETURNS integer LANGUAGE sql SECURITY DEFINER AS 'SELECT 1';
            SELECT tableowner FROM pg_tables WHERE schemaname = 'public' AND tablename = '$TABLE'"
    expect "$app and $system get row access to the table and use of the sequence, nothing more" \
        "$(sorted "$app:DELETE" "$app:INSERT" "$app:SELECT" "$app:UPDATE" "$system:DELETE" "$system:INSERT" "$system:SELECT" "$system:UPDATE")|$(sorted "$app:SELECT" "$app:USAGE" "$system:SELECT" "$system:USAGE")" \
        as "$owner" "$database" "SELECT ($(acl_entries pg_class relacl "relname = '$TABLE' AND acl.grantee <> relowner"))
            || '|' || ($(acl_entries pg_class relacl "relname = '${TABLE}_seq' AND acl.grantee <> relowner"))"

    for role in "$app" "$system"; do
        expect "$role inserts, updates, reads and deletes rows" changed \
            as "$role" "$database" "INSERT INTO $TABLE VALUES (1, 'new'); UPDATE $TABLE SET note = 'changed';
                DELETE FROM $TABLE RETURNING note"
        expect "$role uses a sequence of $owner" t \
            as "$role" "$database" "SELECT nextval('${TABLE}_seq') > 0"
        deny "$role cannot call a function of $owner without a grant" as "$role" "$database" "SELECT ${TABLE}_fn()"
        deny "$role cannot create a table" as "$role" "$database" "CREATE TABLE ${TABLE}_denied (id integer)"
        deny "$role cannot create a temporary table" as "$role" "$database" "CREATE TEMPORARY TABLE ${TABLE}_denied (id integer)"
        deny "$role cannot create a schema" as "$role" "$database" "CREATE SCHEMA ${TABLE}_denied"
        deny "$role cannot create a large object" as "$role" "$database" 'SELECT lo_create(0)'
        deny "$role cannot alter the table" as "$role" "$database" "ALTER TABLE $TABLE ADD COLUMN denied integer"
        deny "$role cannot truncate the table" as "$role" "$database" "TRUNCATE $TABLE"
        deny "$role cannot drop the table" as "$role" "$database" "DROP TABLE $TABLE"
    done
    as "$owner" "$database" "GRANT EXECUTE ON FUNCTION ${TABLE}_fn() TO $app" >/dev/null
    expect "$app calls the function once $owner grants it" 1 as "$app" "$database" "SELECT ${TABLE}_fn()"

    as "$owner" "$database" "ALTER TABLE $TABLE ENABLE ROW LEVEL SECURITY; ALTER TABLE $TABLE FORCE ROW LEVEL SECURITY;
        CREATE POLICY hide_rows ON $TABLE USING (false) WITH CHECK (true)" >/dev/null
    expect "a forced policy hides the rows $app writes from $app" 0 \
        as "$app" "$database" "INSERT INTO $TABLE VALUES (2, 'hidden'); SELECT count(*) FROM $TABLE"
    expect "the forced policy hides the rows from $owner" 0 \
        as "$owner" "$database" "SELECT count(*) FROM $TABLE"
    expect "$system bypasses the policy" 1 \
        as "$system" "$database" "SELECT count(*) FROM $TABLE"

    as "$owner" "$database" "DROP TABLE $TABLE; DROP SEQUENCE ${TABLE}_seq; DROP FUNCTION ${TABLE}_fn()" >/dev/null
}

main "$@"
