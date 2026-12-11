#!/bin/sh
# make test-conformance: tests/conformance/check-conformance.sh <profile>...
# Starts web, identity and the mock provider, then for each profile in tests/conformance/profiles recreates web and
# identity with its environment and runs tests/conformance/check-conformance.php against them. Restores both as
# `make up` starts them, checks that identity then refuses the tokens of the other providers, and removes the mock
# provider. Run from the repository root.

set -u

compose() {
    docker compose --progress quiet --file compose.yaml --file tests/conformance/compose.yaml "$@"
}

# The access tokens each profile leaves for the others.
handover=$(mktemp -d) || exit 1
trap 'rm -rf "$handover"' EXIT

start_apps() {
    compose --profile core up --detach --wait --no-deps --force-recreate web identity
}

check() {
    compose --profile core run --rm --no-deps -T --user "$(id -u):$(id -g)" --volume "$handover:/handover" \
        conformance-check php /tests/conformance/check-conformance.php "$@"
}

for profile in "$@"; do
    if [ ! -f "tests/conformance/profiles/$profile.env" ]; then
        echo "No profile $profile in tests/conformance/profiles" >&2
        exit 2
    fi
done

if ! compose --profile core up --detach --wait web identity hydra \
    || ! compose --profile core run --rm --no-deps identity-migrate doctrine:migrations:migrate --no-interaction --allow-no-migration --quiet; then
    sh docker/init-logs.sh postgres-init authentik-init
    exit 1
fi
compose --profile core build --quiet conformance-check || exit 1

status=0
for profile in "$@"; do
    # Only the environment differs between the profiles.
    (
        set -a
        # shellcheck disable=SC1090
        . "./tests/conformance/profiles/$profile.env"
        set +a
        start_apps && check "$profile"
    ) || status=1
done

echo '== restoring web and identity as make up starts them'
if start_apps; then
    check --other-providers || status=1
else
    status=1
fi
# Left running, it would be an orphan of every compose command without tests/conformance/compose.yaml.
compose --profile core rm --stop --force hydra || status=1

exit $status
