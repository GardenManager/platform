#!/bin/sh
# Requests the stand-in service of `make test-edge` from the host: check-host.sh <domain> <root-ca>
set -u

url=https://app.$1/
echo '== edge seen from the host'

if ! command -v curl >/dev/null 2>&1; then
    echo "FAIL  curl is not installed on the host: $url is not requested"
    exit 1
fi

if ! body=$(curl -fsS --max-time 10 --cacert "$2" "$url" 2>&1); then
    echo "FAIL  curl cannot request $url: $body"
    exit 1
fi
if [ "$body" != "host=app.$1
proto=https" ]; then
    echo "FAIL  curl got an unexpected answer from $url: $body"
    exit 1
fi
echo "ok    curl reaches the service at $url with a certificate of $2"
