#!/bin/sh
# Adds the mkcert root CA to the NSS database of $HOME, which Chromium reads on Linux, then runs the dev entrypoint,
# which adds it to the system trust store for PHP.

set -eu

ca=${MKCERT_ROOT_CA:-/usr/local/share/mkcert/rootCA.pem}
if [ ! -f "$ca" ]; then
    echo "e2e-entrypoint: no root CA at $ca; run make certs" >&2
    exit 1
fi

database="$HOME/.pki/nssdb"
if [ ! -f "$database/cert9.db" ]; then
    mkdir -p "$database"
    certutil -N -d "sql:$database" --empty-password
fi
certutil -A -d "sql:$database" -n 'mkcert development CA' -t 'C,,' -i "$ca"

exec dev-entrypoint "$@"
