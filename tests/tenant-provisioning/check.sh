#!/bin/sh
# make test-tenant-provisioning: checks in a private Compose project with PostgreSQL, Valkey, OpenFGA, Kafka and Temporal
# how the workflow tenant-provisioning of identity-worker provisions the tenant of a sign-up: active with its owner, the
# default roles and their access, and known to other services only then; with the default roles failing for good, a failed
# tenant without a membership, a role, a tuple and an event, also after the projector and the reconcile ran, and although a
# compensation failed more often than a step may; started again
# by an operator once the cause is gone; with a worker that dies between the commit of a step and its answer, the recorded
# result in place of a second change; and with OpenFGA away, no manual action, while a run cancelled meanwhile is undone
# once OpenFGA is back. The histories hold ids only.
set -eu

COMPOSE_PROJECT_NAME="gm-provision-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/tenant-provisioning/compose.yaml
COMPOSE_PROFILES=core,authz,events,temporal
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES
# What the tenant and its two default roles hold: the organization, the owner, five permissions and two tenants of a role.
ACTIVE='active 1 2 9'
FAILED='failed 0 0 0'
topic=$(mktemp)

compose() { docker compose --progress quiet "$@"; }

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        compose logs --no-color --tail 60 identity-starter identity-worker identity-consumer identity-relay openfga temporal-namespace >&2 || true
    fi
    compose down --volumes --rmi local --remove-orphans --timeout 5
    rm -f "var/openfga/$COMPOSE_PROJECT_NAME.env" "$topic"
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
compose up --detach --wait --wait-timeout 180 postgres postgres-init valkey kafka kafka-init temporal openfga otel-collector \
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

step 'Default roles that fail for good'
sql 'ALTER TABLE role ADD CONSTRAINT no_default_roles CHECK (default_role IS NULL) NOT VALID' > /dev/null
# The last step of the compensation fails too, and not because the database is away.
sql "ALTER TABLE tenant ADD CONSTRAINT no_failed_tenant CHECK (status <> 'failed') NOT VALID" > /dev/null
# shellcheck disable=SC2046
set -- $(sign_up 'Orchard of kim@example.com')
tenant=$4
wait_for 60 'the last step of the compensation is tried again' retries_fail "tenant-provisioning/$tenant"
sql 'ALTER TABLE tenant DROP CONSTRAINT no_failed_tenant' > /dev/null
wait_for 60 'the tenant is failed, with nothing left' state_is "$tenant" "$FAILED"
wait_for 10 'the workflow fails' workflow_is "tenant-provisioning/$tenant" FAILED
ran=$(history "tenant-provisioning/$tenant" "$tenant")
[ "$ran" = 'create-owner grant-access create-default-roles remove-default-roles revoke-access fail' ] || fail "the workflow ran: $ran"
attempts=$(temporal workflow show --workflow-id "tenant-provisioning/$tenant" --output json | check history "$tenant" | tr -d '\r' | grep -c '^create-default-roles$')
[ "$attempts" = 5 ] || fail "create-default-roles was scheduled $attempts times, not 5"
compose logs --no-color --no-log-prefix identity-worker | grep -qF "The provisioning of tenant $tenant failed" || fail 'the worker does not log the failure'
ok 'after five attempts the steps before were undone in reverse order, the last of them once it could be, and the workflow failed'
read_topic
[ "$(events "$tenant" '[a-z.-]*')" = 0 ] || fail 'other services learned of the failed tenant'
wait_for 30 'the projector reads every event' consumed
console identity:authz:reconcile > /dev/null
state_is "$tenant" "$FAILED" || fail "after the projector and the reconcile the tenant is $(state "$tenant")"
ok 'no event names the tenant, and neither the projector nor the reconcile brings its access back'

step 'An operator starts it again'
sql 'ALTER TABLE role DROP CONSTRAINT no_default_roles' > /dev/null
[ "$(console identity:tenant:provision "$tenant")" = "Tenant $tenant is being provisioned again." ] || fail 'identity:tenant:provision does not start the tenant again'
wait_for 60 'the tenant is active' state_is "$tenant" "$ACTIVE"
read_topic
[ "$(events "$tenant" tenant.created)" = 1 ] || fail 'the topic does not hold the creation of the tenant once'
[ "$(temporal workflow count --query "WorkflowId STARTS_WITH 'tenant-provisioning/$tenant'" --output json | sed -n 's/.*"count": *"\([0-9]*\)".*/\1/p')" = 2 ] || fail 'the second run has no workflow id of its own'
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
ok 'the workflow waited for OpenFGA and completed by itself'
wait_for 90 'the cancelled run is undone' state_is "$cancelled" "$FAILED"
read_topic
[ "$(events "$cancelled" '[a-z.-]*')" = 0 ] || fail 'other services learned of the cancelled tenant'
ok 'a run cancelled meanwhile left a failed tenant with nothing'
