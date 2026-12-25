#!/bin/sh
# Fails when the given profiles, or COMPOSE_PROFILES without any, start identity without the starter and the worker of its
# workflows, which provision every new tenant, and says so; on success it says what it found. Run from the repository
# root:
#   require-temporal.sh [<profile>...]
set -u

args=''
for profile in "$@"; do
    args="$args --profile $profile"
done
# shellcheck disable=SC2086
services=$(docker compose $args config --services) || exit 2

if ! printf '%s\n' "$services" | grep -qx identity; then
    echo 'no service starts a workflow'
elif printf '%s\n' "$services" | grep -qx identity-worker && printf '%s\n' "$services" | grep -qx identity-starter; then
    echo 'temporal starts the workflows of identity'
elif [ $# -gt 0 ]; then
    echo "profiles=\"$*\" start identity, but not temporal, so every new tenant stays in the status provisioning: add temporal to profiles=" >&2
    exit 1
else
    echo 'COMPOSE_PROFILES starts identity, but not temporal, so every new tenant stays in the status provisioning: add temporal to COMPOSE_PROFILES in .env' >&2
    exit 1
fi
