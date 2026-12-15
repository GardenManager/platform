#!/bin/sh
set -eu

base=${1:-$(git merge-base origin/main HEAD)}
revision=$(git rev-parse --verify --end-of-options "$base^{commit}")
baseline=$(mktemp -d)
trap 'rm -rf "$baseline"' EXIT
trap 'exit 1' HUP INT TERM

git archive --format=tar --output="$baseline/events.tar" "$revision:contracts/events"
tar -xf "$baseline/events.tar" -C "$baseline"
chmod 755 "$baseline"
docker compose --progress quiet -f compose.yaml -f tests/events/compose.yaml --profile core --profile events \
    run --rm --build --quiet-build --no-deps -T --volume "$baseline:/baseline:ro" event-contracts
