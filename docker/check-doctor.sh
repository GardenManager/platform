#!/bin/sh
# Checks what doctor.sh reports for names that do not resolve, for broken certificates and for COMPOSE_PROFILES with
# and without authz and temporal:
#   check-doctor.sh <host>...
set -u

DOMAIN=gm.invalid
failures=0
tmp=''
# COMPOSE_PROFILES of the next run of doctor.sh; empty leaves that of .env.
profiles=''

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }

# run_doctor <title> <cert-dir> <host>...
run_doctor() {
    echo "== doctor: $1"
    before=$failures
    cert_dir=$2
    shift 2
    if [ -n "$profiles" ]; then
        output=$(CERT_DIR=$cert_dir COMPOSE_PROFILES=$profiles sh docker/doctor.sh "$DOMAIN" "$@" 2>&1)
    else
        output=$(CERT_DIR=$cert_dir sh docker/doctor.sh "$DOMAIN" "$@" 2>&1)
    fi
    status=$?
    if [ "$status" -eq 1 ]; then ok 'exits with 1'; else fail "exits with $status, expected 1"; fi
}

expect_line() {
    if printf '%s\n' "$output" | grep -qxF -- "$1"; then ok "prints '$1'"; else fail "does not print '$1'"; fi
}

expect_match() {
    if printf '%s\n' "$output" | grep -qE -- "$1"; then ok "prints a line matching '$1'"; else fail "prints no line matching '$1'"; fi
}

show_output_on_failure() {
    if [ "$failures" -gt "$before" ]; then
        echo '-- doctor printed:'
        printf '%s\n' "$output"
    fi
}

new_ca() {
    mkdir "$1"
    cat >"$1/ca.cnf" <<EOF
[req]
distinguished_name = dn
x509_extensions = ext
prompt = no
[dn]
CN = check-doctor root CA
[ext]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign
EOF
    openssl req -x509 -new -newkey rsa:2048 -nodes -days 2 -config "$1/ca.cnf" \
        -keyout "$1/ca.key" -out "$1/rootCA.pem" 2>/dev/null
}

# new_fixture <dir> <issuing-ca-dir> <root-ca-dir> <subject-alt-name>
new_fixture() {
    mkdir "$1"
    printf '%s\n' 'basicConstraints = CA:FALSE' 'extendedKeyUsage = serverAuth' "subjectAltName = $4" >"$1/leaf.ext"
    openssl req -new -newkey rsa:2048 -nodes -config "$2/ca.cnf" -subj "/CN=$DOMAIN" \
        -keyout "$1/$DOMAIN-key.pem" -out "$1/leaf.csr" 2>/dev/null
    openssl x509 -req -in "$1/leaf.csr" -CA "$2/rootCA.pem" -CAkey "$2/ca.key" -CAcreateserial -days 2 \
        -extfile "$1/leaf.ext" -out "$1/$DOMAIN.pem" 2>/dev/null
    cp "$3/rootCA.pem" "$1/rootCA.pem"
}

profiles=core
run_doctor "$DOMAIN does not resolve, has no certificate and COMPOSE_PROFILES lacks authz and temporal" docker/certs "$@"
profiles=''
for name in "$@"; do
    expect_line "FAIL  $name.$DOMAIN does not resolve"
    expect_line "      127.0.0.1 $name.$DOMAIN"
done
expect_line "FAIL  missing: docker/certs/$DOMAIN.pem docker/certs/$DOMAIN-key.pem; run 'make certs'"
expect_match '^FAIL  COMPOSE_PROFILES starts (.* )?identity( .*)?, which read the settings of make fga-apply, but not authz, so every permission check of the stack would answer 503: add authz to COMPOSE_PROFILES in .env$'
expect_line 'FAIL  COMPOSE_PROFILES starts identity, but not temporal, so every new tenant stays in the status provisioning: add temporal to COMPOSE_PROFILES in .env'
show_output_on_failure

if ! command -v openssl >/dev/null 2>&1; then
    echo '== doctor: certificates'
    fail 'openssl is not installed: the certificate checks of doctor are not exercised'
else
    tmp=$(mktemp -d) || exit 1
    trap 'rm -rf "$tmp"' EXIT
    # Both CAs carry the same name, so only the signature tells them apart.
    new_ca "$tmp/issuer"
    new_ca "$tmp/other"
    new_fixture "$tmp/untrusted" "$tmp/issuer" "$tmp/issuer" "DNS:$DOMAIN,DNS:*.$DOMAIN"
    new_fixture "$tmp/wrong-root" "$tmp/issuer" "$tmp/other" "DNS:$DOMAIN,DNS:*.$DOMAIN"
    new_fixture "$tmp/no-wildcard" "$tmp/issuer" "$tmp/issuer" "DNS:$DOMAIN"

    profiles=core,authz,temporal
    run_doctor 'a certificate of a root CA the system does not trust' "$tmp/untrusted" app
    profiles=''
    expect_line "ok    the certificate is valid and issued by $tmp/untrusted/rootCA.pem"
    expect_line "ok    the certificate covers *.$DOMAIN"
    expect_line 'FAIL  the system trust store does not trust the root CA'
    expect_match '^ok    COMPOSE_PROFILES: authz starts OpenFGA for (.* )?identity( |$)'
    expect_line 'ok    COMPOSE_PROFILES: temporal starts the workflows of identity'
    show_output_on_failure

    run_doctor 'a root CA that did not issue the certificate' "$tmp/wrong-root" app
    expect_line "FAIL  the certificate is not issued by $tmp/wrong-root/rootCA.pem; run 'make certs'"
    show_output_on_failure

    run_doctor 'a certificate without the wildcard name' "$tmp/no-wildcard" app
    expect_line "FAIL  the certificate does not cover *.$DOMAIN; run 'make certs'"
    show_output_on_failure
fi

if [ "$failures" -gt 0 ]; then
    echo "== $failures check(s) failed"
    exit 1
fi
echo '== all checks passed'
