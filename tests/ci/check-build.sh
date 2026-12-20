#!/bin/sh
# Checks the bake definition tools/build hands to BuildKit, without building: a docker in var/test-ci prints what
# `docker buildx bake` would build. `make test-ci` runs it on the host, with the root .env.

set -u

root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
work="$root/var/test-ci/build"
failures=0

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
indent() { sed 's/^/      /'; }

# The docker of the host for `compose`; `buildx bake` prints its definition instead of building, and any other call
# fails.
printing_docker() {
    docker=$(command -v docker) || { echo 'docker is not on the PATH' >&2; exit 1; }
    rm -rf "$work"
    mkdir -p "$work/bin"
    cat >"$work/bin/docker" <<EOF
#!/bin/sh
case "\${1:-} \${2:-}" in
    'buildx bake') shift 2; exec '$docker' buildx bake --print "\$@" ;;
    'compose '*) exec '$docker' "\$@" ;;
esac
echo "tests/ci/check-build.sh prints only docker buildx bake, not: docker \$*" >&2
exit 1
EOF
    chmod +x "$work/bin/docker"
}

# run <command> [argument ...]: the printed definition in $output, the exit status in $status
run() {
    output=$(cd "$root" && PATH="$work/bin:$PATH" "$@" 2>"$work/stderr")
    status=$?
}

# The list <key> of the target <target> of $output, without white space, such as {"type":"registry"}.
list() {
    printf '%s\n' "$output" | awk -v target="$1" -v key="$2" '
        $0 == "    \"" target "\": {" { in_target = 1; next }
        in_target && /^    }/ { exit }
        in_target && $0 == "      \"" key "\": [" { in_list = 1; next }
        in_list && /^      \]/ { print value; exit }
        in_list { gsub(/[ \t]/, ""); value = value $0 }
    '
}

# expect_list <description> <target> <key> <expected>
expect_list() {
    actual=$(list "$2" "$3")
    if [ "$actual" = "$4" ]; then
        ok "$1"
    else
        fail "$1 ($3 of $2 is '$actual', expected '$4')"
    fi
}

# expect_outputs <description> <target> <types>: one exporter per type, such as `registry`; the attributes of an
# output differ between versions of Compose and Buildx.
expect_outputs() {
    actual=$(list "$2" output)
    types=$(printf '%s\n' "$actual" | tr '{' '\n' | sed -n 's/.*"type":"\([a-z]*\)".*/\1/p' | paste -sd , -)
    if [ "$types" = "$3" ]; then
        ok "$1"
    else
        fail "$1 (output of $2 is '$actual', expected one output of each type of '$3')"
    fi
}

# expect_caches <description> <target> <key> <expected>: the caches of the list <key>, cache-from or cache-to, as
# <type>:<scope>[:<mode>] joined by commas, such as gha:qa:max; the other attributes differ between versions of Buildx.
expect_caches() {
    actual=$(list "$2" "$3" | tr '}' '\n' | awk -F'"' '{
        type = ""; scope = ""; mode = ""
        for (i = 2; i + 2 <= NF; i += 4) {
            if ($i == "type") type = $(i + 2)
            else if ($i == "scope") scope = $(i + 2)
            else if ($i == "mode") mode = $(i + 2)
        }
        if (type != "") print type ":" scope (mode == "" ? "" : ":" mode)
    }' | paste -sd , -)
    if [ "$actual" = "$4" ]; then
        ok "$1"
    else
        fail "$1 ($3 of $2 is '$actual', expected '$4')"
    fi
}

# expect_writers <description> <count>: the number of targets of $output with a cache-to
expect_writers() {
    actual=$(printf '%s\n' "$output" | grep -c '^      "cache-to": \[')
    if [ "$actual" -eq "$2" ]; then
        ok "$1"
    else
        fail "$1 ($actual targets write a cache, expected $2)"
    fi
}

# expect_run <description>: the command before it printed a definition
expect_run() {
    if [ "$status" -eq 0 ] && [ -n "$output" ]; then
        ok "$1"
    else
        fail "$1 (exit $status)"
        indent <"$work/stderr"
        return 1
    fi
}

main() {
    printing_docker
    echo '== tools/build'

    run sh tools/publish-images --cache=gha registry.test/gm check
    if expect_run 'tools/publish-images hands BuildKit a definition'; then
        for app in web identity audit; do
            expect_outputs "the published image of $app has one output, the push to the registry" "$app" registry
            expect_list "the published image of $app is tagged <registry>/$app:<tag>" \
                "$app" tags "\"registry.test/gm/$app:check\""
            expect_caches "the published image of $app reads the scopes of the prod images" \
                "$app" cache-from gha:web-prod,gha:identity-prod,gha:audit-prod
        done
        expect_writers 'tools/publish-images --cache=gha writes no cache' 0
    fi

    run sh tools/publish-images --cache=gha-write registry.test/gm check
    if expect_run 'tools/publish-images --cache=gha-write hands BuildKit a definition'; then
        for app in web identity audit; do
            expect_caches "the published image of $app writes the scope $app-prod with mode=max" \
                "$app" cache-to "gha:$app-prod:max"
        done
        expect_writers 'tools/publish-images --cache=gha-write writes only the scopes of the published images' 3
    fi

    run sh tools/build qa
    if expect_run 'a build without a cache hands BuildKit a definition'; then
        expect_caches 'a build without a cache reads none' qa cache-from ''
        expect_writers 'a build without a cache writes none' 0
    fi

    run sh tools/build --cache=gha qa
    if expect_run 'a build with --cache=gha hands BuildKit a definition'; then
        expect_caches 'a build with --cache=gha reads the scope of its service' qa cache-from gha:qa
        expect_caches 'the base image of a build with --cache=gha reads the scope of the service' \
            frankenphp-dev cache-from gha:qa
        expect_writers 'a build with --cache=gha writes no cache' 0
    fi

    run sh tools/build --cache=gha-write qa
    if expect_run 'a build with --cache=gha-write hands BuildKit a definition'; then
        expect_caches 'a build with --cache=gha-write reads the scope of its service' qa cache-from gha:qa
        expect_caches 'a build with --cache=gha-write writes the scope of its service with mode=max' \
            qa cache-to gha:qa:max
        expect_writers 'a build with --cache=gha-write writes only the scope of the service it names' 1
    fi

    run sh tools/build --cache=gha-read qa
    if [ "$status" -eq 2 ] && [ -z "$output" ]; then
        ok 'tools/build refuses an unknown cache'
    else
        fail "tools/build accepts --cache=gha-read (exit $status)"
    fi

    run sh tools/build --target=prod web identity audit
    if expect_run 'a prod build without a registry hands BuildKit a definition'; then
        for app in web identity audit; do
            expect_outputs "the prod image of $app has one output, the local image store" "$app" docker
        done
    fi

    rm -rf "$work"
    [ "$failures" -eq 0 ] || { echo "$failures check(s) of tools/build failed" >&2; exit 1; }
}

main "$@"
