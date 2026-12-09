#!/bin/sh
# Entrypoint of the dev image. Adds the mkcert root CA to the system trust
# store when one is mounted at $MKCERT_ROOT_CA, so that PHP, curl and OpenSSL
# trust the local HTTPS hosts, then hands over to the upstream entrypoint.
set -e

ca=${MKCERT_ROOT_CA:-}
if [ -n "$ca" ] && [ -f "$ca" ]; then
    if [ "$(id -u)" -eq 0 ]; then
        cp "$ca" /usr/local/share/ca-certificates/mkcert-root-ca.crt
        # Quiet on success: it always warns that the bundle file holds more than one certificate.
        if ! output=$(update-ca-certificates 2>&1); then
            printf '%s\n' "$output" >&2
            exit 1
        fi
    else
        echo "dev-entrypoint: not running as root, cannot trust $ca" >&2
    fi
fi

exec docker-php-entrypoint "$@"
