#!/bin/sh
set -eu

project=gm-rls-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')
compose() {
    docker compose --project-name "$project" --progress quiet --profile '*' \
        --file compose.yaml --file tests/rls/compose.yaml "$@"
}

cleanup() {
    compose down --volumes --rmi local --remove-orphans
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

inspect() {
    compose run --rm --no-deps -T --entrypoint php "$1-migrate" /srv/gm/packages/platform-persistence/bin/check-tenant-schema.php
}

check_fixture() {
    compose run --rm --no-deps -T \
        --volume "$PWD/tests/rls/migrations:/srv/gm/apps/identity/migrations:ro" identity-migrate \
        doctrine:migrations:execute --no-interaction --up 'GardenManager\Identity\Migrations\Version20990101000000'
    if result=$(inspect identity 2>&1); then
        echo 'identity: the guard accepted the migration without a policy' >&2
        exit 1
    fi
    printf '%s\n' "$result" | grep -F 'identity: public.missing_policy: missing FOR ALL policy with both USING and WITH CHECK' || {
        printf '%s\n' "$result" >&2
        exit 1
    }
    echo 'identity: rejected the fixture migration as expected'
}

if ! compose up --detach --wait postgres-init; then
    compose logs postgres postgres-init >&2
    exit 1
fi

databases=$(compose exec -T postgres-init printenv SERVICE_DATABASES)
services=$(compose config --services)
for path in apps/*/migrations; do
    [ -d "$path" ] || continue
    app=${path#apps/}
    app=${app%/migrations}
    case " $databases " in
        *" $app "*) ;;
        *) echo "$app: migrations found but missing from SERVICE_DATABASES" >&2; exit 1 ;;
    esac
done

set -f
checked=0
for name in $databases; do
    if [ -n "$1" ] && [ "$1" != "$name" ]; then continue; fi
    # Some databases are reserved before the app exists.
    if [ ! -f "apps/$name/composer.json" ] && [ ! -d "apps/$name/migrations" ]; then continue; fi
    if ! printf '%s\n' "$services" | grep -qxF "$name-migrate"; then
        echo "$name: missing $name-migrate service" >&2
        exit 1
    fi
    compose run --rm --no-deps --build --quiet-build -T "$name-migrate" \
        doctrine:migrations:migrate --no-interaction --allow-no-migration
    # The guard checks the partitions of the months ahead that the partition job creates as well.
    if [ "$name" = audit ]; then
        compose run --rm --no-deps -T --env AUDIT_RETENTION_MONTHS=12 audit-migrate audit:partitions:maintain --months-ahead=3
    fi
    inspect "$name"
    if [ "$name" = identity ]; then check_fixture; fi
    checked=1
done
if [ "$checked" = 0 ]; then
    echo "No database service found for '${1:-all}'" >&2
    exit 1
fi
