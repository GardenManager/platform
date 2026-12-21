#!/bin/sh
# Runs the model tests (*.fga.yaml) of a model directory, by default /contracts/authz, then requires a true and a false
# Check assertion of every relation, that every mutant of mutants.jq fails the tests, run without the tuples the
# mutant does not allow, so that only an assertion fails it, and that model.json is the JSON of the model, as model.sh
# writes it: test.sh [<directory>]
set -eu

source=${1:-/contracts/authz}
here=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

cp -R "$source/." "$work/model"
mkdir "$work/tests" "$work/mutant"
cd "$work/model"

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
for file in *.fga.yaml; do
    yq -o=json '.' "$file" > "$work/tests/$file"
done
printf '{}' > "$work/tuple-files.json"
jq -r '[.tuple_file, (.tuple_files // [])[], ((.tests // [])[] | .tuple_file, (.tuple_files // [])[])] | .[] | strings' \
    "$work"/tests/*.fga.yaml | sort -u | while IFS= read -r file; do
    case $file in
        *.yaml | *.yml | *.json) ;;
        *)
            echo "make fga-test reads tuple files in YAML or JSON only: $file" >&2
            exit 1
            ;;
    esac
    yq -o=json '.' "$file" > "$work/tuples.json"
    jq --arg file "$file" --slurpfile tuples "$work/tuples.json" '.[$file] = $tuples[0]' "$work/tuple-files.json" \
        > "$work/next.json"
    mv "$work/next.json" "$work/tuple-files.json"
done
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
    for file in "$work"/tests/*.fga.yaml; do
        jq --slurpfile model "$work/mutant/mutant.json" --slurpfile files "$work/tuple-files.json" \
            -f "$here/mutant-tests.jq" "$file" > "$work/mutant/${file##*/}"
    done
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

echo '== model.json'
if ! jq . "$work/model.json" | cmp -s - model.json; then
    echo 'model.json is not the JSON of the model; make fga-model writes it' >&2
    exit 1
fi
echo 'model.json is the JSON of the model'
