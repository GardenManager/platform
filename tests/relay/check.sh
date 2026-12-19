#!/bin/sh
# Checks the outbox relay of platform-messaging in a private Compose project with PostgreSQL, Kafka, the Collector,
# VictoriaMetrics and vmalert, after the unit tests of the outbox alerts: one leader of two relays and the takeover
# after a kill, the order of each aggregate on the topic, an event that commits after a later one was published, an
# event as long as the emitter's limit, nothing marked while the broker is stopped, the lag rising, its alert pending
# and the unreachable broker logged at error meanwhile, and the alert clearing once the outbox drained although the
# relay was replaced, a re-publish after a kill between produce and mark, SIGTERM with deliveries outstanding, no alert
# firing through it all, PostgreSQL stopped for 30 s, which each relay logs once when it loses the connection and once
# when it is back, the leader alert pending with every relay killed and clearing once one leads again, and every line of
# the relays a JSON line, those of librdkafka among them.
set -eu

COMPOSE_PROJECT_NAME="gm-relay-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
COMPOSE_FILE=compose.yaml:tests/relay/compose.yaml
COMPOSE_PROFILES=core,events,obs
RELAY_STATE=$(mktemp -d)
export COMPOSE_PROJECT_NAME COMPOSE_FILE COMPOSE_PROFILES RELAY_STATE

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        docker compose logs --no-color relay-a relay-b relay-faulty kafka-init vmalert >&2 || true
    fi
    docker compose down --volumes --remove-orphans --timeout 5
    rm -rf "$RELAY_STATE"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
check() { docker compose run --rm --no-deps -T relay-check "$@"; }
logs() { docker compose logs --no-color --no-log-prefix "$1"; }
# How often a relay took the leader lock since its container was created.
leads() { logs "$1" | grep -cF 'The outbox relay took the leader lock.' || true; }
leads_at_least() {
    if exited "$1"; then
        fail "$1 exited with $(exit_code "$1")"
    fi
    [ "$(leads "$1")" -ge "$2" ]
}
exit_code() { docker inspect --format '{{.State.ExitCode}}' "$(docker compose ps --all --quiet "$1")"; }
exited() { docker compose ps --all --status exited --services | grep -qx "$1"; }
pending() { check pending | tr -d '\r'; }
# The log of a relay since PostgreSQL was stopped.
since_stop() { docker compose logs --no-color --no-log-prefix --since "$since" "$1"; }
reconnected() { since_stop "$1" | grep -qF 'The outbox relay reconnected to its database after'; }
leaders_are() { [ "$(check leaders | tr -d '\r')" = "$1" ]; }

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

step 'The unit tests of the outbox alerts'
docker compose run --rm --no-deps -T vmalert-tool unittest --files tests/outbox.yaml

step 'Start'
docker compose build --quiet relay-a relay-check
if ! docker compose up --detach --wait --wait-timeout 300 postgres postgres-init kafka kafka-init otel-collector victoria-metrics vmalert; then
    sh docker/init-logs.sh postgres-init kafka-init
    fail 'the data services start'
fi
run_started=$(date +%s)
check setup

step 'One leader of two relays'
docker compose up --detach --no-deps relay-a
wait_for 60 'relay-a takes the leader lock' leads_at_least relay-a 1
docker compose up --detach --no-deps relay-b
check write order 6 10
check drained 60
check topic order once
[ "$(leads relay-b)" -eq 0 ] || fail 'relay-b took the leader lock while relay-a held it'
if logs relay-b | grep -qF 'The broker confirmed'; then
    fail 'relay-b published while relay-a led'
fi
wait_for 30 'VictoriaMetrics shows two relays, one of them the leader' leaders_are '2 1'
ok 'relay-a published every event, relay-b none, and the leader flags show one leader of two relays'

step 'Takeover after a kill'
docker compose kill relay-a
killed=$(date +%s)
wait_for 15 'relay-b takes over' leads_at_least relay-b 1
ok "relay-b took the leader lock $(($(date +%s) - killed)) s after relay-a was killed"
check write takeover 2 5
check drained 60
check topic takeover once

step 'An event that commits after a later one was published'
check overlap overlap
check drained 30
check topic overlap once

step 'An event as long as the limit of the emitter'
check largest largest
check drained 30
check topic largest once
ok 'the relay published an event of the largest size the emitter stores, byte for byte'

step 'Broker stopped'
broker_stopped=$(date -u +%Y-%m-%dT%H:%M:%SZ)
docker compose stop kafka
check write outage 2 5
sleep 3
[ "$(pending)" = '10 0' ] || fail "the relay marked events while the broker was stopped: $(pending)"
check lag-rises
[ "$(pending)" = '10 0' ] || fail "the relay marked events while the broker was stopped: $(pending)"
ok 'no event was marked while the broker was stopped'
check alert OutboxLagHigh pending 180
ok 'the lag passed 60 s, and its alert is pending'
docker compose stop relay-b
docker compose logs --no-color --no-log-prefix --since "$broker_stopped" relay-b | check log-lines FAIL:error
ok 'relay-b logged the broker it could not reach as JSON lines at error, with the facility of librdkafka'
logs relay-b > "$RELAY_STATE/relay-b-replaced.log"
# A new container is a series of its own; the last lag of the one it replaces stays in VictoriaMetrics for 5 minutes.
docker compose up --detach --no-deps --force-recreate relay-b
wait_for 60 'the new relay-b takes the leader lock' leads_at_least relay-b 1
docker compose up --detach --wait --wait-timeout 120 --no-deps kafka
check drained 120
check topic outage at-least-once
check alert OutboxLagHigh inactive 90
ok 'the lag alert cleared once the outbox drained, although the relay that reported the lag was replaced'

step 'Kill between produce and mark'
docker compose stop relay-b
check write killed 2 5
[ "$(pending)" = '10 0' ] || fail "events were published without a leader: $(pending)"
docker compose up --detach --no-deps relay-faulty
wait_for 60 'relay-faulty kills itself' exited relay-faulty
[ "$(exit_code relay-faulty)" = 137 ] || fail "relay-faulty exited with $(exit_code relay-faulty), not 137"
logs relay-faulty | grep -qF 'Killing the relay before it marks 10 confirmed events.' || fail 'relay-faulty died elsewhere'
[ "$(pending)" = '10 0' ] || fail "the killed relay marked events: $(pending)"
check topic killed once
docker compose up --detach --no-deps relay-a
check drained 60
check topic killed twice
ok 'the events confirmed before the kill were published again, none was lost'

step 'SIGTERM with deliveries outstanding, the broker back within the shutdown timeout'
wait_for 30 'relay-a leads again' leads_at_least relay-a 2
docker compose pause kafka
# In one transaction, which the relay reads whole.
check write delayed 2 5 together
sleep 3
docker compose stop --timeout 30 relay-a &
stopping=$!
sleep 2
docker compose unpause kafka
wait "$stopping"
[ "$(exit_code relay-a)" = 0 ] || fail "relay-a exited with $(exit_code relay-a) after SIGTERM"
logs relay-a | grep -qF 'The outbox relay stopped and released the leader lock.' || fail 'relay-a did not release the lock'
[ "$(pending)" = '0 0' ] || fail "relay-a did not mark what the broker confirmed while it stopped: $(pending)"
check topic delayed once
ok 'relay-a waited for the broker, marked what it confirmed and released the lock'

step 'SIGTERM with deliveries outstanding, the broker away past the shutdown timeout'
docker compose up --detach --no-deps relay-b
wait_for 30 'relay-b leads again' leads_at_least relay-b 2
docker compose pause kafka
# In one transaction, which the relay reads whole.
check write abandoned 2 5 together
sleep 3
started=$(date +%s)
docker compose stop --timeout 30 relay-b
stopped=$(($(date +%s) - started))
[ "$(exit_code relay-b)" = 0 ] || fail "relay-b exited with $(exit_code relay-b) after SIGTERM"
[ "$stopped" -le 15 ] || fail "relay-b took $stopped s to stop"
logs relay-b | grep -qF 'The outbox relay stopped and released the leader lock.' || fail 'relay-b did not release the lock'
[ "$(pending)" = '10 0' ] || fail "relay-b marked events the broker never confirmed: $(pending)"
ok "relay-b stopped after $stopped s and left the unconfirmed events unpublished"
docker compose unpause kafka
docker compose up --detach --no-deps relay-a
check drained 60
check topic abandoned at-least-once

step 'No alert fired'
for alert in OutboxLagHigh OutboxLeaderMissing; do
    fired=$(check fired "$alert" $(($(date +%s) - run_started + 60)) | tr -d '\r')
    [ "$fired" = 0 ] || fail "$alert fired in $fired evaluations"
done
ok 'neither alert fired through the outage of the broker, the kills, the stops and the replaced relay'

step 'PostgreSQL stopped for 30 s'
docker compose up --detach --no-deps relay-b
wait_for 30 'VictoriaMetrics shows two relays, one of them the leader' leaders_are '2 1'
since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
docker compose stop postgres
down=$(date +%s)
wait_for 20 'VictoriaMetrics shows two relays, neither of them the leader' leaders_are '2 0'
# Whole seconds: from down + 31 on, at least 30 s have passed since the stop returned.
left=$((down + 31 - $(date +%s)))
[ "$left" -le 0 ] || sleep "$left"
docker compose start postgres
for relay in relay-a relay-b; do
    wait_for 60 "$relay reconnects to PostgreSQL" reconnected "$relay"
done
check write database 2 5
check drained 60
check topic database once
for relay in relay-a relay-b; do
    errors=$(since_stop "$relay" | grep -cF '"level":"error"' || true)
    losses=$(since_stop "$relay" | grep -cF 'The outbox relay lost its database connection.' || true)
    returns=$(since_stop "$relay" | grep -cF 'The outbox relay reconnected to its database after' || true)
    [ "$losses" -eq 1 ] || fail "$relay logged the loss of its connection $losses times, not once"
    [ "$errors" -eq 1 ] || fail "$relay logged $errors error lines, not only the loss"
    [ "$returns" -eq 1 ] || fail "$relay logged its return $returns times, not once"
    if since_stop "$relay" | grep -qF -e 'without its database connection' -e 'lost the leader lock'; then
        fail "$relay logged more than the loss and the return"
    fi
    seconds=$(since_stop "$relay" | sed -n 's/.*The outbox relay reconnected to its database after \([0-9.]*\) s\..*/\1/p')
    awk -v seconds="$seconds" 'BEGIN { exit !(seconds >= 30) }' || fail "$relay reconnected after $seconds s, not 30 s or more"
    ok "$relay logged the loss once and its return once, after $seconds s"
done
ok 'the relays published the outbox once PostgreSQL was back'

step 'No relay running'
docker compose kill relay-a relay-b
check alert OutboxLeaderMissing pending 120
[ "$(check latest outbox.leader | tr -d '\r')" = 1 ] || fail 'VictoriaMetrics no longer answers the leader flag of the killed leader'
ok 'with every relay killed, the leader alert is pending, while VictoriaMetrics still answers the last leader flag of 1'
docker compose up --detach --no-deps relay-a
check alert OutboxLeaderMissing inactive 120
ok 'the leader alert cleared once relay-a took the lock'

step 'Every line of the relays a JSON line'
for relay in relay-a relay-b relay-faulty; do
    lines=$(logs "$relay" | check log-lines CONFWARN:info)
    ok "$relay: $lines"
done
lines=$(check log-lines CONFWARN:info < "$RELAY_STATE/relay-b-replaced.log")
ok "relay-b before it was replaced: $lines"
