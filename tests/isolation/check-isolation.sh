#!/bin/sh
# make test-isolation: tests/isolation/check-isolation.sh [iterations] [mutant iterations]
# Starts identity with its dependencies, PgBouncer in transaction mode and two more identity services: isolation-direct,
# connected to PostgreSQL, and isolation-pooled, connected through the pooler. Stores a tenant for alice and one for
# bob, runs the load of tests/isolation/k6/isolation.js against both services and checks the rows afterwards. Then it
# starts both services again with each mutant of tests/isolation/mutants.php mounted over the code and requires the
# load to fail a check of the tenant isolation. Removes the tenants, the pooler and both services at the end, also when
# a step failed. Run from the repository root.

set -u

iterations=${1:-2000}
mutant_iterations=${2:-400}

compose() {
    docker compose --progress quiet --file compose.yaml --file tests/isolation/compose.yaml "$@"
}

handover=$(mktemp -d) || exit 1
# Left running, the pooler and both services would be orphans of every compose command without this compose file.
trap '[ -f "$handover/run.json" ] && { check remove >/dev/null || echo "The tenants of the run could not be removed" >&2; }
compose --profile core rm --stop --force pgbouncer isolation-direct isolation-pooled >/dev/null 2>&1
rm -rf "$handover"' EXIT
trap 'exit 130' INT TERM HUP

check() {
    compose --profile core run --rm --no-deps -T --user "$(id -u):$(id -g)" --volume "$handover:/handover" \
        isolation-check php /tests/isolation/check-isolation.php "$1" /handover/run.json
}

mutate() {
    compose --profile core run --rm --no-deps -T --user "$(id -u):$(id -g)" --volume "$handover:/handover" \
        isolation-check php /tests/isolation/mutants.php "$@"
}

# The load against both services, with fresh access tokens; k6 writes the verdict of its checks to $handover/verdict.
load() {
    rm -f "$handover/verdict"
    check tokens || return 2
    compose --profile core run --rm --no-deps -T --user "$(id -u):$(id -g)" --volume "$handover:/handover" \
        --env ITERATIONS="$1" isolation-load
}

# Starts the pooler and both identity services, with the Compose file of a mutant if one is given.
start_targets() {
    files='--file compose.yaml --file tests/isolation/compose.yaml'
    if [ $# -gt 0 ]; then
        files="$files --file $1"
    fi
    # shellcheck disable=SC2086
    docker compose --progress quiet $files --profile core up --detach --wait --force-recreate pgbouncer isolation-direct isolation-pooled
}

if ! compose --profile core up --detach --wait identity \
    || ! compose --profile core run --rm --no-deps identity-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet; then
    sh docker/init-logs.sh postgres-init authentik-init
    exit 1
fi
compose --profile core build --quiet isolation-check isolation-direct isolation-pooled || exit 1
compose --profile core pull --quiet pgbouncer isolation-load || exit 1

status=0
echo '== both tenants on the same workers, directly and through the pooler'
if start_targets && check setup; then
    load "$iterations" || status=1
    [ "$(cat "$handover/verdict" 2>/dev/null)" = 'checks passed' ] || status=1
    check verify || status=1
else
    exit 1
fi

if ! mutants=$(mutate) || [ -z "$mutants" ]; then
    echo 'FAIL the mutants cannot be listed' >&2
    exit 1
fi
for mutant in $(printf '%s\n' "$mutants" | cut -f1); do
    line=$(mutate "$mutant" "$handover") || exit 1
    echo "== the mutant $mutant: $(printf '%s' "$line" | cut -f2)"
    if ! start_targets "$(printf '%s' "$line" | cut -f1)"; then
        echo "FAIL the identity services do not start with the mutant $mutant" >&2
        exit 1
    fi
    load "$mutant_iterations" >"$handover/$mutant.log" 2>&1
    code=$?
    grep '^FAIL ' "$handover/$mutant.log" | grep -v ' count>=' || true
    # k6 exits with 99 when a threshold failed; the verdict says whether a check of the isolation did.
    if [ "$code" -eq 99 ] && [ "$(cat "$handover/verdict" 2>/dev/null)" = 'isolation checks failed' ]; then
        echo "ok   the load fails a check of the tenant isolation with the mutant $mutant"
    else
        cat "$handover/$mutant.log" >&2
        echo "FAIL the load did not fail a check of the tenant isolation with the mutant $mutant (exit $code)" >&2
        status=1
    fi
done

exit $status
