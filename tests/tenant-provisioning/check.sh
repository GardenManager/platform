#!/bin/sh
# make test-tenant-provisioning: checks in a private Compose project with PostgreSQL, Valkey, OpenFGA, Kafka and Temporal
# how the workflow tenant-provisioning of identity-worker provisions the tenant of a sign-up: active with its owner, the
# default roles and their access, and known to other services only then; with the default roles failing for good, a failed
# tenant without a membership, a role, a tuple and an event, also after the projector and the reconcile ran, and although a
# compensation failed more often than a step may; started again
# by an operator once the cause is gone; with a worker that dies between the commit of a step and its answer, the recorded
# result in place of a second change; and with OpenFGA away, no manual action, while a run cancelled meanwhile is undone
# once OpenFGA is back. The histories hold ids only. Each run is one span in the trace of its sign-up, with a span below it
# for each attempt of an activity and no value of a row in any; the metrics of the provisioning and of the runs reach
# VictoriaMetrics; and a recorded history replays without another span. Without the Collector a tenant is provisioned as fast.
# tests/tenant-provisioning/check.sh [--histories=write]: writes the histories of its runs to contracts/temporal once it passed
set -eu

histories=${1-}
case $histories in
    '' | --histories=write) ;;
    *) echo 'usage: tests/tenant-provisioning/check.sh [--histories=write]' >&2; exit 2 ;;
esac

COMPOSE_PROJECT_NAME="gm-provision-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/tenant-provisioning/compose.yaml
COMPOSE_PROFILES=core,authz,events,temporal,obs
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES
# What the tenant and its two default roles hold: the organization, the owner, five permissions and two tenants of a role.
ACTIVE='active 1 2 9'
FAILED='failed 0 0 0'
topic=$(mktemp)
replay=apps/identity/var/$COMPOSE_PROJECT_NAME

compose() { docker compose --progress quiet "$@"; }

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        compose logs --no-color --tail 60 identity-starter identity-worker identity-consumer identity-relay openfga temporal-namespace >&2 || true
    fi
    compose down --volumes --rmi local --remove-orphans --timeout 5
    rm -f "var/openfga/$COMPOSE_PROJECT_NAME.env" "$topic"
    rm -rf "$replay"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
sql() { compose exec -T postgres psql -U postgres -v ON_ERROR_STOP=1 -Atc "$1" identity; }
probe() { compose exec -T identity-probe "$@"; }
check() { probe env OTEL_SDK_DISABLED=true php /srv/gm/tests/tenant-provisioning/check.php "$@"; }
console() { probe php bin/console "$@" 2>/dev/null | grep -v '^{' | tr -d '\r'; }
temporal() { compose run --rm --no-deps -T temporal-cli "$@"; }
sign_up() { console probe:sign-up "$1"; }
state() { check state "$1" | tr -d '\r'; }
state_is() { [ "$(state "$1")" = "$2" ]; }
workflow_is() { temporal workflow describe --workflow-id "$1" --output json | grep -q "\"status\": *\"WORKFLOW_EXECUTION_STATUS_$2\""; }
# The activities of a run in order, without the repeated attempts of a failed one, after a look for anything but ids.
history() { temporal workflow show --workflow-id "$1" --output json | check history "$2" | tr -d '\r' | uniq | tr '\n' ' ' | sed 's/ $//'; }
# Records the closed run of a tenant as a path of the workflow.
record() { tools/record-history "tenant-provisioning/$1" "$2" "$replay" > /dev/null || fail "the run of the tenant $1 is not recorded"; }
outbox_is_empty() { [ "$(sql 'SELECT count(*) FROM outbox')" = 0 ]; }
# Reads identity.events.v1 into the file $topic once the relay published everything: as many records as it holds.
read_topic() {
    wait_for 30 'the relay publishes the outbox' outbox_is_empty
    records=$(compose exec -T kafka /opt/kafka/bin/kafka-get-offsets.sh --bootstrap-server kafka:9092 --topic identity.events.v1 \
        | awk -F: '{ sum += $3 } END { print sum }')
    compose exec -T kafka /opt/kafka/bin/kafka-console-consumer.sh --bootstrap-server kafka:9092 \
        --topic identity.events.v1 --from-beginning --max-messages "$records" --timeout-ms 60000 > "$topic" 2>/dev/null || true
    [ "$(grep -c . "$topic")" = "$records" ] || fail "only $(grep -c . "$topic") of $records records of identity.events.v1 were read"
}
# The number of the events of the tenant of a type in the file $topic.
events() { grep "\"tenant\":\"$1\"" "$topic" | grep -c "\"type\":\"identity\.$2\.v1\"" || true; }
consumed() {
    compose exec -T kafka /opt/kafka/bin/kafka-consumer-groups.sh --bootstrap-server kafka:9092 --group identity.authz --describe 2>/dev/null \
        | awk '$1 == "identity.authz" { seen = 1; if ($6 != 0 && $6 != "-") behind = 1 } END { exit !seen || behind }'
}
# The outcome of the run in a trace and its attempts, once the trace holds the span of the run, which ends last.
trace() { check trace "$1" "$2" 2>&1 | tr -d '\r'; }
trace_holds_run() { trace "$1" "$2" | grep -qxE 'completed|failed|cancelled'; }
metric_is() { [ "$(check metric "$1" | tr -d '\r')" = "$2" ]; }
export_failures() { compose logs --no-color --no-log-prefix identity-worker | grep -c '"message":"Export failure"' || true; }
retried() {
    temporal workflow describe --workflow-id "$1" --output json | grep -q '"attempt": *[2-9]'
}

# Whether the step fail of a run is at its sixth attempt or a later one.
retries_fail() {
    temporal workflow describe --workflow-id "$1" --output json | tr -d '\n ' | grep -qE '"name":"tenant-provisioning\.fail".*"attempt":([6-9]|[1-9][0-9])[,}]'
}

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

step 'Start'
compose build --quiet identity-migrate identity-relay identity-consumer identity-worker identity-starter identity-probe
make --no-print-directory fga-apply > /dev/null
compose up --detach --wait --wait-timeout 180 postgres postgres-init valkey kafka kafka-init temporal openfga otel-collector victoria-traces victoria-metrics \
    || { sh docker/init-logs.sh postgres-init kafka-init; fail 'the services do not start'; }
compose run --rm --no-deps -T temporal-namespace > /dev/null
compose run --rm --no-deps -T identity-migrate doctrine:migrations:migrate --no-interaction --quiet
compose up --detach --no-deps identity-probe identity-relay identity-consumer identity-starter identity-worker
ok 'identity-starter and identity-worker run with PostgreSQL, OpenFGA, Kafka and Temporal'

step 'A sign-up'
started=$(date +%s)
# shellcheck disable=SC2046
set -- $(sign_up 'Orchard of jo@example.com')
[ $# = 4 ] || fail "the sign-up printed: $*"
trace=$1 founder=$2 tenant=$4
wait_for 60 'the tenant is active' state_is "$tenant" "$ACTIVE"
ok "the tenant is active with its owner, its default roles and their access after $(($(date +%s) - started)) s"
[ "$(check owner "$tenant" | tr -d '\r')" = "user:$founder" ] || fail 'the founder does not own the tenant'
read_topic
[ "$(events "$tenant" tenant.created) $(events "$tenant" membership.created) $(events "$tenant" role.created)" = '1 1 2' ] || fail 'the topic does not hold each event of the tenant once'
grep '"type":"identity.tenant.created.v1"' "$topic" | grep "\"traceparent\":\"00-$trace-" | grep '"actor":"service:identity"' | grep -q "\"onbehalfof\":\"user:$founder\"" \
    || fail 'identity.tenant.created.v1 is not in the trace of the sign-up, of identity for the founder'
wait_for 10 'the workflow completes' workflow_is "tenant-provisioning/$tenant" COMPLETED
ran=$(history "tenant-provisioning/$tenant" "$tenant")
[ "$ran" = 'create-owner grant-access create-default-roles grant-access activate' ] || fail "the workflow ran: $ran"
ok 'other services learn of the tenant once, for its founder, in the trace of the sign-up, and the history holds ids only'
wait_for 30 'the trace holds the run' trace_holds_run "$tenant" "$trace"
spans=$(trace "$tenant" "$trace")
[ "$(printf '%s\n' "$spans" | awk 'NR == 1 { print; next } { print $1, $3, $4 }' | tr '\n' ';')" \
    = 'completed;create-owner 1 ok;grant-access 1 ok;create-default-roles 1 ok;grant-access 1 ok;activate 1 ok;' ] || fail "the trace of the sign-up shows: $spans"
ok 'the run is one span in the trace of the sign-up, with its activities and their writes to OpenFGA below it'
record "$tenant" completed
compose exec -T identity-worker php bin/console temporal:workflow:replay tenant-provisioning --history-file="var/$COMPOSE_PROJECT_NAME/identity/tenant-provisioning/completed.json" > /dev/null \
    || fail 'the history does not replay'
sleep 3
[ "$(trace "$tenant" "$trace")" = "$spans" ] || fail "after a replay the trace shows: $(trace "$tenant" "$trace")"
ok 'the recorded history replays and adds no span'

step 'Default roles that fail for good'
sql 'ALTER TABLE role ADD CONSTRAINT no_default_roles CHECK (default_role IS NULL) NOT VALID' > /dev/null
# The last step of the compensation fails too, and not because the database is away.
sql "ALTER TABLE tenant ADD CONSTRAINT no_failed_tenant CHECK (status <> 'failed') NOT VALID" > /dev/null
# shellcheck disable=SC2046
set -- $(sign_up 'Orchard of kim@example.com')
trace=$1 tenant=$4
wait_for 60 'the last step of the compensation is tried again' retries_fail "tenant-provisioning/$tenant"
sql 'ALTER TABLE tenant DROP CONSTRAINT no_failed_tenant' > /dev/null
wait_for 60 'the tenant is failed, with nothing left' state_is "$tenant" "$FAILED"
wait_for 10 'the workflow fails' workflow_is "tenant-provisioning/$tenant" FAILED
ran=$(history "tenant-provisioning/$tenant" "$tenant")
[ "$ran" = 'create-owner grant-access create-default-roles remove-default-roles revoke-access fail' ] || fail "the workflow ran: $ran"
attempts=$(temporal workflow show --workflow-id "tenant-provisioning/$tenant" --output json | check history "$tenant" | tr -d '\r' | grep -c '^create-default-roles$')
[ "$attempts" = 5 ] || fail "create-default-roles was scheduled $attempts times, not 5"
record "$tenant" failed
compose logs --no-color --no-log-prefix identity-worker | grep -qF "The provisioning of tenant $tenant failed" || fail 'the worker does not log the failure'
ok 'after five attempts the steps before were undone in reverse order, the last of them once it could be, and the workflow failed'
read_topic
[ "$(events "$tenant" '[a-z.-]*')" = 0 ] || fail 'other services learned of the failed tenant'
wait_for 30 'the projector reads every event' consumed
console identity:authz:reconcile > /dev/null
state_is "$tenant" "$FAILED" || fail "after the projector and the reconcile the tenant is $(state "$tenant")"
wait_for 30 'the trace holds the failed run' trace_holds_run "$tenant" "$trace"
spans=$(trace "$tenant" "$trace")
[ "$(printf '%s\n' "$spans" | head -n 1)" = failed ] || fail "the trace of the failed run shows: $spans"
[ "$(printf '%s\n' "$spans" | awk '$1 == "create-default-roles" && $3 == 1 && $4 == "error" { ids[$2] } END { print length(ids) }')" = 5 ] \
    || fail "the trace does not show five activities create-default-roles: $spans"
printf '%s\n' "$spans" | awk '$1 == "fail" { if ($3 != ++n || (n > 1 && $2 != id)) bad = 1; id = $2; last = $4 } END { exit bad || n < 6 || last != "ok" }' \
    || fail "the trace does not show the attempts of the step fail in order: $spans"
ok 'each attempt is a span with its number and names no value of a row'
compose logs --no-color --no-log-prefix identity-worker | grep -F "The provisioning of tenant $tenant failed" | grep -F "\"trace_id\":\"$trace\"" | grep -qF "\"tenant_id\":\"$tenant\"" \
    || fail 'the line of the failure does not name the trace and the tenant'
wait_for 60 'VictoriaMetrics shows the failed tenant' metric_is 'max(last_over_time({__name__="tenant.provisioning.failed"}[30s]))' 1
wait_for 60 'VictoriaMetrics counts the failed run' metric_is 'sum(last_over_time({__name__="workflow.runs",outcome="failed"}[95m]))' 1
wait_for 60 'VictoriaMetrics counts the completed run' metric_is 'sum(last_over_time({__name__="workflow.runs",outcome="completed"}[95m]))' 1
ok 'the log line names the trace, and the metrics show the failed tenant and count each run once'
ok 'no event names the tenant, and neither the projector nor the reconcile brings its access back'

step 'An operator starts it again'
sql 'ALTER TABLE role DROP CONSTRAINT no_default_roles' > /dev/null
[ "$(console identity:tenant:provision "$tenant")" = "Tenant $tenant is being provisioned again." ] || fail 'identity:tenant:provision does not start the tenant again'
wait_for 60 'the tenant is active' state_is "$tenant" "$ACTIVE"
read_topic
[ "$(events "$tenant" tenant.created)" = 1 ] || fail 'the topic does not hold the creation of the tenant once'
[ "$(temporal workflow count --query "WorkflowId STARTS_WITH 'tenant-provisioning/$tenant'" --output json | sed -n 's/.*"count": *"\([0-9]*\)".*/\1/p')" = 2 ] || fail 'the second run has no workflow id of its own'
wait_for 60 'VictoriaMetrics shows no failed tenant' metric_is 'max(last_over_time({__name__="tenant.provisioning.failed"}[30s]))' 0
ok 'a second workflow provisioned the tenant'

step 'A worker that dies before it answers'
compose exec -T identity-worker sh -c 'mkdir -p /tmp/kill-before-answer && cd /tmp/kill-before-answer && touch tenant-provisioning.create-owner tenant-provisioning.create-default-roles tenant-provisioning.activate'
# shellcheck disable=SC2046
set -- $(sign_up 'Orchard of max@example.com')
tenant=$4
wait_for 60 'the tenant is active' state_is "$tenant" "$ACTIVE"
wait_for 60 'the workflow completes' workflow_is "tenant-provisioning/$tenant" COMPLETED
compose exec -T identity-worker sh -c '[ -z "$(ls /tmp/kill-before-answer)" ]' || fail 'the worker did not die at each of the three steps'
[ "$(sql "SELECT string_agg(activity_type, ' ' ORDER BY recorded_at, id) FROM activity_execution WHERE tenant_id = '$(check uuid "$tenant" | tr -d '\r')'")" \
    = 'tenant-provisioning.create-owner tenant-provisioning.grant-access tenant-provisioning.create-default-roles tenant-provisioning.grant-access tenant-provisioning.activate' ] \
    || fail 'not every step is recorded once'
for name in create-owner create-default-roles activate; do
    compose logs --no-color --no-log-prefix identity-worker | grep -F "The step tenant-provisioning.$name of the workflow tenant-provisioning/$tenant did its work before; attempt 2 returns the recorded result." > /dev/null \
        || fail "the second attempt of $name did not return the recorded result"
done
read_topic
[ "$(events "$tenant" tenant.created) $(events "$tenant" membership.created) $(events "$tenant" role.created)" = '1 1 2' ] || fail 'the topic does not hold each event of the tenant once'
ran=$(history "tenant-provisioning/$tenant" "$tenant")
[ "$ran" = 'create-owner grant-access create-default-roles grant-access activate' ] || fail "the workflow ran: $ran"
ok 'the second attempt of each step returned the recorded result, and every event went out once'

step 'OpenFGA away'
compose stop openfga
# shellcheck disable=SC2046
set -- $(sign_up 'Orchard of sam@example.com')
tenant=$4
# shellcheck disable=SC2046
set -- $(sign_up 'Orchard of lee@example.com')
cancelled=$4
wait_for 60 'the access is tried again' retried "tenant-provisioning/$tenant"
wait_for 60 'the access of the second tenant is tried again' retried "tenant-provisioning/$cancelled"
temporal workflow cancel --workflow-id "tenant-provisioning/$cancelled" > /dev/null
[ "$(sql "SELECT string_agg(DISTINCT status, ' ') FROM tenant WHERE status <> 'active'")" = provisioning ] || fail 'a tenant without OpenFGA does not wait'
compose start openfga
wait_for 90 'the tenant is active without manual action' state_is "$tenant" "$ACTIVE"
wait_for 10 'the workflow completes' workflow_is "tenant-provisioning/$tenant" COMPLETED
record "$tenant" retried
ok 'the workflow waited for OpenFGA and completed by itself'
wait_for 90 'the cancelled run is undone' state_is "$cancelled" "$FAILED"
read_topic
[ "$(events "$cancelled" '[a-z.-]*')" = 0 ] || fail 'other services learned of the cancelled tenant'
wait_for 10 'the cancelled workflow ends' workflow_is "tenant-provisioning/$cancelled" CANCELED
record "$cancelled" cancelled
ok 'a run cancelled meanwhile left a failed tenant with nothing'

step 'The Collector away'
compose stop --timeout 2 otel-collector
since=$(date +%s)
failures=$(export_failures)
for name in Ada Bo Cy; do
    # shellcheck disable=SC2046
    set -- $(sign_up "Orchard of $name")
    tenant=$4
    wait_for 15 "the tenant of $name is active" state_is "$tenant" "$ACTIVE"
done
failures=$(($(export_failures) - failures))
# One export of each of the three processes for every pause of 30 s that began.
allowed=$((3 * (1 + ($(date +%s) - since) / 30)))
if [ "$failures" -lt 1 ] || [ "$failures" -gt "$allowed" ]; then
    fail "the worker logged $failures failed exports, not 1 to $allowed"
fi
ok "three tenants are active after $(($(date +%s) - since)) s, and the worker logged $failures failed exports"

if [ -n "$histories" ]; then
    step 'Histories'
    mkdir -p contracts/temporal/identity/tenant-provisioning
    cp "$replay"/identity/tenant-provisioning/*.json contracts/temporal/identity/tenant-provisioning/
    ok "contracts/temporal/identity/tenant-provisioning: $(cd "$replay/identity/tenant-provisioning" && echo *.json)"
fi
