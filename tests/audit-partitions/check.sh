#!/bin/sh
# make test-audit-partitions: checks audit-partitions of apps/audit in a private Compose project with PostgreSQL, the
# Collector, VictoriaMetrics and vmalert: without a run of the job its silence alert is pending; the job waits for the
# migrations of audit, then creates the partitions of the months ahead, records and logs each and reports their reach,
# which clears the alert; a missing next month that a dry run reports fires the alert of the partitions, and the run of
# the job that creates the month clears it. Removes the project and its volumes on exit.
set -eu

COMPOSE_PROJECT_NAME="gm-audit-partitions-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/audit-partitions/compose.yaml
COMPOSE_PROFILES=core,obs
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        docker compose logs --no-color audit-partitions vmalert >&2 || true
    fi
    docker compose down --volumes --remove-orphans --timeout 5
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
check() { docker compose run --rm --no-deps -T audit-partitions-check "$@"; }
sql() { docker compose exec -T postgres psql -U postgres -d audit -XAtq -v ON_ERROR_STOP=1 -c "$1"; }
maintain() { docker compose exec -T audit-partitions php bin/console audit:partitions:maintain "$@"; }
logs() { docker compose logs --no-color --no-log-prefix audit-partitions; }
logged() { logs | grep -qF "$1"; }
# The partition of the month that many months after the current one, in UTC, of audit_entry or of the log $2.
month() { sql "SELECT '${2:-audit_entry}_' || to_char(date_trunc('month', now() AT TIME ZONE 'UTC') + interval '$1 month', 'YYYY_MM')"; }
partitions() { sql "SELECT string_agg(inhrelid::regclass::text, ' ' ORDER BY inhrelid::regclass::text) FROM pg_inherits WHERE inhparent = to_regclass('${1:-audit_entry}')"; }
running() {
    if docker compose ps --all --status exited --services | grep -qx audit-partitions; then
        fail 'audit-partitions exited'
    fi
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

step 'Start'
docker compose build --quiet audit-partitions audit-partitions-check
if ! docker compose up --detach --wait --wait-timeout 300 postgres postgres-init otel-collector victoria-metrics vmalert; then
    sh docker/init-logs.sh postgres-init
    fail 'the data services start'
fi

step 'Without a run of the job'
check alert AuditPartitionJobSilent pending 120
check alert AuditPartitionMissing inactive 5
ok 'the silence alert is pending while no run of the job reported'

step 'The job waits for the migrations of audit'
docker compose up --detach --no-deps audit-partitions
wait_for 60 'audit-partitions reports that it waits for the migrations' logged 'waits until the migrations of audit are applied'
sleep 3
running
[ -z "$(partitions)" ] || fail 'audit_entry has partitions before the migrations'
docker compose run --rm --no-deps audit-migrate doctrine:migrations:migrate --no-interaction
ok 'audit-partitions waited for the migrations'

step 'The first run creates the months ahead'
current=$(month 0)
expected="$current $(month 1) $(month 2) $(month 3)"
cell="$(month 0 cell_audit_entry) $(month 1 cell_audit_entry) $(month 2 cell_audit_entry) $(month 3 cell_audit_entry)"
wait_for 120 'audit-partitions creates the partitions of the 3 months ahead' logged "Created $(month 3 cell_audit_entry)."
[ "$(partitions)" = "$expected" ] || fail "the partitions are $(partitions), not $expected"
[ "$(partitions cell_audit_entry)" = "$cell" ] || fail "the partitions of the cell are $(partitions cell_audit_entry), not $cell"
for partition in $(month 2) $(month 3) $(month 2 cell_audit_entry) $(month 3 cell_audit_entry); do
    logged "\"message\":\"Created the audit log partition $partition.\"" || fail "no log line of $partition"
done
recorded=$(sql "SELECT string_agg(action || ' ' || partition_name, ', ' ORDER BY partition_name) FROM audit_partition_change")
[ "$recorded" = "create $(month 2), create $(month 3), create $(month 2 cell_audit_entry), create $(month 3 cell_audit_entry)" ] || fail "the partition changes recorded are $recorded"
running
ok 'the job created, logged and recorded the partitions it had to create'

step 'The metrics of the run clear the silence'
check metric audit.partitions.ahead 3 60
check alert AuditPartitionJobSilent inactive 120
check alert AuditPartitionMissing inactive 5
ok 'the reach of the partitions is in VictoriaMetrics, and no alert fires'

step 'A missing next month fires the alert'
next=$(month 1)
sql "DROP TABLE $next"
maintain --dry-run | grep -qxF "Would create $next." || fail "the dry run does not list $next"
partitions | grep -qF "$next" && fail "the dry run created $next"
check metric audit.partitions.ahead 0 60
check alert AuditPartitionMissing firing 120
ok "the dry run reported no partition after the current month, and the alert fires"

step 'The job clears it'
maintain | grep -qxF "Created $next." || fail "the job did not create $next"
[ "$(partitions)" = "$expected" ] || fail "the partitions are $(partitions), not $expected"
check metric audit.partitions.ahead 3 60
check alert AuditPartitionMissing inactive 120
ok 'the run of the job created the month again, and the alert cleared'
