#!/bin/sh
set -eu

# Inside the Docker network, as kafka-init, KAFKA_BOOTSTRAP names the broker and the Kafka CLI is local.
kafka() {
    tool=$1
    shift
    if [ -n "${KAFKA_BOOTSTRAP:-}" ]; then
        "/opt/kafka/bin/kafka-$tool.sh" --bootstrap-server "$KAFKA_BOOTSTRAP" "$@" </dev/null
    else
        docker compose --profile core --profile events exec -T kafka "/opt/kafka/bin/kafka-$tool.sh" --bootstrap-server kafka:9092 "$@" </dev/null
    fi
}

# Plan the entire catalog before changing anything. Only summary lines have PartitionCount.
current=$(kafka topics --describe --exclude-internal)
plan=$(printf '%s\n' "$current" | awk '
    FILENAME == "-" {
        if ($1 == "Topic:" && /PartitionCount:/) {
            topic = $2
            for (i=1; i<NF; i++) if ($i=="PartitionCount:") partitions[$2] = $(i+1)
            sub(/^.*Configs: */, "")
            configs[topic] = "," $0
        }
        next
    }
    FNR == 1 && $0 == "name,partitions,retention.ms,segment.ms,cleanup.policy" { next }
    FNR == 1 || NF != 5 || $1 !~ /^[A-Za-z0-9][A-Za-z0-9._-]*$/ || length($1) > 249 || seen[$1]++ ||
        $2 !~ /^[1-9][0-9]*$/ || $3 !~ /^([1-9][0-9]*|-1)$/ ||
        $4 !~ /^[1-9][0-9]*$/ || $5 !~ /^(delete|compact)$/ {
        print FILENAME ":" FNR ": invalid or duplicate topic definition" > "/dev/stderr"
        exit 1
    }
    !($1 in partitions) { print "create", $1, $2, $3, $4, $5; next }
    partitions[$1] != $2 {
        print $1 ": expected " $2 " partitions, found " partitions[$1] ". Refusing to repartition." > "/dev/stderr"
        exit 1
    }
    # A comma may separate values of one policy, as in cleanup.policy=delete,compact.
    configs[$1] !~ (",retention[.]ms=" $3 "(,|$)") ||
        configs[$1] !~ (",segment[.]ms=" $4 "(,|$)") ||
        configs[$1] !~ (",cleanup[.]policy=" $5 "(,[a-zA-Z0-9._-]+=|$)") {
        print "alter", $1, $2, $3, $4, $5
    }
    END { if (!length(seen)) { print "Expected a topic catalog with at least one topic" > "/dev/stderr"; exit 1 } }
' - FS=, "$1")

if [ -z "$plan" ]; then
    echo 'No topic changes.'
    exit 0
fi
while read -r action name partitions retention segment policy; do
    if [ "$action" = create ]; then
        kafka topics --create --topic "$name" --partitions "$partitions" --replication-factor 1 \
            --config "retention.ms=$retention" --config "segment.ms=$segment" --config "cleanup.policy=$policy"
    else
        kafka configs --alter --entity-type topics --entity-name "$name" \
            --add-config "retention.ms=$retention,segment.ms=$segment,cleanup.policy=$policy"
    fi
done <<EOF_PLAN
$plan
EOF_PLAN
