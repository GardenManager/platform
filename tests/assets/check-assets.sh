#!/bin/sh
# make test-assets: checks that the repository has no Node.js project, starts web-assets and web without their other
# dependencies and checks the stylesheet of development and a restart of web-assets, then builds the prod image of web
# and checks its compiled assets. Removes the template it adds and the prod container, also when a step failed. Run from the repository root:
# tests/assets/check-assets.sh [--cache=gha]

set -u

build_options=''
for argument in "$@"; do
    case $argument in
        --cache=gha) build_options=--cache=gha ;;
        *)
            echo 'usage: tests/assets/check-assets.sh [--cache=gha]' >&2
            exit 2
            ;;
    esac
done

compose() { docker compose --progress quiet --profile core "$@"; }

failures=0
ok() { printf 'ok    %s\n' "$*"; }
fail() {
    printf 'FAIL  %s\n' "$*"
    failures=$((failures + 1))
}

project=$(compose config | sed -n '1s/^name: //p')
probe=apps/web/templates/design_system/_assets_check.html.twig
prod="$project-web-prod-check"

cleanup() {
    rm -f "$probe"
    docker rm --force "$prod" >/dev/null 2>&1
}
trap cleanup EXIT
trap 'exit 1' INT TERM

# The stylesheet link of a page on standard input.
stylesheet() { sed -n 's/.*<link rel="stylesheet" href="\([^"]*\)".*/\1/p' | head -n 1; }

# The stylesheet the demo page links in the container of web, as it serves it.
dev_stylesheet() {
    href=$(compose exec -T web curl -fsS http://localhost:8080/_components | stylesheet)
    [ -n "$href" ] && compose exec -T web curl -fsS "http://localhost:8080$href"
}

# Waits up to 30 s until the served stylesheet contains the text $1.
wait_for_stylesheet() {
    attempts=30
    until dev_stylesheet | grep -qF -- "$1"; do
        attempts=$((attempts - 1))
        [ "$attempts" -eq 0 ] && return 1
        sleep 1
    done
}

# Builds the theme once as it is and once with the token $1 of :root set to $2, in web-assets, and prints the lines
# of the second build that differ from the first.
changed_by_token() {
    compose exec -T web-assets sh -s "$1" "$2" <<'EOF'
cd assets/styles || exit 1
tailwindcss -i app.css -o /tmp/theme-before.css 2>/dev/null || exit 1
awk -v token="--$1:" -v value="$2" '!done && $1 == token { sub(/:.*/, ": " value ";"); done = 1 } { print }' app.css \
    | tailwindcss -i - -o /tmp/theme-after.css 2>/dev/null || exit 1
diff /tmp/theme-before.css /tmp/theme-after.css | sed -n 's/^> *//p'
EOF
}

# The rules of the regular build in web-assets that read the token $1.
rules_reading() {
    compose exec -T web-assets grep -c -- "var(--$1)" /tmp/theme-before.css
}

echo '== No Node.js'
node=$(git ls-files | grep -E '(^|/)(package\.json|package-lock\.json|yarn\.lock|pnpm-lock\.yaml|node_modules/)')
modules=$(find . -name node_modules -type d -prune -print)
if [ -z "$node" ] && [ -z "$modules" ]; then
    ok 'the repository tracks no package.json or JavaScript lockfile, and no node_modules directory exists'
else
    fail "files of a Node.js project: $node $modules"
fi

echo '== Development'
if ! compose up --detach --wait web-assets || ! compose up --detach --wait --no-deps web; then
    compose logs --no-log-prefix --tail 50 web-assets web
    exit 1
fi

css=$(dev_stylesheet) || css=''
if printf '%s\n' "$css" | head -n 1 | grep -q '^/\*! tailwindcss v4\.' \
    && ! printf '%s\n' "$css" | grep -qE '@source|@import "tailwindcss"' \
    && printf '%s\n' "$css" | grep -qF '.bg-primary {' \
    && printf '%s\n' "$css" | grep -qF '.dark\:bg-input\/30:is(.dark *) {'; then
    ok 'web serves the demo page with the stylesheet web-assets built, light and dark utilities of the kit included'
else
    fail 'the stylesheet of the demo page is not the output of Tailwind with the utilities of the kit'
fi

# The first restart drops what earlier incremental builds added; the second finds its output unchanged.
compose restart web-assets >/dev/null 2>&1
compose up --detach --wait --wait-timeout 60 --no-deps web-assets >/dev/null 2>&1
compose restart web-assets >/dev/null 2>&1
css=$(dev_stylesheet) || css=''
if printf '%s\n' "$css" | grep -qF '.bg-primary {' && compose up --detach --wait --wait-timeout 60 --no-deps web-assets; then
    ok 'restarted over its unchanged output, web-assets is healthy again and web serves the stylesheet meanwhile'
else
    fail 'after a restart over its unchanged output web-assets is not healthy, or web served no stylesheet meanwhile'
fi

utility="mt-[$(date +%s)px]"
selector=$(printf '.%s' "$utility" | sed 's/\[/\\[/; s/\]/\\]/')
printf '<p class="%s"></p>\n' "$utility" >"$probe"
if wait_for_stylesheet "$selector"; then
    ok "a new template with $utility reaches the served stylesheet without a command"
else
    fail "the served stylesheet lacks $selector 30 s after a template added $utility"
fi
rm -f "$probe"

for change in 'primary oklch(0.6 0.2 140)' 'radius 1rem'; do
    token=${change%% *}
    value=${change#* }
    changed=$(changed_by_token "$token" "$value") || changed=''
    rules=$(rules_reading "$token") || rules=0
    if [ "$changed" = "--$token: $value;" ] && [ "$rules" -gt 0 ]; then
        ok "changing --$token changes its declaration and nothing else, and the $rules rules that read it follow"
    else
        fail "changing --$token to $value changed: ${changed:-nothing}; rules reading it: $rules"
    fi
done

echo '== Prod image'
# shellcheck disable=SC2086
sh tools/build --target=prod $build_options web || exit 1
docker rm --force "$prod" >/dev/null 2>&1
if ! docker run --detach --name "$prod" \
    --env APP_SECRET=assets-check --env OTEL_SDK_DISABLED=true \
    --env OIDC_DISCOVERY_URL=https://oidc.invalid/.well-known/openid-configuration --env OIDC_ISSUER=https://oidc.invalid/ \
    --env OIDC_CLIENT_ID=web --env OIDC_CLIENT_SECRET=assets-check \
    --env CELL_NAMESPACE=984f62ea-27aa-4ccb-b0cd-2d08b7f2213c --env WEB_TOKEN_KEY=LfGZ56QlCVUlHf/QSNESPmSq3k3g6wXpXPP1wGfH/Fk= \
    --env IDENTITY_API_BASE_URI=https://api.invalid/identity/ \
    "$project-web-prod" >/dev/null; then
    exit 1
fi
in_prod() { docker exec "$prod" "$@"; }
attempts=30
until in_prod curl -fsS -o /dev/null http://localhost:8080/health/live 2>/dev/null; do
    attempts=$((attempts - 1))
    if [ "$attempts" -eq 0 ]; then
        docker logs --tail 50 "$prod"
        exit 1
    fi
    sleep 1
done

if in_prod sh -c 'command -v tailwindcss || test -e var/tailwind' >/dev/null; then
    fail 'the prod image has a Tailwind binary or its output in var/tailwind'
elif in_prod sh -c 'cat /proc/[0-9]*/cmdline' 2>/dev/null | tr '\0' ' ' | grep -q tailwind; then
    fail 'a Tailwind process runs in the prod container'
else
    ok 'the prod image has no Tailwind binary, output or process'
fi

page=$(in_prod curl -fsS http://localhost:8080/login/failed) || page=''
href=$(printf '%s\n' "$page" | stylesheet)
headers=$(in_prod curl -fsS -o /tmp/app.css -D - "http://localhost:8080$href") || headers=''
if printf '%s\n' "$href" | grep -qE '^/assets/styles/app-[A-Za-z0-9_-]{7}\.css$' \
    && in_prod test -f "public$href" \
    && printf '%s\n' "$headers" | grep -qiE '^content-type: text/css' \
    && in_prod sh -c 'head -c 30 /tmp/app.css | grep -q "^/\*! tailwindcss v4\." && grep -qF ".bg-primary{background-color:var(--primary)}" /tmp/app.css'; then
    ok "a page of the prod image links $href, which Caddy serves from public/assets, minified"
else
    fail "the prod image does not serve the compiled stylesheet: ${href:-no link}"
fi

strict_transport=$(printf '%s\n' "$headers" | tr -d '\r' | grep -ciE '^strict-transport-security: max-age=31536000$')
nosniff=$(printf '%s\n' "$headers" | tr -d '\r' | grep -ciE '^x-content-type-options: nosniff$')
if [ "$strict_transport" -eq 1 ] && [ "$nosniff" -eq 1 ]; then
    ok 'Caddy sends the compiled assets with Strict-Transport-Security and nosniff'
else
    fail "the compiled stylesheet has $strict_transport Strict-Transport-Security and $nosniff nosniff headers, not one of each"
fi

missing=$(in_prod curl -sS -o /dev/null -D - http://localhost:8080/assets/none.js | tr -d '\r' | grep -ciE '^(strict-transport-security|x-content-type-options):')
if [ "$missing" -eq 2 ]; then
    ok 'an asset that does not exist has each of the two headers once, from Symfony'
else
    fail "an asset that does not exist has $missing of these headers, not 2"
fi

turbo=$(printf '%s\n' "$page" | sed -n 's/.*"@hotwired\/turbo": "\([^"]*\)".*/\1/p' | head -n 1)
if printf '%s\n' "$turbo" | grep -qE '^/assets/vendor/@hotwired/turbo/turbo\.index-[A-Za-z0-9_-]{7}\.js$' \
    && in_prod curl -fsS -o /dev/null "http://localhost:8080$turbo"; then
    ok "the import map of the prod image points at the versioned $turbo"
else
    fail "the import map of the prod image has no versioned Turbo: ${turbo:-none}"
fi

status=$(in_prod curl -sS -o /dev/null -w '%{http_code}' http://localhost:8080/_components)
if [ "$status" = 404 ]; then
    ok 'the prod image has no component demo'
else
    fail "the component demo answered $status in the prod image"
fi

if [ "$failures" -gt 0 ]; then
    printf '\n%d check(s) failed\n' "$failures"
    exit 1
fi
