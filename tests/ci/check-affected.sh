#!/bin/sh
# Checks tools/affected against the project tree in tests/ci/fixtures; `make test-ci` runs it on the host.

set -u

root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
fixtures="$root/tests/ci/fixtures"
failures=0
CHECKS='cross-cutting test-images test-build-cache test-edge test-new-service test-qa test-infra test-kafka test-relay test-consumer test-identity-events test-audit-consumer test-audit-partitions test-notification test-events test-login test-obs test-conformance test-assets test-e2e test-isolation test-rls test-chart test-databases fga-test test-authz test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
ALL_PROJECTS='apps/audit apps/identity apps/notification apps/web packages/platform-api packages/platform-audit packages/platform-cqrs packages/platform-messaging packages/platform-observability packages/platform-security packages/platform-unused tools'

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
indent() { sed 's/^/      /'; }

# The output tools/affected gives for these projects, in its order, and these checks enabled.
expected_output() {
    printf 'projects=['
    separator=''
    for project in $1; do
        case $project in
            apps/*) kind=app ;;
            packages/*) kind=package ;;
            *) kind=tools ;;
        esac
        printf '%s{"path":"%s","kind":"%s","name":"%s"}' "$separator" "$project" "$kind" "${project##*/}"
        separator=','
    done
    printf ']\n'
    for check in $CHECKS; do
        case " $2 " in
            *" $check "*) printf '%s=true\n' "$check" ;;
            *) printf '%s=false\n' "$check" ;;
        esac
    done
}

# expect <description> <changed paths, one per line> <projects> <checks>
expect() {
    output=$(cd "$fixtures" && printf '%s\n' "$2" | sh "$root/tools/affected" - 2>&1)
    expected=$(expected_output "$3" "$4")
    if [ "$output" = "$expected" ]; then
        ok "$1"
    else
        fail "$1"
        echo '    expected:'
        printf '%s\n' "$expected" | indent
        echo '    got:'
        printf '%s\n' "$output" | indent
    fi
}

check_projects() {
    echo '== Projects'
    expect 'a change in audit runs audit, the audit consumer and partitions checks, the guard, which runs its partition job, the conformance check and the browser suite' \
        'apps/audit/src/Log/Domain/Entry.php' \
        'apps/audit' 'cross-cutting test-isolation test-rls test-audit-consumer test-audit-partitions test-conformance test-e2e test-temporal test-tenant-lifecycle'
    expect 'the firewall of audit runs the conformance check, which switches audit between the providers' \
        'apps/audit/config/packages/security.yaml' \
        'apps/audit' 'cross-cutting test-isolation test-rls test-audit-consumer test-audit-partitions test-conformance test-e2e test-temporal test-tenant-lifecycle'
    expect 'a change in notification runs notification, its check, and the identity events check and the browser suite, which send an invitation' \
        'apps/notification/templates/email/invitation.html.twig' \
        'apps/notification' 'cross-cutting test-isolation test-notification test-identity-events test-e2e'
    expect 'a change in identity runs identity and the login, conformance and new-service checks' \
        'apps/identity/src/Tenancy/Domain/Tenant.php' \
        'apps/identity' 'cross-cutting test-isolation test-new-service test-login test-obs test-conformance test-e2e test-identity-events test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'a change in two apps runs both, and web the login, conformance and assets checks' \
        'apps/web/config/services.yaml
apps/identity/composer.lock' \
        'apps/identity apps/web' 'cross-cutting test-isolation test-new-service test-login test-obs test-conformance test-e2e test-assets test-identity-events test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'a template of web runs web and the assets check' \
        'apps/web/templates/components/ui/Button.html.twig' \
        'apps/web' 'cross-cutting test-isolation test-login test-obs test-conformance test-e2e test-assets'
    expect 'a package runs itself and the apps that require it, and the login and conformance checks when identity is one' \
        'packages/platform-cqrs/src/CommandBus.php' \
        'apps/identity packages/platform-cqrs' 'cross-cutting test-isolation test-new-service test-login test-obs test-conformance test-e2e test-identity-events test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'a package runs its dependents through other packages, the login, conformance and assets checks when web is one and the audit consumer and partitions checks when audit is one' \
        'packages/platform-api/src/Problem.php' \
        'apps/audit apps/identity apps/web packages/platform-api packages/platform-cqrs packages/platform-security' 'cross-cutting test-isolation test-new-service test-login test-obs test-conformance test-e2e test-assets test-identity-events test-audit-consumer test-audit-partitions test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'a package web and identity require runs both and the login, conformance and assets checks' \
        'packages/platform-security/src/PrincipalIdFactory.php' \
        'apps/identity apps/web packages/platform-security' 'cross-cutting test-isolation test-new-service test-login test-obs test-conformance test-e2e test-assets test-identity-events test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'a package nobody requires runs itself' \
        'packages/platform-unused/composer.json' \
        'packages/platform-unused' 'cross-cutting test-isolation test-new-service'
    expect 'a removed package runs every project' \
        'packages/platform-gone/composer.json' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-new-service'
    expect 'an app directory without a composer.json runs no project' \
        'apps/empty/.gitkeep' \
        '' 'cross-cutting test-isolation'
    expect 'an event contract runs every app, the contract check, the outbox tests of the generated service, the relay and consumer checks and the browser suite' \
        'contracts/events/tenant-created.json' \
        'apps/audit apps/identity apps/notification apps/web' 'cross-cutting test-isolation test-new-service test-events test-relay test-consumer test-identity-events test-audit-consumer test-notification test-e2e test-workflow-start test-tenant-provisioning test-tenant-lifecycle'
    expect 'the event check runs itself' \
        'tests/events/check.sh' \
        '' 'cross-cutting test-isolation test-events'
    expect 'a package that only audit requires runs audit, the audit consumer, partitions and conformance checks and the browser suite' \
        'packages/platform-audit/src/AuditListener.php' \
        'apps/audit packages/platform-audit' 'cross-cutting test-isolation test-new-service test-audit-consumer test-audit-partitions test-conformance test-e2e test-temporal test-tenant-lifecycle'
    expect 'the messaging package runs itself, notification, the outbox tests of the generated service, the event, relay, consumer, notification and identity events checks and the browser suite' \
        'packages/platform-messaging/src/Relay/Relay.php' \
        'apps/notification packages/platform-messaging' 'cross-cutting test-isolation test-new-service test-events test-relay test-consumer test-notification test-identity-events test-e2e'
    expect 'a package the messaging package requires runs both, notification, the relay, consumer, notification and identity events checks and the browser suite' \
        'packages/platform-observability/src/OpenTelemetry/Telemetry.php' \
        'apps/notification packages/platform-messaging packages/platform-observability' 'cross-cutting test-isolation test-new-service test-relay test-consumer test-notification test-identity-events test-e2e'
}

check_shared() {
    echo '== Shared paths'
    expect 'the FrankenPHP base images run every project and the image checks' \
        'docker/frankenphp/Dockerfile' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-images test-edge test-new-service test-qa test-infra test-login test-obs test-conformance test-e2e test-assets test-rls test-relay test-consumer test-identity-events test-audit-consumer test-notification test-audit-partitions test-build-cache test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'compose.yaml runs every project and the image checks' \
        'compose.yaml' \
        "$ALL_PROJECTS" "$CHECKS"
    expect 'the Kafka catalog runs the app checks, the outbox tests of the generated service, the broker, the relay and consumer checks, the browser suite and the chart, whose topics it renders' \
        'contracts/events/topics.csv' \
        'apps/audit apps/identity apps/notification apps/web' 'cross-cutting test-isolation test-new-service test-kafka test-events test-relay test-consumer test-identity-events test-audit-consumer test-notification test-e2e test-chart test-workflow-start test-tenant-provisioning test-tenant-lifecycle'
    expect 'the topic tool, which kafka-init runs, runs the broker, the relay and consumer checks and the browser suite' \
        'docker/kafka/topics.sh' \
        '' 'cross-cutting test-isolation test-kafka test-relay test-consumer test-identity-events test-audit-consumer test-notification test-e2e test-workflow-start test-tenant-provisioning test-tenant-lifecycle'
    expect 'the relay check runs itself' \
        'tests/relay/check.sh
tests/relay/compose.yaml' \
        '' 'cross-cutting test-isolation test-relay'
    expect 'the consumer check runs itself' \
        'tests/consumer/check.sh
tests/consumer/check.php
tests/consumer/compose.yaml' \
        '' 'cross-cutting test-isolation test-consumer'
    expect 'the identity events check runs itself' \
        'tests/identity-events/check.sh
tests/identity-events/check.php
tests/identity-events/compose.yaml' \
        '' 'cross-cutting test-isolation test-identity-events'
    expect 'the audit consumer check runs itself' \
        'tests/audit-consumer/check.sh
tests/audit-consumer/check.php
tests/audit-consumer/compose.yaml' \
        '' 'cross-cutting test-isolation test-audit-consumer'
    expect 'the audit partitions check runs itself' \
        'tests/audit-partitions/check.sh
tests/audit-partitions/check.php
tests/audit-partitions/compose.yaml' \
        '' 'cross-cutting test-isolation test-audit-partitions'
    expect 'the notification check runs itself' \
        'tests/notification/check.sh
tests/notification/check.php
tests/notification/compose.yaml' \
        '' 'cross-cutting test-isolation test-notification'
    expect 'an alert rule runs the checks that evaluate the rules and the chart, which ships them' \
        'docker/vmalert/rules/outbox.yaml' \
        '' 'cross-cutting test-isolation test-relay test-consumer test-audit-partitions test-obs test-chart test-workflow-start'
    expect 'a unit test of the alerts runs the checks that run the unit tests and evaluate the rules' \
        'docker/vmalert/tests/consumer.yaml' \
        '' 'cross-cutting test-isolation test-relay test-consumer test-audit-partitions test-obs test-workflow-start'
    expect 'the Kafka check runs itself' \
        'tests/kafka/check.sh' \
        '' 'cross-cutting test-isolation test-kafka'
    expect 'the authorization model runs the model tests, the OpenFGA check, identity and audit and the new-service check, whose tests read its JSON, and the checks whose flows ask it' \
        'contracts/authz/identity.fga
contracts/authz/fga.mod' \
        'apps/audit apps/identity' 'cross-cutting test-isolation test-new-service fga-test test-authz test-tenant-provisioning test-tenant-lifecycle test-identity-events test-obs test-conformance test-e2e test-databases'
    expect 'the JSON of the model runs the model tests, which hold it against the DSL, identity and audit and the checks whose flows ask the model' \
        'contracts/authz/model.json' \
        'apps/audit apps/identity' 'cross-cutting test-isolation test-new-service fga-test test-authz test-tenant-provisioning test-tenant-lifecycle test-identity-events test-obs test-conformance test-e2e test-databases'
    expect 'a model test runs the model tests, the OpenFGA check, identity and audit and the checks whose flows ask the model' \
        'contracts/authz/audit.fga.yaml' \
        'apps/audit apps/identity' 'cross-cutting test-isolation test-new-service fga-test test-authz test-tenant-provisioning test-tenant-lifecycle test-identity-events test-obs test-conformance test-e2e test-databases'
    expect 'the fga image and its scripts run the model tests, the OpenFGA check and the checks whose flows ask the model they apply' \
        'docker/openfga/Dockerfile
docker/openfga/mutants.jq' \
        '' 'cross-cutting test-isolation test-new-service fga-test test-authz test-tenant-provisioning test-tenant-lifecycle test-identity-events test-obs test-conformance test-e2e test-databases'
    expect 'the bootstrap of a cell runs the database check, which installs the chart with its image' \
        'docker/cell-bootstrap/store.sh' \
        '' 'cross-cutting test-isolation test-databases'
    expect 'so does the script that creates the namespace of Temporal, with the checks of development that run it' \
        'docker/temporal/namespace.sh' \
        '' 'cross-cutting test-isolation test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-identity-events test-obs test-conformance test-e2e test-new-service test-databases'
    expect 'the client of OpenFGA runs the database check, the only one whose OpenFGA asks for a key' \
        'packages/platform-authz/src/OpenFgaClient.php' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-new-service test-databases'
    expect 'the guard of the authz profile runs the checks of make doctor and make up' \
        'docker/require-authz.sh' \
        '' 'cross-cutting test-isolation test-edge test-new-service'
    expect 'the OpenFGA check runs itself' \
        'tests/authz/check.sh' \
        '' 'cross-cutting test-isolation test-authz'
    expect 'the Temporal check runs itself' \
        'tests/temporal/check.sh' \
        '' 'cross-cutting test-isolation test-temporal'
    expect 'the scripts of the temporal profile run every check whose tenants a workflow provisions' \
        'docker/temporal/worker.sh' \
        '' 'cross-cutting test-isolation test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-identity-events test-obs test-conformance test-e2e test-new-service'
    expect 'the workflow start check runs itself' \
        'tests/workflow-start/check.sh' \
        '' 'cross-cutting test-isolation test-workflow-start'
    expect 'the tenant provisioning check runs itself' \
        'tests/tenant-provisioning/check.sh' \
        '' 'cross-cutting test-isolation test-tenant-provisioning'
    expect 'the script of the tenant provisioning check runs the lifecycle check, which looks with it' \
        'tests/tenant-provisioning/check.php' \
        '' 'cross-cutting test-isolation test-tenant-provisioning test-tenant-lifecycle'
    expect 'the tenant lifecycle check runs itself' \
        'tests/tenant-lifecycle/check.sh' \
        '' 'cross-cutting test-isolation test-tenant-lifecycle'
    expect 'a recorded history runs the replay check and no app' \
        'contracts/temporal/identity/tenant-provisioning/completed.json' \
        '' 'cross-cutting test-isolation test-workflow-replay'
    expect 'a service whose worker is removed runs the replay check, whose histories it may leave behind' \
        'apps/notification/.rr.yaml' \
        'apps/notification' 'cross-cutting test-isolation test-notification test-identity-events test-e2e test-workflow-replay test-databases'
    expect 'the replay check runs itself' \
        'tests/workflow-replay/check.sh' \
        '' 'cross-cutting test-isolation test-workflow-replay'
    expect 'what records a history runs the tenant provisioning check, which records its runs' \
        'tools/record-history
tests/workflow-replay/histories.php' \
        'tools' 'cross-cutting test-isolation test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'the guard of the temporal profile runs the check of make doctor' \
        'docker/require-temporal.sh' \
        '' 'cross-cutting test-isolation test-edge'
    expect 'the Kafka client probe stays manual' \
        'tests/kafka-client/produce.php' \
        '' 'cross-cutting test-isolation'
    expect 'the OpenFGA benchmark stays manual' \
        'tests/authz-bench/bench.sh
tests/authz-bench/public/index.php' \
        '' 'cross-cutting test-isolation'
    expect 'the throwaway cluster of the Istio spike stays manual' \
        'tests/istio-ambient/run.sh
tests/istio-ambient/cilium/values.yaml' \
        '' 'cross-cutting test-isolation'
    expect 'the Makefile runs everything' \
        'Makefile' \
        "$ALL_PROJECTS" "$CHECKS"
    expect 'a base configuration runs every project, the QA toolchain check and the end-to-end suite, which checks tests/e2e' \
        'deptrac.base.php' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-qa test-e2e'
    expect 'the ShellCheck settings run every project, the QA toolchain check and the end-to-end suite' \
        '.shellcheckrc' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-qa test-e2e'
    expect 'tools/qa runs every project, the QA toolchain, the template and the end-to-end suite' \
        'tools/qa' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-qa test-new-service test-e2e test-rls'
    expect 'a QA tool runs every project, the QA toolchain check and the end-to-end suite' \
        'tools/phpstan/composer.lock' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-qa test-e2e'
    expect 'the qa image runs every project, the QA toolchain check and the end-to-end suite' \
        'docker/qa/Dockerfile' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-qa test-e2e test-rls test-build-cache'
    expect 'tools/build runs the tools, every app and the image checks' \
        'tools/build' \
        'apps/audit apps/identity apps/notification apps/web tools' 'cross-cutting test-isolation test-images test-new-service test-login test-obs test-conformance test-e2e test-assets test-rls test-build-cache test-databases test-temporal'
    expect 'the workflow runs everything' \
        '.github/workflows/ci.yaml' \
        "$ALL_PROJECTS" "$CHECKS"
    expect 'a path no rule names runs everything' \
        'tests/unknown/tenants.spec' \
        "$ALL_PROJECTS" "$CHECKS"
}

check_checks() {
    echo '== Checks'
    expect 'a migration of a service other than identity runs the schema guard and the databases of the chart' \
        'apps/audit/migrations/Version20261214000000.php' \
        'apps/audit' 'cross-cutting test-isolation test-rls test-audit-consumer test-audit-partitions test-conformance test-e2e test-databases test-temporal test-tenant-lifecycle'
    expect 'a migration in a new app runs the guard before the app is known' \
        'apps/next/migrations/Version20261214000000.php' \
        '' 'cross-cutting test-isolation test-rls'
    expect 'the migration rule takes precedence over the Markdown exclusion' \
        'apps/audit/migrations/README.md' \
        'apps/audit' 'cross-cutting test-isolation test-rls test-audit-consumer test-audit-partitions test-conformance test-e2e test-databases test-temporal test-tenant-lifecycle'
    expect 'Doctrine migration configuration runs the guard' \
        'apps/audit/config/packages/doctrine_migrations.yaml' \
        'apps/audit' 'cross-cutting test-isolation test-rls test-audit-consumer test-audit-partitions test-conformance test-e2e test-temporal test-tenant-lifecycle'
    expect 'the app Compose file runs the guard and the OpenFGA check, which reads the environment it gives' \
        'apps/audit/compose.yaml' \
        'apps/audit' 'cross-cutting test-isolation test-rls test-audit-consumer test-audit-partitions test-conformance test-e2e test-authz test-build-cache test-edge test-temporal test-tenant-lifecycle'
    expect 'the Compose file of identity runs the OpenFGA check, which reads the environment it gives' \
        'apps/identity/compose.yaml' \
        'apps/identity' 'cross-cutting test-isolation test-new-service test-rls test-login test-obs test-conformance test-e2e test-identity-events test-authz test-build-cache test-chart test-edge test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'the Compose file of notification runs no OpenFGA check' \
        'apps/notification/compose.yaml' \
        'apps/notification' 'cross-cutting test-isolation test-rls test-notification test-identity-events test-build-cache test-e2e test-edge'
    expect 'the Compose file of web runs no OpenFGA check, but the chart check, which requests its routes' \
        'apps/web/compose.yaml' \
        'apps/web' 'cross-cutting test-isolation test-rls test-login test-obs test-conformance test-e2e test-assets test-build-cache test-chart test-edge'
    expect 'the Symfony .env of web runs the chart check, which compares its rate limits' \
        'apps/web/.env' \
        'apps/web' 'cross-cutting test-isolation test-login test-obs test-conformance test-e2e test-assets test-chart'
    expect 'the Symfony .env of identity runs the chart check, which compares its rate limits' \
        'apps/identity/.env' \
        'apps/identity' 'cross-cutting test-isolation test-new-service test-login test-obs test-conformance test-e2e test-identity-events test-chart test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'the RoadRunner configuration of a worker runs the chart check, whose probes ask its status address' \
        'apps/audit/.rr.yaml' \
        'apps/audit' 'cross-cutting test-isolation test-audit-consumer test-audit-partitions test-conformance test-e2e test-chart test-temporal test-tenant-lifecycle test-workflow-replay test-databases'
    expect 'the environment defaults run every project and check' \
        '.env.dist' \
        "$ALL_PROJECTS" "$CHECKS"
    expect 'an identity exception runs the schema guard' \
        'apps/identity/config/tenant-schema.json' \
        'apps/identity' 'cross-cutting test-isolation test-new-service test-rls test-login test-obs test-conformance test-e2e test-identity-events test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'a migration of the template runs the guard and checks the generated service' \
        'templates/service/migrations/Version20261214000000.php' \
        '' 'cross-cutting test-isolation test-rls test-new-service'
    expect 'the catalog query runs the guard' \
        'packages/platform-persistence/src/Schema/tenant-schema.sql' \
        "$ALL_PROJECTS" 'cross-cutting test-isolation test-rls test-new-service'
    expect 'the schema guard runner runs the guard' \
        'tests/rls/check.sh' \
        '' 'cross-cutting test-isolation test-rls'
    expect 'the isolation suite runs only itself, which every change but documentation runs' \
        'tests/isolation/k6/isolation.js' \
        '' 'cross-cutting test-isolation'
    expect 'Traefik runs the edge check only' \
        'docker/traefik/check-edge.sh' \
        '' 'cross-cutting test-isolation test-edge'
    expect 'the limit of a client runs the edge check, the chart, whose values repeat it, and every check that goes through Traefik' \
        'docker/traefik/dynamic/client-limit.yaml' \
        '' 'cross-cutting test-isolation test-edge test-chart test-new-service test-identity-events test-login test-obs test-conformance test-e2e'
    expect 'the routers of the template run the edge check and the new-service check' \
        'templates/service/compose.yaml' \
        '' 'cross-cutting test-isolation test-edge test-new-service'
    expect 'a doctor script runs the edge check only' \
        'docker/check-doctor.sh' \
        '' 'cross-cutting test-isolation test-edge'
    expect 'mkcert runs the edge check only' \
        'docker/mkcert/Dockerfile' \
        '' 'cross-cutting test-isolation test-edge'
    expect 'the template runs the new-service check only' \
        'templates/service/src/Kernel.php' \
        '' 'cross-cutting test-isolation test-new-service'
    expect 'the new-service check runs itself' \
        'tests/template/check-new-service.sh' \
        '' 'cross-cutting test-isolation test-new-service'
    expect 'the generator runs the tools and the new-service check' \
        'tools/new-service' \
        'tools' 'cross-cutting test-isolation test-new-service'
    expect 'PostgreSQL runs the infrastructure, new-service, relay, consumer, audit partitions and chart database checks and the browser suite' \
        'docker/postgres/init.sh' \
        '' 'cross-cutting test-isolation test-infra test-new-service test-rls test-relay test-consumer test-identity-events test-audit-consumer test-notification test-audit-partitions test-e2e test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-databases'
    expect 'a QA fixture runs the QA toolchain check only' \
        'tests/qa/fixtures/valid/apps/demo/src/Kernel.php' \
        '' 'cross-cutting test-isolation test-qa'
    expect 'tools/affected runs the tools' \
        'tools/affected' \
        'tools' 'cross-cutting test-isolation test-rls'
    expect 'tools/openapi runs the tools and every app, whose tests check the exported documents' \
        'tools/openapi' \
        'apps/audit apps/identity apps/notification apps/web tools' 'cross-cutting test-isolation'
    expect 'tools/check-conventions runs the tools' \
        'tools/check-conventions' \
        'tools' 'cross-cutting test-isolation'
    expect 'tools/publish-images runs the tools' \
        'tools/publish-images' \
        'tools' 'cross-cutting test-isolation'
    expect 'tools/check-neutrality runs the tools' \
        'tools/check-neutrality' \
        'tools' 'cross-cutting test-isolation'
    expect 'the pull request template runs nothing' \
        '.github/pull_request_template.md' \
        '' ''
    expect 'a case of this check runs no project' \
        'tests/ci/fixtures/apps/web/composer.json' \
        '' 'cross-cutting test-isolation'
    expect 'a deployment file runs no project but the chart checks' \
        'deploy/charts/cell/values.yaml' \
        '' 'cross-cutting test-isolation test-chart test-databases'
    expect 'the chart and its examples run the chart checks' \
        'deploy/charts/garden-manager/values.yaml
deploy/charts/garden-manager/examples/pooled.yaml' \
        '' 'cross-cutting test-isolation test-chart test-databases'
    expect 'the database check of the chart runs itself' \
        'tests/databases/check.sh' \
        '' 'cross-cutting test-isolation test-databases'
    expect 'the chart check runs itself' \
        'tests/chart/check.sh' \
        '' 'cross-cutting test-isolation test-chart'
    expect 'an authentik blueprint runs the new-service, login and conformance checks' \
        'docker/authentik/blueprints/web.yaml' \
        '' 'cross-cutting test-isolation test-new-service test-login test-obs test-conformance test-e2e test-identity-events'
    expect 'the login check runs itself and the conformance check, which uses its browser' \
        'tests/login/check-login.php' \
        '' 'cross-cutting test-isolation test-login test-conformance test-identity-events'
    expect 'the browser of the login check and the providers of the conformance check run the new-service check too, which signs in with them' \
        'tests/login/web.php
tests/conformance/providers.php' \
        '' 'cross-cutting test-isolation test-login test-conformance test-identity-events test-new-service'
    expect 'the conformance check runs itself' \
        'tests/conformance/check-conformance.php
tests/conformance/profiles/hydra.env' \
        '' 'cross-cutting test-isolation test-conformance'
    expect 'the telemetry check runs itself' \
        'tests/obs/check-obs.php' \
        '' 'cross-cutting test-isolation test-obs'
    expect 'the Collector runs the telemetry check, the relay, consumer and audit partitions checks, whose metrics pass it, the browser suite and the chart check, which compares the Collector of a cell with it' \
        'docker/otel-collector/config.yaml' \
        '' 'cross-cutting test-isolation test-obs test-relay test-consumer test-identity-events test-audit-consumer test-notification test-audit-partitions test-e2e test-chart test-edge test-workflow-start test-tenant-provisioning test-tenant-lifecycle'
    expect 'Grafana runs the telemetry check and the browser suite, which opens a trace in it' \
        'docker/grafana/provisioning/datasources/datasources.yaml' \
        '' 'cross-cutting test-isolation test-obs test-e2e'
    expect 'the assets check runs itself' \
        'tests/assets/check-assets.sh' \
        '' 'cross-cutting test-isolation test-assets'
    expect 'the build cache check runs itself' \
        'tests/build-cache/check.sh' \
        '' 'cross-cutting test-isolation test-build-cache'
    expect 'the Dockerfile of a published image runs its app and the build cache check' \
        'apps/identity/Dockerfile' \
        'apps/identity' 'cross-cutting test-isolation test-new-service test-login test-obs test-conformance test-e2e test-identity-events test-build-cache test-temporal test-workflow-start test-tenant-provisioning test-tenant-lifecycle test-workflow-replay'
    expect 'the end-to-end suite runs itself' \
        'tests/e2e/tests/Shell/SmokeTest.php
tests/e2e/docker/Dockerfile' \
        '' 'cross-cutting test-isolation test-e2e'
}

check_documentation() {
    echo '== Documentation'
    expect 'documentation alone runs nothing' \
        'README.md
docs/versions.md
apps/identity/README.md
CLAUDE.md
LICENSE' \
        '' ''
    expect 'no change runs nothing' \
        '' \
        '' ''
    expect 'documentation next to code runs the code' \
        'docs/versions.md
apps/web/src/Kernel.php' \
        'apps/web' 'cross-cutting test-isolation test-login test-obs test-conformance test-e2e test-assets'
}

check_modes() {
    echo '== Modes'
    output=$(cd "$fixtures" && sh "$root/tools/affected" --all 2>&1)
    if [ "$output" = "$(expected_output "$ALL_PROJECTS" "$CHECKS")" ]; then
        ok '--all runs everything'
    else
        fail '--all does not run everything'
        printf '%s\n' "$output" | indent
    fi
    for arguments in '' '--other' 'a b'; do
        # shellcheck disable=SC2086
        if (cd "$fixtures" && sh "$root/tools/affected" $arguments >/dev/null 2>&1); then
            fail "tools/affected $arguments succeeds"
        else
            ok "tools/affected ${arguments:-without arguments} fails"
        fi
    done
    if (cd "$root" && sh tools/affected no-such-revision >/dev/null 2>&1); then
        fail 'an unknown base revision succeeds'
    else
        ok 'an unknown base revision fails'
    fi
}

main() {
    check_projects
    check_shared
    check_checks
    check_documentation
    check_modes

    if [ "$failures" -gt 0 ]; then
        printf '\n== %s check(s) failed\n' "$failures"
        exit 1
    fi
    printf '\n== all checks passed\n'
}

main "$@"
