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

# Deptrac reports no violations when no class is in any layer.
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
    export QA_SUITE=integration
    expect_pass test "$fixtures/valid/apps/demo"
    unset QA_SUITE
}

check_qa() {
    echo '== qa runs every step'
    expect_fail qa "$fixtures/qa-stan-fails/apps/demo" \
        '== Deptrac: ' \
        '== Translations: no project has translations' \
        '== PHPUnit: '
    if printf '%s\n' "$output" | grep -qx '== qa failed: stan'; then
        ok '  reports stan as the only failed step'
    else
        fail '  does not report stan as the only failed step'
        show_output
    fi
}

check_deptrac() {
    echo '== Deptrac layer rules'
    expect_pass deptrac "$fixtures/deptrac-domain-allowed-vendor/apps/demo"
    expect_pass deptrac "$fixtures/deptrac-platform-orm-filter/packages/platform-tenancy"
    expect_fail deptrac "$fixtures/deptrac-layer-direction/apps/demo" \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on Fixture\Demo\Garden\Infrastructure\Persistence\DoctrinePlantRepository' \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on Fixture\Demo\Garden\Infrastructure\Persistence\plant_table()' \
        'Fixture\Demo\Garden\Application\Command\PlantCommandHandler must not depend on Fixture\Demo\Garden\Infrastructure\Persistence\DoctrinePlantRepository'
    expect_fail deptrac "$fixtures/deptrac-domain-vendor/apps/demo" \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on Symfony\Component\HttpFoundation\Request' \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on Doctrine\DBAL\Connection' \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on PDO' \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on RedisSentinel' \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on GardenManager\Platform\Api\Http\Problem' \
        'Fixture\Demo\Garden\Domain\Entity\Plant must not depend on GardenManager\Platform\Tenancy\TenantContext'
    expect_fail deptrac "$fixtures/deptrac-stray-module-dir/apps/demo" \
        'A module holds only Domain, Application, Infrastructure' \
        'src/Garden/Presentation' \
        'src/Garden/Infrastucture' \
        'src/Garden/GardenModule.php'
    expect_fail deptrac "$fixtures/deptrac-module-boundary/apps/demo" \
        'Fixture\Demo\Ordering\Domain\Entity\Order must not depend on Fixture\Demo\Catalog\Application\Query\FindProductQuery' \
        'Fixture\Demo\Ordering\Application\Command\PlaceOrderCommandHandler must not depend on Fixture\Demo\Catalog\Domain\Entity\Product' \
        'Fixture\Demo\Ordering\Infrastructure\CatalogClient must not depend on Fixture\Demo\Catalog\Application\Query\FindProductQueryHandler'
    expect_fail deptrac "$fixtures/deptrac-entity-in-platform/packages/platform-leaky" \
        'Fixture\Platform\Leaky\Entity\Plant must not depend on Doctrine\ORM\Mapping\Entity'
    expect_fail deptrac "$fixtures/deptrac-domain-in-platform/packages/platform-leaky" \
        'A package has no Domain directory' \
        'src/Domain'
    expect_fail deptrac "$fixtures/deptrac-platform-uses-app/packages/platform-leaky" \
        'Fixture\Platform\Leaky\Garden\PlantCounter must not depend on Fixture\Demo\Garden\Domain\Entity\Plant'
}

check_stan() {
    echo '== PHPStan'
    expect_pass stan "$fixtures/worker-state/pass"
    expect_fail stan "$fixtures/worker-state/fail" \
        'Memoized.php' 'History.php' 'StaticProperty.php' 'PlantCommandHandler' 'workerState.property' \
        'AliasWrite.php' 'TraitService' 'InstanceStatic.php' 'AliasStatic.php' 'ClassStringStatic.php' \
        'BlankReason.php' 'UnknownReason.php' 'workerState.reason' \
        'MemoizedSetting.php' 'workerState.localStatic'
    expect_pass stan "$fixtures/worker-exit/pass"
    expect_fail stan "$fixtures/worker-exit/fail" \
        'index.php' 'ExitInMethod.php' 'ExitCallable.php' 'DieInClosure.php' 'DumpAndDie.php' \
        'workerExit.exit'
    expect_pass stan "$fixtures/kafka-consumer-close/pass"
    expect_fail stan "$fixtures/kafka-consumer-close/fail" \
        'ClosedConsumer.php' 'NullsafeClose.php' 'ShutdownClose.php' 'DynamicClose.php' 'CallableArrayClose.php' \
        'rdkafka.consumerClose'
    expect_pass stan "$fixtures/authorization-write/pass"
    expect_fail stan "$fixtures/authorization-write/fail" \
        'StoreWrite.php' 'ClientWrite.php' 'DynamicWrite.php' 'CallableWrite.php' 'CallableArrayWrite.php' 'EitherWrite.php' \
        'authz.write'
    expect_pass stan "$fixtures/workflow-start/pass"
    expect_fail stan "$fixtures/workflow-start/fail" \
        'StartsInController.php' 'StartsInCommandHandler.php' 'StartsThroughTheStarter.php' \
        'phpat.testOnlyTheStarterCallsTemporal'
    expect_pass stan "$fixtures/workflow-payload/pass"
    expect_fail stan "$fixtures/workflow-payload/fail" \
        'EmailInput.php' '$email' 'OpenInput.php' 'LeakingContract.php' '$contracted' \
        'LeakingSteps.php' '$address' '$plantIds' '$input' 'LeakingSteps::nameOf()' \
        'LeakingWorkflow.php' 'LeakingWorkflow::run()' '$signalled' 'LeakingWorkflow::weight()' '$updated' \
        'LocalSteps.php' 'WiderSteps.php' 'RegisteredHandlers.php' 'registerSignal()' 'registerDynamicUpdate()' \
        'workflowPayload.type' 'workflowPayload.class' 'workflowPayload.handler'
    expect_fail stan "$fixtures/phpat-violation/apps/demo" \
        'src/Garden/Domain/Entity/Plant.php' \
        'phpat.testDomainClassesAreFinal'
    expect_fail stan "$fixtures/phpstan-ignore-errors/apps/demo" \
        'ignoreErrors and baselines are not allowed'
    expect_fail stan "$fixtures/phpstan-lowered-level/apps/demo" \
        'The PHPStan level must stay at max'
    expect_fail stan "$fixtures/phpat-built-in-classes/apps/demo" \
        'phpat.ignore_built_in_classes must stay false'
}

check_lint_translations() {
    echo '== Translations'
    expect_fail lint-translations "$fixtures/lint-translations/apps/demo" \
        '== Translations: tests/qa/fixtures/lint-translations/apps/demo' \
        'lint:translations in the test environment' \
        'templates/page.html.twig:3: hard-coded text "Watering starts at dawn."'
}

check_shellcheck() {
    echo '== ShellCheck'
    expect_fail lint "$fixtures/shellcheck-violation/apps/demo" \
        'bin/setup.sh line 4' \
        'SC2086' \
        'bin/run line 4' \
        'SC2034'
}

check_composer_audit() {
    echo '== Composer audit'
    expect_pass composer-audit "$fixtures/composer-audit/pass"
    expect 'composer-audit reports the abandoned package' reports 'fixture/abandoned'
    expect_fail composer-audit "$fixtures/composer-audit/fail" \
        '== Composer audit: tests/qa/fixtures/composer-audit/fail' \
        'twig/twig' \
        'CVE-2026-156287'
}

check_fix() {
    echo '== Lint and fix'
    project="$work/lint/apps/demo"
    rm -rf "$work"
    mkdir -p "$project"
    for file in composer.json composer.lock rector.php src; do
        cp -R "$fixtures/lint/apps/demo/$file" "$project/"
    done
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

# reports <text>: the output of the last step contains the text.
reports() { printf '%s\n' "$output" | grep -qF -- "$1"; }

# expect <description> <command> [argument ...]: the command succeeds.
expect() {
    description=$1
    shift
    if "$@"; then ok "$description"; else fail "$description"; fi
}

# edit_json <file> <statements>: runs the PHP statements on $json, the decoded file, and writes it back.
edit_json() {
    php -r '$json = json_decode(file_get_contents($argv[1]));'"$2"'
        file_put_contents($argv[1], json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");' "$1"
}

newer() { [ -n "$(find "$1" -newer "$2")" ]; }

check_install() {
    echo '== Install of path packages'
    fixture="$fixtures/install-path-package"
    project="$work/install/apps/demo"
    lock="$project/composer.lock"
    installed="$project/vendor/composer/installed.json"
    autoload="$project/vendor/composer/autoload_files.php"
    rm -rf "$work/install"
    mkdir -p "$work/install"
    cp -R "$fixture/." "$work/install/"

    expect_pass install "$project"
    expect 'install loads the files of the path package' grep -qsF 'platform-sample/src/register.php' "$autoload"

    # A vendor/ written after composer.lock, from before the package declared its files.
    edit_json "$installed" 'unset($json->packages[0]->autoload->files);'
    rm "$autoload"
    touch -t 200001010000 "$lock"
    expect_pass install "$project"
    expect 'install refreshes a path package whose locked metadata changed' \
        grep -qsF 'platform-sample/src/register.php' "$autoload"

    # composer install writes the autoloader on every run.
    rm -f "$autoload"
    expect_pass install "$project"
    expect 'install runs no composer install when the path packages are unchanged' test ! -e "$autoload"

    edit_json "$lock" '$json->packages[0]->require->{"ext-gm-missing"} = "*";'
    touch -t 200001010000 "$lock"
    expect_fail install "$project" 'ext-gm-missing'
    expect 'install drops a path package whose locked requirements changed' \
        test -z "$(grep -F '"fixture/platform-sample"' "$installed")"
    expect 'a failed install leaves composer.lock newer than installed.json' newer "$lock" "$installed"
    cp "$fixture/apps/demo/composer.lock" "$lock"
    expect_pass install "$project"
    expect 'the next install installs the path package again' grep -qsF '"fixture/platform-sample"' "$installed"
}

main() {
    check_valid
    check_qa
    check_deptrac
    check_stan
    check_lint_translations
    check_shellcheck
    check_composer_audit
    check_fix
    check_install

    if [ "$failures" -gt 0 ]; then
        echo "== $failures check(s) failed"
        exit 1
    fi
    echo '== all checks passed'
}

main "$@"
