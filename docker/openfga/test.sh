#!/bin/sh
# Runs the model tests (*.fga.yaml) of a model directory, by default /contracts/authz, then requires a true and a false
# Check assertion of every relation and that every mutant of mutants.jq fails the tests: test.sh [<directory>]
set -eu

source=${1:-/contracts/authz}
here=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

cp -R "$source/." "$work/model"
cp -R "$source/." "$work/mutant"
cd "$work/model"
for file in *.fga.yaml; do
    sed 's|^model_file:.*|model_file: ./mutant.json|' "$file" > "$work/mutant/$file"
done

echo '== Model tests'
fga model test --tests '*.fga.yaml'

echo '== Assertions'
fga model test --tests '*.fga.yaml' --verbose --suppress-summary > "$work/results.json"
fga model transform --file fga.mod --output-format json > "$work/model.json"
missing=$(jq -nr --slurpfile model "$work/model.json" --slurpfile results "$work/results.json" '
    [$results[][] | .check_results[] | {key: "\(.request.object | split(":")[0])#\(.request.relation)", expected}]
        as $asserted
    | $model[0].type_definitions[]
    | .type as $type
    | (.relations // {} | keys[]) as $relation
    | "\($type)#\($relation)" as $key
    | [$asserted[] | select(.key == $key) | .expected] as $seen
    | [(if any($seen[]; . == true) then empty else "true" end), (if any($seen[]; . == false) then empty else "false" end)]
    | select(length > 0)
    | "\($key) has no Check assertion that expects \(join(" or "))"
')
if [ -n "$missing" ]; then
    printf '%s\n' "$missing"
    exit 1
fi
echo 'Every relation has a true and a false Check assertion'

echo '== Mutants'
jq -c -f "$here/mutants.jq" "$work/model.json" > "$work/mutants.jsonl"
tested="$work/tested-groups"
: > "$tested"
killed=0
invalid=0
survived=''
while IFS= read -r mutant; do
    group=$(printf '%s' "$mutant" | jq -r '.group')
    if grep -qxF -- "$group" "$tested"; then
        continue
    fi
    name=$(printf '%s' "$mutant" | jq -r '.name')
    printf '%s' "$mutant" | jq '.model' > "$work/mutant/mutant.json"
    validation=$(fga model validate --file "$work/mutant/mutant.json" 2> /dev/null || true)
    case $(printf '%s' "$validation" | jq -r '.is_valid' 2> /dev/null) in
        true) ;;
        false)
            invalid=$((invalid + 1))
            continue
            ;;
        *)
            echo "Cannot validate the mutant: $name" >&2
            fga model validate --file "$work/mutant/mutant.json" >&2 || true
            exit 1
            ;;
    esac
    printf '%s\n' "$group" >> "$tested"
    if (cd "$work/mutant" && fga model test --tests '*.fga.yaml' > /dev/null 2>&1); then
        survived="$survived$name
"
    else
        killed=$((killed + 1))
    fi
done < "$work/mutants.jsonl"

echo "$killed mutants failed the tests; $invalid invalid mutants were skipped"
if [ -n "$survived" ]; then
    printf 'The tests pass for these changes of the model:\n%s' "$survived"
    exit 1
fi
