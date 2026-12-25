#!/bin/sh
# Checks a FrankenPHP base image from the inside: sh -s dev|prod < check-image.sh
# The script is read from stdin, so all code stays inside main(), called on the last line.

ADDED='intl mbstring opentelemetry pcntl pdo_pgsql protobuf rdkafka redis sockets'
UPSTREAM='ctype curl dom fileinfo filter iconv json openssl pcre PDO session SimpleXML sodium tokenizer xml xmlwriter zlib'
DEV_ONLY='xdebug'
URL='http://127.0.0.1:8080/'

main() {
    exec </dev/null
    set -fu

    target=${1:-}
    case $target in
        dev) required="$ADDED $UPSTREAM $DEV_ONLY" entrypoint=dev-entrypoint ;;
        prod) required="$ADDED $UPSTREAM" entrypoint=docker-php-entrypoint ;;
        *) echo 'usage: sh -s dev|prod < check-image.sh' >&2; exit 2 ;;
    esac
    failures=0

    echo "== FrankenPHP $target image"
    report_versions
    check_modules
    "check_$target"
    check_worker

    if [ "$failures" -gt 0 ]; then
        echo "== $failures check(s) failed"
        exit 1
    fi
    echo '== all checks passed'
}

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }

missing_words() {
    for word in $1; do
        # shellcheck disable=SC2086
        printf '%s\n' $2 | grep -qixF "$word" || printf '%s ' "$word"
    done
}

report_versions() {
    frankenphp version
    # shellcheck disable=SC2086
    php -r '
        printf("PHP %s %s, extensions:\n", PHP_VERSION, PHP_ZTS ? "ZTS" : "NTS");
        foreach (array_slice($argv, 1) as $name) {
            printf("  %-14s %s\n", $name, phpversion($name) ?: "-");
        }
        printf("  ICU            %s\n", defined("INTL_ICU_VERSION") ? INTL_ICU_VERSION : "-");
    ' -- $ADDED $DEV_ONLY
    php --ri rdkafka 2>/dev/null | sed -n 's/^librdkafka version (runtime) => /  librdkafka     /p'
    php --ri pdo_pgsql 2>/dev/null | sed -n 's/^PostgreSQL(libpq) Version => /  libpq          /p'
}

check_modules() {
    if modules=$(php -m 2>/tmp/php-m.err); then
        ok 'php -m runs'
    else
        fail 'php -m exits with an error'
    fi

    errors=$( (cat /tmp/php-m.err; printf '%s\n' "$modules") | grep -iE '(warning|error|deprecated|notice)[: ]')
    if [ -z "$errors" ]; then
        ok 'PHP starts without warnings'
    else
        fail "PHP reports problems at startup: $errors"
    fi

    absent=$(missing_words "$required" "$modules")
    if [ -z "$absent" ]; then
        ok "php -m lists every required extension: $required"
    else
        fail "required extensions missing from php -m: $absent"
    fi

    if printf '%s\n' "$modules" | grep -qxF 'Zend OPcache'; then
        ok 'OPcache is loaded'
    else
        fail 'OPcache is not loaded'
    fi

    if [ "$target" = prod ] && printf '%s\n' "$modules" | grep -qixF xdebug; then
        fail 'Xdebug is loaded in the prod image'
    fi
}

check_dev() {
    if version=$(composer --version --no-ansi 2>&1); then
        ok "$(printf '%s\n' "$version" | head -n 1)"
    else
        fail "composer does not run: $version"
    fi

    for tool in git unzip; do
        if command -v "$tool" >/dev/null; then ok "$tool is installed"; else fail "$tool is missing"; fi
    done

    if [ "$(php -r 'echo ini_get("display_errors");')" = 1 ]; then
        ok 'php.ini-development is in use'
    else
        fail 'display_errors is off: php.ini-development is not in use'
    fi

    if [ "${XDEBUG_MODE:-}" = off ]; then ok 'XDEBUG_MODE defaults to off'; else fail "XDEBUG_MODE is '${XDEBUG_MODE:-}', expected off"; fi

    check_mkcert_hook
}

check_mkcert_hook() {
    dir=$(mktemp -d)
    openssl req -x509 -new -newkey ec -pkeyopt ec_paramgen_curve:P-256 -noenc -days 1 \
        -subj '/CN=Garden Manager check root CA' -keyout "$dir/ca.key" -out "$dir/ca.pem" 2>/dev/null
    openssl req -new -newkey ec -pkeyopt ec_paramgen_curve:P-256 -noenc \
        -subj '/CN=app.gm.localtest.me' -keyout "$dir/leaf.key" -out "$dir/leaf.csr" 2>/dev/null
    printf '%s\n' 'basicConstraints = CA:FALSE' 'extendedKeyUsage = serverAuth' \
        'subjectAltName = DNS:app.gm.localtest.me' >"$dir/leaf.ext"
    openssl x509 -req -in "$dir/leaf.csr" -CA "$dir/ca.pem" -CAkey "$dir/ca.key" -days 1 \
        -extfile "$dir/leaf.ext" -out "$dir/leaf.pem" 2>/dev/null

    trusted='exit(openssl_x509_checkpurpose(file_get_contents($argv[1]), X509_PURPOSE_SSL_SERVER) === true ? 0 : 1);'
    if php -r "$trusted" -- "$dir/leaf.pem"; then
        fail 'PHP trusts the test certificate before the hook ran; the check proves nothing'
    elif MKCERT_ROOT_CA="$dir/ca.pem" dev-entrypoint php -r "$trusted" -- "$dir/leaf.pem"; then
        ok 'dev-entrypoint makes PHP trust a root CA mounted at $MKCERT_ROOT_CA'
    else
        fail 'PHP does not trust a certificate of the CA given in MKCERT_ROOT_CA'
    fi
}

check_prod() {
    if [ "$(id -u)" -ne 0 ]; then
        ok "runs as $(id -un) (uid $(id -u))"
    else
        fail 'runs as root'
    fi

    found=''
    for tool in composer git cc gcc c++ g++ cpp as ld make; do
        if command -v "$tool" >/dev/null; then found="$found $tool"; fi
    done
    found="$found $(dpkg-query -W -f '${db:Status-Abbrev} ${Package}\n' 'binutils*' 'cpp*' 'gcc*' 'g++*' 2>/dev/null \
        | awk '$1 == "ii" && $2 !~ /^gcc-[0-9]+-base$/ { printf "%s ", $2 }')"
    if [ -d /usr/libexec/gcc ]; then found="$found /usr/libexec/gcc"; fi
    if [ -z "$(printf '%s' "$found" | tr -d ' ')" ]; then
        ok 'no Composer, Git, compiler, assembler or linker installed'
    else
        fail "development tools are installed:$found"
    fi

    if ! caps=$(getcap /usr/local/bin/frankenphp 2>&1); then
        fail "getcap cannot read the capabilities of frankenphp: $caps"
    elif [ -z "$caps" ]; then
        ok 'frankenphp has no file capabilities'
    else
        fail "frankenphp has capabilities: $caps"
    fi

    settings=$(php -r '
        foreach (["display_errors" => "", "opcache.enable" => "1", "opcache.validate_timestamps" => "0"] as $name => $expected) {
            if (ini_get($name) !== $expected) {
                printf("%s=%s (expected %s) ", $name, var_export(ini_get($name), true), var_export($expected, true));
            }
        }
    ')
    if [ -z "$settings" ]; then
        ok 'php.ini-production and the OPcache settings are in use'
    else
        fail "unexpected settings: $settings"
    fi
}

check_worker() {
    root=$(mktemp -d)
    cat >"$root/index.php" <<'PHP'
<?php
$requests = 0;
$handler = static function () use (&$requests): void {
    ++$requests;
    $opcache = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    header('Content-Type: text/plain');
    printf("sapi=%s\nzts=%d\nrequests=%d\nopcache=%d\n", PHP_SAPI, PHP_ZTS, $requests, $opcache['opcache_enabled'] ?? 0);
    printf("extensions=%s\n", implode(' ', get_loaded_extensions()));
};
while (frankenphp_handle_request($handler)) {
    gc_collect_cycles();
}
PHP

    SERVER_ROOT=$root FRANKENPHP_CONFIG="worker $root/index.php 1" \
        "$entrypoint" --config /etc/frankenphp/Caddyfile --adapter caddyfile >"$root/server.log" 2>&1 &
    pid=$!

    tries=0
    until curl -fsS -o /dev/null "$URL" 2>/dev/null; do
        tries=$((tries + 1))
        if [ "$tries" -ge 100 ] || ! kill -0 "$pid" 2>/dev/null; then
            fail "the server does not answer on $URL; its log:"
            cat "$root/server.log"
            kill "$pid" 2>/dev/null
            return
        fi
        sleep 0.1
    done

    response=$(curl -fsS "$URL")

    if curl -fsS -o /dev/null http://localhost:2019/metrics; then
        ok 'the health check endpoint answers'
    else
        fail 'the health check endpoint http://localhost:2019/metrics does not answer'
    fi

    kill "$pid"
    wait "$pid" 2>/dev/null

    field() { printf '%s\n' "$response" | sed -n "s/^$1=//p"; }

    if [ "$(field sapi)" = frankenphp ] && [ "$(field zts)" = 1 ]; then
        ok 'the request runs in the frankenphp SAPI on ZTS PHP'
    else
        fail "unexpected SAPI or thread safety: sapi=$(field sapi) zts=$(field zts)"
    fi

    # The readiness probe is the first request.
    if [ "$(field requests)" = 2 ]; then
        ok 'a worker serves consecutive requests'
    else
        fail "the requests did not reach one worker: requests=$(field requests)"
    fi

    absent=$(missing_words "$required" "$(field extensions)")
    if [ -z "$absent" ]; then
        ok 'every required extension is loaded in the worker thread'
    else
        fail "required extensions missing in the worker thread: $absent"
    fi

    if [ "$target" = prod ]; then
        if [ "$(field opcache)" = 1 ]; then ok 'OPcache is enabled in the worker'; else fail 'OPcache is disabled in the worker'; fi
    fi
}

main "$@"
