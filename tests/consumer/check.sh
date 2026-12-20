#!/bin/sh
# Checks the event consumer of platform-messaging in a private Compose project with PostgreSQL, Kafka, the Collector,
# VictoriaMetrics, VictoriaTraces and vmalert, after the unit tests of the consumer alerts: each event handled once in
# its tenant and its trace, a duplicate absorbed by the inbox, a retry in place that later records of the key wait for,
# a handler kept out of another tenant, dead letters of refused records and their alert for each reason, two members of
# a group and a killed one, SIGTERM with a record in process, a retry longer than max.poll.interval.ms, a handler that
# blocks past it, the pruning of the inbox, the metrics, a record retried 150 times, more than the events a span keeps,
# whose stall alert is pending until it is handled and whose span holds the exceptions of the first attempts and the
# last, no stall alert firing through it all, the broker stopped, which a consumer logs at error, the Collector stopped,
# whose failed exports a consumer logs as lines of the OpenTelemetry SDK at error, and every line of the consumers a
# JSON line, those of librdkafka and of the OpenTelemetry SDK among them.
set -eu

COMPOSE_PROJECT_NAME="gm-consumer-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/consumer/compose.yaml
COMPOSE_PROFILES=core,events,obs
CONSUMER_STATE=$(mktemp -d)
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES CONSUMER_STATE

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        docker compose logs --no-color consumer-a consumer-b consumer-impatient kafka-init vmalert >&2 || true
    fi
    docker compose down --volumes --remove-orphans --timeout 5
    rm -rf "$CONSUMER_STATE"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
check() { docker compose run --rm --no-deps -T consumer-check "$@"; }
logs() { docker compose logs --no-color --no-log-prefix "$1"; }
exit_code() { docker inspect --format '{{.State.ExitCode}}' "$(docker compose ps --all --quiet "$1")"; }
exited() { docker compose ps --all --status exited --services | grep -qx "$1"; }
# How often a consumer was assigned partitions since its container was created.
assignments() { logs "$1" | grep -cF 'The event consumer was assigned' || true; }
assigned_at_least() {
    if exited "$1"; then
        fail "$1 exited with $(exit_code "$1")"
    fi
    [ "$(assignments "$1")" -ge "$2" ]
}
logged() { logs "$1" | grep -qF "$2"; }
# A line of librdkafka at error with the facility FAIL since the broker stopped.
broker_failed() {
    docker compose logs --no-color --no-log-prefix --since "$broker_stopped" "$1" \
        | grep -F '"level":"error","channel":"kafka"' | grep -qF '"facility":"FAIL"'
}
# A failed export, which the OpenTelemetry SDK logs at error, since the Collector stopped.
export_failed() {
    docker compose logs --no-color --no-log-prefix --since "$collector_stopped" "$1" \
        | grep -qF '"level":"error","channel":"opentelemetry","message":"Export failure"'
}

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

step 'The unit tests of the consumer alerts'
docker compose run --rm --no-deps -T vmalert-tool unittest --files tests/consumer.yaml

step 'Start'
docker compose build --quiet consumer-a consumer-check
if ! docker compose up --detach --wait --wait-timeout 300 postgres postgres-init kafka kafka-init otel-collector victoria-metrics victoria-traces vmalert; then
    sh docker/init-logs.sh postgres-init kafka-init
    fail 'the data services start'
fi
run_started=$(date +%s)
check setup

step 'Each event handled once, in its tenant and its trace'
docker compose up --detach --no-deps consumer-a
wait_for 60 'consumer-a is assigned the partitions' assigned_at_least consumer-a 1
check produce first ok 6 3
check handled first 60
check once first
check trace first
check committed first 30
ok 'consumer-a handled every event of six aggregates once, in version order, in the trace of the producer'

step 'The inbox past its retention'
check pruned 30
ok 'the inbox row of two days ago is gone'

step 'A duplicate delivery'
check produce twice twice
check handled twice 60
check committed twice 30
check once twice
logged consumer-a 'The inbox already holds the event' || fail 'consumer-a did not report the duplicate'
ok 'the second delivery of one event left one sample row and one inbox row'

step 'Two failed attempts, then success, and the later versions of the aggregate wait'
check produce retry retry
check handled retry 60
check once retry
[ "$(logs consumer-a | grep -cF 'failed on attempt' || true)" -ge 2 ] || fail 'consumer-a did not retry'
ok 'the first version was handled on its third attempt, before versions 2 and 3'

step 'A handler that writes into another tenant'
check produce foreign foreign
check committed foreign 60
check handled foreign 5
check unhandled foreign
check dead-letters foreign
ok 'row-level security refused the write, and after five attempts the record went to the dead-letter topic'

step 'Records that are no valid events, and one the handler refuses'
check produce invalid invalid
check produce refused unprocessable
check committed invalid 60
check committed refused 60
check handled invalid 5
check unhandled invalid
check unhandled refused
check dead-letters invalid
check dead-letters refused
ok 'the schema-invalid, undecodable and unprocessable records are dead letters, and the consumer went on'
for reason in retries-exhausted schema-invalid undecodable unprocessable; do
    check alert ConsumerDeadLettered firing 120 messaging.consumer.group.name=consumer-check reason="$reason"
done
ok 'the dead-letter alert of the group fires for each reason'

step 'Two members, and the partitions of a killed one'
docker compose up --detach --no-deps consumer-b
wait_for 60 'consumer-b is assigned partitions' assigned_at_least consumer-b 1
check produce shared ok 12 2
check handled shared 60
check once shared
docker compose kill consumer-a
check produce takeover ok 6 2
check handled takeover 60
check once takeover
ok 'consumer-b handled the records of the killed member once'

step 'SIGTERM with a record in process'
check produce slow slow 4000
sleep 2
started=$(date +%s)
docker compose stop --timeout 30 consumer-b
stopped=$(($(date +%s) - started))
[ "$(exit_code consumer-b)" = 0 ] || fail "consumer-b exited with $(exit_code consumer-b) after SIGTERM"
logged consumer-b 'The event consumer stopped and left the group' || fail 'consumer-b did not leave its group'
check once slow
check committed slow 5
ok "consumer-b finished the record in process, committed its offset and stopped after $stopped s"

step 'A retry longer than max.poll.interval.ms'
docker compose up --detach --no-deps consumer-impatient
wait_for 60 'consumer-impatient is assigned the partitions' assigned_at_least consumer-impatient 1
check produce outage outage 12
check handled outage 60
check once outage
if logged consumer-impatient 'left its group'; then
    fail 'consumer-impatient left its group during the retries'
fi
ok 'twelve transient failures over more than 7 s, and consumer-impatient stayed in its group'

step 'A handler that blocks past max.poll.interval.ms'
check produce stall slow 10000
check handled stall 60
wait_for 60 'consumer-impatient handles the record again' logged consumer-impatient 'The inbox already holds the event'
check committed stall 30
check once stall
logged consumer-impatient 'left its group' || fail 'consumer-impatient did not report that it left its group'
if exited consumer-impatient; then
    fail "consumer-impatient exited with $(exit_code consumer-impatient)"
fi
ok 'the offset commit after the blocked handler failed, and the inbox absorbed the record when it came again'

step 'Metrics'
check metrics

step 'A record retried 150 times'
# The rule looks a minute back for a processed record.
sleep 60
check produce stalled outage 150
check alert ConsumerStalled pending 90 messaging.consumer.group.name=consumer-check
check handled stalled 180
check attempts stalled 150
check alert ConsumerStalled inactive 120 messaging.consumer.group.name=consumer-check
fired=$(check fired ConsumerStalled $(($(date +%s) - run_started + 60)) | tr -d '\r')
[ "$fired" = 0 ] || fail "ConsumerStalled fired in $fired evaluations"
ok 'the stall alert was pending while the record was retried 150 times, cleared once it was handled, and never fired'

step 'Broker stopped'
broker_stopped=$(date -u +%Y-%m-%dT%H:%M:%SZ)
docker compose stop kafka
wait_for 30 'consumer-impatient logs the broker it cannot reach' broker_failed consumer-impatient
docker compose up --detach --wait --wait-timeout 120 --no-deps kafka
check produce back ok 2 2
check handled back 120
check once back
docker compose logs --no-color --no-log-prefix --since "$broker_stopped" consumer-impatient | check log-lines FAIL:error
ok 'consumer-impatient logged the broker it could not reach as JSON lines at error, with the facility of librdkafka, and went on once it was back'

step 'Collector stopped'
collector_stopped=$(date -u +%Y-%m-%dT%H:%M:%SZ)
docker compose stop otel-collector
wait_for 30 'consumer-impatient logs the export it cannot make' export_failed consumer-impatient
docker compose up --detach --wait --wait-timeout 60 --no-deps otel-collector
docker compose logs --no-color --no-log-prefix --since "$collector_stopped" consumer-impatient | check log-lines opentelemetry:error
ok 'consumer-impatient logged the exports it could not make as JSON lines of the OpenTelemetry SDK at error'

step 'Every line of the consumers a JSON line'
for consumer in consumer-a consumer-b consumer-impatient; do
    lines=$(logs "$consumer" | check log-lines)
    ok "$consumer: $lines"
done
