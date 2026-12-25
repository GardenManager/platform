#!/bin/sh
# Creates the databases temporal and temporal_visibility unless they exist and brings their schemas to the version of
# the temporal-sql-tool of this image, which reads the connection from the SQL_* variables.
set -eu

schemas=/etc/temporal/schema/postgresql/v12

tool() {
    if ! output=$(temporal-sql-tool "$@" 2>&1); then
        printf '%s\n' "$output" >&2
        exit 1
    fi
}

for schema in temporal visibility; do
    database=temporal
    [ "$schema" = temporal ] || database=temporal_visibility
    tool --database "$database" create-database --defaultdb temporal
    tool --database "$database" setup-schema --version 0.0
    tool --database "$database" update-schema --schema-dir "$schemas/$schema/versioned"
    echo "The schema of $database is up to date."
done
