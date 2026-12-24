#!/bin/sh
# Checks make new-service from the generator to the running container with the throwaway service "probe",
# then removes the service, its databases, roles and images: check-new-service.sh <dev domain> <root CA>
# `make test-new-service` runs it on the host, which needs curl. The rest of the stack keeps running.

set -u

domain=$1
ca=$2
name=probe
root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
cd "$root" || exit 1
work="$root/var/test-new-service"
config=$(docker compose config) || exit 1
project=$(printf '%s\n' "$config" | sed -n '1s/^name: //p')
prod_image="$project-$name-prod"
api="https://api.$domain/$name"
failures=0

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
step() { printf '\n== %s\n' "$*"; }
indent() { sed 's/^/      /'; }

compose() { docker compose --progress quiet --profile core "$@"; }
# The client of the API, whose Compose file adds to those of the stack.
client() { docker compose --progress quiet --file compose.yaml --file tests/template/compose.yaml --profile core "$@"; }
admin() { compose exec -T --env PGOPTIONS='-c client_min_messages=warning' postgres psql --username=postgres --no-psqlrc --quiet --tuples-only --no-align -v ON_ERROR_STOP=1 "$@"; }
drop_databases() {
    admin --dbname=postgres -c "DROP DATABASE IF EXISTS $name WITH (FORCE)" -c "DROP DATABASE IF EXISTS ${name}_test WITH (FORCE)"
}
# fingerprint: one checksum of compose.yaml and every file below apps/.
fingerprint() { { cat compose.yaml; find apps -path 'apps/*/vendor' -prune -o -path 'apps/*/var' -prune -o -type f -exec cksum {} + | sort; } | cksum; }

cleanup() {
    step 'Cleanup'
    images=$(client config --images "$name" "$name-migrate" "$name-idempotency-purge" service-check 2>/dev/null)
    compose rm --stop --force "$name" "$name-idempotency-purge" >/dev/null 2>&1
    [ -f "$work/compose.yaml" ] && cat "$work/compose.yaml" >compose.yaml
    rm -rf "apps/$name"
    # shellcheck disable=SC2086
    [ -n "$images" ] && docker image rm --force $images >/dev/null 2>&1
    docker rm --force "$name-prod-check" >/dev/null 2>&1
    docker image rm --force "$prod_image" >/dev/null 2>&1
    # postgres-init follows the restored compose.yaml again, so that a later run recreates the roles.
    if ! drop_databases || ! admin --dbname=postgres -c "DROP ROLE IF EXISTS ${name}_owner, ${name}_app, ${name}_system"; then
        fail "could not drop the databases or roles of $name"
    elif ! output=$(compose up --detach --wait postgres-init 2>&1); then
        fail "postgres-init does not start again from the restored compose.yaml"
        { printf '%s\n' "$output"; sh docker/init-logs.sh postgres-init 2>&1; } | tail -n 30 | indent
    else
        ok "removed apps/$name, its entries in compose.yaml, its databases, roles and images"
    fi
    rm -rf "$work"
    if [ "$failures" -gt 0 ]; then
        printf '\n== %s check(s) failed\n' "$failures"
        exit 1
    fi
    printf '\n== all checks passed\n'
}

if [ -e "apps/$name" ]; then
    echo "apps/$name exists; this check generates and removes it itself." >&2
    exit 1
fi
mkdir -p "$work"
cp compose.yaml "$work/compose.yaml"
trap cleanup EXIT
trap 'exit 1' INT TERM

# Leftovers of an interrupted run would hold the schema that migrate-diff has to create.
compose up --detach --wait postgres >/dev/null 2>&1 && drop_databases >/dev/null

step 'Generator'
if output=$(make new-service name="$name" 2>&1); then
    ok "make new-service name=$name creates apps/$name"
else
    fail "make new-service name=$name fails"
    printf '%s\n' "$output" | indent
    exit 1
fi
if grep -Fq "apps/$name/compose.yaml" compose.yaml; then
    ok '  includes its compose.yaml'
else
    fail '  does not include its compose.yaml'
fi
if grep -Eq "SERVICE_DATABASES:.* $name( |$)" compose.yaml; then
    ok '  adds it to SERVICE_DATABASES'
else
    fail '  does not add it to SERVICE_DATABASES'
fi

for argument in "$name" Probe 9lives web pg platform qa; do
    before=$(fingerprint)
    if output=$(make new-service name="$argument" 2>&1); then
        fail "make new-service name=$argument succeeds"
    elif printf '%s\n' "$output" | grep -q 'Nothing was changed' && [ "$(fingerprint)" = "$before" ]; then
        ok "make new-service name=$argument fails and changes nothing: $(printf '%s\n' "$output" | grep 'Nothing was changed')"
    else
        fail "make new-service name=$argument fails without the message or changes files"
        printf '%s\n' "$output" | indent
    fi
done

step 'Quality gate'
if output=$(make qa service="$name" 2>&1); then
    ok "make qa service=$name passes on the generated service"
else
    fail "make qa service=$name fails"
    printf '%s\n' "$output" | tail -n 60 | indent
fi

# Four dependencies: one on RdKafka in the class-level handler, two in the method-level one, and one on the relay.
kafka="apps/$name/src/Example/Infrastructure/Kafka"
rule=phpat.testCommandHandlersCannotPublishDirectlyToKafka
mkdir -p "$kafka"
cp tests/template/fixtures/kafka/*.php "$kafka/"
if output=$(make stan service="$name" 2>&1); then
    fail "make stan service=$name accepts command handlers that use RdKafka or the relay"
elif printf '%s\n' "$output" | grep -qF '[ERROR] Found 4 errors' \
    && [ "$(printf '%s\n' "$output" | grep -cF "$rule")" -eq 4 ] \
    && printf '%s\n' "$output" | grep -qF ProducingCommandHandler.php \
    && printf '%s\n' "$output" | grep -qF ProducingMethodHandler.php \
    && printf '%s\n' "$output" | grep -qF RelayingCommandHandler.php; then
    ok "make stan service=$name rejects the command handlers of tests/template/fixtures/kafka with $rule"
else
    fail "make stan service=$name does not reject only the Kafka dependencies of the command handlers"
    printf '%s\n' "$output" | tail -n 40 | indent
fi
rm -rf "$kafka"

step 'Running service'
if output=$(make test-rls service="$name" 2>&1) && printf '%s\n' "$output" | grep -qF "$name: tenant schema passed"; then
    ok "make test-rls checks the generated service"
else
    fail "make test-rls did not check the generated service"
    printf '%s\n' "$output" | indent
fi

relay=$(docker compose --progress quiet --profile core --profile events config --format json "$name-relay" 2>&1)
if compose config --services | grep -qx "$name-relay"; then
    fail "$name-relay starts with the core profile"
elif printf '%s' "$relay" | grep -qF '"kafka-init"' \
    && printf '%s' "$relay" | grep -qF "${name}_system:" \
    && printf '%s' "$relay" | grep -qF '"init": true'; then
    ok "$name-relay is in the events profile, with init, the system role and kafka-init"
else
    fail "$name-relay is not in the events profile with init, the system role and kafka-init"
    printf '%s\n' "$relay" | tail -n 30 | indent
fi

if output=$(make up profiles=core 2>&1); then
    fail 'make up profiles=core starts the stack without OpenFGA'
elif printf '%s\n' "$output" | grep -qE "start (.* )?$name( .*)?, which read the settings of make fga-apply, but not authz, so every permission check of the stack would answer 503"; then
    ok "make up profiles=core refuses to start $name without OpenFGA"
else
    fail "make up profiles=core fails without naming $name and the missing authz"
    printf '%s\n' "$output" | tail -n 10 | indent
fi

if output=$(make up 2>&1); then
    ok 'make up starts it'
else
    fail 'make up fails'
    printf '%s\n' "$output" | tail -n 30 | indent
    exit 1
fi

purged=
for _ in $(seq 1 30); do
    purged=$(compose logs --no-log-prefix "$name-idempotency-purge" 2>&1)
    printf '%s\n' "$purged" | grep -q '^Deleted [0-9]* expired idempotency keys\.$' && break
    sleep 1
done
if printf '%s\n' "$purged" | grep -q '^Deleted [0-9]* expired idempotency keys\.$'; then
    ok "$name-idempotency-purge purges the idempotency keys once the migrations are applied"
else
    fail "$name-idempotency-purge does not purge the idempotency keys"
    printf '%s\n' "$purged" | tail -n 10 | indent
fi
expected=$(grep '^OPENFGA_' "var/openfga/$project.env" 2>/dev/null | sort)
actual=$(compose exec -T "$name" env | grep '^OPENFGA_' | sort)
if [ -n "$expected" ] && [ "$actual" = "$expected" ]; then
    ok "$name gets the OpenFGA API URL and the ids that make fga-apply wrote"
else
    fail "$name gets other OpenFGA settings than var/openfga/$project.env holds"
    printf 'expected:\n%s\ngot:\n%s\n' "$expected" "$actual" | indent
fi
checker=$(compose exec -T "$name" php bin/console debug:container 'GardenManager\Platform\Cqrs\Authorization\PermissionChecker' --format=json 2>&1)
if printf '%s\n' "$checker" | grep -qF '"service": "GardenManager\\Platform\\Authz\\Checker\\OpenFgaPermissionChecker"'; then
    ok "$name asks OpenFGA for its permission checks in dev"
else
    fail "$name does not ask OpenFGA for its permission checks in dev"
    printf '%s\n' "$checker" | head -n 10 | indent
fi
for path in health/live health/ready; do
    if body=$(curl -fsS --cacert "$ca" "$api/$path") && printf '%s' "$body" | grep -q '"status":"pass"'; then
        ok "$api/$path answers 200 through Traefik: $body"
    else
        fail "$api/$path does not pass: $body"
    fi
done
headers=$(curl -sS --cacert "$ca" -o "$work/problem.json" -D - "$api/v1/nothing-here")
if printf '%s' "$headers" | grep -q '^HTTP/[0-9.]* 404' \
    && printf '%s' "$headers" | grep -qi '^content-type: application/problem+json' \
    && grep -q '"type":"not-found","title":"Not Found","status":404' "$work/problem.json"; then
    ok "an unknown route under /v1 is a problem: $(cat "$work/problem.json")"
else
    fail "an unknown route under /v1 is not a problem response"
    { printf '%s\n' "$headers"; cat "$work/problem.json"; } | indent
fi
if output=$(client run --rm --no-deps --build --quiet-build -T service-check php /tests/template/check-api.php "$name" 2>&1); then
    printf '%s\n' "$output" | while IFS= read -r line; do ok "$line"; done
else
    fail "the example API does not authenticate as it should"
    printf '%s\n' "$output" | tail -n 20 | indent
fi

step 'Migrations'
owner=$(admin --dbname="$name" -c "SELECT tableowner FROM pg_tables WHERE schemaname = 'public' AND tablename = 'example'")
if [ "$owner" = "${name}_owner" ]; then
    ok "make up applied the migration of the template as ${name}_owner"
else
    fail "make up did not apply the migration of the template; the example table belongs to: ${owner:-nobody}"
fi
security=$(admin --dbname="$name" -c "SELECT c.relrowsecurity AND c.relforcerowsecurity AND count(p.polname) = 1 AND bool_and(p.polname = 'tenant_isolation' AND p.polqual IS NOT NULL AND p.polwithcheck IS NOT NULL) FROM pg_class c LEFT JOIN pg_policy p ON p.polrelid = c.oid WHERE c.relname = 'example' GROUP BY c.oid")
if [ "$security" = t ]; then
    ok "  the example table forces its tenant_isolation policy"
else
    fail "  the example table does not force one tenant_isolation policy with USING and WITH CHECK: ${security:-no table}"
fi
if output=$(compose run --rm --no-deps "$name-migrate" doctrine:migrations:migrate first --no-interaction 2>&1); then
    ok "the migration of the template reverts"
else
    fail "the migration of the template does not revert"
    printf '%s\n' "$output" | tail -n 20 | indent
fi
rm -f "apps/$name"/migrations/*.php
if output=$(make migrate-diff service="$name" 2>&1) && grep -lq 'CREATE TABLE example' "apps/$name"/migrations/*.php 2>/dev/null; then
    ok "make migrate-diff service=$name generates a migration from the mapping"
else
    fail "make migrate-diff service=$name generates no migration of the example table"
    printf '%s\n' "$output" | tail -n 20 | indent
fi
if output=$(make migrate service="$name" 2>&1); then
    ok "make migrate service=$name applies it"
else
    fail "make migrate service=$name fails"
    printf '%s\n' "$output" | tail -n 20 | indent
fi
owners=$(admin --dbname="$name" -c "SELECT string_agg(DISTINCT tableowner, ' ') FROM pg_tables WHERE schemaname = 'public'")
if [ "$owners" = "${name}_owner" ]; then
    ok "  its tables belong to ${name}_owner"
else
    fail "  its tables belong to: ${owners:-nobody}"
fi
environment=$(compose exec -T "$name" env)
if printf '%s\n' "$environment" | grep -q "//${name}_app:" && ! printf '%s\n' "$environment" | grep -q "${name}_owner"; then
    ok "the running container holds the app role and no owner credentials"
else
    fail "the environment of the running container is wrong: $(printf '%s\n' "$environment" | grep -i -E 'owner|database')"
fi

step 'Mail and Valkey'
subject="test-new-service $$ $(date +%s)"
if compose exec -T "$name" php bin/console mailer:test check@example.com --subject="$subject" >/dev/null 2>&1 \
    && sleep 1 \
    && curl -fsS --cacert "$ca" "https://mail.$domain/api/v1/search?query=subject:%22$(printf '%s' "$subject" | sed 's/ /%20/g')%22" \
        | grep -q '"messages_count":1'; then
    ok 'a test mail sent from the service appears in Mailpit'
else
    fail 'the test mail did not reach Mailpit'
fi
pong=$(compose exec -T "$name" php -r '$r = new Redis(); $r->connect("valkey", 6379, 2.0); var_export($r->ping());' 2>&1)
if [ "$pong" = true ]; then
    ok 'a Valkey PING from its container succeeds'
else
    fail "a Valkey PING from its container answers: $pong"
fi

step 'Prod image'
if output=$(make build service="$name" target=prod 2>&1); then
    ok "make build service=$name target=prod builds $prod_image from the repository root, with the cache warmed up"
    # The app role and the OIDC settings of the running service: the firewall builds its token handler from them for
    # every request, with or without a token.
    compose exec -T "$name" env | grep -E '^(DATABASE_URL|CELL_NAMESPACE|OIDC_[A-Z_]+)=' >"$work/prod.env"
    docker run --detach --name "$name-prod-check" --network "${project}_default" \
        --env APP_SECRET=check --env-file "$work/prod.env" "$prod_image" >/dev/null
    tries=0
    until docker exec "$name-prod-check" curl -fsS -o /dev/null http://localhost:8080/health/live 2>/dev/null; do
        tries=$((tries + 1))
        [ "$tries" -lt 30 ] || break
        sleep 1
    done
    live=$(docker exec "$name-prod-check" curl -sS http://localhost:8080/health/live 2>&1)
    if [ "$live" = '{"status":"pass"}' ]; then
        ok "  it serves /health/live as uid $(docker exec "$name-prod-check" id -u)"
    else
        fail "  /health/live answers: $live"
    fi
    tenant=01JF8ZQ7W5W9W1G3Q9V6Y2T3K4
    denied=$(docker exec "$name-prod-check" curl -sS -w ' %{http_code}' "http://localhost:8080/v1/tenants/$tenant/examples/$tenant" 2>&1)
    if printf '%s' "$denied" | grep -q '"type":"unauthenticated".* 401$'; then
        ok "  the example API refuses a request without a token: $denied"
    else
        fail "  the example API answers: $denied"
        docker logs --tail 20 "$name-prod-check" 2>&1 | indent
    fi
else
    fail 'the prod target does not build'
    printf '%s\n' "$output" | tail -n 30 | indent
fi
