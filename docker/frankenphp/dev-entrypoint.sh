#!/bin/sh
set -e

ca=${MKCERT_ROOT_CA:-}
if [ -n "$ca" ] && [ -f "$ca" ]; then
    cp "$ca" /usr/local/share/ca-certificates/mkcert-root-ca.crt
    if ! output=$(update-ca-certificates 2>&1); then
        printf '%s\n' "$output" >&2
        exit 1
    fi
fi

exec docker-php-entrypoint "$@"
