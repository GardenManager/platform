#!/bin/sh
# make spike-istio-ambient: tests/istio-ambient/run.sh [up|check|shell|down|clean]
# Without an argument it builds the throwaway cluster, runs every check and the rollback, and removes the cluster.
# `check` works once on a cluster of `up`, since it ends with other settings than it began with.
# Everything, kubectl and its kubeconfig included, lives in one container; nothing on the host is changed. The volume
# gm-istio-ambient-cache keeps the downloads for the next run, until `clean`.

set -eu

name=gm-istio-ambient
mine=
dir=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
# A copy runs, because bash reads a script while it runs it.
lab() { docker exec "$name" sh -c 'rm -rf /lab/scripts && cp -r /spike/lab /lab/scripts && exec bash "/lab/scripts/$1.sh"' sh "$1"; }

up() {
    [ -w /dev/kvm ] || { echo 'The nodes are virtual machines: /dev/kvm must be writable.' >&2; exit 1; }
    if docker container inspect "$name" >/dev/null 2>&1; then
        echo "The container $name exists already; remove it with: sh tests/istio-ambient/run.sh down" >&2
        exit 1
    fi
    docker build --quiet --tag "$name" "$dir" >/dev/null
    mine=$(docker run --detach --init --name "$name" --hostname "$name" --device /dev/kvm --device /dev/net/tun --cap-add NET_ADMIN \
        --sysctl net.ipv4.ip_forward=1 --sysctl net.ipv4.conf.all.rp_filter=0 --sysctl net.ipv4.conf.default.rp_filter=0 \
        --sysctl net.ipv4.fib_multipath_hash_policy=1 \
        --volume "$dir:/spike:ro" --volume "$name-cache:/cache" "$name")
    docker exec "$name" sh -c 'mkdir -p /lab && touch /lab/.gm-istio-ambient'
    lab up
    lab workloads
}
down() { docker rm --force --volumes "$name" >/dev/null 2>&1 || true; }

case ${1:-all} in
    up) up ;;
    check) lab check ;;
    shell) docker exec --interactive --tty "$name" bash ;;
    down) down ;;
    clean) down; docker volume rm "$name-cache" >/dev/null 2>&1 || true; docker image rm "$name" >/dev/null 2>&1 || true ;;
    all)
        # Never a container that another run started.
        trap '[ -z "$mine" ] || docker rm --force --volumes "$mine" >/dev/null 2>&1' EXIT
        trap 'exit 130' INT TERM HUP
        up
        lab check
        ;;
    *) sed -n '2,4p' "$0"; exit 2 ;;
esac
