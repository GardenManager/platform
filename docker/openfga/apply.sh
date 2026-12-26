#!/bin/sh
# Creates the store $OPENFGA_STORE, by default garden-manager, in the OpenFGA at $FGA_API_URL unless it exists, writes the
# model of a model directory, by default /contracts/authz, unless it is the latest model of the store already, and writes
# the API URL and the ids of the store and the model to $OPENFGA_IDS_FILE: apply.sh [<directory>]
set -eu

source=${1:-/contracts/authz}
name=${OPENFGA_STORE:-garden-manager}

# The CLI retries an API it cannot reach without end.
fga() { timeout 30 /usr/local/bin/fga "$@"; }

stores=$(fga store list --name "$name") || {
    echo "OpenFGA at $FGA_API_URL does not answer" >&2
    exit 1
}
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

# Compared as DSL: the stored JSON carries defaults that the transformed JSON leaves out.
wanted=$(fga model transform --file "$source/fga.mod" --output-format fga)
models=$(fga model list --store-id "$store" --max-pages 1)
latest_id=$(printf '%s' "$models" | jq -r '.authorization_models[0].id // empty')
latest=''
if [ -n "$latest_id" ]; then
    latest=$(fga model get --store-id "$store" --model-id "$latest_id" --format fga)
fi
if [ -n "$latest_id" ] && [ "$latest" = "$wanted" ]; then
    model=$latest_id
    echo "The latest model of the store is the model of $source: $model" >&2
else
    model=$(fga model write --store-id "$store" --file "$source/fga.mod" | jq -er '.authorization_model_id')
    echo "Wrote the model of $source: $model" >&2
fi

printf 'OPENFGA_API_URL=%s\nOPENFGA_STORE_ID=%s\nOPENFGA_MODEL_ID=%s\n' "$FGA_API_URL" "$store" "$model" \
    > "$OPENFGA_IDS_FILE.tmp"
mv "$OPENFGA_IDS_FILE.tmp" "$OPENFGA_IDS_FILE"
echo "Wrote the ids to ${OPENFGA_IDS_FILE##*/}" >&2
