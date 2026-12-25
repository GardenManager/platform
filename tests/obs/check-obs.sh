#!/bin/sh
# make test-obs: runs the unit tests authz.yaml and deltas.yaml of docker/vmalert/tests, starts web and identity with the obs profile,
# recreating them, the Collector and Grafana, checks the start log of the Collector, then runs tests/obs/check-obs.php
# against them: the traces and log lines of a login, the standard output of both services, the metrics of requests to
# several worker threads of identity, the time of a request on one worker thread of identity with and without the SDK,
# consecutive requests while web runs one worker thread, the time of a request on that thread with and without the SDK,
# thousands of requests on it while web exports to a Collector without the backends of obs, and the recording rules.
# Restores web and identity as `make up` starts them. Run from the repository root.

set -u

compose() {
    docker compose --progress quiet --file compose.yaml --file tests/obs/compose.yaml "$@"
}

# Starts the service with the override files given, one worker thread unless none is given.
start_service() {
    service=$1
    shift
    files=''
    for file in "$@"; do
        files="$files --file tests/obs/$file"
    done
    # shellcheck disable=SC2086
    docker compose --progress quiet --file compose.yaml $files --profile core up --detach --wait --no-deps "$service"
}

check() {
    compose --profile core --profile obs run --rm --no-deps -T obs-check php /tests/obs/check-obs.php "$@"
}

# Prints the log of a Collector container once it is ready, or its last lines when it is not within 30 s.
ready_log() {
    log=''
    for _ in $(seq 1 30); do
        log=$(docker logs "$1" 2>&1)
        case $log in *'Everything is ready'*) printf '%s\n' "$log" && return 0 ;; esac
        sleep 1
    done
    printf '%s\n' "$log" | tail -n 5
    return 1
}

# Checks that the start log of the Collector of the stack names no deprecated component or setting.
check_collector_start() {
    if ! log=$(ready_log "$(compose --profile core ps --quiet otel-collector)"); then
        printf 'FAIL  collector start: the Collector did not start within 30 s:\n%s\n' "$log"
        return 1
    fi
    deprecated=$(printf '%s\n' "$log" | grep -i 'deprecat')
    if [ -n "$deprecated" ]; then
        printf 'FAIL  collector start: the Collector logs a deprecation at start:\n%s\n' "$deprecated"
        return 1
    fi
    echo 'ok    collector start: the Collector starts from docker/otel-collector/config.yaml without a deprecated component or setting'
}

median() {
    printf '%s\n' "$1" | sed -n 's/.*median \([0-9.]*\) ms.*/\1/p'
}
p95() {
    printf '%s\n' "$1" | sed -n 's/^measure .*p95 \([0-9.]*\) ms.*/\1/p'
}

status=0
printf '== the recording rules of the checks and the query of the deltas\n'
compose --profile obs run --rm --no-deps -T vmalert-tool unittest --files tests/authz.yaml --files tests/deltas.yaml || status=1
# A running Collector keeps the configuration it started with: recreate it, and the services that export to it.
if ! compose --profile core --profile obs up --detach --wait --force-recreate otel-collector web identity grafana vmalert \
    || ! compose --profile core --profile authz --profile temporal up --detach --wait identity-starter identity-worker \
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

check metrics || status=1
identity_token=$(check token) || status=1
if start_service identity compose.worker.yaml compose.untraced.yaml; then
    identity_untraced=$(printf '%s\n' "$identity_token" | check measure-identity untraced) || status=1
    printf '%s\n' "$identity_untraced"
else
    status=1
fi
if start_service identity compose.worker.yaml; then
    printf '%s\n' "$identity_token" | check measure-identity traced "$(p95 "${identity_untraced:-}")" || status=1
else
    status=1
fi
start_service identity || status=1

if start_service web compose.worker.yaml; then
    check worker || status=1
    traced=$(check measure traced) || status=1
    printf '%s\n' "$traced"
else
    status=1
fi
if start_service web compose.worker.yaml compose.untraced.yaml; then
    untraced=$(check measure untraced) || status=1
    printf '%s\n' "$untraced"
else
    status=1
fi

# Thousands of requests to web on one worker thread while it exports to a Collector without the backends of obs: each
# export answered, what the Collector cannot deliver dropped, and no request slower for it.
check_without_obs() {
    # shellcheck disable=SC2086
    docker compose --progress quiet $without_obs --profile core up --detach --wait --no-deps --force-recreate \
        otel-collector-without-obs web || return 1
    # shellcheck disable=SC2086
    collector=$(docker compose $without_obs --profile core ps --quiet otel-collector-without-obs)
    if ! ready_log "$collector" >/dev/null; then
        echo 'FAIL  collector without obs: the Collector did not start within 30 s'
        return 1
    fi
    since=$(date +%s)
    result=0
    check without-obs "$(p95 "${untraced:-}")" || result=1

    log=$(docker logs "$collector" 2>&1)
    refused=$(printf '%s\n' "$log" | grep -E 'sending queue is full|Refusing data')
    if [ -n "$refused" ]; then
        printf 'FAIL  collector without obs: the Collector refused exports:\n%s\n' "$(printf '%s\n' "$refused" | head -n 3)"
        result=1
    elif ! printf '%s\n' "$log" | grep -q 'Dropping data'; then
        echo 'FAIL  collector without obs: the Collector dropped no data, so it reached a backend'
        result=1
    else
        echo 'ok    collector without obs: the Collector of docker/otel-collector/config.yaml without the backends of obs dropped what it could not deliver and refused no export'
    fi
    failed=$(docker logs --since "$since" "$(compose --profile core ps --quiet web)" 2>/dev/null | grep '"channel":"opentelemetry"')
    if [ -n "$failed" ]; then
        printf 'FAIL  web without obs: the SDK logged:\n%s\n' "$(printf '%s\n' "$failed" | head -n 3 | cut -c 1-400)"
        result=1
    else
        echo 'ok    web without obs: the SDK of web logged no failed export'
    fi
    return $result
}

without_obs="--file compose.yaml --file tests/obs/compose.worker.yaml --file tests/obs/compose.without-obs.yaml"
check_without_obs || status=1
# shellcheck disable=SC2086
collector=$(docker compose $without_obs --profile core ps --all --quiet otel-collector-without-obs)
network=''
if [ -n "$collector" ]; then
    network=$(docker inspect --format '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{end}}' "$collector")
    docker rm --force "$collector" >/dev/null
fi
start_service web || status=1
[ -z "$network" ] || docker network rm "$network" >/dev/null || status=1
check rules || status=1

if [ -n "$(median "${traced:-}")" ] && [ -n "$(median "${untraced:-}")" ]; then
    awk -v traced="$(median "$traced")" -v untraced="$(median "$untraced")" \
        'BEGIN { printf "the SDK, flush included, adds %.2f ms to the median request of one worker thread\n", traced - untraced }'
fi

exit $status
