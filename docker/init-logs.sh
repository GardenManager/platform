#!/bin/sh
# Prints the logs of the given init containers that exited, which `up --wait` reports without their error:
#   init-logs.sh <service>...
# Run from the repository root.
set -u

[ $# -gt 0 ] || { echo 'usage: init-logs.sh <service>...' >&2; exit 2; }
exited=$(docker compose --profile '*' ps --status exited --services)
for service in "$@"; do
    if printf '%s\n' "$exited" | grep -qx "$service"; then
        docker compose --profile '*' logs --no-color "$service" >&2
    fi
done
