#!/bin/sh
# Writes model.json next to fga.mod of a model directory, by default /contracts/authz: the JSON of the model, which the
# PHP tests read: model.sh [<directory>]
set -eu

directory=${1:-/contracts/authz}
fga model transform --file "$directory/fga.mod" --output-format json | jq . > "$directory/model.json.next"
mv "$directory/model.json.next" "$directory/model.json"
echo "Wrote model.json, the JSON of fga.mod"
