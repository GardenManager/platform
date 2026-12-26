# shellcheck shell=bash
# Shared by the scripts of the lab, which run in its container only.

set -euo pipefail

[ -f /lab/.gm-istio-ambient ] || { echo 'Run tests/istio-ambient/run.sh: this script works in the container of the lab only.' >&2; exit 1; }
[ "$KUBECONFIG" = /lab/kubeconfig ] || { echo 'KUBECONFIG must be that of the lab.' >&2; exit 1; }

# shellcheck source=/dev/null
. /spike/versions.env

export NODES='1 2 3'
export ROUTER=10.90.0.1
export REGISTRIES='docker.io=https://registry-1.docker.io ghcr.io=https://ghcr.io quay.io=https://quay.io'

log() { printf '%s %s\n' "$(date +%H:%M:%S)" "$*"; }
now() { date +%s%3N; }

node_ssh() {
    local node=$1
    shift
    ssh -q -i /lab/id -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null -o ConnectTimeout=3 "root@10.90.0.1$node" "$@"
}

# wait_for <seconds> <text> <command...>
wait_for() {
    local deadline=$((SECONDS + $1)) text=$2
    shift 2
    until "$@" >/dev/null 2>&1; do
        if [ $SECONDS -ge $deadline ]; then
            log "Timed out waiting for $text" >&2
            "$@" >&2 || true
            return 1
        fi
        sleep 1
    done
}
