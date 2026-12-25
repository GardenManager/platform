#!/bin/sh
# Runs the RoadRunner of a service in development, with the .rr.yaml of the working directory, and starts it again when a
# PHP or YAML file among the given files and directories changes, or ten seconds after it stopped by itself, as with
# broken code or without Temporal: worker.sh <path> ...
# Every restart lets the activities in progress finish.
set -u

stopping=''
trap 'stopping=1' TERM INT

state() {
    find "$@" \( -name vendor -o -name var \) -prune -o -type f \( -name '*.php' -o -name '*.yaml' \) -printf '%T@ %p\n' | sort | cksum
}
pause() {
    sleep 1 &
    wait $!
}
runs() { kill -0 "$rr" 2>/dev/null; }

while [ -z "$stopping" ]; do
    seen=$(state "$@")
    rr serve --silent &
    rr=$!
    # The new process loses a signal that arrives before it runs rr.
    sleep 0.2
    changed=''
    while runs && [ -z "$stopping$changed" ]; do
        pause
        if [ "$(state "$@")" != "$seen" ]; then
            changed=1
            echo 'The code changed; RoadRunner starts again.' >&2
        fi
    done
    kill -TERM "$rr" 2>/dev/null
    while runs; do
        wait "$rr"
    done
    if [ -z "$stopping$changed" ]; then
        echo 'RoadRunner stopped; it starts again when the code changes, or in 10 s.' >&2
        i=0
        while [ "$i" -lt 10 ] && [ -z "$stopping" ] && [ "$(state "$@")" = "$seen" ]; do
            pause
            i=$((i + 1))
        done
    fi
done
