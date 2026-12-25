#!/bin/sh
# make test-workflow-replay: replays the histories of contracts/temporal against the workflows of every service with a
# .rr.yaml, in its worker image and a private Compose project, with the replayer of the SDK, and requires a history of each
# workflow type and one in which each activity type was scheduled, those of tests aside. Then it checks itself with the
# workflow of tests/workflow-replay/fixture, which it runs and records: an open run and a name are not recorded; two
# swapped activities fail with the names of the workflow and of the history, and the same change behind a version replays;
# and a workflow without a history fails. Removes the project and its images on exit.
set -eu

COMPOSE_PROJECT_NAME="gm-replay-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/workflow-replay/compose.yaml
export COMPOSE_PROJECT_NAME COMPOSE_FILE
work=$(mktemp -d)

compose() { docker compose --progress quiet --profile temporal "$@"; }

cleanup() {
    status=$?
    for container in $(docker ps --all --quiet --filter "label=com.docker.compose.project=$COMPOSE_PROJECT_NAME" --filter label=com.docker.compose.oneoff=True); do
        if [ "$status" -ne 0 ]; then docker logs --tail 40 "$container" >&2 || true; fi
        docker rm --force --volumes "$container" > /dev/null || true
    done
    compose down --volumes --rmi local --remove-orphans --timeout 5
    rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
# worker <service> <name> [<docker compose run option> ...]: starts RoadRunner with the worker of the service in the
# container $COMPOSE_PROJECT_NAME-<name>, with a kernel cache of its own.
worker() {
    service=$1 name=$COMPOSE_PROJECT_NAME-$2 var=$work/var/$2
    shift 2
    mkdir -p "$var"
    compose run --detach --no-deps --name "$name" --entrypoint dev-entrypoint \
        --env TEMPORAL_ADDRESS=replay-temporal:7233 --env OTEL_SDK_DISABLED=true \
        --volume "$var:/srv/gm/apps/$service/var" \
        --volume "$PWD/tests/workflow-replay:/srv/gm/tests/workflow-replay:ro" \
        "$@" "$service-worker" rr serve --silent > /dev/null
}
# fixture <code> <namespace>: the worker of identity with the code of the fixture and the history that the check recorded
# of it. A namespace of its own keeps the runs of the recorded code from the other workers of the task queue.
fixture() {
    worker identity "$1" --env HELLO_CODE="$1" --env TEMPORAL_NAMESPACE="$2" --volume "$work/histories:/srv/gm/contracts/temporal" \
        --volume "$PWD/tests/workflow-replay/fixture/HelloWorkflow.php:/srv/gm/apps/identity/tests/Fixture/Workflow/HelloWorkflow.php:ro" \
        --volume "$PWD/tests/workflow-replay/fixture/HelloActivity.php:/srv/gm/apps/identity/tests/Fixture/Workflow/HelloActivity.php:ro"
}
temporal() { compose exec -T replay-temporal temporal "$@" --address 127.0.0.1:7233 --namespace recorded; }
histories() {
    container=$COMPOSE_PROJECT_NAME-$1
    shift
    docker exec --interactive "$container" php /srv/gm/tests/workflow-replay/histories.php "$@"
}
await_worker() {
    deadline=$(($(date +%s) + 60))
    until docker exec "$COMPOSE_PROJECT_NAME-$1" curl -fsS -o /dev/null 'http://127.0.0.1:2114/ready?plugin=temporal' 2> /dev/null; do
        [ "$(date +%s)" -lt "$deadline" ] || fail "the worker $1 is not ready within 60 s"
        sleep 0.2
    done
}
# The workflow types of a service in the file of all registered types.
workflows() { sed -n "s/^workflow $1 //p" "$work/registered"; }

services=$(for file in apps/*/.rr.yaml; do basename "$(dirname "$file")"; done)

step 'Start'
# shellcheck disable=SC2046,SC2086
compose build --quiet $(printf '%s-worker ' $services)
compose up --detach --wait --wait-timeout 60 replay-temporal || fail 'the development server of Temporal does not start'
for service in $services; do worker "$service" "$service" --volume "$PWD/contracts/temporal:/srv/gm/contracts/temporal:ro"; done
mkdir "$work/histories"
fixture recorded recorded
for code in swapped versioned; do fixture "$code" garden-manager; done
for name in $services recorded swapped versioned; do await_worker "$name"; done
for service in $services; do histories "$service" registered "$service"; done > "$work/registered"
[ -s "$work/registered" ] || fail 'no worker registers a workflow or an activity'
ok "the workers of $(printf '%s' "$services" | tr '\n' ' ') run; workflows: $(grep -c '^workflow ' "$work/registered"), activities: $(grep -c '^activity ' "$work/registered")"

failed=''
step 'Replay of every history'
for service in $services; do
    # shellcheck disable=SC2046
    histories "$service" replay "$service" $(workflows "$service") || failed=1
done

step 'A history of every workflow and activity'
if histories identity complete /srv/gm/contracts/temporal < "$work/registered"; then
    ok 'every workflow has a history, and every activity was scheduled in one'
else
    failed=1
fi
[ -z "$failed" ] || fail 'see "Change a workflow" of docs/conventions/workflows.md'

step 'A recorded run'
id=01JZ0000000000000000000000
temporal workflow execute --type hello --task-queue identity --workflow-id "hello/$id" --input "\"$id\"" > /dev/null
temporal workflow show --workflow-id "hello/$id" --output json > "$work/run.json"
record() { histories recorded write /srv/gm/contracts/temporal completed > "$work/output" 2>&1; }
if sed 's/EVENT_TYPE_WORKFLOW_EXECUTION_COMPLETED/EVENT_TYPE_WORKFLOW_TASK_COMPLETED/' "$work/run.json" | record; then
    fail 'a run that did not end is recorded'
fi
grep -q '^FAIL  The input is of a run that did not end by itself' "$work/output" || fail "an open run fails with: $(cat "$work/output")"
if sed "s/$(printf '"%s"' "$id" | base64)/$(printf '"Jo Example"' | base64)/" "$work/run.json" | record; then
    fail 'a history with a name is recorded'
fi
grep -qxF 'FAIL  The input holds more than ids: "Jo Example"' "$work/output" || fail "a history with a name fails with: $(cat "$work/output")"
record < "$work/run.json" || fail "the run is not recorded: $(cat "$work/output")"
recorded=$work/histories/identity/hello/completed.json
if grep -qE '"identity":|"stackTrace"|TASK_QUEUE_KIND_STICKY' "$recorded" || ! grep -q '"identity":' "$work/run.json"; then
    fail 'the recorded history names the worker'
fi
histories recorded replay identity hello > /dev/null || fail 'the recorded history does not replay'
ok 'a closed run is recorded without its worker and replays; an open one and one with a name are refused'

step 'Two swapped activities'
if histories swapped replay identity hello > "$work/output" 2>&1; then
    fail 'the workflow with swapped activities replays'
fi
grep -qxF 'FAIL  The workflow hello of identity does not replay contracts/temporal/identity/hello/completed.json:' "$work/output" \
    || fail "the swapped activities fail with: $(cat "$work/output")"
ok 'the replay fails and names the workflow and the history'
histories versioned replay identity hello > /dev/null || fail 'the same change behind a version does not replay'
ok 'the same change behind a version replays'

step 'A workflow without a history'
histories identity registered identity --fixtures > "$work/fixtures"
if histories identity complete /srv/gm/contracts/temporal < "$work/fixtures" > "$work/output" 2>&1; then
    fail 'a workflow without a history passes'
fi
for line in 'The workflow hello of identity has no history in contracts/temporal/identity/hello.' 'No history schedules the activity hello.greet of identity.'; do
    grep -qxF "FAIL  $line" "$work/output" || fail "a workflow without a history fails with: $(cat "$work/output")"
done
ok 'the check fails and names the workflow and its activity'
