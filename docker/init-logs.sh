#!/bin/sh
# Prints the logs of the init containers that exited, which `up --wait` reports without their error. Run from the
# repository root.
set -u

exited=$(docker compose --profile '*' ps --status exited --services | grep -xE 'postgres-init|authentik-init')
if [ -n "$exited" ]; then
    # shellcheck disable=SC2086
    docker compose --profile '*' logs --no-color $exited >&2
fi
