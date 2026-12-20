#!/bin/sh
# make test-obs: starts web and identity with the obs profile, recreating them, the Collector and Grafana, checks the
# start log of the Collector, then runs tests/obs/check-obs.php against them: the traces and log lines of a login, the
# standard output of both services, consecutive requests while web runs one worker thread, and the time of a request on
# that thread with and without the SDK. Restores web as `make up` starts it. Run from the repository root.

set -u

compose() {
    docker compose --progress quiet --file compose.yaml --file tests/obs/compose.yaml "$@"
}

# Starts web with the override files given, one worker thread unless none is given.
start_web() {
    files=''
    for file in "$@"; do
        files="$files --file tests/obs/$file"
    done
    # shellcheck disable=SC2086
    docker compose --progress quiet --file compose.yaml $files --profile core up --detach --wait --no-deps web
}

check() {
    compose --profile core --profile obs run --rm --no-deps -T obs-check php /tests/obs/check-obs.php "$@"
}

# Checks that the start log of the Collector of the stack names no deprecated component or setting.
check_collector_start() {
    container=$(compose --profile core ps --quiet otel-collector)
    log=''
    for _ in $(seq 1 30); do
        log=$(docker logs "$container" 2>&1)
        case $log in *'Everything is ready'*) break ;; esac
        sleep 1
    done
    if ! printf '%s\n' "$log" | grep -q 'Everything is ready'; then
        printf 'FAIL  collector start: the Collector did not start within 30 s:\n%s\n' "$(printf '%s\n' "$log" | tail -n 5)"
        return 1
    fi
    deprecated=$(printf '%s\n' "$log" | grep -i 'deprecat')
    if [ -n "$deprecated" ]; then
        printf 'FAIL  collector start: the Collector logs a deprecation at start:\n%s\n' "$deprecated"
        return 1
    fi
    echo 'ok    collector start: the Collector starts from docker/otel-collector/config.yaml without a deprecated component or setting'
}

status=0
# A running Collector keeps the configuration it started with: recreate it, and the services that export to it.
if ! compose --profile core --profile obs up --detach --wait --force-recreate otel-collector web identity grafana \
    || ! compose --profile core run --rm --no-deps identity-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet; then
    sh docker/init-logs.sh postgres-init authentik-init otel-collector
    exit 1
fi
compose --profile core build --quiet obs-check || exit 1

check_collector_start || status=1
since=$(date +%s)
check traces || status=1
# The standard output only: FrankenPHP and Caddy write their own lines to the standard error.
for service in web identity; do
    docker logs --since "$since" "$(compose --profile core ps --quiet "$service")" 2>/dev/null \
        | check stdout "$service" || status=1
done

if start_web compose.worker.yaml; then
    check worker || status=1
    traced=$(check measure traced) || status=1
    printf '%s\n' "$traced"
else
    status=1
fi
if start_web compose.worker.yaml compose.untraced.yaml; then
    untraced=$(check measure untraced) || status=1
    printf '%s\n' "$untraced"
else
    status=1
fi
start_web || status=1

median() {
    printf '%s\n' "$1" | sed -n 's/.*median \([0-9.]*\) ms.*/\1/p'
}
if [ -n "$(median "${traced:-}")" ] && [ -n "$(median "${untraced:-}")" ]; then
    awk -v traced="$(median "$traced")" -v untraced="$(median "$untraced")" \
        'BEGIN { printf "the SDK, flush included, adds %.2f ms to the median request of one worker thread\n", traced - untraced }'
fi

exit $status
