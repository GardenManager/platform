#!/bin/sh
# Creates the namespace $TEMPORAL_NAMESPACE of the Temporal at $TEMPORAL_ADDRESS unless it exists.
set -eu

i=0
until temporal operator cluster health >/dev/null 2>&1; do
    i=$((i + 1))
    if [ "$i" -ge 60 ]; then
        temporal operator cluster health
        exit 1
    fi
    sleep 1
done
if temporal operator namespace describe --namespace "$TEMPORAL_NAMESPACE" >/dev/null 2>&1; then
    echo "Found the namespace $TEMPORAL_NAMESPACE."
else
    temporal operator namespace create --namespace "$TEMPORAL_NAMESPACE" --retention 7d
fi
