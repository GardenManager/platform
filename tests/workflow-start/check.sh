#!/bin/sh
# make test-workflow-start: checks in a private Compose project with PostgreSQL, Kafka, Temporal, the Collector and
# VictoriaMetrics, after the unit tests of the alerts, how identity-starter starts the workflows that the commands of
# identity ask for: a handler that throws leaves no workflow; the workflow of a committed command runs its activity,
# whose event is in the trace of the command; two starts of one id, and one more after it completed, make one execution;
# a starter killed between the start and the removal, and the next one, make one execution; while Temporal is away the
# starts wait, the events of the same commands are published, the loss is logged once, and every workflow starts once
# Temporal is back; a start that Temporal refuses waits alone, with its reason.
set -eu

COMPOSE_PROJECT_NAME="gm-start-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/workflow-start/compose.yaml
COMPOSE_PROFILES=core,events,obs,temporal
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES

# More than one read of the starter, whose batch is 100.
PROBES=120

compose() { docker compose --progress quiet "$@"; }

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        compose logs --no-color identity-starter identity-starter-faulty identity-worker identity-relay temporal-namespace >&2 || true
    fi
    compose down --volumes --rmi local --remove-orphans --timeout 5
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
logs() { compose logs --no-color --no-log-prefix "$@"; }
sql() { compose exec -T postgres psql -U postgres -v ON_ERROR_STOP=1 -Atc "$1" identity; }
starts() { sql 'SELECT count(*) FROM workflow_start'; }
events() { sql 'SELECT count(*) FROM outbox'; }
starts_are() { [ "$(starts)" = "$1" ]; }
events_are() { [ "$(events)" = "$1" ]; }
# Prints the trace id and then the id of each probe.
probe() { compose exec -T identity-probe php bin/console probe:workflow-start "$@" 2>/dev/null | grep -v '^{' | tr -d '\r'; }
temporal() { compose run --rm --no-deps -T temporal-cli "$@"; }
# The number of the executions that match a query.
count() { temporal workflow count --query "$1" --output json | sed -n 's/.*"count": *"\([0-9]*\)".*/\1/p'; }
executions() { count "WorkflowType='start-probe'"; }
executions_of() { count "WorkflowId='start-probe/$1'"; }
completed() { [ "$(count "ExecutionStatus='Completed'")" = "$1" ]; }
exited() { compose ps --all --status exited --services | grep -qx "$1"; }
exit_code() { docker inspect --format '{{.State.ExitCode}}' "$(compose ps --all --quiet "$1")"; }
# Whether the topic has version 2 of a probe, the event of its activity, in a trace.
event_in_trace() {
    compose exec -T kafka /opt/kafka/bin/kafka-console-consumer.sh --bootstrap-server kafka:9092 \
        --topic audit.events.v1 --from-beginning --timeout-ms 4000 2>/dev/null \
        | grep "\"resourceId\":\"$1\"" | grep '"aggregateversion":2' | grep -q "\"traceparent\":\"00-$2-"
}
metric() {
    compose exec -T identity-probe curl -fsS -G http://victoria-metrics:8428/api/v1/query --data-urlencode "query=$1" --data-urlencode latency_offset=1ms \
        | sed -n 's/.*"value":\[[^,]*,"\([0-9]*\)[."].*/\1/p'
}
reports_pending() { [ "$(metric 'max(last_over_time({__name__="workflow_start.pending"}[30s]))')" = "$PROBES" ]; }

wait_for() {
    seconds=$1
    description=$2
    shift 2
    deadline=$(($(date +%s) + seconds))
    until "$@"; do
        [ "$(date +%s)" -lt "$deadline" ] || fail "$description within ${seconds} s"
        sleep 0.5
    done
}

step 'The unit tests of the alerts'
compose run --rm --no-deps -T vmalert-tool unittest --files tests/workflow.yaml

step 'Start'
compose build --quiet identity-migrate identity-relay identity-worker identity-starter identity-probe identity-starter-faulty
compose up --detach --wait --wait-timeout 180 postgres postgres-init kafka kafka-init temporal otel-collector victoria-metrics \
    || { sh docker/init-logs.sh postgres-init kafka-init; fail 'the services do not start'; }
compose run --rm --no-deps -T temporal-namespace > /dev/null
compose up --detach --no-deps identity-starter identity-probe
wait_for 30 'identity-starter waits for the migrations' sh -c "docker compose logs --no-color identity-starter | grep -qF 'waits until the migrations of identity are applied'"
compose run --rm --no-deps -T identity-migrate doctrine:migrations:migrate --no-interaction --quiet
compose up --detach --no-deps identity-relay identity-worker
ok 'the starter waited until the migrations were applied'

step 'A handler that throws, and one that commits'
if compose exec -T identity-probe php bin/console probe:workflow-start 1 --fail > /dev/null 2>&1; then fail 'the handler did not throw'; fi
starts_are 0 || fail 'the handler that threw left a start'
output=$(probe 1)
trace=$(printf '%s\n' "$output" | sed -n 1p)
first=$(printf '%s\n' "$output" | sed -n 2p)
wait_for 30 'the workflow of the command completes' completed 1
[ "$(executions)" = 1 ] || fail 'the handler that threw left a workflow'
wait_for 15 'the events are published' events_are 0
wait_for 45 'the event of the activity is on its topic in the trace of the command' event_in_trace "$first" "$trace"
ok 'only the committed command started a workflow, and the event of its activity is in the trace of the command'

step 'Two starts of one id, and one more after it completed'
twice=$(probe 1 --starts=2 | sed -n 2p)
wait_for 15 'both starts are removed' starts_are 0
wait_for 30 'the workflow completes' completed 2
sql "INSERT INTO workflow_start (tenant_id, id, workflow_type, workflow_id, task_queue, input, traceparent, created_at, next_attempt_at)
     VALUES (gen_random_uuid(), gen_random_uuid(), 'start-probe', 'start-probe/$twice', 'identity', '[]', '00-$trace-00f067aa0ba902b7-01', now(), now())" > /dev/null
wait_for 15 'the later start is removed' starts_are 0
[ "$(executions_of "$twice")" = 1 ] || fail 'three starts of one id made more than one execution'
[ "$(logs identity-starter | grep -cF "The workflow start-probe/$twice was started before.")" = 2 ] || fail 'the starter does not log the two repeated starts'
ok 'three starts of one id made one execution, and all of them are gone'

step 'A starter killed between the start and the removal'
compose stop identity-starter
[ "$(exit_code identity-starter)" = 0 ] || fail 'the starter does not stop with 0'
killed=$(probe 1 | sed -n 2p)
compose up --detach --no-deps identity-starter-faulty
wait_for 30 'the faulty starter kills itself' exited identity-starter-faulty
[ "$(exit_code identity-starter-faulty)" = 137 ] || fail "the faulty starter exited with $(exit_code identity-starter-faulty), not 137"
starts_are 1 || fail 'the killed starter removed the start'
wait_for 30 'the workflow that the killed starter started completes' completed 3
compose up --detach --no-deps identity-starter
wait_for 30 'the next starter removes the start' starts_are 0
[ "$(executions_of "$killed")" = 1 ] || fail 'the start after the kill made another execution'
ok 'the start came again after the kill and made no second execution'

step 'Temporal away'
compose stop temporal
before=$(date +%s)
probe "$PROBES" > /dev/null
wait_for 10 'the events of the commands are published while Temporal is away' events_are 0
published=$(($(date +%s) - before))
starts_are "$PROBES" || fail "$(starts) of $PROBES starts wait"
wait_for 20 'VictoriaMetrics shows the waiting starts' reports_pending
ok "$PROBES events were published within $published s of the first command, and their $PROBES starts wait"
[ "$(logs identity-starter | grep -cF 'The workflow starter lost its connection to')" = 1 ] || fail 'the starter does not log the loss once'
compose start temporal
wait_for 60 'every workflow starts once Temporal is back' starts_are 0
wait_for 60 'the workflows complete' completed "$((3 + PROBES))"
[ "$(executions)" = "$((3 + PROBES))" ] || fail "$(executions) executions, not $((3 + PROBES))"
[ "$(logs identity-starter | grep -cF 'The workflow starter reached')" = 1 ] || fail 'the starter does not log its return once'
ok 'every workflow started once, and the starter logged one loss and one return'

step 'A start that Temporal refuses'
sql "INSERT INTO workflow_start (tenant_id, id, workflow_type, workflow_id, task_queue, input, traceparent, created_at, next_attempt_at)
     VALUES (gen_random_uuid(), gen_random_uuid(), 'start-probe', 'start-probe/refused', '', '[]', '00-$trace-00f067aa0ba902b7-01', now(), now())" > /dev/null
probe 2 > /dev/null
wait_for 15 'the later starts pass the refused one' starts_are 1
sleep 4
refused=$(sql 'SELECT workflow_id, last_refusal, refusals BETWEEN 2 AND 4 FROM workflow_start')
[ "$refused" = 'start-probe/refused|INVALID_ARGUMENT|t' ] || fail "the refused start is $refused"
compose stop identity-starter
[ "$(exit_code identity-starter)" = 0 ] || fail "the starter exited with $(exit_code identity-starter) after failed starts"
ok 'the refused start waits alone, with its reason and a growing pause, and the starter stops with 0'

step 'Every line of the starter a JSON line'
if logs identity-starter | sed -n '/The workflow starter took/,$p' | grep -v '^{"datetime":' | grep -q .; then
    logs identity-starter | grep -v '^{"datetime":' >&2
    fail 'the starter writes other lines'
fi
ok 'the starter writes the JSON lines of the service only'
