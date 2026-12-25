#!/bin/sh
# Checks that this machine can run the local stack and that COMPOSE_PROFILES starts OpenFGA and Temporal with the services that
# check permissions. Run from the repository root:
#   doctor.sh <domain> <host>...
# CERT_DIR overrides the directory of the certificate.
set -u

CERT_DIR=${CERT_DIR:-docker/certs}
PORTS='80 443'
PROBE_IMAGE=busybox:1.37
MIN_CPUS=4
MIN_MEMORY_GB=8
EXPIRY_WARNING_DAYS=30

[ $# -ge 2 ] || { echo 'usage: doctor.sh <domain> <host>...' >&2; exit 2; }
domain=$1
shift
hosts=$*

cert=$CERT_DIR/$domain.pem
key=$CERT_DIR/$domain-key.pem
root_ca=$CERT_DIR/rootCA.pem

failures=0
skips=0
docker_ok=0
dns_ok=1
traefik_runs=0

ok() { printf 'ok    %s\n' "$*"; }
warn() { printf 'warn  %s\n' "$*"; }
skip() { printf 'skip  %s\n' "$*"; skips=$((skips + 1)); }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
hint() { sed 's/^./      &/'; }
has() { command -v "$1" >/dev/null 2>&1; }

check_docker() {
    echo '== Docker'
    if ! has docker; then
        fail 'docker is not installed'
        return
    fi
    if ! version=$(docker version --format '{{.Server.Version}}' 2>&1); then
        fail "the Docker daemon does not answer: $(printf '%s\n' "$version" | tail -n 1)"
        return
    fi
    ok "Docker Engine $version"
    docker_ok=1

    if compose=$(docker compose version --short 2>/dev/null); then
        ok "Docker Compose plugin $compose"
    else
        fail 'the Docker Compose plugin (docker compose) is missing'
    fi

    check_resources

    if [ -n "$(docker compose ps --quiet --status running traefik 2>/dev/null)" ]; then
        traefik_runs=1
    fi
}

check_resources() {
    resources=$(docker info --format '{{.NCPU}} {{.MemTotal}}' 2>/dev/null)
    case $resources in
        *[!0-9\ ]*|'') warn 'docker info does not report the CPUs and the memory'; return ;;
        [0-9]*' '[0-9]*) ;;
        *) warn 'docker info does not report the CPUs and the memory'; return ;;
    esac
    cpus=${resources% *}
    memory_gb=$(( ${resources#* } / 1073741824 ))
    if [ "$cpus" -ge "$MIN_CPUS" ] && [ "$memory_gb" -ge "$MIN_MEMORY_GB" ]; then
        ok "Docker has $cpus CPUs and $memory_gb GB of memory"
    else
        warn "Docker has $cpus CPUs and $memory_gb GB of memory; $MIN_CPUS CPUs and $MIN_MEMORY_GB GB are recommended"
    fi
}

resolve() {
    if has getent; then
        getent ahosts "$1" | awk '{ print $1 }' | sort -u
    elif has dscacheutil; then
        dscacheutil -q host -a name "$1" | awk '/^ip(v6)?_address:/ { print $2 }' | sort -u
    else
        return 2
    fi
}

check_dns() {
    echo '== Name resolution'
    for name in $hosts; do
        fqdn=$name.$domain
        addresses=$(resolve "$fqdn")
        if [ $? -eq 2 ]; then
            skip 'neither getent nor dscacheutil is available to resolve names'
            return
        fi
        addresses=$(printf '%s' "$addresses" | tr '\n' ' ')
        # shellcheck disable=SC2086
        other=$(printf '%s\n' $addresses | grep -vE '^(127\.|::1$)' | tr '\n' ' ')
        # shellcheck disable=SC2086
        loopback=$(printf '%s\n' $addresses | grep '^127\.')
        if [ -z "$addresses" ]; then
            fail "$fqdn does not resolve"
            dns_ok=0
        elif [ -z "$loopback" ]; then
            fail "$fqdn resolves to $addresses, not to 127.0.0.1"
            dns_ok=0
        elif [ -n "$other" ]; then
            fail "$fqdn resolves to $other besides loopback"
            dns_ok=0
        else
            ok "$fqdn resolves to $addresses"
        fi
    done

    if [ "$dns_ok" -eq 0 ]; then
        hint <<EOF
A router or DNS filter with rebind protection drops public names that point to
loopback. Allow $domain there, or add these lines to /etc/hosts
(C:\\Windows\\System32\\drivers\\etc\\hosts on Windows):

EOF
        for name in $hosts; do printf '127.0.0.1 %s.%s\n' "$name" "$domain"; done | hint
    fi
}

check_ports() {
    echo '== Ports'
    if [ "$docker_ok" -eq 0 ]; then
        skip 'the ports are not probed without Docker'
        return
    fi
    if [ "$traefik_runs" -eq 1 ]; then
        ok "Traefik of this stack holds the ports $PORTS"
        return
    fi
    for port in $PORTS; do
        if output=$(docker run --rm --publish "127.0.0.1:$port:80" "$PROBE_IMAGE" true 2>&1); then
            ok "127.0.0.1:$port is free"
        else
            reason=$(printf '%s\n' "$output" | grep -i 'error' | head -n 1)
            fail "Docker cannot publish 127.0.0.1:$port: ${reason:-$output}"
        fi
    done
}

# openssl verify also searches the system store unless it is given a CApath.
issued_by_root_ca() {
    empty=$(mktemp -d) || return 1
    openssl verify -CAfile "$root_ca" -CApath "$empty" "$cert" >/dev/null 2>&1
    result=$?
    rmdir "$empty"
    return "$result"
}

system_trusts() {
    case $(uname -s) in
        Darwin) security verify-cert -c "$1" -p ssl >/dev/null 2>&1 ;;
        *) env -u SSL_CERT_FILE -u SSL_CERT_DIR openssl verify "$1" >/dev/null 2>&1 ;;
    esac
}

check_certificates() {
    echo '== Certificates'
    missing=''
    for file in "$cert" "$key" "$root_ca"; do
        [ -f "$file" ] || missing="$missing $file"
    done
    if [ -n "$missing" ]; then
        fail "missing:$missing; run 'make certs'"
        return
    fi
    ok "the certificate, its key and the root CA are in $CERT_DIR"

    if ! has openssl; then
        skip 'openssl is not installed: the certificate and the trust store are not checked'
        return
    fi

    if issued_by_root_ca; then
        ok "the certificate is valid and issued by $root_ca"
    elif ! openssl x509 -checkend 0 -noout -in "$cert" >/dev/null 2>&1; then
        fail "the certificate expired on $(openssl x509 -enddate -noout -in "$cert" | cut -d= -f2); run 'make certs'"
        return
    else
        fail "the certificate is not issued by $root_ca; run 'make certs'"
        return
    fi

    if openssl x509 -noout -text -in "$cert" 2>/dev/null | grep -qF "DNS:*.$domain"; then
        ok "the certificate covers *.$domain"
    else
        fail "the certificate does not cover *.$domain; run 'make certs'"
    fi

    if ! openssl x509 -checkend $((EXPIRY_WARNING_DAYS * 86400)) -noout -in "$cert" >/dev/null 2>&1; then
        warn "the certificate expires on $(openssl x509 -enddate -noout -in "$cert" | cut -d= -f2); run 'make certs'"
    fi

    if system_trusts "$cert"; then
        ok 'the system trust store trusts the root CA'
    else
        fail 'the system trust store does not trust the root CA'
        sh docker/mkcert/certs.sh "$domain" trust-help | hint
    fi
}

check_https() {
    echo '== HTTPS'
    # Served by Traefik itself.
    url=https://traefik.$domain/
    if [ "$traefik_runs" -eq 0 ]; then
        skip "Traefik is not running: start the stack with 'make up' to check $url"
    elif ! has curl; then
        skip "curl is not installed: $url is not requested"
    elif [ "$dns_ok" -eq 0 ]; then
        skip "$url is not requested while name resolution fails"
    elif output=$(curl -sS --max-time 10 -o /dev/null "$url" 2>&1); then
        ok "curl reaches $url and trusts its certificate"
    else
        fail "curl cannot request $url: $(printf '%s\n' "$output" | head -n 1)"
    fi
}

check_profiles() {
    echo '== Profiles'
    if [ "$docker_ok" -eq 0 ]; then
        skip 'the profiles of COMPOSE_PROFILES are not checked without Docker'
        return
    fi
    output=$(sh docker/require-authz.sh 2>&1)
    case $? in
        0) ok "COMPOSE_PROFILES: $output" ;;
        1) fail "$output" ;;
        *) fail "docker compose cannot read the project: $(printf '%s\n' "$output" | tail -n 1)" ;;
    esac
    if output=$(sh docker/require-temporal.sh 2>&1); then
        ok "COMPOSE_PROFILES: $output"
    else
        fail "$output"
    fi
}

check_docker
check_dns
check_ports
check_certificates
check_https
check_profiles

if [ "$failures" -gt 0 ]; then
    echo "== $failures check(s) failed"
    exit 1
fi
if [ "$skips" -gt 0 ]; then
    echo "== no check failed, $skips skipped"
    exit 0
fi
echo '== all checks passed'
