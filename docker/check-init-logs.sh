#!/bin/sh
# Checks that make test prints the error of a postgres-init that exits, through a Compose override, then starts
# postgres-init again from compose.yaml. Run from the repository root.
set -u

marker='postgres-init: exits on purpose for check-init-logs.sh'
override=$(mktemp) || exit 1
trap 'rm -f "$override"' EXIT
cat >"$override" <<EOF
services:
  postgres-init:
    command: ["sh", "-c", "echo '$marker' >&2; exit 1"]
EOF

echo '== the error of an init container that exits'
status=0
if output=$(COMPOSE_FILE="compose.yaml:$override" make --no-print-directory test package=platform-api suite=integration 2>&1); then
    echo 'FAIL  make test passes with a postgres-init that exits'
    status=1
elif printf '%s\n' "$output" | grep -qF "$marker"; then
    echo 'ok    make test prints the error of a postgres-init that exits'
else
    echo 'FAIL  make test does not print the error of a postgres-init that exits:'
    printf '%s\n' "$output" | tail -n 20 | sed 's/^/      /'
    status=1
fi
if ! output=$(docker compose --profile core up --detach --wait --no-deps --force-recreate postgres-init 2>&1); then
    echo 'FAIL  postgres-init does not start again from compose.yaml:'
    printf '%s\n' "$output" | tail -n 20 | sed 's/^/      /'
    status=1
fi
exit "$status"
