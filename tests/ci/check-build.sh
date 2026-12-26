#!/bin/sh
# Checks the bake definitions tools/build hands to BuildKit, without building: a docker in var/test-ci prints what
# each `docker buildx bake` would build, one definition per call. `make test-ci` runs it on the host, with the root .env.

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

# The object <key> of the target <target> of $output as <name>=<value> joined by commas, such as base=docker-image://x.
object() {
    printf '%s\n' "$output" | awk -v target="$1" -v key="$2" '
        $0 == "    \"" target "\": {" { in_target = 1; next }
        in_target && /^    }/ { exit }
        in_target && $0 == "      \"" key "\": {" { in_object = 1; next }
        in_object && /^      }/ { exit }
        in_object { gsub(/[ \t",]/, ""); sub(/:/, "="); value = value (value == "" ? "" : ",") $0 }
        END { print value }
    '
}

# The number of the bake call of $output that builds the target <target>, counted from 1, or 0.
call_of() {
    printf '%s\n' "$output" | awk -v target="$1" '
        /^\{$/ { call++ }
        $0 == "    \"" target "\": {" { print call; found = 1; exit }
        END { if (!found) print 0 }
    '
}

# expect_calls <description> <call> <target ...>: each target is built by the bake call <call>
expect_calls() {
    description=$1
    expected=$2
    shift 2
    for name in "$@"; do
        actual=$(call_of "$name")
        if [ "$actual" != "$expected" ]; then
            fail "$description ($name is built by call $actual, expected $expected)"
            return
        fi
    done
    ok "$description"
}

# expect_contexts <description> <target> <expected>: the contexts of a target, such as base=docker-image://x
expect_contexts() {
    actual=$(object "$2" contexts)
    if [ "$actual" = "$3" ]; then
        ok "$1"
    else
        fail "$1 (contexts of $2 are '$actual', expected '$3')"
    fi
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

# expect_value <description> <target> <key> <expected>: a text of a target, such as its target in the Dockerfile
expect_value() {
    actual=$(printf '%s\n' "$output" | awk -v target="$2" -v key="$3" '
        $0 == "    \"" target "\": {" { in_target = 1; next }
        in_target && /^    }/ { exit }
        in_target && index($0, "      \"" key "\": \"") == 1 { gsub(/^[^:]*: "|",?$/, ""); print; exit }
    ')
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
# <type>:<scope or directory>[:<mode>] joined by commas, such as gha:qa:max; the other attributes differ between versions
# of Buildx.
expect_caches() {
    actual=$(list "$2" "$3" | tr '}' '\n' | awk -F'"' '{
        type = ""; scope = ""; mode = ""
        for (i = 2; i + 2 <= NF; i += 4) {
            if ($i == "type") type = $(i + 2)
            else if ($i == "scope" || $i == "src" || $i == "dest") scope = $(i + 2)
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
    project=$(cd "$root" && docker compose config | sed -n '1s/^name: //p')
    dev="docker-image://$project-frankenphp-dev"
    prod="docker-image://$project-frankenphp-prod"

    run sh tools/publish-images --cache=gha registry.test/gm check
    if expect_run 'tools/publish-images hands BuildKit two definitions'; then
        expect_calls 'the first bake call builds the base images' 1 frankenphp-dev frankenphp-prod frankenphp-worker fga
        expect_calls 'the second bake call builds the published images' 2 \
            web identity audit notification identity-worker audit-worker cell-bootstrap
        expect_caches 'the base image frankenphp-dev reads its own scope' frankenphp-dev cache-from gha:frankenphp-dev
        expect_caches 'the base image frankenphp-prod reads its own scope' frankenphp-prod cache-from gha:frankenphp-prod
        for app in web identity audit notification identity-worker audit-worker cell-bootstrap; do
            case $app in
                cell-bootstrap) contexts="fga=docker-image://$project-fga" ;;
                *-worker) contexts="base-dev=$dev,base-prod=$prod,base-worker=docker-image://$project-frankenphp-worker" ;;
                *) contexts="base-dev=$dev,base-prod=$prod" ;;
            esac
            expect_contexts "the published image of $app takes the base images from the local image store" \
                "$app" "$contexts"
            expect_outputs "the published image of $app has one output, the push to the registry" "$app" registry
            expect_list "the published image of $app is tagged <registry>/$app:<tag>" \
                "$app" tags "\"registry.test/gm/$app:check\""
            expect_caches "the published image of $app reads the scopes of the prod images" \
                "$app" cache-from gha:web-prod,gha:identity-prod,gha:audit-prod,gha:notification-prod,gha:cell-bootstrap-prod
        done
        expect_value 'the published image of a worker is the target worker of its service' audit-worker target worker
        expect_outputs 'the base image frankenphp-prod goes to the local image store' frankenphp-prod docker
        expect_writers 'tools/publish-images --cache=gha writes no cache' 0
    fi

    run sh tools/publish-images --cache=gha-write registry.test/gm check
    if expect_run 'tools/publish-images --cache=gha-write hands BuildKit two definitions'; then
        for app in web identity audit notification cell-bootstrap; do
            expect_caches "the published image of $app writes the scope $app-prod with mode=max" \
                "$app" cache-to "gha:$app-prod:max"
        done
        expect_writers 'tools/publish-images --cache=gha-write writes only the scopes of the apps and of cell-bootstrap, not of the workers' 5
    fi

    run sh tools/build qa
    if expect_run 'a build without a cache hands BuildKit two definitions'; then
        expect_calls 'the base image of qa is built by the first bake call' 1 frankenphp-dev
        expect_calls 'qa is built by the second bake call' 2 qa
        expect_contexts 'qa takes its base image from the local image store' qa "base=$dev"
        expect_caches 'a build without a cache reads none' qa cache-from ''
        expect_writers 'a build without a cache writes none' 0
    fi

    run sh tools/build --cache=gha qa
    if expect_run 'a build with --cache=gha hands BuildKit two definitions'; then
        expect_caches 'a build with --cache=gha reads the scope of its service' qa cache-from gha:qa
        expect_caches 'the base image of a build with --cache=gha reads its own scope' \
            frankenphp-dev cache-from gha:frankenphp-dev
        expect_writers 'a build with --cache=gha writes no cache' 0
    fi

    run sh tools/build --cache=gha-write qa
    if expect_run 'a build with --cache=gha-write hands BuildKit two definitions'; then
        expect_caches 'a build with --cache=gha-write reads the scope of its service' qa cache-from gha:qa
        expect_caches 'a build with --cache=gha-write writes the scope of its service with mode=max' \
            qa cache-to gha:qa:max
        expect_writers 'a build with --cache=gha-write writes only the scope of the service it names' 1
    fi

    run sh tools/build --cache=gha-write frankenphp-dev qa
    if expect_run 'a build of a base image with --cache=gha-write hands BuildKit two definitions'; then
        expect_caches 'a base image that a build names writes its own scope with mode=max' \
            frankenphp-dev cache-to gha:frankenphp-dev:max
        expect_writers 'a build with --cache=gha-write writes the scopes of the base image and the service it names' 2
    fi

    run sh tools/build --cache=gha-write
    if expect_run 'a build of every service with --cache=gha-write hands BuildKit two definitions'; then
        expect_calls 'a build of every service builds the base images in the first bake call' 1 frankenphp-dev frankenphp-prod
        expect_calls 'a build of every service builds the services in the second bake call' 2 qa web identity audit notification
        for base in frankenphp-dev frankenphp-prod; do
            expect_caches "a build of every service writes the scope of the base image $base with mode=max" \
                "$base" cache-to "gha:$base:max"
        done
        expect_caches 'a build of every service writes the scope of qa with mode=max' qa cache-to gha:qa:max
    fi

    mkdir -p "$work/cache/qa"
    run sh tools/build --cache=local:"$work/cache" qa
    if expect_run 'a build with --cache=local:<dir> hands BuildKit two definitions'; then
        expect_caches 'a build with --cache=local:<dir> reads the directory of the scope of its service' \
            qa cache-from "local:$work/cache/qa"
        expect_caches 'a build with --cache=local:<dir> reads no directory that is missing' frankenphp-dev cache-from ''
        expect_writers 'a build with --cache=local:<dir> writes no cache' 0
    fi

    run sh tools/build --cache=local-write:"$work/cache" frankenphp-dev qa
    if expect_run 'a build with --cache=local-write:<dir> hands BuildKit two definitions'; then
        expect_caches 'a build with --cache=local-write:<dir> writes the directory of each scope it names' \
            frankenphp-dev cache-to "local:$work/cache/frankenphp-dev:max"
        expect_caches 'a build with --cache=local-write:<dir> writes the directory of its service with mode=max' \
            qa cache-to "local:$work/cache/qa:max"
    fi

    for cache in gha-read local: local-write:; do
        run sh tools/build --cache="$cache" qa
        if [ "$status" -eq 2 ] && [ -z "$output" ]; then
            ok "tools/build refuses --cache=$cache"
        else
            fail "tools/build accepts --cache=$cache (exit $status)"
        fi
    done

    run sh tools/build --target=prod web identity audit notification
    if expect_run 'a prod build without a registry hands BuildKit two definitions'; then
        for app in web identity audit notification; do
            expect_outputs "the prod image of $app has one output, the local image store" "$app" docker
            expect_contexts "the prod image of $app takes the base images from the local image store" \
                "$app" "base-dev=$dev,base-prod=$prod"
        done
    fi

    run sh tools/build --target=prod --cache=gha identity-worker
    if expect_run 'a prod build of a Temporal worker hands BuildKit two definitions'; then
        expect_calls 'the files of the worker are built with the base images by the first bake call' 1 \
            frankenphp-dev frankenphp-prod frankenphp-worker
        expect_value 'the prod image of a worker is the target worker of its service' identity-worker target worker
        expect_contexts 'the prod image of a worker takes its base images from the local image store' identity-worker \
            "base-dev=$dev,base-prod=$prod,base-worker=docker-image://$project-frankenphp-worker"
        expect_list 'the prod image of a worker is tagged <project>-<service>-worker-prod' \
            identity-worker tags "\"$project-identity-worker-prod\""
        expect_caches 'the prod image of a worker reads the scope of the prod image of its service' \
            identity-worker cache-from gha:identity-prod
    fi

    run sh tools/build --target=prod qa
    if [ "$status" -eq 2 ] && [ -z "$output" ]; then
        ok 'tools/build --target=prod refuses a service outside apps/'
    else
        fail "tools/build --target=prod accepts qa (exit $status)"
    fi

    rm -rf "$work"
    [ "$failures" -eq 0 ] || { echo "$failures check(s) of tools/build failed" >&2; exit 1; }
}

main "$@"
