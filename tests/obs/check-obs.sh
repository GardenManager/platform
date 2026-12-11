#!/bin/sh
# make test-obs: starts web and identity with the obs profile, then runs tests/obs/check-obs.php against them: the
# traces and log lines of a login, the standard output of both services, consecutive requests while web runs one
# worker thread, and the time of a request on that thread with and without the SDK. Restores web as `make up` starts
# it. Run from the repository root.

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

status=0
if ! compose --profile core --profile obs up --detach --wait web identity grafana \
    || ! compose --profile core run --rm --no-deps identity-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet; then
    sh docker/init-logs.sh postgres-init authentik-init
    exit 1
fi
compose --profile core build --quiet obs-check || exit 1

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
