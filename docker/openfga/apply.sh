#!/bin/sh
# Creates the store garden-manager in the OpenFGA at $FGA_API_URL unless it exists, writes the model of a model
# directory, by default /contracts/authz, unless it is the latest model of the store already, and writes the API URL
# and the ids of the store and the model to $OPENFGA_IDS_FILE: apply.sh [<directory>]
set -eu

source=${1:-/contracts/authz}
name=garden-manager

stores=$(fga store list --name "$name")
case $(printf '%s' "$stores" | jq '.stores | length') in
    0)
        store=$(fga store create --name "$name" | jq -er '.store.id')
        echo "Created the store $name: $store" >&2
        ;;
    1)
        store=$(printf '%s' "$stores" | jq -er '.stores[0].id')
        echo "Found the store $name: $store" >&2
        ;;
    *)
        echo "More than one store is named $name; delete all but one:" >&2
        printf '%s' "$stores" | jq -r '.stores[] | "  \(.id) created at \(.created_at)"' >&2
        exit 1
        ;;
esac

# The stored JSON carries defaults that the transformed one leaves out; the DSL of both, with its module comments, does not.
wanted=$(fga model transform --file "$source/fga.mod" --output-format fga)
latest=$(fga model get --store-id "$store" --field id --field model --format fga 2> /dev/null || true)
latest_id=$(printf '%s\n' "$latest" | sed -n 's/^# Model ID: *//p')
if [ -n "$latest_id" ] && [ "$(printf '%s\n' "$latest" | sed '/^# Model ID:/d')" = "$wanted" ]; then
    model=$latest_id
    echo "The latest model of the store is the model of $source: $model" >&2
else
    model=$(fga model write --store-id "$store" --file "$source/fga.mod" | jq -er '.authorization_model_id')
    echo "Wrote the model of $source: $model" >&2
fi

printf 'OPENFGA_API_URL=%s\nOPENFGA_STORE_ID=%s\nOPENFGA_MODEL_ID=%s\n' "$FGA_API_URL" "$store" "$model" \
    > "$OPENFGA_IDS_FILE.tmp"
mv "$OPENFGA_IDS_FILE.tmp" "$OPENFGA_IDS_FILE"
echo "Wrote the ids to var/openfga/${OPENFGA_IDS_FILE##*/}" >&2
