#!/bin/sh
set -eu

COMPOSE_PROJECT_NAME="gm-client-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
export COMPOSE_PROJECT_NAME
export COMPOSE_FILE=compose.yaml:tests/kafka-client/compose.yaml
export COMPOSE_PROFILES=core,events

cleanup() {
    docker compose --progress quiet down --volumes --rmi local kafka-client kafka frankenphp-dev
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

docker compose --progress quiet build kafka-client
docker compose --progress quiet up -d --wait --wait-timeout 180 kafka
sh docker/kafka/topics.sh tests/kafka-client/topics.csv
docker compose --progress quiet run --rm --no-deps -T kafka-client
