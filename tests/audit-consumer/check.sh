#!/bin/sh
# make test-audit-consumer: checks audit-consumer of apps/audit in a private Compose project with PostgreSQL, Kafka, the
# Collector and VictoriaMetrics: it waits for the migrations of audit before it joins its group; each audit event
# becomes one entry of its tenant with the values and the trace id of its event; a delivery again records nothing, also
# after the inbox forgot the event, which is then claimed again and committed without a retry or a dead letter; a record
# that is no valid audit event and an event of a month without a partition go to the dead-letter topic while the later
# events are recorded; audit-replay sends an event of a month without a partition back once the partition job created
# the month, where it is recorded once, reads no further than a dead letter that waits, fails without a broker, which
# it logs at error, and leaves every other dead letter; while PostgreSQL is stopped the group commits nothing and the consumer logs the loss
# of its database once, and once it is back it logs the return once and records every entry in the order of its offset;
# the metrics of the group and the sums of the runs of the replay. Removes the project and its volumes on exit.
set -eu

COMPOSE_PROJECT_NAME="gm-audit-consumer-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/audit-consumer/compose.yaml
COMPOSE_PROFILES=core,events,obs
AUDIT_CONSUMER_STATE=$(mktemp -d)
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES AUDIT_CONSUMER_STATE

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        docker compose logs --no-color audit-consumer audit-replay kafka-init >&2 || true
    fi
    docker compose down --volumes --remove-orphans --timeout 5
    rm -rf "$AUDIT_CONSUMER_STATE"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
check() { docker compose run --rm --no-deps -T audit-consumer-check "$@"; }
logs() { docker compose logs --no-color --no-log-prefix audit-consumer; }
replayed_by_loop() { docker compose logs --no-color --no-log-prefix audit-replay | grep -qxF "$1"; }
replay() { docker compose exec -T audit-replay php bin/console audit:dead-letters:replay; }
maintain() { docker compose run --rm --no-deps --entrypoint dev-entrypoint audit-partitions php bin/console audit:partitions:maintain; }
sql() { docker compose exec -T postgres psql -U postgres -d audit -XAtq -v ON_ERROR_STOP=1 -c "$1"; }
logged() { logs | grep -qF "$1"; }
failed_attempts() { logs | grep -F 'failed on attempt' || true; }
# The log of audit-consumer since PostgreSQL was stopped.
since_stop() { docker compose logs --no-color --no-log-prefix --since "$since" audit-consumer; }
exit_code() { docker inspect --format '{{.State.ExitCode}}' "$(docker compose ps --all --quiet audit-consumer)"; }
running() {
    if docker compose ps --all --status exited --services | grep -qx audit-consumer; then
        fail "audit-consumer exited with $(exit_code)"
    fi
}
assigned() { running && logged 'The event consumer was assigned'; }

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
docker compose build --quiet audit-consumer audit-replay audit-partitions audit-consumer-check
if ! docker compose up --detach --wait --wait-timeout 300 postgres postgres-init kafka kafka-init otel-collector victoria-metrics; then
    sh docker/init-logs.sh postgres-init kafka-init
    fail 'the data services start'
fi

step 'The consumer waits for the migrations of audit'
docker compose up --detach --no-deps audit-consumer
wait_for 60 'audit-consumer reports that it waits for the migrations' logged 'waits until the migrations of audit are applied'
sleep 5
running
if logged 'The event consumer joined the group'; then
    fail 'audit-consumer joined its group before the migrations were applied'
fi
docker compose run --rm --no-deps audit-migrate doctrine:migrations:migrate --no-interaction
wait_for 120 'audit-consumer is assigned the partitions after the migrations' assigned
ok 'audit-consumer joined its group once the migrations were applied'

step 'Each event one entry of its tenant or of the cell, in the trace of its request'
check produce changes changes
check entries changes 60
check committed changes 30
ok 'creations, changes, deletions and a change by a service for a user in two tenants, and a creation in the cell, each one entry'

step 'An event delivered again'
check produce twice twice
check committed twice 60
check entries twice 5
logged 'The inbox already holds the event' || fail 'audit-consumer did not report the second delivery'
ok 'the second delivery of an event recorded no second entry'

step 'An event delivered again after the inbox forgot it'
check produce forgotten once
check committed forgotten 60
check entries forgotten 30
check forget forgotten
before=$(failed_attempts | wc -l)
check produce again resend forgotten
check committed again 60
check entries again 5
check claimed again
check no-dead-letters again
[ "$(failed_attempts | wc -l)" -eq "$before" ] || fail 'audit-consumer retried the event whose entry exists'
logged 'processed before; the inbox holds it again' || fail 'audit-consumer did not report the event whose entry exists'
ok 'the event whose entry exists recorded no second entry and was claimed again and committed without a retry or a dead letter'

step 'Records that are no valid audit events'
check produce invalid invalid
check committed invalid 60
check entries invalid 30
check unrecorded invalid
check dead-letters invalid
ok 'an audit event without a time and a value that is no JSON are dead letters, and the next event is recorded'

step 'An event of a month without a partition'
check produce unpartitioned unpartitioned
check committed unpartitioned 90
check entries unpartitioned 30
check unrecorded unpartitioned
check dead-letters unpartitioned
ok 'the event failed on five attempts with SQLSTATE 23514 and is a dead letter, and the next event is recorded'

step 'An event of a month that the partition job is still to create'
check produce missing missing
check committed missing 120
check dead-letters missing
docker compose up --detach --no-deps audit-replay
wait_for 120 'the first run of audit-replay leaves the earlier dead letters and waits for the month, reading no further' \
    replayed_by_loop 'Replayed 0, left 3 and kept 1 waiting.'
check unrecorded missing
check unreplayed missing
if errors=$(docker compose exec -T -e KAFKA_BROKERS=nowhere.invalid:9092 audit-replay php bin/console audit:dead-letters:replay 2>&1 >/dev/null); then
    fail 'the replay succeeded without a broker'
fi
printf '%s\n' "$errors" | grep -qF 'The broker did not open the dead-letter topics' || fail "the replay without a broker failed otherwise: $errors"
printf '%s\n' "$errors" | grep -F '"level":"error","channel":"kafka"' | grep -F '"facility":"FAIL"' | grep -qF '"client":"replay-consumer"' \
    || fail "the replay without a broker did not log the broker it cannot reach: $errors"
maintain
[ "$(replay)" = 'Replayed 1, left 1 and kept 0 waiting.' ] || fail 'the replay did not send the event back once its month had a partition'
check entries missing 60
[ "$(replay)" = 'Replayed 0, left 0 and kept 0 waiting.' ] || fail 'a second replay sent a dead letter back'
check entries missing 5
check replayed missing
check unreplayed missing left
check unreplayed invalid
check unreplayed unpartitioned
[ "$(sql "SELECT to_regclass('audit_entry_2001_01') IS NULL")" = t ] || fail 'a partition was created for a month past the retention'
sql "DROP TABLE $(sql "SELECT 'audit_entry_' || to_char(date_trunc('month', now() AT TIME ZONE 'UTC') + interval '3 month', 'YYYY_MM')")"
check produce ahead ahead
check committed ahead 90
check dead-letters ahead
maintain
[ "$(replay)" = 'Replayed 1, left 0 and kept 0 waiting.' ] || fail 'the replay did not send back the event of a month created again'
check entries ahead 60
check replay-metrics 2 4 1
ok 'each event was recorded once after the partition job created its month, every other dead letter stayed, and the counters of the runs add up'

step 'PostgreSQL stopped'
since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
docker compose stop --timeout 10 postgres
check produce outage ordered 6
check uncommitted outage 15
running
since_stop | grep -qF 'The event consumer lost its database connection.' || fail 'audit-consumer did not log the loss of its database'
docker compose start postgres
check entries outage 120
check ordered outage
check committed outage 30
losses=$(since_stop | grep -cF 'The event consumer lost its database connection.' || true)
returns=$(since_stop | grep -cF 'The event consumer reconnected to its database after' || true)
[ "$losses" -eq 1 ] || fail "audit-consumer logged the loss of its database $losses times, not once"
[ "$returns" -eq 1 ] || fail "audit-consumer logged the return of its database $returns times, not once"
if since_stop | grep -qF -e 'failed on attempt' -e 'without its database connection'; then
    fail 'audit-consumer logged more than the loss and the return of its database while PostgreSQL was stopped'
fi
ok 'while PostgreSQL was stopped the group committed nothing and the consumer logged the loss once, and afterwards it logged the return once and recorded every entry in order'

step 'Metrics'
check metrics
