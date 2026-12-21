#!/bin/sh
# Fails when services of the given profiles, or of COMPOSE_PROFILES without any, read the settings of make fga-apply
# while the profiles do not start openfga, and names them; on success it says what it found. Exits with 2 when Compose
# cannot read the project. Run from the repository root:
#   require-authz.sh [<profile>...]
set -u

profiles=$*
args=''
for profile in "$@"; do
    args="$args --profile $profile"
done
# shellcheck disable=SC2086
config=$(docker compose $args config --no-env-resolution --format yaml) || exit 2

readers=$(printf '%s\n' "$config" | awk '
    /^services:/ { in_services = 1; next }
    /^[^ ]/ { in_services = 0; in_env_file = 0 }
    in_services && /^  [^ ]/ { service = substr($1, 1, length($1) - 1); in_env_file = 0; next }
    in_services && /^    [^ ]/ { in_env_file = $1 == "env_file:"; next }
    in_env_file && /path: .*\/var\/openfga\// { print service }
' | sort -u | tr '\n' ' ' | sed 's/ $//')

if [ -z "$readers" ]; then
    echo 'no service reads the settings of make fga-apply'
    exit 0
fi
if printf '%s\n' "$config" | grep -qx '  openfga:'; then
    echo "authz starts OpenFGA for $readers"
    exit 0
fi
if [ -n "$profiles" ]; then
    echo "profiles=\"$profiles\" start $readers, which read the settings of make fga-apply, but not authz, so every permission check of the stack would answer 503: add authz to profiles=" >&2
else
    echo "COMPOSE_PROFILES starts $readers, which read the settings of make fga-apply, but not authz, so every permission check of the stack would answer 503: add authz to COMPOSE_PROFILES in .env" >&2
fi
exit 1
