#!/bin/sh
set -e

ca=${MKCERT_ROOT_CA:-}
if [ -n "$ca" ] && [ -f "$ca" ]; then
    if [ "$(id -u)" -eq 0 ]; then
        cp "$ca" /usr/local/share/ca-certificates/mkcert-root-ca.crt
        if ! output=$(update-ca-certificates 2>&1); then
            printf '%s\n' "$output" >&2
            exit 1
        fi
    else
        echo "dev-entrypoint: not running as root, cannot trust $ca" >&2
    fi
fi

exec docker-php-entrypoint "$@"
