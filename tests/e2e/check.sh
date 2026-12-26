#!/bin/sh
# make test-e2e: starts web, identity and audit with the OpenFGA of make fga-apply, Temporal with the starter and the
# worker of identity, identity-relay, Kafka, audit-consumer
# and notification-consumer of events and Grafana with VictoriaTraces of obs, applies the migrations of identity, audit
# and notification and runs the browser suite of tests/e2e in its container, or only the tests whose name matches the given filter. After
# the whole suite passed, it stops audit-consumer and requires the vertical slice test to fail naming the missing audit
# entry, starts the consumer again and runs the slice test once more on the same stack. When a step fails, the logs of
# every container of the run since its start go to var/e2e/logs. With E2E_CELL, the file of the runner settings of a
# deployed cell, it starts nothing and runs only the vertical slice test against that cell, with PROVIDER_API_TOKEN
# from the environment. Run from the repository root:
#   check.sh [<filter>]
#   E2E_CELL=<file of NAME=value lines> PROVIDER_API_TOKEN=... check.sh
set -eu

filter=${1:-}
since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
slice=VerticalSliceTest
missing='No audit entry of the creation of tenant'
consumer_stopped=0

compose() {
    docker compose --progress quiet --profile core --profile authz --profile events --profile obs --profile temporal "$@"
}

suite() {
    docker compose --progress quiet --file compose.yaml --file tests/e2e/compose.yaml --profile core \
        run --rm --no-deps --build --quiet-build -T "$@"
}

collect_logs() {
    mkdir -p var/e2e/logs
    for service in $(compose ps --all --services); do
        compose logs --no-color --timestamps --since "$since" "$service" > "var/e2e/logs/$service.log" 2>&1 || true
    done
    echo "The logs of the run are in var/e2e/logs." >&2
}

# The settings of the cell's file are lines NAME=value; the token stays out of it.
if [ -n "${E2E_CELL:-}" ]; then
    : "${PROVIDER_API_TOKEN:?set PROVIDER_API_TOKEN to the token of the provider that may manage the users of the cell}"
    # A token pasted into read keeps the escape sequences of bracketed paste, which no HTTP header may hold.
    case $PROVIDER_API_TOKEN in
        *[![:graph:]]*)
            echo 'PROVIDER_API_TOKEN holds a space or a control character, such as the marks of a bracketed paste' >&2
            exit 2
            ;;
    esac
    set --
    while IFS= read -r line || [ -n "$line" ]; do
        case $line in '' | '#'*) continue ;; esac
        set -- "$@" --env "$line"
    done < "$E2E_CELL"
    exec docker compose --progress quiet --file compose.yaml --file tests/e2e/compose.yaml --profile core \
        run --rm --no-deps --build --quiet-build -T "$@" --env PROVIDER_API_TOKEN e2e php vendor/bin/phpunit --filter "$slice"
fi

trap '[ "$consumer_stopped" -eq 0 ] || compose start audit-consumer || true' EXIT
trap 'exit 1' HUP INT TERM

# Requires the slice test to fail on the audit entry while audit-consumer is stopped, then to pass once it is back.
without_consumer() {
    printf '\n== The vertical slice test while audit-consumer is stopped\n'
    consumer_stopped=1
    compose stop audit-consumer || return 1
    passed=1
    output=$(suite --env E2E_ARRIVAL_SECONDS=15 e2e php vendor/bin/phpunit --filter "$slice" 2>&1) || passed=0
    compose start audit-consumer || return 1
    consumer_stopped=0
    if [ "$passed" -eq 1 ]; then
        printf '%s\n' "$output" > var/e2e/without-consumer.log
        echo 'FAIL  the vertical slice test passed while audit-consumer was stopped; its output is in var/e2e/without-consumer.log' >&2
        return 1
    fi
    if ! printf '%s\n' "$output" | grep -F "$missing"; then
        printf '%s\n' "$output" > var/e2e/without-consumer.log
        echo 'FAIL  the vertical slice test failed without naming the missing audit entry; its output is in var/e2e/without-consumer.log' >&2
        return 1
    fi
    echo 'ok    the vertical slice test failed naming the missing audit entry'

    printf '\n== The vertical slice test again, with audit-consumer back\n'
    suite e2e php vendor/bin/phpunit --filter "$slice"
}

if ! compose up --detach --wait web identity identity-starter identity-worker audit audit-worker identity-relay audit-consumer notification-consumer grafana \
    || ! compose run --rm --no-deps identity-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet \
    || ! compose run --rm --no-deps audit-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet \
    || ! compose run --rm --no-deps notification-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet; then
    sh docker/init-logs.sh postgres-init authentik-init kafka-init
    collect_logs
    exit 1
fi

status=0
if [ -n "$filter" ]; then
    suite e2e php vendor/bin/phpunit --filter "$filter" || status=$?
else
    suite e2e php vendor/bin/phpunit || status=$?
    if [ "$status" -eq 0 ]; then
        without_consumer || status=1
    fi
fi
if [ "$status" -ne 0 ]; then
    collect_logs
fi
exit "$status"
