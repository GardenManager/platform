#!/bin/sh
# Checks OpenFGA in a private Compose project: `docker compose --profile authz up -d` starts OpenFGA and its
# PostgreSQL alone, healthy by the gRPC health check; make fga-apply creates the store and writes the model, and their
# ids reach identity and audit; a second run creates no second store or model; a changed model becomes a new model of
# the same store, which answers a Check as the model tests expect; the store and its model outlive a restart. Then
# make fga-test passes for contracts/authz and fails for a changed relation, a relation without assertions, a
# relation with a part that no assertion needs, also when a tuple uses it, and a model.json that is not the JSON of the
# model.
set -eu

COMPOSE_PROJECT_NAME="gm-authz-$(od -An -N8 -tx1 /dev/urandom | tr -d ' ')"
export COMPOSE_PROJECT_NAME
ids=var/openfga/$COMPOSE_PROJECT_NAME.env
work=$(mktemp -d)

cleanup() {
    status=$?
    if [ "$status" -ne 0 ]; then
        docker compose --profile authz logs --no-color openfga-migrate openfga >&2 || true
    fi
    docker compose --profile authz down --volumes --rmi local --remove-orphans --timeout 5
    rm -rf "$work" "$ids"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
ok() { printf 'ok    %s\n' "$*"; }
# Runs a shell command with the fga CLI and jq; the arguments after the command are its $1, $2, ...
cli() {
    command=$1
    shift
    docker compose --progress quiet --profile authz run --rm --no-deps -T fga sh -c "$command" sh "$@"
}
stores() { cli 'fga store list | jq -r ".stores[] | \"\(.name) \(.id)\""'; }
models() { cli 'fga model list --store-id "$1" | jq -r ".authorization_models[].id"' "$1"; }
id() { sed -n "s/^$1=//p" "$ids"; }
# The value of a variable in the environment Compose gives a service of core.
environment() { docker compose --profile core config "$1" | sed -n "s/^ *$2: //p"; }
# make fga-test for a copy of contracts/authz that sed scripts changed must fail and print the text given:
#   guard_fails <case> <text> <file> <sed script> [<file> <sed script>]...
guard_fails() {
    case=$1
    text=$2
    shift 2
    rm -rf "$work/model"
    cp -R contracts/authz "$work/model"
    while [ $# -gt 1 ]; do
        sed -i "$2" "$work/model/$1"
        shift 2
    done
    if output=$(make --no-print-directory fga-test model="$work/model" 2>&1); then
        printf '%s\n' "$output"
        fail "make fga-test passes for $case"
    fi
    printf '%s\n' "$output" | grep -qF -- "$text" || { printf '%s\n' "$output"; fail "make fga-test fails without \"$text\" for $case"; }
    ok "make fga-test fails for $case: $text"
}

step 'docker compose --profile authz up -d'
docker compose --profile authz up -d --wait --wait-timeout 180 || fail 'the authz profile does not start'
running=$(docker compose --profile authz ps --services --status running | sort | tr '\n' ' ')
[ "$running" = 'openfga openfga-postgres ' ] || fail "the authz profile runs: $running"
ok 'the authz profile runs OpenFGA and its PostgreSQL alone'
health=$(docker inspect --format '{{.State.Health.Status}}' "$(docker compose --profile authz ps -q openfga)")
[ "$health" = healthy ] || fail "openfga is $health"
ok 'openfga is healthy by its gRPC health check'

step 'make fga-apply'
make --no-print-directory fga-apply
store=$(id OPENFGA_STORE_ID)
model=$(id OPENFGA_MODEL_ID)
[ "$(id OPENFGA_API_URL)" = http://openfga:8080 ] || fail "$ids names the API $(id OPENFGA_API_URL)"
if [ -z "$store" ] || [ -z "$model" ]; then
    fail "$ids lacks the store or the model: $(cat "$ids")"
fi
[ "$(stores)" = "garden-manager $store" ] || fail "the stores are: $(stores)"
[ "$(models "$store")" = "$model" ] || fail "the models of the store are: $(models "$store")"
ok "make fga-apply created the store $store with the model $model"
for service in identity audit; do
    [ "$(environment "$service" OPENFGA_STORE_ID) $(environment "$service" OPENFGA_MODEL_ID)" = "$store $model" ] \
        || fail "$service gets the store $(environment "$service" OPENFGA_STORE_ID) and the model $(environment "$service" OPENFGA_MODEL_ID)"
    [ "$(environment "$service" OPENFGA_API_URL)" = http://openfga:8080 ] || fail "$service gets no OPENFGA_API_URL"
done
ok 'identity and audit get the API URL and both ids'

make --no-print-directory fga-apply
[ "$(id OPENFGA_STORE_ID) $(id OPENFGA_MODEL_ID)" = "$store $model" ] || fail "a second run wrote: $(cat "$ids")"
[ "$(stores)" = "garden-manager $store" ] || fail "after a second run the stores are: $(stores)"
[ "$(models "$store")" = "$model" ] || fail "after a second run the models are: $(models "$store")"
ok 'a second run creates no second store and no second model'

step 'a Check of the stored model'
cli 'fga tuple write --store-id "$1" --model-id "$2" user:anne owner tenant:a1 > /dev/null
     fga tuple write --store-id "$1" --model-id "$2" organization:acme organization tenant:a1 > /dev/null
     fga tuple write --store-id "$1" --model-id "$2" user:carol admin organization:acme > /dev/null' "$store" "$model"
check() {
    cli 'fga query check --store-id "$1" --model-id "$2" "$3" "$4" "$5" | jq -r .allowed' "$store" "$model" "$@"
}
[ "$(check user:anne admin tenant:a1)" = true ] || fail 'the owner of tenant:a1 is not its admin'
[ "$(check user:carol can_view_audit_log tenant:a1)" = true ] || fail 'the admin of its organization does not view the audit log of tenant:a1'
[ "$(check user:carol member tenant:a1)" = false ] || fail 'the admin of its organization is a member of tenant:a1'
ok 'the stored model answers a Check as the model tests expect'

step 'a changed model'
cp -R contracts/authz "$work/changed"
printf '    define can_export_audit_log: admin\n' >> "$work/changed/audit.fga"
make --no-print-directory fga-apply model="$work/changed"
changed=$(id OPENFGA_MODEL_ID)
[ "$(id OPENFGA_STORE_ID)" = "$store" ] || fail "the changed model went to the store $(id OPENFGA_STORE_ID)"
[ "$changed" != "$model" ] || fail 'the changed model kept the model id'
[ "$(models "$store" | head -n 1)" = "$changed" ] || fail "the latest model is $(models "$store" | head -n 1)"
[ "$(environment identity OPENFGA_MODEL_ID)" = "$changed" ] || fail 'identity does not get the id of the changed model'
ok "the changed model is the model $changed of the same store"
make --no-print-directory fga-apply
model=$(id OPENFGA_MODEL_ID)
if [ "$model" = "$changed" ] || [ "$(models "$store" | head -n 1)" != "$model" ]; then
    fail "contracts/authz again wrote the model $model, and the latest is $(models "$store" | head -n 1)"
fi
ok "the model of contracts/authz again is the model $model"

step 'a restart'
docker compose --profile authz down --timeout 5
docker compose --profile authz up -d --wait --wait-timeout 180 || fail 'the authz profile does not start again'
make --no-print-directory fga-apply
[ "$(id OPENFGA_STORE_ID) $(id OPENFGA_MODEL_ID)" = "$store $model" ] || fail "after a restart: $(cat "$ids")"
[ "$(stores)" = "garden-manager $store" ] || fail "after a restart the stores are: $(stores)"
ok 'the store and its model outlive a restart of OpenFGA and its PostgreSQL'

step 'make fga-test'
make --no-print-directory fga-test
ok 'make fga-test passes for contracts/authz'
guard_fails 'a changed relation' 'Check(user=user:carol,relation=admin,object=tenant:a1): expected=true, got=false' \
    identity.fga 's/define admin: owner or admin from organization/define admin: owner/'
guard_fails 'a relation without assertions' 'tenant#can_export has no Check assertion that expects true or false' \
    identity.fga 's/^    define can_manage_tenant: admin$/&\n    define can_export: admin/'
guard_fails 'a part of a relation that no test needs' 'tenant#owner without [service] of [user, service]' \
    identity.fga 's/^    define owner: \[user\]$/    define owner: [user, service]/'
guard_fails 'a part of a relation that only a tuple uses' 'tenant#owner without [service] of [user, service]' \
    identity.fga 's/^    define owner: \[user\]$/    define owner: [user, service]/' \
    tuples.yaml 's/^- user: user:grace$/- user: service:audit\n  relation: owner\n  object: tenant:a2\n&/'
guard_fails 'a model.json that is not the JSON of the model' 'model.json is not the JSON of the model; make fga-model writes it' \
    model.json 's/"can_manage_tenant"/"can_manage_tenants"/'
