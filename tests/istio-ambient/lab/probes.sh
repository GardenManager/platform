# shellcheck shell=bash
# What the checks look with.

# client <address> <host> [path]: a request through the address of Traefik from a client outside the cluster.
client() {
    local address=$1 host=$2 path=${3:-/}
    shift $(($# < 3 ? $# : 3))
    curl --silent --max-time 5 --interface "$address" --header "Host: $host" "$@" "http://10.91.0.30$path"
}
client_status() { client "$1" "$2" "${3:-/}" --output /dev/null --write-out '%{http_code}' || true; }

# call <namespace> <workload> <url>: the status the workload gets, 000 without an answer. The images of the cell have PHP
# only, the others Python.
call() {
    local namespace=$1 workload=$2 url=$3
    if [ "$namespace" = cell ]; then
        # shellcheck disable=SC2016
        kubectl -n cell exec "$workload" -- php -r '
            @file_get_contents($argv[1], false, stream_context_create(["http" => ["timeout" => 3, "ignore_errors" => true]]));
            echo explode(" ", http_get_last_response_headers()[0] ?? "- 000")[1];' "$url" 2>/dev/null || echo 000
    else
        kubectl -n "$namespace" exec "$workload" -- python -c '
import sys, urllib.request, urllib.error
try: print(urllib.request.urlopen(sys.argv[1], timeout=3).status, end="")
except urllib.error.HTTPError as error: print(error.code, end="")
except Exception: print("000", end="")' "$url" 2>/dev/null || echo 000
    fi
}

# outages <since in ms> [namespace] [path]: for each path the longest outage that began since then in ms and how many
# there were, over all nodes; with a path only its longest one.
outages() {
    local since=$1 namespace=${2:-outside} path=${3:-}
    sleep 1
    kubectl -n "$namespace" logs -l app=watch --prefix --tail=-1 --max-log-requests 9 | python3 -c '
import sys, time
since, longest, count, open_ = int(sys.argv[1]), {}, {}, {}
for line in sys.stdin:
    pod, at, name, event, *rest = line.split(None, 4) + [""] * 4
    if not at.isdigit(): continue
    if name == "watch":
        for path in rest[0].split(): longest.setdefault(path, 0); count.setdefault(path, 0)
        continue
    longest.setdefault(name, 0); count.setdefault(name, 0)
    if event == "down": open_[pod, name] = int(at)
    elif event == "up":
        open_.pop((pod, name), None)
        if int(at) - int(rest[0]) >= since: longest[name] = max(longest[name], int(rest[0])); count[name] += 1
for (pod, name), at in open_.items():
    longest[name] = max(longest[name], int(time.time() * 1000) - at); count[name] += 1
print(longest[sys.argv[2]] if sys.argv[2] else ", ".join(f"{name} {longest[name]} ms ({count[name]}x)" for name in sorted(longest)))' "$since" "$path"
}

restarts() { kubectl get pods -A -o json | jq -r '[.items[].status.containerStatuses[]?.restartCount] | add'; }
pod_uids() { kubectl get pods -A -o json | jq -r '.items[] | select(.status.phase == "Running") | "\(.metadata.namespace)/\(.metadata.name) \(.metadata.uid)"' | sort; }

# mesh_connections <seconds> <grep pattern>: the connections that ztunnel logged.
mesh_connections() { kubectl -n istio-system logs -l app=ztunnel --since="$1s" --tail=-1 --max-log-requests 9 | grep 'connection complete' | grep -E "$2"; }

audit_count() {
    kubectl -n cell exec audit-db-1 -c postgres -- psql -U postgres -d audit -Atc 'SELECT count(*) FROM cell_audit_entry' 2>/dev/null
}

# application_event [seconds]: writes an event through identity and waits until audit recorded it, over PostgreSQL and
# Kafka.
application_event() {
    local before after deadline=$((SECONDS + ${1:-30}))
    before=$(audit_count)
    kubectl -n cell exec identity-db-1 -c postgres -- psql -U postgres -d identity -qc \
        "UPDATE cell_bootstrap SET expires_at = now() - interval '1 hour'" > /dev/null 2>&1 || true
    if [ "$before" = 0 ]; then set --; else set -- --reissue; fi
    kubectl -n cell exec deployment/identity -- php bin/console identity:cell:bootstrap "$@" > /dev/null 2>&1 || return 1
    until after=$(audit_count) && [ "$after" -gt "$before" ]; do
        [ $SECONDS -lt $deadline ] || return 1
        sleep 1
    done
}

# policy <file> <name...>: applies the documents of a manifest with these names.
policy() {
    local file=$1 name
    shift
    for name in "$@"; do
        kubectl apply -f "/spike/manifests/$file" --dry-run=client -o json \
            | jq --arg name "$name" '.items[] | select(.metadata.name == $name)' | kubectl apply -f - > /dev/null
    done
}
ready() { kubectl -n "$1" get deployment "$2" -o jsonpath='{.status.readyReplicas}/{.spec.replicas}'; }

# latency <address> <host>: the median and the 95th percentile of 400 requests on one connection, in ms.
latency() {
    curl --silent --max-time 60 --interface 10.92.0.10 --header "Host: $2" --output /dev/null --write-out '%{http_code} %{time_starttransfer}\n' "http://$1/?[1-450]" \
        | awk '$1 == 200 && NR > 50 { print $2 * 1000 }' | sort -n | awk '{ a[NR] = $1 } END { printf "p50 %.2f ms, p95 %.2f ms (%d)", a[int(NR * .5)], a[int(NR * .95)], NR }'
}
