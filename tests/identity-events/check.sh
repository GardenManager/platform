#!/bin/sh
# make test-identity-events: starts identity with authentik, Kafka, the Collector and VictoriaTraces, then checks the
# event backbone from the API to a consumer: alice creates an organization and a tenant, whose three events wait in the
# outbox of identity; a relay publishes them and is killed between the delivery reports and the mark, so nothing is
# marked; identity-relay publishes them again; a consumer built on the consumer runtime handles each event once, in its
# tenant or in none, in the trace of the request that wrote it. At the end, also when a step failed, starts
# identity-relay again if the run left it stopped and waits until it has emptied the outbox, saying so with its logs
# when it has not, then removes the organization of the run with what it holds, the tuples they grant where OpenFGA
# runs, the consumer and the killed relay, and fails when the organization or its tuples could not be removed. A
# further signal does not stop the cleanup. Leaves identity and identity-relay running. Run from the repository root.
set -eu

IDENTITY_EVENTS_STATE=$(mktemp -d)
IDENTITY_EVENTS_GROUP="identity-events-check-$(od -An -N6 -tx1 /dev/urandom | tr -d ' ')"
export IDENTITY_EVENTS_STATE IDENTITY_EVENTS_GROUP

compose() {
    docker compose --progress quiet --file compose.yaml --file tests/identity-events/compose.yaml \
        --profile core --profile events --profile obs "$@"
}

# Set while this script holds identity-relay stopped.
relay_stopped=

cleanup() {
    status=$?
    # A further signal does not end the cleanup.
    trap : HUP INT TERM
    if [ "$status" -ne 0 ]; then
        compose logs --no-color identity-relay identity-relay-faulty identity-events-consumer >&2 || true
    fi
    if [ -n "$relay_stopped" ]; then
        # The faulty relay may still hold the leader lock.
        compose rm --stop --force identity-relay-faulty >/dev/null 2>&1 || true
        restarted=$(date -u +%Y-%m-%dT%H:%M:%SZ)
        if ! { compose up --detach --no-deps identity-relay && check drained 60; }; then
            compose logs --no-color --since "$restarted" identity-relay >&2 || true
            printf 'FAIL  identity-relay did not start again and empty the outbox of identity\n' >&2
            [ "$status" -ne 0 ] || status=1
        fi
    fi
    if [ -f "$IDENTITY_EVENTS_STATE/run.json" ] && ! remove; then
        printf 'FAIL  the organization of the run and what it holds could not be removed: %s\n' "$(cat "$IDENTITY_EVENTS_STATE/run.json")" >&2
        [ "$status" -ne 0 ] || status=1
    fi
    compose rm --stop --force identity-relay-faulty identity-events-consumer >/dev/null 2>&1 || true
    rm -rf "$IDENTITY_EVENTS_STATE"
    exit "$status"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
check() { compose run --rm --no-deps -T identity-events-check php /srv/gm/tests/identity-events/check.php "$@"; }
# Removes the run, and its tuples while openfga of the authz profile runs.
remove() {
    if compose --profile authz ps --status running --services | grep -qx openfga; then
        check remove openfga
    else
        check remove
    fi
}
pending() { check pending | tr -d '\r'; }
exit_code() { docker inspect --format '{{.State.ExitCode}}' "$(compose ps --all --quiet "$1")"; }
exited() { compose ps --all --status exited --services | grep -qx "$1"; }

wait_for() {
    seconds=$1
    description=$2
    shift 2
    deadline=$(($(date +%s) + seconds))
    until "$@"; do
        [ "$(date +%s)" -lt "$deadline" ] || fail "$description within ${seconds} s"
        sleep 1
    done
}

step 'Start'
if ! compose up --detach --wait --wait-timeout 300 identity kafka-init otel-collector victoria-traces \
    || ! compose run --rm --no-deps identity-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet; then
    sh docker/init-logs.sh postgres-init authentik-init kafka-init
    fail 'identity, Kafka and VictoriaTraces start'
fi
compose build --quiet identity-relay-faulty identity-events-consumer identity-events-check
check setup

step 'An empty outbox, then no relay'
compose up --detach --no-deps identity-relay
check drained 120
relay_stopped=1
compose stop identity-relay
ok 'identity-relay published what the outbox held and stopped'

step 'An organization and a tenant through the API'
compose up --detach --no-deps identity-events-consumer
check create
[ "$(pending)" = '3 0' ] || fail "the events of the run were published without a relay: $(pending)"
ok 'the outbox holds the three events of the run, unpublished'

step 'Kill between produce and mark'
compose up --detach --no-deps identity-relay-faulty
wait_for 60 'identity-relay-faulty kills itself' exited identity-relay-faulty
[ "$(exit_code identity-relay-faulty)" = 137 ] || fail "identity-relay-faulty exited with $(exit_code identity-relay-faulty), not 137"
compose logs --no-color --no-log-prefix identity-relay-faulty | grep -qF 'Killing the relay before it marks' || fail 'identity-relay-faulty died elsewhere'
[ "$(pending)" = '3 0' ] || fail "the killed relay marked events: $(pending)"
check topic once
ok 'the broker holds each event once and the outbox still all three, unmarked'

step 'Restart'
compose up --detach --no-deps identity-relay
relay_stopped=
check drained 60
check topic twice
ok 'identity-relay published the three events again and cleared them'

step 'One effect per event, in the trace of its request'
check effects 60
events=$(check events | tr -d '\r')
[ "$(printf '%s\n' "$events" | grep -c .)" = 3 ] || fail "the run has no three events: $events"
for event in $events; do
    compose logs --no-color --no-log-prefix identity-events-consumer | grep -F "The inbox already holds the event $event;" >/dev/null \
        || fail "the consumer did not absorb the second copy of the event $event in its inbox"
done
ok 'the inbox absorbed the second copy of each event'
check trace
