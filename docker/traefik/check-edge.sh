#!/bin/sh
# Checks name resolution and certificate trust from inside a service container:
#   sh -s <domain> <host>... < check-edge.sh
# The script is read from stdin, so all code stays inside main(), called on the last line.

# The hosts compose.check.yaml routes to this container.
ROUTED='app api auth'

main() {
    exec </dev/null
    set -fu

    domain=$1
    shift
    failures=0

    echo '== edge seen from a service container'
    if [ "$(id -u)" -ne 0 ]; then
        ok "the container runs as uid $(id -u)"
    else
        fail 'the container runs as root, so trust as another user is not checked'
    fi
    traefik=$(addresses traefik)
    if [ -z "$traefik" ]; then
        fail 'the traefik service does not resolve'
    fi

    wait_for_route "app.$domain"
    for name in "$@"; do check_resolution "$name.$domain"; done
    check_unaliased_name "unaliased.$domain"
    check_localhost
    check_redirect "app.$domain"
    for name in $ROUTED; do
        check_https 'curl' "$name.$domain" curl -fsS --max-time 10
        check_https 'PHP curl' "$name.$domain" php -r '
            $curl = curl_init($argv[1]);
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
            $body = curl_exec($curl);
            if ($body === false) { fwrite(STDERR, curl_error($curl)); exit(1); }
            echo $body;' --
        check_https 'PHP streams' "$name.$domain" php -r '
            $body = @file_get_contents($argv[1]);
            if ($body === false) { fwrite(STDERR, error_get_last()["message"] ?? ""); exit(1); }
            echo $body;' --
    done

    if [ "$failures" -gt 0 ]; then
        echo "== $failures check(s) failed"
        exit 1
    fi
    echo '== all checks passed'
}

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }

# Traefik picks a container up a moment after it turns healthy.
wait_for_route() {
    tries=0
    until [ "$(curl -ks -o /dev/null -w '%{http_code}' --max-time 5 "https://$1/")" = 200 ] || [ "$tries" -ge 50 ]; do
        tries=$((tries + 1))
        sleep 0.2
    done
}

addresses() { getent ahosts "$1" | awk '{ print $1 }' | sort -u | tr '\n' ' ' | sed 's/ $//'; }

check_resolution() {
    found=$(addresses "$1")
    if [ -n "$traefik" ] && [ "$found" = "$traefik" ]; then
        ok "$1 resolves to Traefik ($found)"
    else
        fail "$1 resolves to '$found', not to Traefik ($traefik): is it a network alias of traefik in compose.yaml?"
    fi
}

check_unaliased_name() {
    found=$(addresses "$1")
    case $found in
        127.*|::1|'') ok "a name without an alias does not reach Traefik: $1 resolves to '$found'" ;;
        *) fail "$1 has no alias and resolves to '$found'" ;;
    esac
}

check_localhost() {
    remote=$(curl -s -o /dev/null -w '%{remote_ip}' --max-time 5 http://app.localhost:8080/)
    case $remote in
        127.*|::1) ok "curl connects app.localhost to loopback ($remote), so *.localhost cannot reach Traefik" ;;
        *) fail "curl connected app.localhost to '$remote', expected loopback" ;;
    esac
}

check_redirect() {
    answer=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --max-time 10 "http://$1/path")
    if [ "$answer" = "301 https://$1/path" ]; then
        ok "http://$1 redirects to https"
    else
        fail "http://$1/path answered '$answer', expected a 301 to https://$1/path"
    fi
}

check_https() {
    client=$1 host=$2
    shift 2
    if ! body=$("$@" "https://$host/" 2>&1); then
        fail "$client: cannot request https://$host/: $body"
    elif [ "$body" = "host=$host
proto=https" ]; then
        ok "$client: https://$host/ is trusted and served through Traefik"
    else
        fail "$client: unexpected answer from https://$host/: $body"
    fi
}

main "$@"
