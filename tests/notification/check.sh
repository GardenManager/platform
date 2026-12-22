#!/bin/sh
# make test-notification: checks apps/notification in a private Compose project with PostgreSQL, Kafka, Mailpit, the
# Collector, VictoriaLogs and VictoriaTraces: notification-consumer waits for the migrations; a command sends one email
# with its invitation link and a delivery again sends none; a command that fails its schema, one with a link sealed for
# another command, one of an expired invitation, an email the mail server refuses and one it defers at every attempt go to
# the dead-letter topic while the next command of their partition is sent; while the mail server refuses the sender or is
# away the group commits nothing, and once it is back the email is sent once; the service answers its health endpoints and
# nothing else; and no link and no address is in the output of the containers, a log record, a trace or a dlq- header.
# Removes the project and its volumes on exit.
set -eu

COMPOSE_PROJECT_NAME="gm-notification-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/notification/compose.yaml
COMPOSE_PROFILES=core,events,obs
NOTIFICATION_STATE=$(mktemp -d)
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES NOTIFICATION_STATE

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        docker compose logs --no-color notification notification-consumer kafka-init >&2 || true
    fi
    docker compose down --volumes --remove-orphans --timeout 5
    rm -rf "$NOTIFICATION_STATE"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
check() { docker compose run --rm --no-deps -T notification-check "$@"; }
logs() { docker compose logs --no-color --no-log-prefix notification-consumer; }
logged() { logs | grep -qF "$1"; }
running() {
    if docker compose ps --all --status exited --services | grep -qx notification-consumer; then
        fail 'notification-consumer exited'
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
docker compose build --quiet notification notification-consumer notification-check
if ! docker compose up --detach --wait --wait-timeout 300 \
    postgres postgres-init kafka kafka-init mailpit otel-collector victoria-logs victoria-traces; then
    sh docker/init-logs.sh postgres-init kafka-init
    fail 'the data services start'
fi

step 'The consumer waits for the migrations of notification'
docker compose up --detach --no-deps notification notification-consumer
wait_for 60 'notification-consumer reports that it waits for the migrations' logged 'waits until the migrations of notification are applied'
if logged 'The event consumer joined the group'; then
    fail 'notification-consumer joined its group before the migrations were applied'
fi
docker compose run --rm --no-deps notification-migrate doctrine:migrations:migrate --no-interaction
wait_for 120 'notification-consumer is assigned the partitions after the migrations' assigned
ok 'notification-consumer joined its group once the migrations were applied'

step 'A command sends one email with the invitation link'
check produce valid valid
check committed valid 60
check emails valid
ok 'each command of two tenants is one email with its link in the HTML and the text'

step 'A command delivered again'
check resend valid
check committed valid 30
check emails valid
logged 'The inbox already holds the event' || fail 'notification-consumer did not report the second delivery'
ok 'the second delivery sent no second email'

step 'A command that fails its schema, one with a link sealed for another command and one of an expired invitation'
check produce invalid schema-invalid missealed expired valid
check committed invalid 60
check emails invalid
check dead-letters invalid
ok 'all three are dead letters, and the next command of the partition is sent'

step 'An email the mail server refuses and one it defers'
check answer 550 Recipient
check produce refused refused
check committed refused 60
check answer 451 Recipient
check produce deferred deferred
check committed deferred 60
check answer 250 Recipient
check produce after valid
check committed after 60
check emails refused
check emails deferred
check emails after
check dead-letters refused
check dead-letters deferred
ok 'both are dead letters without the reply of the server, and the next command is sent'

step 'A mail server that refuses the sender'
check answer 550 Sender
check produce sender valid
check uncommitted sender 12
check answer 250 Sender
check committed sender 60
check emails sender
ok 'nothing was committed or dead-lettered while the mail server refused the sender of every email, and afterwards the email was sent once'

step 'The mail server stopped'
docker compose stop --timeout 5 mailpit
check produce outage valid
check uncommitted outage 12
running
logged 'The mail server is unavailable' || fail 'notification-consumer did not log that the mail server is unavailable'
docker compose up --detach --wait --no-deps mailpit
check committed outage 60
check emails outage
ok 'nothing was committed or dead-lettered while the mail server was away, and afterwards the email was sent once'

step 'Only health endpoints'
check health
ok 'the service answers /health/live and /health/ready, and 404 under /v1'

step 'No link and no address in what the service shows'
docker compose logs --no-color --no-log-prefix notification notification-consumer notification-migrate > "$NOTIFICATION_STATE/output.log" 2>&1
check hidden
ok 'the output of the containers, the log records, the traces and the dlq- headers show every command, and no link or address'
