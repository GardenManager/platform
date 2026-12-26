#!/bin/sh
# make test-tenant-lifecycle: checks in a private Compose project with PostgreSQL, Valkey, OpenFGA, Kafka and Temporal how
# the workflows of identity-worker suspend, resume and delete a tenant.
# A suspended tenant is refused at once and without a tuple soon after, also after the projector and the reconcile ran, and
# has every tuple back after the resumption; the same tenant is suspended once more; a step that fails more often than a step
# of a provisioning may is tried until it succeeds and shown in VictoriaMetrics; after a worker that dies between the commit
# of a step and its answer each event is on the topic once; with OpenFGA away the run waits until it is back; and of three
# runs of one tenant that wait for a worker only the last one does its work.
# A deletion whose first step fails for good gives the tenant its access back; one whose step in audit fails stays, tried
# again and shown, and a cancellation stops nothing past the point of no return; afterwards no row of identity and no tuple
# names the tenant, while audit keeps its log with the entries that arrived late; and of two runs only the later one removes
# the tenant, also with a worker that dies before it answers.
# The histories hold ids only; --histories=write records them again.
set -eu

histories=
for argument in "$@"; do
    case $argument in
        --histories=write) histories='write' ;;
        *) echo 'usage: tests/tenant-lifecycle/check.sh [--histories=write]' >&2; exit 2 ;;
    esac
done
COMPOSE_PROJECT_NAME="gm-lifecycle-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/tenant-lifecycle/compose.yaml
COMPOSE_PROFILES=core,authz,events,temporal,obs
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES
# The organization, the owner, five permissions and the tenants of two roles, as make test-tenant-provisioning counts them.
ACTIVE='active 1 2 9'
SUSPENDED='suspended 1 2 0'
operator=0b8f5c1e-7a52-5d3b-9c64-1f2e3d4c5b6a
topic=$(mktemp)
recorded=apps/identity/var/$COMPOSE_PROJECT_NAME

compose() { docker compose --progress quiet "$@"; }

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        compose logs --no-color --tail 60 audit-worker audit-consumer identity-starter identity-worker identity-consumer identity-relay openfga temporal-namespace >&2 || true
    fi
    compose down --volumes --rmi local --remove-orphans --timeout 5
    rm -f "var/openfga/$COMPOSE_PROJECT_NAME.env" "$topic"
    rm -rf "$recorded"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
sql() { compose exec -T postgres psql -U postgres -v ON_ERROR_STOP=1 -Atc "$1" "${2:-identity}"; }
probe() { compose exec -T identity-probe "$@"; }
check() { probe env OTEL_SDK_DISABLED=true php /srv/gm/tests/tenant-provisioning/check.php "$@" | tr -d '\r'; }
console() { probe php bin/console "$@" 2>/dev/null | grep -v '^{' | tr -d '\r'; }
temporal() { compose run --rm --no-deps -T temporal-cli "$@"; }
state_is() { [ "$(check state "$1")" = "$2" ]; }
suspend_tenant() { console probe:operate-tenant "$operator" suspend "$1"; }
resume_tenant() { console probe:operate-tenant "$operator" resume "$1"; }
delete_tenant() { console probe:operate-tenant "$operator" delete "$1"; }
# The id of the workflow of the current run of a tenant: <type> <tenant>.
workflow() {
    run=$(sql "SELECT workflow_run FROM tenant WHERE tenant_id = '$(check uuid "$2")'")
    printf '%s/%s/%s' "$1" "$2" "$(check ulid "$run")"
}
workflow_is() { temporal workflow describe --workflow-id "$1" --output json | grep -q "\"status\": *\"WORKFLOW_EXECUTION_STATUS_$2\""; }
# The activities of a run in order, without the repeated attempts of a failed one, after a look for anything but ids.
history() { temporal workflow show --workflow-id "$1" --output json | check history "$2" | uniq | tr '\n' ' ' | sed 's/ $//'; }
retried() { temporal workflow describe --workflow-id "$1" --output json | tr -d '\n ' | grep -qE "\"attempt\":($2)[,}]"; }
record() {
    [ -n "$histories" ] || return 0
    sh tools/record-history "$1" "$2" "$recorded" > /dev/null
}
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
events() { grep "\"tenant\":\"$1\"" "$topic" | grep -c "\"type\":\"identity\.$2\.v1\"" || true; }
# Whether a consumer group read every event: consumed [<group>].
consumed() {
    compose exec -T kafka /opt/kafka/bin/kafka-consumer-groups.sh --bootstrap-server kafka:9092 --group "${1:-identity.authz}" --describe 2>/dev/null \
        | awk -v group="${1:-identity.authz}" '$1 == group { seen = 1; if ($6 != 0 && $6 != "-") behind = 1 } END { exit !seen || behind }'
}
age_above() { [ "$(check metric "max(last_over_time({__name__=\"tenant.run.age\",temporal.workflow.type=\"$1\"}[30s]))" | sed 's/none/0/;s/\..*//')" -gt "$2" ]; }
age_is_none() { [ "$(check metric "max(last_over_time({__name__=\"tenant.run.age\",temporal.workflow.type=\"$1\"}[30s]))")" = 0 ]; }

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
compose build --quiet audit-migrate audit-consumer audit-worker identity-migrate identity-relay identity-consumer identity-worker identity-starter identity-probe
make --no-print-directory fga-apply > /dev/null
compose up --detach --wait --wait-timeout 180 postgres postgres-init valkey kafka kafka-init temporal openfga otel-collector victoria-metrics \
    || { sh docker/init-logs.sh postgres-init kafka-init; fail 'the services do not start'; }
compose run --rm --no-deps -T temporal-namespace > /dev/null
compose run --rm --no-deps -T identity-migrate doctrine:migrations:migrate --no-interaction --quiet
compose run --rm --no-deps -T audit-migrate doctrine:migrations:migrate --no-interaction --quiet
compose up --detach --no-deps identity-probe identity-relay identity-consumer identity-starter identity-worker audit-consumer audit-worker
# shellcheck disable=SC2046
set -- $(console probe:sign-up 'Orchard of jo@example.com')
[ $# = 4 ] || fail "the sign-up printed: $*"
first=$4
# shellcheck disable=SC2046
set -- $(console probe:sign-up 'Orchard of kim@example.com')
second=$4
# shellcheck disable=SC2046
set -- $(console probe:sign-up 'Orchard of lee@example.com')
third=$4
wait_for 60 'the first tenant is active' state_is "$first" "$ACTIVE"
wait_for 60 'the second tenant is active' state_is "$second" "$ACTIVE"
wait_for 60 'the third tenant is active' state_is "$third" "$ACTIVE"
ok 'three tenants are active with their owner, their default roles and their access'

step 'A suspension'
trace=$(suspend_tenant "$first")
[ "$(sql "SELECT status FROM tenant WHERE tenant_id = '$(check uuid "$first")'")" = suspended ] || fail 'the command did not suspend the tenant'
suspension=$(workflow tenant-suspension "$first")
wait_for 30 'the workflow completes' workflow_is "$suspension" COMPLETED
state_is "$first" "$SUSPENDED" || fail "the tenant is $(check state "$first")"
ran=$(history "$suspension" "$first")
[ "$ran" = 'delete-access end' ] || fail "the workflow ran: $ran"
read_topic
grep '"type":"identity.tenant.suspended.v1"' "$topic" | grep "\"tenant\":\"$first\"" | grep "\"traceparent\":\"00-$trace-" | grep '"actor":"service:identity"' | grep -q "\"onbehalfof\":\"user:$operator\"" \
    || fail 'identity.tenant.suspended.v1 is not in the trace of the command, of identity for the operator'
wait_for 30 'the projector reads every event' consumed
console identity:authz:reconcile > /dev/null
state_is "$first" "$SUSPENDED" || fail "after the projector and the reconcile the tenant is $(check state "$first")"
record "$suspension" completed
ok 'the tenant has its rows and no tuple, also after the projector and the reconcile, and the history holds ids only'

step 'A resumption, and another suspension'
resume_tenant "$first" > /dev/null
resumption=$(workflow tenant-resumption "$first")
wait_for 30 'the access is back' state_is "$first" "$ACTIVE"
wait_for 30 'the workflow completes' workflow_is "$resumption" COMPLETED
ran=$(history "$resumption" "$first")
[ "$ran" = 'restore-access end' ] || fail "the workflow ran: $ran"
record "$resumption" completed
suspend_tenant "$first" > /dev/null
wait_for 30 'the second suspension takes the access' state_is "$first" "$SUSPENDED"
wait_for 30 'the second workflow completes' workflow_is "$(workflow tenant-suspension "$first")" COMPLETED
read_topic
[ "$(events "$first" tenant.suspended) $(events "$first" tenant.resumed)" = '2 1' ] || fail 'the topic does not hold two suspensions and one resumption'
ok 'every tuple is back after the resumption, and the tenant was suspended a second time by a workflow of its own'

step 'A step that fails, and a worker that dies before it answers'
sql "ALTER TABLE tenant ADD CONSTRAINT no_end CHECK (status <> 'suspended' OR run_ended_at IS NULL) NOT VALID" > /dev/null
compose exec -T identity-worker sh -c 'mkdir -p /tmp/kill-before-answer && touch /tmp/kill-before-answer/tenant-suspension.delete-access'
suspend_tenant "$second" > /dev/null
suspension=$(workflow tenant-suspension "$second")
wait_for 60 'the last step is tried a sixth time' retried "$suspension" '[6-9]|[1-9][0-9]'
state_is "$second" "$SUSPENDED" || fail "the tenant is $(check state "$second")"
workflow_is "$suspension" RUNNING || fail 'the workflow gave up'
wait_for 60 'VictoriaMetrics shows the age of the run' age_above tenant-suspension 5
sql 'ALTER TABLE tenant DROP CONSTRAINT no_end' > /dev/null
wait_for 90 'the workflow completes' workflow_is "$suspension" COMPLETED
compose exec -T identity-worker sh -c '[ -z "$(ls /tmp/kill-before-answer)" ]' || fail 'the worker did not die'
compose logs --no-color --no-log-prefix identity-worker | grep -qF "The step tenant-suspension.delete-access of the workflow $suspension did its work before; attempt 2 returns the recorded result." \
    || fail 'the second attempt did not return the recorded result'
wait_for 90 'VictoriaMetrics shows no run at work' age_is_none tenant-suspension
read_topic
[ "$(events "$second" tenant.suspended)" = 1 ] || fail 'the topic does not hold the suspension once'
ok 'the step was tried until it succeeded, while the metric showed the run, and the event went out once'

step 'OpenFGA away'
resume_tenant "$second" > /dev/null
wait_for 30 'the access of the second tenant is back' state_is "$second" "$ACTIVE"
# The command asks OpenFGA for the permission of the operator, so the worker waits until OpenFGA is gone.
compose stop --timeout 15 identity-worker
suspend_tenant "$second" > /dev/null
suspension=$(workflow tenant-suspension "$second")
compose stop --timeout 2 openfga
compose up --detach --no-deps identity-worker
wait_for 60 'the access is tried again' retried "$suspension" '[2-9]'
compose start openfga
wait_for 90 'the access is gone without manual action' state_is "$second" "$SUSPENDED"
wait_for 30 'the workflow completes' workflow_is "$suspension" COMPLETED
record "$suspension" retried
ok 'the workflow waited for OpenFGA and completed by itself'

step 'Runs that another one replaces'
compose stop --timeout 15 identity-worker
resume_tenant "$first" > /dev/null
resumption=$(workflow tenant-resumption "$first")
suspend_tenant "$first" > /dev/null
suspension=$(workflow tenant-suspension "$first")
resume_tenant "$first" > /dev/null
last=$(workflow tenant-resumption "$first")
compose up --detach --no-deps identity-worker
for id in "$resumption" "$suspension" "$last"; do
    wait_for 60 "the workflow $id completes" workflow_is "$id" COMPLETED
done
state_is "$first" "$ACTIVE" || fail "the tenant is $(check state "$first")"
[ "$(history "$resumption" "$first")|$(history "$suspension" "$first")|$(history "$last" "$first")" = 'restore-access|delete-access|restore-access end' ] \
    || fail 'a replaced run went on'
read_topic
[ "$(events "$first" tenant.suspended) $(events "$first" tenant.resumed)" = '2 2' ] || fail 'a replaced run has an event'
record "$resumption" replaced
record "$suspension" replaced
ok 'only the last of three runs did its work and told other services'

step 'A deletion whose first step fails for good'
resume_tenant "$second" > /dev/null
wait_for 30 'the access of the second tenant is back' state_is "$second" "$ACTIVE"
wait_for 30 'the workflow completes' workflow_is "$(workflow tenant-resumption "$second")" COMPLETED
sql "ALTER TABLE activity_execution ADD CONSTRAINT no_record CHECK (activity_type <> 'tenant-deletion.delete-access') NOT VALID" > /dev/null
delete_tenant "$second" > /dev/null
[ "$(sql "SELECT status FROM tenant WHERE tenant_id = '$(check uuid "$second")'")" = deleting ] || fail 'the command did not refuse the tenant'
deletion=$(workflow tenant-deletion "$second")
wait_for 60 'the workflow fails' workflow_is "$deletion" FAILED
sql 'ALTER TABLE activity_execution DROP CONSTRAINT no_record' > /dev/null
state_is "$second" "$ACTIVE" || fail "the tenant is $(check state "$second")"
ran=$(history "$deletion" "$second")
[ "$ran" = 'delete-access cancel' ] || fail "the workflow ran: $ran"
record "$deletion" failed
ok 'the tenant is active again with its rows and every tuple'

step 'A deletion that is cancelled before the first data goes'
sql "ALTER TABLE tenant ADD CONSTRAINT no_return CHECK (status <> 'deleting' OR deleting_from IS NOT NULL) NOT VALID" > /dev/null
delete_tenant "$second" > /dev/null
deletion=$(workflow tenant-deletion "$second")
removes() { history "$deletion" "$second" | grep -q remove-data; }
wait_for 60 'the workflow tries to remove the first data' removes
temporal workflow cancel --workflow-id "$deletion" > /dev/null
wait_for 60 'the workflow is cancelled' workflow_is "$deletion" CANCELED
sql 'ALTER TABLE tenant DROP CONSTRAINT no_return' > /dev/null
state_is "$second" "$ACTIVE" || fail "the tenant is $(check state "$second")"
ran=$(history "$deletion" "$second")
[ "$ran" = 'delete-access remove-data cancel' ] || fail "the workflow ran: $ran"
record "$deletion" cancelled
ok 'the tenant is active again although its access was gone already'

step 'A deletion whose step in audit fails'
sql 'ALTER TABLE deleted_tenant ADD CONSTRAINT no_closing CHECK (false) NOT VALID' audit > /dev/null
organization=$(sql "SELECT organization_id FROM tenant WHERE tenant_id = '$(check uuid "$first")'")
trace=$(delete_tenant "$first")
deletion=$(workflow tenant-deletion "$first")
wait_for 60 'the step of audit is tried a sixth time' retried "$deletion" '[6-9]|[1-9][0-9]'
temporal workflow describe --workflow-id "$deletion" --output json | tr -d '\n ' | grep -q '"pendingActivities":\[{.*"name":"audit-log.close"' || fail 'Temporal does not show the step of audit as pending'
temporal workflow cancel --workflow-id "$deletion" > /dev/null
wait_for 60 'VictoriaMetrics shows the age of the run' age_above tenant-deletion 5
[ "$(sql "SELECT status FROM tenant WHERE tenant_id = '$(check uuid "$first")'")" = deleting ] || fail 'the tenant is not being deleted any more'
workflow_is "$deletion" RUNNING || fail 'the cancelled workflow stopped past the point of no return'
ok 'the tenant stays in deletion, and Temporal and the metric show the step that is tried again, also after a cancellation'
sql 'ALTER TABLE deleted_tenant DROP CONSTRAINT no_closing' audit > /dev/null
wait_for 90 'the tenant is gone' state_is "$first" 'missing 0 0 0'
closed() { workflow_is "$deletion" COMPLETED || workflow_is "$deletion" CANCELED; }
wait_for 30 'the workflow ends' closed
workflow_is "$deletion" COMPLETED || fail 'the workflow does not show as completed'
ran=$(history "$deletion" "$first")
[ "$ran" = 'delete-access remove-data close remove-tenant remove-organization' ] || fail "the workflow ran: $ran"
record "$deletion" retried
read_topic
grep '"type":"identity.tenant.deleted.v1"' "$topic" | grep "\"tenant\":\"$first\"" | grep "\"traceparent\":\"00-$trace-" | grep -q "\"onbehalfof\":\"user:$operator\"" \
    || fail 'identity.tenant.deleted.v1 is not in the trace of the command, of identity for the operator'
[ "$(grep -c '"type":"identity.organization.deleted.v1"' "$topic")" = 1 ] || fail 'the personal organization is not gone once'
wait_for 30 'the projector reads every event' consumed
console identity:authz:reconcile > /dev/null
console identity:tenants:purge > /dev/null
state_is "$first" 'missing 0 0 0' || fail "after the projector and the reconcile the tenant is $(check state "$first")"
left="$(check tables "$first")$(check tables "$(check ulid "$organization")")"
[ -z "$left" ] || fail "rows of identity still name the tenant or its organization: $left"
ok 'no row of identity and no tuple names the tenant or its personal organization'
wait_for 60 'audit records every event' consumed audit.entries
log=$(sql "SELECT count(*) FILTER (WHERE action = 'create'), count(*) FILTER (WHERE action = 'delete' AND resource_type = 'identity.tenant'), count(*) FILTER (WHERE action = 'delete' AND resource_type = 'identity.membership') FROM audit_entry WHERE tenant_id = '$(check uuid "$first")'" audit)
[ "$log" = '4|1|1' ] || fail "the audit log of the deleted tenant holds: $log"
[ "$(sql "SELECT count(*) FROM audit_entry e JOIN deleted_tenant d USING (tenant_id) WHERE e.tenant_id = '$(check uuid "$first")' AND e.action = 'delete' AND e.resource_type = 'identity.tenant' AND e.occurred_at >= date_trunc('second', d.deleted_at)" audit)" = 1 ] \
    || fail 'audit did not close the log before the tenant went'
ok 'audit keeps the log of the tenant from its creation to its deletion, whose entry arrived after the log was closed'

step 'Two runs of a deletion, and a worker that dies before it answers'
compose stop --timeout 15 identity-worker
delete_tenant "$second" > /dev/null
replaced=$(workflow tenant-deletion "$second")
delete_tenant "$second" > /dev/null
deletion=$(workflow tenant-deletion "$second")
compose up --detach --no-deps identity-worker
compose exec -T identity-worker sh -c 'mkdir -p /tmp/kill-before-answer && cd /tmp/kill-before-answer && touch tenant-deletion.remove-data tenant-deletion.remove-tenant tenant-deletion.remove-organization'
for id in "$replaced" "$deletion"; do
    wait_for 90 "the workflow $id completes" workflow_is "$id" COMPLETED
done
compose exec -T identity-worker sh -c '[ -z "$(ls /tmp/kill-before-answer)" ]' || fail 'the worker did not die at each of the three steps'
state_is "$second" 'missing 0 0 0' || fail "the tenant is $(check state "$second")"
[ "$(history "$replaced" "$second")|$(history "$deletion" "$second")" = 'delete-access|delete-access remove-data close remove-tenant remove-organization' ] || fail 'the replaced run went on'
read_topic
[ "$(events "$second" tenant.deleted) $(grep -c '"type":"identity.organization.deleted.v1"' "$topic")" = '1 2' ] || fail 'the topic does not hold the deletion once'
record "$replaced" replaced
ok 'only the later run removed the tenant, and each event went out once'

step 'A suspended tenant that is deleted'
suspend_tenant "$third" > /dev/null
wait_for 30 'the third tenant has no access' state_is "$third" "$SUSPENDED"
wait_for 30 'the workflow completes' workflow_is "$(workflow tenant-suspension "$third")" COMPLETED
# The row that names the run goes with the tenant.
compose stop --timeout 15 identity-worker
delete_tenant "$third" > /dev/null
deletion=$(workflow tenant-deletion "$third")
compose up --detach --no-deps identity-worker
wait_for 30 'the workflow completes' workflow_is "$deletion" COMPLETED
state_is "$third" 'missing 0 0 0' || fail "the tenant is $(check state "$third")"
record "$deletion" completed
ok 'the tenant is gone'

if [ -n "$histories" ]; then
    step 'Histories'
    for type in tenant-suspension tenant-resumption tenant-deletion; do
        mkdir -p "contracts/temporal/identity/$type"
        cp "$recorded/identity/$type"/*.json "contracts/temporal/identity/$type/"
        ok "contracts/temporal/identity/$type: $(cd "$recorded/identity/$type" && echo *.json)"
    done
fi
