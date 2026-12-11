#!/bin/sh
# Checks tools/check-neutrality against throwaway repositories in var/test-ci; `make test-ci` runs it on the host.

set -u

root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
work="$root/var/test-ci/neutrality"
failures=0

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
indent() { sed 's/^/      /'; }

# A repository holding one file with one line.
repository() {
    rm -rf "$work"
    mkdir -p "$work/$(dirname -- "$1")"
    printf '%s\n' "$2" >"$work/$1"
    git -C "$work" init --quiet
    git -C "$work" add --all
}

run() {
    output=$(cd "$work" && sh "$root/tools/check-neutrality" 2>&1)
    status=$?
}

# expect <description> <status> <file> <line>
expect() {
    repository "$3" "$4"
    run
    if [ "$status" -eq "$2" ]; then
        ok "$1"
    else
        fail "$1 (exit $status, expected $2)"
        printf '%s\n' "$output" | indent
    fi
}

main() {
    echo '== tools/check-neutrality'
    expect 'code of an app that names a provider fails' 1 \
        'apps/web/src/Authentication/Login.php' "if (\$issuer === 'Authentik') {"
    expect 'a package that names a provider fails' 1 \
        'packages/platform-security/src/Oidc/Provider.php' '// Hydra issues opaque tokens'
    expect 'configuration that names the host of a provider fails' 1 \
        'apps/identity/config/packages/security.yaml' '    issuer: https://auth.gm.localtest.me/'
    expect 'the service template is code too' 1 \
        'templates/service/config/services.yaml' '    keycloak: true'
    expect 'a Symfony env file of an app that names the host of a provider fails' 1 \
        'apps/web/.env.dev' 'OIDC_ISSUER=https://oidc.gm.localtest.me/realm'
    expect 'a class named after a provider fails' 1 \
        'apps/web/src/Security/AuthentikClaims.php' 'final class AuthentikClaims {}'
    expect 'an environment variable named after a provider fails' 1 \
        'apps/identity/config/packages/security.yaml' "    issuer: '%env(AUTHENTIK_ISSUER)%'"
    expect 'a method that asks for a provider fails' 1 \
        'apps/web/src/Login.php' 'if ($settings->isKeycloak()) {'
    expect 'a constant named after a provider that is a word part fails' 1 \
        'packages/platform-security/src/Oidc/Endpoints.php' "private const string HYDRA_USERINFO = '/userinfo';"
    expect 'a class that starts with such a provider fails' 1 \
        'apps/web/src/Security/HydraUserInfo.php' 'final class HydraUserInfo {}'
    expect 'a lowercase identifier part of such a provider fails' 1 \
        'apps/identity/config/services.yaml' '    hydra_admin: true'
    expect 'a client of a provider that words contain fails' 1 \
        'apps/web/src/Security/OktaClient.php' 'final class OktaClient { private string $oktaDomain; }'
    expect 'a provider named in a string fails' 1 \
        'packages/platform-security/src/Oidc/Names.php' "private const string POOL = 'Amazon Cognito';"
    expect 'a test of an app may name a provider' 0 \
        'apps/web/tests/Integration/LoginTest.php' "// Like Authentik's discovery document"
    expect 'the compose file of an app may name a provider' 0 \
        'apps/web/compose.yaml' '      authentik-init:'
    expect 'a word that contains a provider name passes' 0 \
        'apps/web/src/Index.php' 'final class Index { private bool $category; }'
    expect 'words that contain the names of providers pass' 0 \
        'packages/platform-api/src/Hydrator.php' 'final class Hydrator { private string $directory = DIRECTORY_SEPARATOR . $index . $central . $Central . $memory . $DEXTER; }'
    expect 'identifiers that join words around a provider name pass' 0 \
        'apps/web/src/Webhook.php' 'final class Webhook { private string $webhookTarget, $hookTask, $bookTag, $lookTable, $incognito; }'
    expect 'another host of the domain passes' 0 \
        'apps/identity/config/packages/mailer.yaml' '    sender: identity@gm.localtest.me'
    if (cd "$work" && sh "$root/tools/check-neutrality" extra >/dev/null 2>&1); then
        fail 'an argument is accepted'
    else
        ok 'an argument is refused'
    fi
    rm -rf "$work"

    if [ "$failures" -gt 0 ]; then
        printf '\n== %s check(s) failed\n' "$failures"
        exit 1
    fi
    printf '\n== all checks passed\n'
}

main "$@"
