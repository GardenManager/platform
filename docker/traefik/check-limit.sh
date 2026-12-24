#!/bin/sh
# Checks client-limit of docker/traefik/dynamic for `make test-edge`: every router of web and the APIs has it, one
# client over it gets 429 whatever X-Forwarded-For it sends while another is served, Valkey counts both by their
# addresses and VictoriaMetrics gets the refused requests. Run from the repository root while the stand-in service, its
# second client and victoria-metrics run: check-limit.sh <domain>
set -u

domain=$1
url=https://api.$domain/
limit=docker/traefik/dynamic/client-limit.yaml
average=$(sed -n 's/^ *average: //p' "$limit")
burst=$(sed -n 's/^ *burst: //p' "$limit")
FLOOD_SECONDS=6
failures=0
codes=$(mktemp)
trap 'rm -f "$codes"' EXIT

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
compose() { docker compose --progress quiet --file compose.yaml --file docker/traefik/compose.check.yaml --profile core --profile obs "$@"; }
in_client() { compose exec -T edge-client "$@" < /dev/null; }
count() { grep -c "^$1\$" "$codes"; }
address() { compose exec -T "$1" hostname -i < /dev/null | awk '{ print $1 }'; }

# The routers of web and the APIs in a Compose file whose first middleware is not client-limit.
unlimited_routers() {
    awk '
        match($1, /^traefik\.http\.routers\.[a-z0-9-]+\./) {
            router = substr($1, 22, RLENGTH - 22)
            if ($1 ~ /\.rule:$/ && $0 ~ /Host\(`(app|api)\./) routed[router] = 1
            if ($1 ~ /\.middlewares:$/ && $2 ~ /^client-limit@file(,|$)/) limited[router] = 1
        }
        END { for (router in routed) { found = 1; if (!(router in limited)) print router } if (!found) print "no router" }
    ' "$1"
}

# Requests for FLOOD_SECONDS seconds, each with an X-Forwarded-For of its own; prints the status of each.
flood() {
    compose exec -T edge-check sh -s "$url" "$FLOOD_SECONDS" <<'FLOOD'
end=$(($(date +%s) + $2))
batch=0
while [ "$(date +%s)" -lt "$end" ]; do
    batch=$((batch + 1))
    seq 1 200 | sed "s|.*|next\nurl = \"$1\"\nheader = \"X-Forwarded-For: 203.0.$((batch % 250)).&\"\nheader = \"X-Real-Ip: 203.0.113.&\"\noutput = \"/dev/null\"\nwrite-out = \"%{http_code}\\\\n\"|" \
        | curl --silent --parallel --parallel-max 20 --config -
done
FLOOD
}

# Those that the running container of Traefik counted, not one before it.
refused_in_metrics() {
    in_client curl -s --max-time 5 --get http://victoria-metrics:8428/api/v1/query \
        --data-urlencode 'query=sum(last_over_time(traefik_router_requests_total{router="edge-check@docker",code="429",host.name="'"$traefik"'"}[15s]))' \
        --data-urlencode latency_offset=1ms --data-urlencode nocache=1 \
        | sed -n 's/.*"value":\[[^,]*,"\([0-9]*\)"\].*/\1/p'
}

echo '== limit of one client'
for file in apps/*/compose.yaml templates/service/compose.yaml; do
    missing=$(unlimited_routers "$file" | tr '\n' ' ')
    if [ -z "$missing" ]; then
        ok "client-limit is the first middleware of every router of $file"
    else
        fail "client-limit is not the first middleware in $file of: $missing"
    fi
done

traefik=$(compose exec -T traefik hostname < /dev/null)
before=$(refused_in_metrics)
flood > "$codes" 2>/dev/null &
flooding=$!
tries=0
until [ "$(count 429)" -gt 0 ] || [ "$tries" -ge 50 ]; do
    tries=$((tries + 1))
    sleep 0.1
done
refused=$(count 429)
# shellcheck disable=SC2016
served=$(in_client sh -c 'for _ in 1 2 3 4 5 6 7 8 9 10; do curl -s -o /dev/null -w "%{http_code} " --max-time 5 "$1"; done' sh "$url")
keys=$(compose exec -T valkey valkey-cli --scan --pattern 'rate:*' < /dev/null | sort)
refused_meanwhile=$(($(count 429) - refused))
wait "$flooding"

if [ "$served" = '200 200 200 200 200 200 200 200 200 200 ' ] && [ "$refused_meanwhile" -gt 0 ]; then
    ok 'another client is served while the first is refused'
else
    fail "another client got '$served' while the first was refused $refused_meanwhile times"
fi
missing=''
for client in edge-check edge-client; do
    printf '%s\n' "$keys" | grep -qFx "rate:client-limit@file:$(address "$client")" || missing="$missing $client"
done
if [ -z "$missing" ] && ! printf '%s\n' "$keys" | grep -qF ':203.0.'; then
    ok 'Valkey counts each client by the address of its connection, not by its X-Forwarded-For'
else
    fail "Valkey counts not by the address of the connection: '$keys'"
fi

passed=$(count 200)
most=$((burst + average * (FLOOD_SECONDS + 2)))
if [ "$(count 429)" -gt 0 ] && [ "$passed" -ge "$burst" ] && [ "$passed" -le "$most" ] && [ "$((passed + $(count 429)))" -eq "$(grep -c . "$codes")" ]; then
    ok "one client got $passed requests through in $FLOOD_SECONDS s and 429 for the other $(count 429)"
else
    fail "one client got $passed requests through, expected $burst to $most, and these answers: $(sort "$codes" | uniq -c | tr '\n' ' ')"
fi

refused=$(count 429)
wanted=$((${before:-0} + refused))
tries=0
# A Traefik that was restarted just before counts from zero again.
until found=$(refused_in_metrics) && { [ "$found" = "$wanted" ] || [ "$found" = "$refused" ]; } || [ "$tries" -ge 20 ]; do
    tries=$((tries + 1))
    sleep 1
done
if [ "$found" = "$wanted" ] || [ "$found" = "$refused" ]; then
    ok 'VictoriaMetrics counts the refused requests of the router'
else
    fail "VictoriaMetrics counts '$found' refused requests of the router, expected $wanted"
fi

if [ "$failures" -gt 0 ]; then
    echo "== $failures check(s) failed"
    exit 1
fi
echo '== all checks passed'
