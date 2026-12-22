#!/bin/sh
set -eu

COMPOSE_PROJECT_NAME="gm-kafka-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
export COMPOSE_PROJECT_NAME
# The relays of events extend their services of core, so loading the project needs both.
export COMPOSE_PROFILES=core,events
catalog=$(mktemp)

cleanup() {
    rm -f "$catalog"
    docker compose down --volumes
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

broker() {
    docker compose exec -T kafka "$@"
}

describe() {
    broker /opt/kafka/bin/kafka-topics.sh --bootstrap-server kafka:9092 --describe --exclude-internal
}

produce() {
    printf 'check-message\n' | broker /opt/kafka/bin/kafka-console-producer.sh \
        --bootstrap-server kafka:9092 --topic "$1" --sync --command-property max.block.ms=5000
}

ui() {
    broker wget -T 15 -qO- "http://kafka-ui:8080/api/clusters$1"
}

if ! docker compose up -d --wait --wait-timeout 180 kafka kafka-init kafka-ui; then
    docker compose logs >&2
    exit 1
fi

# kafka-init applied the catalog before up --wait returned.
first=$(describe)
check_topic() {
    printf '%s\n' "$1" | awk -v topic="$2" -v retention="$3" -v segment="$4" '
        $2 == topic && /PartitionCount: 3[[:space:]]/ &&
            /[ ,]cleanup[.]policy=delete(,[a-zA-Z0-9._-]+=|$)/ &&
            $0 ~ ("[ ,]retention[.]ms=" retention "(,|$)") && $0 ~ ("[ ,]segment[.]ms=" segment "(,|$)") { print; found=1 }
        END { exit !found }
    '
}
check_topic "$first" audit.events.v1 604800000 604800000
check_topic "$first" audit.events.v1.dlq 1209600000 604800000
check_topic "$first" notification.send-email.v1 86400000 3600000
check_topic "$first" notification.send-email.v1.dlq 86400000 3600000
broker /opt/kafka/bin/kafka-configs.sh --bootstrap-server kafka:9092 --alter \
    --entity-type topics --entity-name audit.events.v1 --add-config 'cleanup.policy=[delete,compact]'
mixed=$(describe)
printf '%s\n' "$mixed" | grep -F 'cleanup.policy=delete,compact'
docker compose up -d --wait --wait-timeout 120 --no-deps --force-recreate kafka-init
[ "$(describe)" = "$first" ]
broker /opt/kafka/bin/kafka-configs.sh --bootstrap-server kafka:9092 --alter \
    --entity-type topics --entity-name audit.events.v1 --add-config 'cleanup.policy=[delete,compact]'
make topics
[ "$(describe)" = "$first" ]
again=$(make --no-print-directory topics)
echo "$again"
[ "$again" = 'No topic changes.' ]
[ "$(describe)" = "$first" ]

sed 's/^audit\.events\.v1,3,604800000,604800000,delete$/audit.events.v1,3,86400000,3600000,delete/' contracts/events/topics.csv > "$catalog"
make topics catalog="$catalog"
updated=$(describe)
check_topic "$updated" audit.events.v1 86400000 3600000
check_topic "$updated" audit.events.v1.dlq 1209600000 604800000
sed 's/^audit\.events\.v1\.dlq,3,/audit.events.v1.dlq,4,/' contracts/events/topics.csv > "$catalog"
if result=$(make topics catalog="$catalog" 2>&1); then
    echo 'Unexpectedly accepted a partition count change' >&2
    exit 1
fi
printf '%s\n' "$result" | grep -F 'Refusing to repartition.'
[ "$(describe)" = "$updated" ]

sed '/^audit\.events\.v1\.dlq,/d' contracts/events/topics.csv > "$catalog"
make topics catalog="$catalog"
[ "$(describe)" = "$first" ]

sed 's/^audit\.events\.v1,3,604800000,/audit.events.v1,3,one-week,/' contracts/events/topics.csv > "$catalog"
if result=$(make topics catalog="$catalog" 2>&1); then
    echo 'Unexpectedly accepted a malformed catalog' >&2
    exit 1
fi
printf '%s\n' "$result" | grep -F ':2: invalid or duplicate topic definition'
[ "$(describe)" = "$first" ]

produce audit.events.v1
if result=$(produce undefined.topic 2>&1); then
    echo 'Unexpectedly wrote to an undefined topic' >&2
    exit 1
fi
printf '%s\n' "$result" | grep -F 'undefined.topic not present in metadata'

# The topics and the record survive a restart that keeps the volume.
docker compose down
if ! docker compose up -d --wait --wait-timeout 180 kafka kafka-init kafka-ui; then
    docker compose logs >&2
    exit 1
fi
[ "$(make --no-print-directory topics)" = 'No topic changes.' ]
[ "$(describe)" = "$first" ]
ui '' | grep -F '"readOnly":true'
ui '/local/topics/audit.events.v1/messages/v2?limit=10&mode=EARLIEST' | grep -F '"value":"check-message"'
