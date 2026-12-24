#!/bin/sh
# Checks authentik from the host: check-host.sh <domain> <root-ca> <failed blueprint>
# The discovery document of web through Traefik, the health of the authentik containers, and that authentik-init
# applied the blueprint that make test-authentik marked as failed again, before the blueprints of the repository.
set -u

url=https://auth.$1/application/o/web/.well-known/openid-configuration
failures=0
echo '== authentik seen from the host'

if ! command -v curl >/dev/null 2>&1; then
    echo "FAIL  curl is not installed on the host: $url is not requested"
    failures=$((failures + 1))
elif ! body=$(curl -fsS --max-time 10 --cacert "$2" "$url" 2>&1); then
    echo "FAIL  curl cannot request $url: $body"
    failures=$((failures + 1))
else
    case $body in
        *"\"issuer\": \"https://auth.$1/\""* | *"\"issuer\":\"https://auth.$1/\""*)
            echo "ok    curl gets the discovery document at $url with a certificate of $2" ;;
        *)
            echo "FAIL  the discovery document at $url has another issuer than https://auth.$1/: $body"
            failures=$((failures + 1)) ;;
    esac
fi

for service in authentik-server authentik-worker authentik-init; do
    health=$(docker compose --profile core ps --format '{{.Health}}' "$service" 2>&1)
    if [ "$health" = healthy ]; then
        echo "ok    the $service container is healthy"
    else
        echo "FAIL  the $service container is not healthy: ${health:-not running}"
        failures=$((failures + 1))
    fi
done

expected="applied again: $3, custom/services.yaml, custom/users.yaml, custom/web.yaml"
last=$(docker compose --profile core logs --no-log-prefix authentik-init 2>&1 | tail -n 1)
case $last in
    *"$expected") echo "ok    authentik-init applied $3, marked as failed, again before the blueprints of the repository" ;;
    *)
        echo "FAIL  authentik-init did not report \"$expected\": $last"
        failures=$((failures + 1)) ;;
esac

[ "$failures" -eq 0 ]
