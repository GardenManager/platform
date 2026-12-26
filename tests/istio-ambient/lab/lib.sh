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

# fetch <url> <sha256> <name>: a download into the cache, which keeps no broken one.
fetch() {
    local url=$1 sum=$2 file=/cache/$3
    if ! echo "$sum  $file" | sha256sum --check --status 2>/dev/null; then
        curl --fail --silent --show-error --location --retry 3 "$url" --output "$file.part"
        echo "$sum  $file.part" | sha256sum --check --status || { echo "$url: wrong checksum" >&2; return 1; }
        mv "$file.part" "$file"
    fi
}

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
