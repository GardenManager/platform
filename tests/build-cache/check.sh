#!/bin/sh
# Builds the published images and the qa image from the cache twice, each time on a fresh private Docker Engine of the
# runners' version, and fails when a step after a base image runs again: tests/build-cache/check.sh [--cache=gha]
# The builder of this machine, which --cache=gha fills from the GitHub Actions cache first, gives the cache its layers;
# a fresh engine of the runners' version writes it again, as the key of a local image differs between versions of
# BuildKit.

set -u

root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
cd "$root" || exit 1

# The Docker Engine of the GitHub runners, as docs/versions.md lists it.
ENGINE=docker:28.0.4-dind@sha256:4de6a5668da5d138bf9c18b29d2702e43c8773daee085087ba4fac61a6d34b7f
DEV='frankenphp-dev frankenphp-prod qa'
PUBLISHED='web identity audit notification'

warm=''
case ${1:-} in
    '') ;;
    --cache=gha) warm=$1 ;;
    *) echo 'usage: tests/build-cache/check.sh [--cache=gha]' >&2; exit 2 ;;
esac

work=$root/var/test-build-cache
engine=''
failures=0

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
indent() { sed 's/^/      /'; }

stop_engine() {
    if [ -n "$engine" ]; then
        docker rm --force --volumes "$engine" >/dev/null 2>&1
        engine=''
    fi
}

cleanup() {
    stop_engine
    rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 1' INT TERM

# start_engine <name>: a fresh engine with the containerd image store, its address in $engine_host
start_engine() {
    engine=$1
    docker rm --force --volumes "$engine" >/dev/null 2>&1
    docker run --detach --privileged --name "$engine" --publish 127.0.0.1::2375 --env DOCKER_TLS_CERTDIR= \
        --volume "$work/daemon.json:/etc/docker/daemon.json:ro" "$ENGINE" --host=tcp://0.0.0.0:2375 >/dev/null || return 1
    engine_host=tcp://$(docker port "$engine" 2375/tcp | head -n 1)
    i=0
    until DOCKER_HOST=$engine_host docker info >/dev/null 2>&1; do
        i=$((i + 1))
        if [ "$i" -ge 60 ]; then
            docker logs "$engine" 2>&1 | tail -n 20 | indent
            return 1
        fi
        sleep 1
    done
}

# ran <log>: the Dockerfile steps of the last bake call of the log that did not come from the cache, one per line; the
# base images, FROM and an ADD of a URL, which BuildKit reports as done when its checksum matched, are left out.
ran() {
    awk '/^#0 building with / { section = "" } { section = section $0 "\n" } END { printf "%s", section }' "$1" | awk '
        /^#[0-9]+ \[[^]]*[0-9]+\/[0-9]+\] / {
            step = $0
            sub(/^#[0-9]+ /, "", step)
            if (step ~ /^\[[^]]*\] FROM / || step ~ /^\[[^]]*\] ADD .*https?:\/\//) next
            if (!($1 in steps)) { steps[$1] = step; order[++count] = $1 }
            next
        }
        /^#[0-9]+ CACHED$/ { cached[$1] = 1 }
        END {
            for (i = 1; i <= count; i++) if (!(order[i] in cached)) print substr(steps[order[i]], 1, 120)
            if (count == 0) print "no step of the services in the log"
        }
    '
}

# check_build <round> <label> <tools/build argument ...>: builds on the engine of the round and checks the log
check_build() {
    round=$1
    label=$2
    shift 2
    log=$work/$label-$round.log
    if ! DOCKER_HOST=$engine_host BUILDX_BUILDER=default BUILDKIT_PROGRESS=plain \
        sh tools/build --cache=local:"$work/cache" "$@" >"$log" 2>&1; then
        fail "round $round: tools/build $* failed"
        tail -n 20 "$log" | indent
        return
    fi
    steps=$(ran "$log")
    if [ -z "$steps" ]; then
        ok "round $round: every step of $label after its base image came from the cache"
    else
        fail "round $round: steps of $label ran again"
        printf '%s\n' "$steps" | indent
    fi
}

main() {
    rm -rf "$work"
    mkdir -p "$work/cache"
    printf '%s\n' '{"features": {"containerd-snapshotter": true}}' >"$work/daemon.json"
    project=$(docker compose config | sed -n '1s/^name: //p')

    if [ "${GITHUB_ACTIONS:-}" = true ]; then
        runner=$(docker version --format '{{.Server.Version}}')
        version=${ENGINE#docker:}
        version=${version%%-dind*}
        if [ "$runner" != "$version" ]; then
            fail "the runner's Docker Engine is $runner and the engine of the check $version: pin $runner in ENGINE and docs/versions.md"
            exit 1
        fi
        ok "the engine of the check is the runner's, $runner"
    fi

    echo '== Filling the cache from the builder of this machine'
    # shellcheck disable=SC2086
    if [ -n "$warm" ]; then
        sh tools/build "$warm" $DEV && sh tools/build --target=prod "$warm" $PUBLISHED || exit 1
    fi
    # shellcheck disable=SC2086
    sh tools/build --cache=local-write:"$work/cache" $DEV &&
        sh tools/build --target=prod --cache=local-write:"$work/cache" $PUBLISHED || exit 1

    echo "== Writing the cache again on a fresh engine $ENGINE"
    if ! start_engine "$project-build-cache-fill"; then
        echo 'The engine that writes the cache did not start.' >&2
        exit 1
    fi
    log=$work/fill.log
    # shellcheck disable=SC2086
    if ! { DOCKER_HOST=$engine_host BUILDX_BUILDER=default sh tools/build --cache=local-write:"$work/cache" $DEV &&
        DOCKER_HOST=$engine_host BUILDX_BUILDER=default \
            sh tools/build --target=prod --cache=local-write:"$work/cache" $PUBLISHED; } >"$log" 2>&1; then
        tail -n 20 "$log" | indent
        echo 'The engine could not write the cache.' >&2
        exit 1
    fi
    stop_engine

    for round in 1 2; do
        echo "== Round $round on a fresh engine $ENGINE"
        if ! start_engine "$project-build-cache-$round"; then
            fail "round $round: the engine did not start"
            stop_engine
            continue
        fi
        check_build "$round" qa qa
        # shellcheck disable=SC2086
        check_build "$round" published --target=prod $PUBLISHED
        stop_engine
    done

    [ "$failures" -eq 0 ] || { echo "$failures check(s) of the build cache failed" >&2; exit 1; }
}

main "$@"
