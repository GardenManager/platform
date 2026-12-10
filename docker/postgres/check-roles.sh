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
    if output=$(admin --command="ALTER ROLE ${ADDED}_app BYPASSRLS" \
        --command="GRANT CONNECT ON DATABASE $ADDED TO PUBLIC, ${other}_app") &&
        output=$(psql_at --dbname="$ADDED" \
            --command="ALTER DEFAULT PRIVILEGES FOR ROLE ${ADDED}_owner GRANT EXECUTE ON FUNCTIONS TO PUBLIC"); then
        run_init 'init.sh runs again on existing databases'
        expect "${ADDED}_app has lost the BYPASSRLS set by hand" f \
            admin --command="SELECT rolbypassrls FROM pg_roles WHERE rolname = '${ADDED}_app'"
    else
        fail "cannot introduce drift: $output"
    fi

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
        expect "${1}_$suffix logs in, is no superuser, creates no databases or roles, bypassrls=$bypass" \
            "t|f|f|f|f|$bypass" \
            admin --command="SELECT rolcanlogin, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls
                FROM pg_roles WHERE rolname = '${1}_$suffix'"
    done
    if output=$(PGPASSWORD=wrong psql_at --username="${1}_app" --dbname=postgres --command='SELECT 1'); then
        fail "${1}_app logs in with a wrong password"
    else
        case $output in
            *'password authentication failed'*) ok "${1}_app needs its password over TCP" ;;
            *) fail "${1}_app with a wrong password failed for another reason: $output" ;;
        esac
    fi
    for database in postgres template1; do
        deny "${1}_app cannot connect to $database" as "${1}_app" "$database" 'SELECT 1'
    done
}

check_database() {
    prefix=$1 database=$2
    owner=${prefix}_owner app=${prefix}_app system=${prefix}_system
    intruder=${other}_app
    [ "$prefix" = "$other" ] && intruder=${ADDED}_app
    echo "== $database"

    expect "$database exists and belongs to $owner" "$owner" \
        admin --command="SELECT pg_get_userbyid(datdba) FROM pg_database WHERE datname = '$database'"
    expect "only $app, $owner and $system may connect to $database" "$app $owner $system" \
        admin --command="SELECT string_agg(rolname, ' ' ORDER BY rolname) FROM pg_roles
            WHERE rolcanlogin AND NOT rolsuper AND has_database_privilege(oid, '$database', 'CONNECT')"
    deny "$intruder cannot connect to $database" as "$intruder" "$database" 'SELECT 1'

    expect "$owner creates a table and owns it" "$owner" \
        as "$owner" "$database" "DROP TABLE IF EXISTS $TABLE; DROP SEQUENCE IF EXISTS ${TABLE}_seq;
            DROP FUNCTION IF EXISTS ${TABLE}_fn();
            CREATE TABLE $TABLE (id integer PRIMARY KEY, note text); CREATE SEQUENCE ${TABLE}_seq;
            CREATE FUNCTION ${TABLE}_fn() RETURNS integer LANGUAGE sql SECURITY DEFINER AS 'SELECT 1';
            SELECT tableowner FROM pg_tables WHERE schemaname = 'public' AND tablename = '$TABLE'"

    for role in "$app" "$system"; do
        expect "$role inserts, updates, reads and deletes rows" changed \
            as "$role" "$database" "INSERT INTO $TABLE VALUES (1, 'new'); UPDATE $TABLE SET note = 'changed';
                DELETE FROM $TABLE RETURNING note"
        expect "$role uses a sequence of $owner" t \
            as "$role" "$database" "SELECT nextval('${TABLE}_seq') > 0"
        deny "$role cannot call a function of $owner without a grant" as "$role" "$database" "SELECT ${TABLE}_fn()"
        deny "$role cannot create a table" as "$role" "$database" "CREATE TABLE ${TABLE}_denied (id integer)"
        deny "$role cannot create a schema" as "$role" "$database" "CREATE SCHEMA ${TABLE}_denied"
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
