#!/bin/sh
# Checks the QA toolchain against tests/qa/fixtures; `make test-qa` runs it in the qa container.

set -u

root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
fixtures="$root/tests/qa/fixtures"
work="$root/var/qa/test-qa"
failures=0

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }

name() { printf '%s' "${1#"$root"/}"; }

run() {
    output=$("$root/tools/qa" "$1" "$2" 2>&1)
    status=$?
}

show_output() { printf '%s\n' "$output" | sed 's/^/      /'; }

expect_pass() {
    run "$1" "$2"
    if [ "$status" -eq 0 ]; then
        ok "$1 passes on $(name "$2")"
    else
        fail "$1 fails on $(name "$2")"
        show_output
    fi
}

# expect_fail <step> <project> <text>...: the step fails and its output contains every text.
expect_fail() {
    step=$1
    project=$2
    shift 2
    run "$step" "$project"
    if [ "$status" -eq 0 ]; then
        fail "$step passes on $(name "$project")"
        show_output
        return
    fi
    ok "$step fails on $(name "$project")"
    missing=0
    for text in "$@"; do
        if printf '%s\n' "$output" | grep -qF -- "$text"; then
            ok "  reports $text"
        else
            fail "  does not report $text"
            missing=1
        fi
    done
    [ "$missing" -eq 0 ] || show_output
}

# Deptrac reports no violation when no class matches a layer, so the valid app must have allowed dependencies.
expect_classified() {
    run deptrac "$1"
    allowed=$(printf '%s\n' "$output" | sed -n 's/^ *Allowed *\([0-9][0-9]*\).*/\1/p')
    if [ "${allowed:-0}" -gt 0 ]; then
        ok "deptrac assigns layers in $(name "$1") ($allowed allowed dependencies)"
    else
        fail "deptrac assigns no layers in $(name "$1")"
        show_output
    fi
}

check_valid() {
    echo '== Valid app and package'
    expect_pass qa "$fixtures/valid/apps/demo"
    expect_pass qa "$fixtures/valid/packages/platform-sample"
    expect_classified "$fixtures/valid/apps/demo"
}

check_deptrac() {
    echo '== Deptrac layer rules'
    expect_pass deptrac "$fixtures/deptrac-domain-allowed-vendor/apps/demo"
    expect_fail deptrac "$fixtures/deptrac-layer-direction/apps/demo" \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on Fixture\Demo\Garden\Infrastructure\Persistence\DoctrinePlantRepository' \
        'Fixture\Demo\Garden\Application\Command\PlantCommandHandler must not depend on Fixture\Demo\Garden\Infrastructure\Persistence\DoctrinePlantRepository'
    expect_fail deptrac "$fixtures/deptrac-domain-vendor/apps/demo" \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on Symfony\Component\HttpFoundation\Request' \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on Doctrine\DBAL\Connection'
    expect_fail deptrac "$fixtures/deptrac-module-boundary/apps/demo" \
        'Fixture\Demo\Ordering\Domain\Entity\Order must not depend on Fixture\Demo\Catalog\Application\Query\FindProductQuery' \
        'Fixture\Demo\Ordering\Application\Command\PlaceOrderCommandHandler must not depend on Fixture\Demo\Catalog\Domain\Entity\Product' \
        'Fixture\Demo\Ordering\Infrastructure\CatalogClient must not depend on Fixture\Demo\Catalog\Application\Query\FindProductQueryHandler'
    expect_fail deptrac "$fixtures/deptrac-entity-in-platform/packages/platform-leaky" \
        'Fixture\Platform\Leaky\Entity\Plant must not depend on Doctrine\ORM\Mapping\Entity'
    expect_fail deptrac "$fixtures/deptrac-domain-in-platform/packages/platform-leaky" \
        'Fixture\Platform\Leaky\Domain\PlantName must not depend on Symfony\Component\String\UnicodeString' \
        'Fixture\Platform\Leaky\Naming\Namer must not depend on Fixture\Platform\Leaky\Domain\PlantName'
    expect_fail deptrac "$fixtures/deptrac-platform-uses-app/packages/platform-leaky" \
        'Fixture\Platform\Leaky\Garden\PlantCounter must not depend on Fixture\Demo\Garden\Domain\Entity\Plant'
}

check_architecture_tests() {
    echo '== PHPat architecture tests'
    expect_fail stan "$fixtures/phpat-violation/apps/demo" \
        'src/Garden/Domain/Entity/Plant.php' \
        'phpat.testDomainClassesAreFinal'
}

check_fix() {
    echo '== Lint and fix'
    project="$work/lint/apps/demo"
    rm -rf "$work"
    mkdir -p "$project"
    cp -R "$fixtures/lint/apps/demo/composer.json" "$fixtures/lint/apps/demo/rector.php" \
        "$fixtures/lint/apps/demo/src" "$project/"
    expect_fail lint "$project" \
        'ClassPropertyAssignToConstructorPromotionRector' \
        "$project/src/Garden/Domain/Entity/Seed.php"
    expect_pass fix "$project"
    expect_pass lint "$project"
    if grep -qF 'private string $name' "$project/src/Garden/Domain/Entity/Plant.php" \
        && ! grep -qF '$this->name = $name' "$project/src/Garden/Domain/Entity/Plant.php"; then
        ok 'fix applied the Rector change'
    else
        fail 'fix did not apply the Rector change'
    fi
}

main() {
    check_valid
    check_deptrac
    check_architecture_tests
    check_fix

    if [ "$failures" -gt 0 ]; then
        echo "== $failures check(s) failed"
        exit 1
    fi
    echo '== all checks passed'
}

main "$@"
