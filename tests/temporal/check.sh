#!/bin/sh
# make test-temporal: checks the temporal profile and the worker of identity in a private Compose project:
# `docker compose --profile temporal up` starts Temporal, its PostgreSQL, its UI, identity-worker and identity-starter,
# which waits for a database, without core; the hello workflow runs its activity end to end, started through ext-grpc,
# in worker processes that keep their kernel and reset its services between activities; a failed activity is tried
# again; a completed workflow id does not start again; an exported history replays, and one of another activity does
# not; a stopped worker finishes its activity; a changed file starts the worker again; the workflows outlive a restart;
# and the prod image of the worker, built from the Dockerfile of the service, polls the task queue. Removes the
# project, its volumes and images on exit.
# tests/temporal/check.sh [--cache=gha]
set -eu

COMPOSE_PROJECT_NAME="gm-temporal-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/temporal/compose.yaml
export COMPOSE_PROJECT_NAME COMPOSE_FILE
prod_worker=$COMPOSE_PROJECT_NAME-prod-worker
prod_image=$COMPOSE_PROJECT_NAME-identity-worker-prod
history=apps/identity/var/$COMPOSE_PROJECT_NAME

compose() { docker compose --profile temporal "$@"; }

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        compose logs --no-color temporal-migrate temporal temporal-namespace identity-worker >&2 || true
        docker logs "$prod_worker" >&2 2>/dev/null || true
    fi
    docker rm --force --volumes "$prod_worker" >/dev/null 2>&1 || true
    compose down --volumes --rmi local --remove-orphans --timeout 5
    docker image rm "$prod_image" >/dev/null 2>&1 || true
    rm -rf "$history"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
client() { compose exec -T identity-worker php /srv/gm/tests/temporal/check.php "$@"; }
temporal() { compose --progress quiet run --rm --no-deps -T temporal-cli "$@"; }
replay() { compose exec -T identity-worker php bin/console temporal:workflow:replay hello --history-file="var/$COMPOSE_PROJECT_NAME/$1"; }
start() { compose up -d --wait --wait-timeout 180 || fail 'the temporal profile does not start'; }

step 'docker compose --profile temporal up'
start
running=$(compose ps --services --status running | sort | tr '\n' ' ')
[ "$running" = 'audit-worker identity-starter identity-worker temporal temporal-postgres temporal-ui ' ] || fail "the temporal profile runs: $running"
compose exec -T temporal-ui wget -qO- http://127.0.0.1:8080/api/v1/namespaces/garden-manager | grep -q '"garden-manager"' \
    || fail 'the UI does not show the namespace garden-manager'
ok 'the profile runs Temporal, its PostgreSQL, its UI, which shows the namespace, the workers of identity and audit and the starter, without core'

step 'The hello workflow'
client hello 6 > /dev/null
ok 'six workflows ran their activity, in processes that kept their kernel and reset its services after each'
client retry
ok 'an activity that fails twice succeeds at its third attempt'
client duplicate
ok 'a completed workflow id does not start again'
compose logs --no-color --no-log-prefix identity-worker | grep -q '^{"datetime":.*"message":"The hello activity runs\."' \
    || fail 'the log of the worker has no JSON line of the activity'
ok 'the log lines of the activities are JSON lines of the service'

step 'Replay of an exported history'
client start replayed 0
client result replayed
mkdir -p "$history"
temporal workflow show --workflow-id replayed --output json > "$history/hello.json"
replay hello.json || fail 'the history of the hello workflow does not replay'
sed 's/"hello\.greet"/"hello.other"/' "$history/hello.json" > "$history/other.json"
if replay other.json; then
    fail 'the history of a workflow with another activity replays'
fi
ok 'the exported history replays, and the one of another activity does not'

step 'A stop with an activity in progress'
client start stopped 4
sleep 2
compose stop identity-worker
[ "$(docker inspect --format '{{.State.ExitCode}}' "$(compose ps --all -q identity-worker)")" = 0 ] || fail 'the worker does not stop with 0'
start
client result stopped
ok 'the worker finished the activity before it stopped, so it did not run again'

step 'A changed file'
before=$(client hello 6)
touch apps/identity/tests/Fixture/Workflow/HelloActivity.php
deadline=$(($(date +%s) + 60))
while :; do
    after=$(client hello 1)
    printf '%s\n' "$before" | grep -qxF "$after" || break
    [ "$(date +%s)" -lt "$deadline" ] || fail 'the worker still runs the code from before the change after 60 s'
    sleep 1
done
ok 'the worker started again with the changed code'

step 'A restart of the profile'
compose down --timeout 40
start
client result replayed
ok 'the workflows outlive a restart, and the schemas and the namespace are kept'

step 'The prod image of the worker'
sh tools/build --target=prod "$@" identity-worker
compose stop identity-worker
docker run --detach --name "$prod_worker" --network "${COMPOSE_PROJECT_NAME}_default" \
    --env TEMPORAL_ADDRESS=temporal:7233 --env TEMPORAL_NAMESPACE=garden-manager --env OTEL_SDK_DISABLED=true \
    "$prod_image" > /dev/null
deadline=$(($(date +%s) + 60))
until [ "$(docker inspect --format '{{.State.Health.Status}}' "$prod_worker")" = healthy ]; do
    [ "$(date +%s)" -lt "$deadline" ] || fail 'the prod worker is not healthy within 60 s'
    sleep 1
done
[ "$(docker exec "$prod_worker" id -u)" = 10001 ] || fail 'the prod worker does not run as the user app'
docker exec "$prod_worker" php -m | grep -qx grpc || fail 'the prod worker has no ext-grpc'
docker logs "$prod_worker" 2>&1 | grep -q '"Started Worker".*"TaskQueue":"identity"' || fail 'the prod worker does not poll the task queue identity'
temporal task-queue describe --task-queue identity --output json | grep -q '"identity"' || fail 'no worker polls the task queue identity'
docker stop --timeout 40 "$prod_worker" > /dev/null
[ "$(docker inspect --format '{{.State.ExitCode}}' "$prod_worker")" = 0 ] || fail 'the prod worker does not stop with 0'
ok 'the prod image runs the same code base on RoadRunner, polls the task queue and stops with 0'
