#!/bin/sh
# make test-conformance: tests/conformance/check-conformance.sh <profile>...
# Starts web, identity, audit and the mock provider, then for each profile in tests/conformance/profiles recreates web,
# identity and audit with its environment, empties their discovery caches and runs
# tests/conformance/check-conformance.php against them, then recreates identity with a mapping of the group claim and
# checks the groups of two more logins, and runs tests/conformance/check-backchannel.php against the provider. Restores
# the three as `make up` starts them, empties the caches again, checks that identity and audit then refuse the tokens of
# the other providers and accept their own, and removes the mock provider, also when a step fails, after printing its
# logs then. A running identity-relay is stopped meanwhile, so that the outbox of identity keeps the events the check
# reads. Run from the repository root.

set -u

compose() {
    docker compose --progress quiet --file compose.yaml --file tests/conformance/compose.yaml "$@"
}

# The access tokens each profile leaves for the others.
handover=$(mktemp -d) || exit 1
# The container of identity-relay, when it ran before the check.
relay=
cleanup() {
    exit_code=$?
    if [ "$exit_code" -ne 0 ]; then
        echo '== logs of the mock provider'
        # The log of the migrations is every statement they ran; an error is at its end.
        compose --profile core logs --no-color --tail 20 hydra-migrate
        compose --profile core logs --no-color hydra-postgres
        compose --profile core logs --no-color hydra
    fi
    # Left running, they would be orphans of every compose command without tests/conformance/compose.yaml.
    compose --profile core rm --stop --force hydra hydra-migrate hydra-postgres >/dev/null 2>&1
    [ -z "$relay" ] || compose --profile core --profile events start identity-relay
    rm -rf "$handover"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

start_apps() {
    compose --profile core up --detach --wait --no-deps --force-recreate web identity audit || return 1
    # The pools outlive the recreate in Valkey, with the keys of an earlier Hydra.
    for app in web identity audit; do
        compose --profile core exec -T "$app" php bin/console cache:pool:clear --quiet cache.security.discovery || return 1
    done
}

check() {
    compose --profile core run --rm --no-deps -T --user "$(id -u):$(id -g)" --volume "$handover:/handover" \
        conformance-check php /tests/conformance/check-conformance.php "$@"
}

# Recreates identity with mappings of the claim groups to two new groups of the tenant of alice, and deletes the groups
# also when a step fails, unless identity does not start with the mappings.
check_group_claim() {
    claim_status=0
    if ! check --map-groups "$1" \
        || ! GROUP_CLAIM_ENABLED=true GROUP_CLAIM_NAME=groups GROUP_CLAIM_MAPPINGS=$(cat "$handover/group-claim-mappings") \
            compose --profile core up --detach --wait --no-deps --force-recreate identity \
        || ! check --group-claim "$1"; then
        claim_status=1
    fi
    check --delete-groups "$1" || claim_status=1
    return "$claim_status"
}

# Then looks for the logout tokens that the check posted to web in the logs of the containers they passed.
check_backchannel() {
    : >"$handover/logout-tokens"
    compose --profile core run --rm --no-deps -T --user "$(id -u):$(id -g)" --volume "$handover:/handover" \
        conformance-check php /tests/conformance/check-backchannel.php "$1" || return 1
    # The claims and the signature of each token.
    tr . '\n' <"$handover/logout-tokens" | grep -E '^.{40,}$' | sort -u >"$handover/logout-token-parts"
    [ -s "$handover/logout-token-parts" ] || { echo 'FAIL  logs: the check posted no logout token'; return 1; }
    compose --profile core logs --no-color traefik web identity >"$handover/logs" 2>&1 || return 1
    grep -q 'back-channel logout token' "$handover/logs" || { echo 'FAIL  logs: web logged no refused logout token'; return 1; }
    if grep -q -F -f "$handover/logout-token-parts" "$handover/logs"; then
        echo 'FAIL  logs: a log line of traefik, web or identity holds a logout token'
        return 1
    fi
    echo 'ok    logs: no log line of traefik, web and identity holds a logout token'
}

for profile in "$@"; do
    if [ ! -f "tests/conformance/profiles/$profile.env" ]; then
        echo "No profile $profile in tests/conformance/profiles" >&2
        exit 2
    fi
done
# The restore runs web, identity and audit with .env, which .env.dist gives Authentik's settings.
if [ "$(grep '^OIDC_' .env.dist)" != "$(grep '^OIDC_' tests/conformance/profiles/authentik.env)" ]; then
    echo 'The OIDC settings of .env.dist and tests/conformance/profiles/authentik.env differ' >&2
    exit 1
fi

if ! compose --profile core up --detach --wait web identity audit hydra \
    || ! compose --profile core --profile authz --profile temporal up --detach --wait identity-starter identity-worker \
    || ! compose --profile core run --rm --no-deps identity-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet \
    || ! compose --profile core run --rm --no-deps audit-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet; then
    sh docker/init-logs.sh postgres-init authentik-init
    exit 1
fi
compose --profile core build --quiet conformance-check || exit 1

relay=$(compose --profile core --profile events ps --quiet --status running identity-relay)
[ -z "$relay" ] || compose --profile core --profile events stop identity-relay || exit 1

status=0
for profile in "$@"; do
    # Only the environment differs between the profiles.
    (
        set -a
        # shellcheck disable=SC1090
        . "./tests/conformance/profiles/$profile.env"
        set +a
        start_apps && check "$profile" && check_group_claim "$profile" && check_backchannel "$profile"
    ) || status=1
done

echo '== restoring web, identity and audit as make up starts them'
if start_apps; then
    check --other-providers || status=1
else
    status=1
fi

[ "$status" -eq 0 ]
