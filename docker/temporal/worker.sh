#!/bin/sh
# Runs the RoadRunner of a service in development, with the .rr.yaml of the working directory, and starts it again when a
# PHP or YAML file among the given files and directories changes, or ten seconds after it stopped by itself, as with
# broken code or without Temporal: worker.sh <path> ...
# Every restart lets the activities in progress finish.
set -u

rr=''
stopping=''
stop() {
    stopping=1
    [ -z "$rr" ] || kill -TERM "$rr" 2>/dev/null
}
trap stop TERM INT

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
    changed=''
    while runs && [ -z "$stopping" ] && [ -z "$changed" ]; do
        pause
        if [ "$(state "$@")" != "$seen" ]; then
            changed=1
            echo 'The code changed; RoadRunner starts again.' >&2
            kill -TERM "$rr"
        fi
    done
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
