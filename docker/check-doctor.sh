#!/bin/sh
# Checks what doctor.sh reports for a domain that does not resolve: check-doctor.sh <host>...
set -u

DOMAIN=gm.invalid
failures=0

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
expect_line() {
    if printf '%s\n' "$output" | grep -qxF -- "$1"; then ok "$2"; else fail "$2: no line '$1'"; fi
}

echo "== doctor on $DOMAIN, which does not resolve"
output=$(sh docker/doctor.sh "$DOMAIN" "$@" 2>&1)
status=$?

if [ "$status" -eq 1 ]; then ok 'doctor exits with 1'; else fail "doctor exits with $status, expected 1"; fi
for name in "$@"; do
    expect_line "FAIL  $name.$DOMAIN does not resolve" "doctor reports $name.$DOMAIN"
    expect_line "      127.0.0.1 $name.$DOMAIN" "doctor prints the hosts-file line of $name.$DOMAIN"
done
expect_line "FAIL  missing: docker/certs/$DOMAIN.pem docker/certs/$DOMAIN-key.pem; run 'make certs'" \
    'doctor reports the missing certificate'

if [ "$failures" -gt 0 ]; then
    echo "== $failures check(s) failed; doctor printed:"
    printf '%s\n' "$output"
    exit 1
fi
echo '== all checks passed'
