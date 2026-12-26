#!/bin/sh
# make test-chart: lints the chart of deploy/charts with the values of its examples, a pooled and a dedicated cell of no
# real cluster, validates what it renders in each mode of its routes and dependencies against the schemas of their
# kinds, and checks the contract of the chart: the values it refuses; the routes of Traefik and of the Gateway API; what
# each dependency installs and what it requires when it is expected; the processes, their images, probes and disruption
# budgets; the topics of contracts/events/topics.csv, the alerts of docker/vmalert/rules, the roles of the databases and
# of the replay of the audit dead letters, the order of migrations, partition job, workloads and alerts, the certificate
# of the routes, the containers' security, the start of the Collector without a deprecation, its sums of the deltas of
# the request workers, the limit of a client at Traefik and its access log for a link with a token.
# kubeconform downloads the schemas from GitHub and runs again, with waits of 225 s in all, while a download
# fails.
# The sections run at the same time and print one after another.
# Helm, at the version Argo CD renders with, kubeconform, yq, the Collector and Traefik run in containers. Run from the
# repository root.
set -u

# One order of sort and comm on every machine.
export LC_ALL=C

HELM=alpine/helm:4.3.2@sha256:a3b9d617c0c30a6c488cebb429c4ba83995a26dc2184599af5fd408a361b2e67
KUBECONFORM=ghcr.io/yannh/kubeconform:v0.7.0@sha256:85dbef6b4b312b99133decc9c6fc9495e9fc5f92293d4ff3b7e1b30f5611823c
YQ=mikefarah/yq:4.50.1@sha256:4facc66fdcc785ec961ef7f2185f53f862f462eefe1d50c2eb311c2bb26823e3
# The Traefik of the development stack.
TRAEFIK=$(sed -n 's/^    image: \(traefik:.*\)$/\1/p' compose.yaml)
# The JSON schemas of the custom resources, at a fixed commit of the catalog.
CRDS='https://raw.githubusercontent.com/datreeio/CRDs-catalog/c8d113b36f975e6aa942b34a80a2074d242dea08/{{.Group}}/{{.ResourceKind}}_{{.ResourceAPIVersion}}.json'
CHART=deploy/charts/garden-manager
VALUES=$CHART/examples/pooled.yaml
DEDICATED=$CHART/examples/dedicated.yaml
TAG=$(sed -n 's/^  tag: //p' "$VALUES")
# Every dependency expected, with its endpoint and secrets.
EXPECTED='--set postgresql.mode=expected,postgresql.expected.host=pg.stores.svc'
for service in identity audit notification; do
    for role in owner app system; do
        EXPECTED="$EXPECTED --set postgresql.expected.secretNames.$service.$role=pg-$service-$role"
    done
done
EXPECTED="$EXPECTED --set kafka.mode=expected,kafka.expected.brokers=kafka.stores.svc:9092"
EXPECTED="$EXPECTED --set redis.mode=expected,redis.expected.host=redis.stores.svc,redis.expected.secretName=stores-redis"
EXPECTED="$EXPECTED --set openfga.mode=expected,openfga-server.enabled=false,openfga.expected.apiUrl=http://openfga.stores.svc:8080,openfga.expected.secretName=stores-openfga"
EXPECTED="$EXPECTED --set temporal.mode=expected,temporal-server.enabled=false,temporal.expected.address=temporal.stores.svc:7233,temporal.expected.namespace=cell,temporal.expected.tlsSecretName=stores-temporal"
EXPECTED="$EXPECTED --set telemetry.mode=expected,telemetry.expected.endpoint=http://collector.telemetry.svc:4318"
# The seconds to wait before each further download of the schemas, shared by every validation.
waits='15 30 60 120'
# The Docker network of kubeconform, the default one when empty.
network=
work=$(mktemp -d)
schemas=$work/schemas
mkdir "$schemas"
collector=gm-chart-collector-$$
traefik=gm-chart-traefik-$$
cleanup() {
    trap '' HUP INT TERM
    # shellcheck disable=SC2046
    kill $(jobs -p) 2> /dev/null
    docker rm --force "$tools-helm" "$tools-yq" "$collector" "$traefik-cell" "$traefik-development" > /dev/null 2>&1
    rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; }

# Helm and yq each run in one container, as a start for every call would take most of the time.
tools=gm-chart-tools-$$
start() { docker run --detach --rm --init --name "$tools-$1" --entrypoint sleep -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD:/repo:ro" -w /repo "$2" infinity > /dev/null; }
run() {
    tool=$1
    shift
    docker exec -i "$tools-$tool" "$tool" "$@"
}
# helm [arguments]: Helm with its exit status, without its warnings about the links of files/ and about a value of the
# PostgreSQL that the chart of OpenFGA brings and this one leaves off.
helm() {
    helm_status=0
    helm_output=$(run helm "$@" 2>&1) || helm_status=$?
    printf '%s\n' "$helm_output" | grep -v -e 'found symbolic link in path' -e 'openfga-server.postgresql.image'
    return "$helm_status"
}
yq() { run yq "$@"; }

# validate <manifests>: checks the manifests against their schemas, with the report in $output; tries again after each of
# $waits only while a schema fails to download and no manifest is invalid.
validate() {
    while ! output=$(printf '%s\n' "$1" | docker run --rm -i ${network:+--network "$network"} -u "$(id -u):$(id -g)" \
        -v "$schemas:/schemas" "$KUBECONFORM" -strict -summary -cache /schemas -schema-location default -schema-location "$CRDS" -); do
        case $output in
            *' is invalid: '*) return 1 ;;
            *'failed downloading schema at '* | *'error while downloading schema at '* | *'failed parsing schema from '*) ;;
            *) return 1 ;;
        esac
        [ -n "$waits" ] || return 1
        pause=${waits%% *}
        waits=${waits#"$pause"}
        waits=${waits# }
        printf '      a schema failed to download, next try in %s s\n' "$pause"
        sleep "$pause"
    done
}

# render [helm arguments]: the manifests of the chart for the pooled cell; Helm's errors go to the standard error.
render() {
    render_errors=$(mktemp "$work/errors.XXXXXX")
    render_status=0
    run helm template garden-manager "$CHART" --namespace garden-manager --values "$VALUES" "$@" 2> "$render_errors" || render_status=$?
    grep -v -e 'found symbolic link in path' -e 'openfga-server.postgresql.image' "$render_errors" >&2
    rm -f "$render_errors"
    return "$render_status"
}

# expect <description> <expected> <actual>
expect() {
    if [ "$2" = "$3" ]; then
        ok "$1"
    else
        fail "$1"
        printf '      expected: %s\n      got:      %s\n' "$2" "$3"
    fi
}

# refuses <description> <expected message> [helm arguments]: the chart refuses to render, with the message.
refuses() {
    refuses_what=$1
    refuses_message=$2
    shift 2
    if refuses_output=$(render "$@" 2>&1); then
        fail "$refuses_what"
    elif printf '%s\n' "$refuses_output" | grep -qF -- "$refuses_message"; then
        ok "$refuses_what: $refuses_message"
    else
        fail "$refuses_what, with the message: $refuses_message"
        printf '%s\n' "$refuses_output" | tail -n 3 | sed 's/^/      /'
    fi
}
# kinds <manifests>: the kind and name of each manifest, sorted.
kinds() { printf '%s\n' "$1" | yq -N 'select(.kind != null) | .kind + " " + .metadata.name' | sort; }
# only_in <first> <second>: the lines of the first list that the second lacks.
only_in() {
    printf '%s\n' "$1" > "$work/first.$section"
    printf '%s\n' "$2" > "$work/second.$section"
    comm -23 "$work/first.$section" "$work/second.$section"
}
# environment <manifests> <variable>: the variable of every container that has it, as "<kind> <name> <value>".
environment() {
    printf '%s\n' "$1" | yq -N "select(.kind == \"Deployment\" or .kind == \"Job\" or .kind == \"CronJob\") | (.kind + \" \" + .metadata.name) as \$of | (.spec.template // .spec.jobTemplate.spec.template) | .spec.containers[0].env[] | select(.name == \"$2\") | \$of + \" \" + (.value // .valueFrom.secretKeyRef.name)"
}

section_examples() {
printf '\n== Examples\n'
for example in pooled dedicated; do
    if output=$(helm lint --strict "$CHART" --values "$CHART/examples/$example.yaml"); then
        ok "helm lint --strict of the $example cell"
    else
        fail "helm lint --strict of the $example cell"
        printf '%s\n' "$output" | sed 's/^/      /'
    fi
done
}

section_settings() {
printf '\n== Settings\n'
expect 'audit keeps every tenant closed without the interim setting, and opens them with it' \
    'false true' \
    "$(environment "$manifests" INTERIM_ALL_TENANTS_ACTIVE | cut -d ' ' -f 3) $(render --set interim.allTenantsActive=true | yq -N '.. | select(has("env")) | .env[] | select(.name == "INTERIM_ALL_TENANTS_ACTIVE") | .value')"
expect 'the chart closes it by default' \
    'false' "$(yq '.interim.allTenantsActive | tostring' "$CHART/values.yaml")"
expect 'browsers enforce the Content Security Policy of web, and only report it with the setting' \
    'false true' \
    "$(for values in false true; do
        render --set "web.contentSecurityPolicy.reportOnly=$values" | yq -N 'select(.kind == "Deployment" and .metadata.name == "web") | .spec.template.spec.containers[0].env[] | select(.name == "CSP_REPORT_ONLY") | .value'
    done | paste -s -d ' ' -)"
expect 'the chart enforces it by default' \
    'false' "$(yq '.web.contentSecurityPolicy.reportOnly | tostring' "$CHART/values.yaml")"
for required in images.tag cell.name cell.mode cell.namespace web.host oidc.issuer oidc.clientId mailer.host mailer.from externalSecrets.smtpPassword.key notification.publicKey externalSecrets.notificationPrivateKey.key; do
    refuses "the chart refuses to render without $required" "$required is required" --set "$required="
done
refuses 'the chart refuses to render without a retention' 'audit.partitions.retentionMonths is required' --set audit.partitions.retentionMonths=null
refuses 'the chart refuses a dedicated cell with self sign-up' 'cell.mode dedicated: such a cell is invite-only' --set cell.mode=dedicated
refuses 'the chart refuses an unknown mode of a cell' "'/cell/mode': value must be one of '', 'pooled', 'dedicated'" --set cell.mode=shared
refuses 'the chart refuses a setting it does not know' "additional properties 'relayReplicas' not allowed" --set identity.relayReplicas=2
refuses 'the chart refuses a text as a number' "'/web/replicas': got string, want integer" --set-string web.replicas=two
# A missing setting fails the render only: helm lint takes it for an empty text.
if helm lint --strict "$CHART" --values "$VALUES" --set cell.mode=shared > /dev/null; then
    fail 'helm lint fails on values that the schema refuses'
else
    ok 'helm lint fails on values that the schema refuses'
fi
labels() { printf '%s\n' "$1" | yq -N 'select(.kind != null and (.metadata.labels["helm.sh/chart"] | test("^(openfga|temporal)-server-") | not)) | .metadata.labels | .["garden-manager/cell"] + " " + .["garden-manager/cell-mode"]' | sort -u; }
expect 'the mode and the name of the cell are labels of every resource but those of the official charts' \
    'example-dedicated dedicated example-pooled pooled' "$(labels "$dedicated") $(labels "$manifests")"
expect 'the users of a pooled cell may sign up, those of a dedicated one come by invitation' \
    'true false' \
    "$(for rendered in "$manifests" "$dedicated"; do environment "$rendered" SELF_SIGNUP | cut -d ' ' -f 3 | sort -u; done | paste -s -d ' ' -)"
}

section_routing() {
printf '\n== Routes\n'
traefik_routes='IngressRoute temporal-ui
IngressRoute traces
IngressRoute web
Middleware web-new-trace'
gateway_routes='Gateway web
HTTPRoute temporal-ui
HTTPRoute traces
HTTPRoute web'
expect 'routing.kind traefik renders the resources of Traefik in place of those of the Gateway API' \
    "$traefik_routes" "$(only_in "$(kinds "$manifests")" "$(kinds "$gateway")")"
expect 'routing.kind gateway renders those of the Gateway API in place of those of Traefik' \
    "$gateway_routes" "$(only_in "$(kinds "$gateway")" "$(kinds "$manifests")")"
# The manifests but the routes, in a fixed form.
without_routes() { printf '%s\n' "$1" | yq -N -o=json -I=0 'select(.kind != null and .kind != "IngressRoute" and .kind != "Gateway" and .kind != "HTTPRoute" and (.kind != "Middleware" or .metadata.name != "web-new-trace")) | sort_keys(..)' | sort; }
expect 'and changes nothing else' "$(without_routes "$manifests")" "$(without_routes "$gateway")"
expect 'the Gateway ends TLS for each host at its port with the certificate of the cell' \
    'traefik web HTTPS 8443 app.cell.example.test web-tls
traefik temporal-ui HTTPS 9443 temporal.cell.example.test web-tls
traefik traces HTTPS 9443 traces.cell.example.test web-tls' \
    "$(printf '%s\n' "$gateway" | yq -N 'select(.kind == "Gateway") | .spec.gatewayClassName as $class | .spec.listeners[] | $class + " " + .name + " " + .protocol + " " + .port + " " + .hostname + " " + .tls.certificateRefs[0].name')"
expect 'its route of web limits a client and drops the trace context of the browser' \
    '["app.cell.example.test"] web [{"type":"ExtensionRef","extensionRef":{"group":"traefik.io","kind":"Middleware","name":"client-limit"}},{"type":"RequestHeaderModifier","requestHeaderModifier":{"remove":["traceparent","tracestate"]}}] web 8080' \
    "$(printf '%s\n' "$gateway" | yq -N 'select(.kind == "HTTPRoute" and .metadata.name == "web") | (.spec.hostnames | @json) + " " + .spec.parentRefs[0].sectionName + " " + (.spec.rules[0].filters | @json) + " " + .spec.rules[0].backendRefs[0].name + " " + .spec.rules[0].backendRefs[0].port')"
expect 'and that of the traces is on the listener of the cluster only' \
    '["traces.cell.example.test"] web traces /select/jaeger vtsingle-traces 10428' \
    "$(printf '%s\n' "$gateway" | yq -N 'select(.kind == "HTTPRoute" and .metadata.name == "traces") | (.spec.hostnames | @json) + " " + .spec.parentRefs[0].name + " " + .spec.parentRefs[0].sectionName + " " + .spec.rules[0].matches[0].path.value + " " + .spec.rules[0].backendRefs[0].name + " " + .spec.rules[0].backendRefs[0].port')"
expect 'as is the one of the UI of Temporal' \
    '["temporal.cell.example.test"] web temporal-ui temporal-ui 8080' \
    "$(printf '%s\n' "$gateway" | yq -N 'select(.kind == "HTTPRoute" and .metadata.name == "temporal-ui") | (.spec.hostnames | @json) + " " + .spec.parentRefs[0].name + " " + .spec.parentRefs[0].sectionName + " " + .spec.rules[0].backendRefs[0].name + " " + .spec.rules[0].backendRefs[0].port')"
expect 'the routes of Traefik to both are on the entry points of the cluster only' \
    'temporal-ui internal
traces internal
web websecure' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "IngressRoute") | .metadata.name + " " + (.spec.entryPoints | join(","))' | sort)"
for kind in traefik gateway; do
    rendered=$(render --set routing.kind=$kind --set routing.gateway.port=8443 --set telemetry.installed.traces.host=,temporal.installed.ui.host=)
    expect "only web has a route of $kind without a host for the traces and the UI of Temporal" 'web' \
        "$(printf '%s\n' "$rendered" | yq -N '(select(.kind == "IngressRoute") | .spec.routes[].services[].name), (select(.kind == "HTTPRoute") | .spec.rules[].backendRefs[].name)' | sort -u)"
done
expect 'no Service is reachable from outside but through a route' \
    '' "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Service" and (.spec.type // "ClusterIP") != "ClusterIP") | .metadata.name')"
refuses 'the Traefik route of the traces requires its entry points' 'routing.traefik.internalEntryPoints is required' --set routing.traefik.internalEntryPoints=null
refuses 'a Gateway requires its port' 'routing.gateway.port is required with routing.kind gateway' --set routing.kind=gateway
refuses 'a Gateway requires the port of the traces' 'routing.gateway.internalPort is required' --set routing.kind=gateway,routing.gateway.port=8443
refuses 'as the Traefik route of the UI does its entry points' 'routing.traefik.internalEntryPoints is required' --set telemetry.installed.traces.host= --set routing.traefik.internalEntryPoints=null
refuses 'the chart refuses another kind of route' "'/routing/kind': value must be one of 'traefik', 'gateway'" --set routing.kind=ingress
expect 'nothing of a service mesh is rendered' \
    '' "$(printf '%s\n' "$manifests" "$dedicated" "$expected" | grep -v -e '^ *#' -e instanceSidecarConfiguration | grep -iE 'istio|ambient|hbone|cilium|sidecar')"
}

section_dependencies() {
printf '\n== Dependencies\n'
# What each dependency installs, by the modes of the pooled cell with every dependency installed.
kinds_of() { printf '%s\n' "$2" | grep -E "$1"; }
stores='^(Cluster|Database|ObjectStore|ScheduledBackup|ExternalSecret (.*-db-(owner|app|system)|postgresql-backup)|Kafka|KafkaNodePool|KafkaTopic|StatefulSet|NetworkPolicy|Service (redis|otel-collector|postgresql-primary)|ExternalSecret redis-credentials|VTSingle|ConfigMap (otel-collector|grafana-datasource-traces)|Deployment otel-collector|IngressRoute traces|[A-Za-z]* (openfga|temporal)(-.*)?)( |$)'
# The ConfigMap of the bootstrap is there in both modes.
stores_of() { kinds_of "$stores" "$1" | grep -vx 'ConfigMap openfga-store'; }
expect 'installed dependencies create their resources' \
    'Certificate Cluster ConfigMap Database Deployment ExternalSecret IngressRoute Issuer Job Kafka KafkaNodePool KafkaTopic NetworkPolicy ObjectStore Pod PodDisruptionBudget ScheduledBackup Service StatefulSet VMPodScrape VTSingle' \
    "$(stores_of "$(kinds "$installed")" | cut -d ' ' -f 1 | sort -u | paste -s -d ' ' -)"
expect 'expected ones create none, and nothing else goes with them' \
    "$(stores_of "$(kinds "$installed")")" "$(only_in "$(kinds "$installed")" "$(kinds "$expected")")"
expect 'nor does anything come in their place' '' "$(only_in "$(kinds "$expected")" "$(kinds "$installed")")"
expect 'the services reach the expected ones only' \
    'http://collector.telemetry.svc:4318
kafka.stores.svc:9092
redis://:$(REDIS_PASSWORD)@redis.stores.svc:6379/5
stores-redis' \
    "$(for variable in OTEL_EXPORTER_OTLP_ENDPOINT KAFKA_BROKERS REDIS_URL REDIS_PASSWORD; do environment "$expected" "$variable" | cut -d ' ' -f 3; done | sort -u)"
expect 'each role of each service connects to the expected PostgreSQL with its own Secret' \
    'audit_app pg-audit-app
audit_owner pg-audit-owner
audit_system pg-audit-system
identity_app pg-identity-app
identity_owner pg-identity-owner
identity_system pg-identity-system
notification_app pg-notification-app
notification_owner pg-notification-owner
notification_system pg-notification-system' \
    "$(for variable in DATABASE_URL DATABASE_SYSTEM_URL; do
        environment "$expected" "$variable" | sed 's|^\([^ ]* [^ ]*\) postgresql://\([a-z_]*\):[^@]*@pg.stores.svc:5432/.*|\1 \2|' | sort > "$work/roles"
        environment "$expected" "${variable}_PASSWORD" | sort > "$work/secrets"
        paste -d ' ' "$work/roles" "$work/secrets" | cut -d ' ' -f 3,6
    done | sort -u)"
expect 'Traefik counts the requests of a client in the expected Redis' \
    'redis.stores.svc:6379 5 stores-redis' \
    "$(printf '%s\n' "$expected" | yq -N 'select(.kind == "Middleware" and .metadata.name == "client-limit") | .spec.rateLimit.redis | .endpoints[0] + " " + .db + " " + .secret')"
expect 'the Redis of the chart is reached by the pods of the cell and by Traefik, which finds it from its namespace' \
    'redis.garden-manager.svc:6379 0 redis-credentials [{"podSelector":{}},{"namespaceSelector":{"matchLabels":{"kubernetes.io/metadata.name":"traefik"}}}]' \
    "$(printf '%s\n' "$installed" | yq -N 'select(.kind == "Middleware" and .metadata.name == "client-limit") | .spec.rateLimit.redis | .endpoints[0] + " " + .db + " " + .secret') $(printf '%s\n' "$installed" | yq -N 'select(.kind == "NetworkPolicy" and .metadata.name == "redis") | .spec.ingress[0].from | @json')"
# shellcheck disable=SC2016
expect 'it asks for the password that the services send' \
    '--requirepass $(REDIS_PASSWORD) redis-credentials' \
    "$(printf '%s\n' "$installed" | yq -N 'select(.kind == "StatefulSet") | .spec.template.spec.containers[0] | (.args | join(" ") | sub(".*(--requirepass [^ ]*).*", "${1}")) + " " + (.env[] | select(.name == "REDIS_PASSWORD") | .valueFrom.secretKeyRef.name)')"
expect 'its password is generated once' \
    'CreatedOnce gm-password' \
    "$(printf '%s\n' "$installed" | yq -N 'select(.kind == "ExternalSecret" and .metadata.name == "redis-credentials") | .spec.refreshPolicy + " " + .spec.dataFrom[0].sourceRef.generatorRef.name')"
# requires <dependency> <setting> [helm arguments]: the expected dependency requires the setting.
requires() {
    dependency=$1
    setting=$2
    shift 2
    refuses "an expected $dependency requires $setting" "$dependency.expected.$setting is required" \
        --set "$dependency.mode=expected" "$@" --set "$dependency.expected.$setting="
}
# shellcheck disable=SC2086
requires postgresql host $EXPECTED
# shellcheck disable=SC2086
requires postgresql secretNames.identity.owner $EXPECTED
requires kafka brokers
requires redis host
requires telemetry endpoint
# shellcheck disable=SC2086
requires openfga apiUrl $EXPECTED
# shellcheck disable=SC2086
requires temporal address $EXPECTED
# shellcheck disable=SC2086
requires temporal namespace $EXPECTED
refuses 'an expected Redis requires a Secret or the item of its password' 'externalSecrets.redisPassword.key is required' --set externalSecrets.redisPassword.key=
refuses 'an installed telemetry requires where its metrics go' 'telemetry.installed.collector.metricsEndpoint is required' --set telemetry.installed.collector.metricsEndpoint=
for dependency in openfga temporal; do
    refuses "the chart refuses an official chart of $dependency that is on without its mode" "$dependency.mode expected: set $dependency-server.enabled to false" \
        --set "$dependency.mode=expected"
    refuses 'and one that is off with it' "$dependency.mode installed: set $dependency-server.enabled to true" --set "$dependency-server.enabled=false"
done
refuses 'an installed OpenFGA requires a database on an expected PostgreSQL' 'set openfga-server.datastore.existingSecret' --set postgresql.mode=expected,postgresql.expected.host=pg,temporal.mode=expected,temporal-server.enabled=false
refuses 'as an installed Temporal does for each of its datastores' 'temporal-server.server.config.persistence.datastores.visibility.sql' --set temporal-server.server.config.persistence.datastores.default.sql.connectAddr=pg:5432,temporal-server.server.config.persistence.datastores.default.sql.existingSecret=own --set postgresql.mode=expected,postgresql.expected.host=pg,openfga-server.datastore.existingSecret=own
}

section_processes() {
printf '\n== Processes\n'
expect 'the cell runs every process with its image' \
    "$(cat << END
audit audit
audit-consumer audit php bin/console events:consume
audit-relay audit php bin/console outbox:relay
audit-worker audit-worker rr serve --silent -o temporal.tls.root_ca=/etc/temporal-tls/ca.crt -o temporal.tls.cert=/etc/temporal-tls/tls.crt -o temporal.tls.key=/etc/temporal-tls/tls.key
identity identity
identity-consumer identity php bin/console events:consume
identity-relay identity php bin/console outbox:relay
identity-starter identity-worker php bin/console workflows:start-pending
identity-worker identity-worker rr serve --silent -o temporal.tls.root_ca=/etc/temporal-tls/ca.crt -o temporal.tls.cert=/etc/temporal-tls/tls.crt -o temporal.tls.key=/etc/temporal-tls/tls.key
notification notification
notification-consumer notification php bin/console events:consume
openfga -
otel-collector -
temporal-frontend -
temporal-history -
temporal-matching -
temporal-ui -
temporal-worker -
web web
END
)" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment") | .metadata.name + " " + (.spec.template.spec.containers[0] | (.image | select(test("gardenmanager")) | sub(".*/(.*):.*", "${1}")) // "-") + (.spec.template.spec.containers[0].command | select(. != null) | " " + join(" "))' | sort)"
expect 'and every job at its time' \
    "$(cat << 'END'
audit-partitions 17 * * * * php bin/console audit:partitions:maintain
audit-purge 37 * * * * sh -c status=0; php bin/console activities:purge || status=1; php bin/console audit:deleted-tenants:purge || status=1; exit $status
audit-replay 47 * * * * php bin/console audit:dead-letters:replay
identity-idempotency-purge 7 * * * * sh -c status=0; php bin/console idempotency:purge || status=1; php bin/console activities:purge || status=1; php bin/console identity:tenants:purge || status=1; exit $status
identity-reconcile 27 3 * * * php bin/console identity:authz:reconcile
END
)" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "CronJob") | .metadata.name + " " + .spec.schedule + " " + (.spec.jobTemplate.spec.template.spec.containers[0].command | join(" "))' | sort)"
expect 'the processes that check permissions or write tuples know the store of OpenFGA, and no other' \
    "$(printf 'CronJob identity-reconcile\nDeployment audit\nDeployment identity\nDeployment identity-consumer\nDeployment identity-worker')" \
    "$(environment "$manifests" OPENFGA_STORE_ID | cut -d ' ' -f 1,2 | sort)"
expect 'the processes that send or read events reach Kafka, and no other' \
    "$(printf 'CronJob audit-replay\nDeployment audit\nDeployment audit-consumer\nDeployment audit-relay\nDeployment identity\nDeployment identity-consumer\nDeployment identity-relay\nDeployment notification-consumer')" \
    "$(environment "$manifests" KAFKA_BROKERS | cut -d ' ' -f 1,2 | sort)"
expect 'the processes that work across tenants connect as the system role of their service, and no other' \
    "$(cat << 'END'
CronJob audit-purge audit
CronJob identity-idempotency-purge identity
CronJob identity-reconcile identity
Deployment audit-consumer audit
Deployment audit-relay audit
Deployment identity-consumer identity
Deployment identity-relay identity
Deployment identity-starter identity
Deployment notification-consumer notification
END
)" \
    "$(environment "$manifests" DATABASE_SYSTEM_URL | sed 's|postgresql://\([a-z]*\)_system:.*|\1|' | sort)"
expect 'the starter and the workers reach Temporal in the namespace of the cell, and nothing else does' \
    "$(printf 'Deployment audit-worker garden-manager\nDeployment identity-starter garden-manager\nDeployment identity-worker garden-manager')" \
    "$(environment "$manifests" TEMPORAL_NAMESPACE | sort)"
expect 'the processes with a leader lock hold it on a direct connection of the system role' \
    "$(printf 'audit-relay postgresql-rw:5432\nidentity-relay postgresql-rw:5432\nidentity-starter postgresql-rw:5432')" \
    "$(environment "$manifests" DATABASE_SYSTEM_URL | sed -n 's/^Deployment \([a-z]*-\(relay\|starter\)\) .*_system:[^@]*@\([^/]*\).*/\1 \3/p' | sort)"
expect 'the servers and the Temporal workers have the three probes' \
    "$(cat << 'END'
audit /health/live /health/live /health/ready
audit-worker /health?plugin=temporal /health?plugin=temporal /ready?plugin=temporal
identity /health/live /health/live /health/ready
identity-worker /health?plugin=temporal /health?plugin=temporal /ready?plugin=temporal
notification /health/live /health/live /health/ready
web /health/live /health/live /health/ready
END
)" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment") | .metadata.name as $name | .spec.template.spec.containers[0] | select(.image | test("gardenmanager")) | select(.readinessProbe) | $name + " " + .startupProbe.httpGet.path + " " + .livenessProbe.httpGet.path + " " + .readinessProbe.httpGet.path' | sort)"
# The status address of RoadRunner of each worker.
for service in identity audit; do
    expect "the probes of $service-worker ask the status address of its .rr.yaml" \
        "$(yq '.status.address | sub(".*:", "")' "apps/$service/.rr.yaml")" \
        "$(printf '%s\n' "$manifests" | yq -N "select(.kind == \"Deployment\" and .metadata.name == \"$service-worker\") | .spec.template.spec.containers[0].ports[0].containerPort")"
done
expect 'the Temporal workers export as those of development do' \
    "$(yq -o=json -I=0 '.services.identity-worker.environment | with_entries(select(.key | test("^OTEL_"))) | sort_keys(.)' apps/identity/compose.yaml)" \
    "$(printf '%s\n' "$manifests" | yq -o=json -I=0 'select(.kind == "Deployment" and .metadata.name == "identity-worker") | .spec.template.spec.containers[0].env | map(select(.name | test("^OTEL_(PHP_DETECTORS|EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE|BSP_|BLRP_)"))) | map({"key": .name, "value": .value}) | from_entries | sort_keys(.)')"
# That of Temporal selects the pods of a process by their component.
budgets() { printf '%s\n' "$1" | yq -N 'select(.kind == "PodDisruptionBudget") | .metadata.name + " " + .spec.maxUnavailable + " " + .spec.selector.matchLabels["app.kubernetes.io/name"] + "-" + (.spec.selector.matchLabels["app.kubernetes.io/component"] // "")' | sed 's/-pdb / /; s/-$//' | sort; }
expect 'a drain takes one pod at a time of every process with more than one' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .spec.replicas > 1) | .metadata.name + " 1 " + .metadata.name' | sort)" "$(budgets "$manifests")"
expect 'the budget of OpenFGA leaves out the pod of its migration, which it cannot count' \
    'batch.kubernetes.io/job-name DoesNotExist' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "PodDisruptionBudget" and .metadata.name == "openfga") | .spec.selector.matchExpressions[] | .key + " " + .operator')"
expect 'and is not held up by a process with one' '' "$(budgets "$dedicated")"
}

section_schemas() {
printf '\n== Manifests\n'
all=$(printf '%s\n---\n' "$manifests" "$dedicated" "$expected" "$gateway" "$existing" "$installed" "$digits")
if validate "$all"; then
    ok "the manifests of the examples, of every mode and of texts that look like numbers match their schemas: $(printf '%s\n' "$output" | tail -n 1)"
else
    fail 'the manifests of the examples, of every mode and of texts that look like numbers match their schemas'
    printf '%s\n' "$output" | sed 's/^/      /'
fi
# refused <description> <expected report> <manifests>
refused() {
    if validate "$3"; then
        fail "$1"
    else
        case $output in
            *"$2"*) ok "$1" ;;
            *) fail "$1"; printf '%s\n' "$output" | sed 's/^/      /' ;;
        esac
    fi
}
topic=$(printf '%s\n' "$manifests" | yq 'select(.kind == "KafkaTopic" and .spec.topicName == "audit.events.v1")')
refused 'a manifest that breaks its schema is refused' "at '/spec/partitions': got string, want integer" \
    "$(printf '%s\n' "$topic" | yq '.spec.partitions = "three"')"
invalid=$output
refused 'a manifest without a schema is refused' 'could not find schema for KafkaTopik' \
    "$(printf '%s\n' "$topic" | yq '.kind = "KafkaTopik"')"
missing=$output
# outage: validates the topic without a network for two tries, then with it and the waits that are left.
outage() (
    waits="0 0 $waits"
    network=none
    sleep() {
        [ "${waits%% *}" = 0 ] || network=
        command sleep "$1"
    }
    validate "$topic" && return
    printf '%s\n' "$output"
    return 1
)
if output=$(outage); then
    ok 'schemas that download at a later try are validated'
else
    fail 'schemas that download at a later try are validated'
    printf '%s\n' "$output" | sed 's/^/      /'
fi
# final <report>: a run of kubeconform that fails with the report is not repeated.
final() (
    report=$1
    waits=0
    docker() { cat > /dev/null; printf '%s\n' "$report"; return 1; }
    ! validate "$topic" && [ "$waits" = 0 ]
)
if final "$invalid" && final "$invalid failed downloading schema at " && final "$missing"; then
    ok 'an invalid manifest and one without a schema are not validated again'
else
    fail 'an invalid manifest and one without a schema are not validated again'
fi
waits=
network=none
refused 'schemas that never download fail the check' 'failed downloading schema at ' "$topic"
}

section_kafka() {
printf '\n== Kafka\n'
catalog=$(tail -n +2 contracts/events/topics.csv | grep -v '^$' | sort)
actual=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "KafkaTopic") | .spec.topicName + "," + (.spec.partitions | tostring) + "," + (.spec.config["retention.ms"] | tostring) + "," + (.spec.config["segment.ms"] | tostring) + "," + .spec.config["cleanup.policy"]' | sort)
expect 'every topic of contracts/events/topics.csv is a KafkaTopic with its partitions, retention, segment time and cleanup policy' \
    "$catalog" "$actual"
expect 'only the pods of the namespace of the cell reach the listener of Kafka' \
    '{"name":"plain","peers":[{"podSelector":{}}]}' \
    "$(printf '%s\n' "$manifests" | yq -o=json -I=0 'select(.kind == "Kafka") | .spec.kafka.listeners[] | {"name": .name, "peers": .networkPolicyPeers}')"
expect 'every topic belongs to the Kafka cluster of the cell' \
    'kafka' "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "KafkaTopic") | .metadata.labels["strimzi.io/cluster"]' | sort -u)"
}

section_alerts() {
printf '\n== Alerts\n'
for rules in docker/vmalert/rules/*.yaml; do
    name=$(basename "$rules" .yaml)
    expect "the VMRule $name holds the rule groups of $rules as they are" \
        "$(yq -o=json -I=0 '.groups | sort_keys(..)' "$rules")" \
        "$(printf '%s\n' "$manifests" | yq -o=json -I=0 "select(.kind == \"VMRule\" and .metadata.name == \"$name\") | .spec.groups | sort_keys(..)")"
done
expect 'the VMRules are those of the files of docker/vmalert/rules' \
    "$(for rules in docker/vmalert/rules/*.yaml; do basename "$rules" .yaml; done | sort)" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "VMRule") | .metadata.name' | sort)"
}

section_databases() {
printf '\n== Databases\n'
cluster() { printf '%s\n' "$1" | yq -N "select(.kind == \"Cluster\") | $2"; }
expect 'one cluster holds a database for each service, which its owner role owns, and those of OpenFGA and Temporal, and each stays when its resource goes' \
    "$(printf 'postgresql audit audit_owner retain\npostgresql identity identity_owner retain\npostgresql notification notification_owner retain\npostgresql openfga openfga retain\npostgresql temporal temporal retain\npostgresql temporal_visibility temporal retain')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Database") | .spec.cluster.name + " " + .spec.name + " " + .spec.owner + " " + .spec.databaseReclaimPolicy' | sort)"
expect 'over the network only the roles of each service reach its database, with TLS, and nothing reaches another one' \
    'hostssl identity identity_owner,identity_app,identity_system all scram-sha-256
hostssl audit audit_owner,audit_app,audit_system all scram-sha-256
hostssl notification notification_owner,notification_app,notification_system all scram-sha-256
hostssl openfga openfga all scram-sha-256
hostssl temporal,temporal_visibility temporal all scram-sha-256
host all all all reject' \
    "$(cluster "$manifests" '.spec.postgresql.pg_hba[]')"
expect 'a restart waits 15 s for the open sessions' 15 "$(cluster "$manifests" .spec.smartShutdownTimeout)"
expect 'only the system roles bypass row-level security, and each role has the password of its Secret' \
    "$(for service in audit identity notification; do for role in app owner system; do
        printf '%s_%s %s %s-db-%s\n' $service $role "$([ $role = system ] && echo true || echo false)" $service $role
    done; done; printf 'openfga false openfga-db\ntemporal false temporal-db')" \
    "$(cluster "$manifests" '.spec.managed.roles[] | .name + " " + (.bypassrls // false | tostring) + " " + .passwordSecret.name' | sort)"
expect 'a commit waits for a standby where there is one' \
    '{"method":"any","number":1,"dataDurability":"preferred"} null' \
    "$(cluster "$manifests" '.spec.postgresql.synchronous | @json') $(cluster "$dedicated" '.spec.postgresql.synchronous | @json')"
expect 'Argo CD never deletes the cluster, and a Database only after everything else' \
    'Prune=false PruneLast=true' \
    "$(cluster "$manifests" '.metadata.annotations["argocd.argoproj.io/sync-options"]') $(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Database") | .metadata.annotations["argocd.argoproj.io/sync-options"]' | sort -u)"
for rendered in "$manifests" "$expected"; do
    host=$([ "$rendered" = "$manifests" ] && echo postgresql-rw || echo pg.stores.svc)
    expect "each migration job first sets the privileges as the owner, at $host" \
        "$(for service in audit identity notification; do echo "$host $service ${service}_owner --set=service=$service"; done)" \
        "$(printf '%s\n' "$rendered" | yq -N 'select(.kind == "Job" and (.metadata.name | test("^(audit|identity|notification)-migrate$"))) | .spec.template.spec.initContainers[] | (.env | map({"key": .name, "value": .value}) | from_entries) as $env | $env.PGHOST + " " + $env.PGDATABASE + " " + $env.PGUSER + " " + (.command[] | select(test("--set=service")))' | sort)"
done
expect 'with those of development' \
    "$(cat docker/postgres/privileges.sql)" \
    "$(printf '%s\n' "$expected" | yq -N 'select(.kind == "ConfigMap" and .metadata.name == "postgresql-privileges") | .data["privileges.sql"]')"

expect 'no backup is made by default' \
    '' "$(printf '%s\n' "$dedicated" | yq -N '(select(.kind == "ObjectStore" or .kind == "ScheduledBackup") | .kind), (select(.kind == "Cluster") | .spec.plugins[].name)')"
expect 'backup.enabled archives the write-ahead log and makes base backups in the store of the cell, below the name of the cluster' \
    's3://example-backups/example-pooled https://s3.cell.example.test 30d postgresql-backup
barman-cloud.cloudnative-pg.io true postgresql-backup postgresql
postgresql 0 30 1 * * * plugin barman-cloud.cloudnative-pg.io true' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "ObjectStore") | .spec.configuration.destinationPath + " " + .spec.configuration.endpointURL + " " + .spec.retentionPolicy + " " + .spec.configuration.s3Credentials.accessKeyId.name')
$(cluster "$manifests" '.spec.plugins[] | .name + " " + (.isWALArchiver | tostring) + " " + .parameters.barmanObjectName + " " + .parameters.serverName')
$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "ScheduledBackup") | .spec.cluster.name + " " + .spec.schedule + " " + .spec.method + " " + .spec.pluginConfiguration.name + " " + (.spec.immediate | tostring)')"
refuses 'another cluster restarts OpenFGA and Temporal, which would stay connected to the earlier one' 'set garden-manager/postgresql of openfga-server.podAnnotations' --set postgresql.installed.name=postgresql-2
restored=$(render --set-string 'openfga-server.podAnnotations.garden-manager/postgresql=postgresql-2,temporal-server.server.podAnnotations.garden-manager/postgresql=postgresql-2' --set postgresql.installed.name=postgresql-2,postgresql.installed.recovery.from=postgresql,postgresql.installed.recovery.targetTime=2027-01-31T12:00:00Z)
expect 'recovery.from starts a new cluster from the backups of another one, which the services then reach' \
    'postgresql-2 {"recovery":{"source":"postgresql","recoveryTarget":{"targetTime":"2027-01-31T12:00:00Z"}}} postgresql postgresql postgresql-2
postgresql-2-rw' \
    "$(cluster "$restored" '.metadata.name + " " + (.spec.bootstrap | @json) + " " + .spec.externalClusters[0].name + " " + .spec.externalClusters[0].plugin.parameters.serverName + " " + .spec.plugins[0].parameters.serverName')
$(environment "$restored" DATABASE_URL | sed 's|.*@\([^:]*\):.*|\1|' | sort -u)"
refuses 'a backup requires its store' 'postgresql.installed.backup.destinationPath is required' --set postgresql.installed.backup.destinationPath=
refuses 'and the access to it' 'externalSecrets.backupAccessKeyId.key is required' --set externalSecrets.backupAccessKeyId.key=
refuses 'a restore requires the store of the backups' 'set its enabled to true' --set postgresql.installed.recovery.from=postgresql-1,postgresql.installed.backup.enabled=false
refuses 'a cluster is never restored into its own backups' 'must be another cluster than postgresql.installed.name' --set postgresql.installed.recovery.from=postgresql
refuses 'a time to go back to requires the cluster to restore' 'needs postgresql.installed.recovery.from' --set postgresql.installed.recovery.targetTime=2027-01-31T12:00:00Z
expect 'only the migrations and the partition job read the passwords of the owners' \
    "$(printf 'CronJob audit-partitions\nJob audit-migrate\nJob audit-partitions-sync\nJob identity-migrate\nJob notification-migrate')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.. | select(has("secretKeyRef")) | .secretKeyRef.name | test("-db-owner$")) | .kind + " " + .metadata.name' | sort -u)"

expect 'the purge of the idempotency keys of identity runs every hour and connects as the system role' \
    "$(printf '7 * * * *\nDATABASE_SYSTEM_URL_PASSWORD=identity-db-system')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "CronJob" and .metadata.name == "identity-idempotency-purge") | (.spec.schedule, (.spec.jobTemplate.spec.template.spec.containers[0].env[] | select(.name == "DATABASE_SYSTEM_URL_PASSWORD") | .name + "=" + .valueFrom.secretKeyRef.name))')"
expect 'the replay of the audit dead letters connects as the app role, reaches Kafka, keeps the retention of the partition job and exports the counts of each run' \
    "$(printf 'AUDIT_RETENTION_MONTHS=12\nDATABASE_URL_PASSWORD=audit-db-app\nKAFKA_BROKERS=kafka-kafka-bootstrap:9092\nOTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "CronJob" and .metadata.name == "audit-replay") | .spec.jobTemplate.spec.template.spec.containers[].env[] | select(.name == "DATABASE_URL_PASSWORD" or .name == "KAFKA_BROKERS" or .name == "AUDIT_RETENTION_MONTHS" or .name == "OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE") | .name + "=" + (.value // .valueFrom.secretKeyRef.name)' | sort)"

for service in identity audit; do
    expect "$service sends its standard reads to Kafka" 'kafka-kafka-bootstrap:9092' \
        "$(printf '%s\n' "$manifests" | yq -N "select(.kind == \"Deployment\" and .metadata.name == \"$service\") | .spec.template.spec.containers[].env[] | select(.name == \"KAFKA_BROKERS\") | .value")"
done
}

section_email() {
printf '\n== Email\n'
expect 'the consumer of notification connects as the app role, reaches Kafka and takes the credentials of the mail server from their secret' \
    "$(printf 'DATABASE_SYSTEM_URL_PASSWORD=notification-db-system\nDATABASE_URL_PASSWORD=notification-db-app\nKAFKA_BROKERS=kafka-kafka-bootstrap:9092\nMAILER_FROM=Garden Manager <no-reply@cell.example.test>\nMAILER_PASSWORD=notification-mailer\nMAILER_USERNAME=notification-mailer')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .metadata.name == "notification-consumer") | .spec.template.spec.containers[].env[] | select(.name == "DATABASE_URL_PASSWORD" or .name == "DATABASE_SYSTEM_URL_PASSWORD" or .name == "KAFKA_BROKERS" or .name == "MAILER_USERNAME" or .name == "MAILER_PASSWORD" or .name == "MAILER_FROM") | .name + "=" + (.value // .valueFrom.secretKeyRef.name)' | sort)"
expect 'only the consumer of notification holds the credentials of the mail server' \
    'notification-consumer' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.. | select(has("secretKeyRef")) | .secretKeyRef.name == "notification-mailer") | .metadata.name' | sort -u)"
mailer_dsn() { yq -N 'select(.kind == "Deployment" and .metadata.name == "notification-consumer") | .spec.template.spec.containers[].env[] | select(.name == "MAILER_DSN") | .value'; }
# shellcheck disable=SC2016
expect 'the mail server is reached with TLS only' \
    'smtp://$(MAILER_USERNAME):$(MAILER_PASSWORD)@smtp.cell.example.test:587?require_tls=true&timeout=180' \
    "$(printf '%s\n' "$manifests" | mailer_dsn)"
# shellcheck disable=SC2016
expect 'another mail server changes the pod of the consumer, which restarts it' \
    'smtp://$(MAILER_USERNAME):$(MAILER_PASSWORD)@other.cell.example.test:465?require_tls=true&timeout=180' \
    "$(render --set mailer.host=other.cell.example.test --set mailer.port=465 | mailer_dsn)"
expect 'the variables of the URL come before it, as Kubernetes expands only those' \
    'MAILER_PASSWORD MAILER_USERNAME MAILER_DSN ' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .metadata.name == "notification-consumer") | .spec.template.spec.containers[].env[] | select(.name == "MAILER_USERNAME" or .name == "MAILER_PASSWORD" or .name == "MAILER_DSN") | .name' | tr '\n' ' ')"
expect 'the user and the password of the store go into the URL escaped' \
    '{{ .username | urlquery | replace "+" "%20" }} {{ .password | urlquery | replace "+" "%20" }} smtp username,smtp password' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "ExternalSecret" and .metadata.name == "notification-mailer") | .spec.target.template.data.username + " " + .spec.target.template.data.password + " " + ([.spec.data[] | .remoteRef.key + " " + .remoteRef.property] | join(","))')"
}

section_limits() {
printf '\n== Rate limits\n'
# The limits that the container of the app $1 gets, sorted.
limits_of() {
    printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .metadata.name == "'"$1"'") | .spec.template.spec.containers[].env[] | select(.name | test("_PER_(ADDRESS|USER)_AND_MINUTE$")) | .name + "=" + .value' | sort
}
expect 'web gets the limits of a client address, those of its Symfony .env' \
    "$(grep -E '^[A-Z_]+_PER_ADDRESS_AND_MINUTE=' apps/web/.env | sort)" "$(limits_of web)"
expect 'identity gets the limits of a user, those of its Symfony .env' \
    "$(grep -E '^[A-Z_]+_PER_USER_AND_MINUTE=' apps/identity/.env | sort)" "$(limits_of identity)"

for limit in web.rateLimits.loginStarts identity.rateLimits.logouts edge.rateLimit.requestsPerSecond edge.rateLimit.burst; do
    refuses "the chart refuses 0 as $limit" "'/$(printf '%s' "$limit" | tr . /)': minimum: got 0, want 1" --set "$limit=0"
done
}

section_edge() {
printf '\n== Limit of one client at the edge\n'
client_limit() { yq -o=json -I=0 'select(.kind == "Middleware" and .metadata.name == "client-limit") | .spec.rateLimit | sort_keys(..)'; }
expect 'Traefik limits a client as in the development stack, and counts in the Redis of the cell' \
    "$(yq -o=json -I=0 '.http.middlewares.client-limit.rateLimit | .redis += {"endpoints": ["redis.cache.svc:6379"], "db": 5, "secret": "redis-credentials"} | sort_keys(..)' docker/traefik/dynamic/client-limit.yaml)" \
    "$(printf '%s\n' "$manifests" | client_limit)"
expect 'every route of web has the limit as its first middleware' \
    'client-limit' "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "IngressRoute" and .metadata.name == "web") | .spec.routes[] | .middlewares[0].name // "none"' | sort -u)"
expect 'a cell sets its rate and burst' \
    '100 500' "$(render --set edge.rateLimit.requestsPerSecond=100 --set edge.rateLimit.burst=500 | client_limit | yq -p=json '.average + " " + .burst')"
# shellcheck disable=SC2016
expect 'Traefik signs in to Redis as its default user with the password of the store' \
    'default {{ .password }} redis password' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "ExternalSecret" and .spec.target.name == "redis-credentials") | .spec.target.template.data.username + " " + .spec.target.template.data.password + " " + .spec.data[0].remoteRef.key + " " + .spec.data[0].remoteRef.property')"
}

section_invitations() {
printf '\n== Invitations\n'
expect 'identity knows the address of web, the public key of notification and the limits of the emails' \
    "$(printf 'INVITATION_EMAILS_PER_TENANT_AND_DAY=100\nINVITATION_EMAILS_PER_USER_AND_HOUR=20\nNOTIFICATION_PUBLIC_KEY=%s\nWEB_BASE_URL=https://app.cell.example.test' "$(yq '.notification.publicKey' "$VALUES")")" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .metadata.name == "identity") | .spec.template.spec.containers[].env[] | select(.name | test("^(INVITATION_EMAILS_|NOTIFICATION_|WEB_)")) | .name + "=" + .value' | sort)"
expect 'only the consumer of notification holds the private key' \
    'notification-consumer' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.. | select(has("secretKeyRef")) | .secretKeyRef.name == "notification-private-key") | .metadata.name' | sort -u)"
}

section_clients() {
printf '\n== Service clients\n'
service_clients() { yq -N 'select(.kind == "Deployment" and (.metadata.name == "identity" or .metadata.name == "audit")) | .metadata.name + " " + (.spec.template.spec.containers[].env[] | select(.name == "OIDC_SERVICE_CLIENTS") | .value)' | sort; }
expect 'identity and audit accept the token of no service by default' \
    "$(printf 'audit \nidentity ')" \
    "$(printf '%s\n' "$manifests" | service_clients)"
expect 'identity and audit get the clients of the services' \
    "$(printf 'audit gm-audit=audit,gm-identity=identity\nidentity gm-audit=audit,gm-identity=identity')" \
    "$(render --set oidc.serviceClients.gm-identity=identity --set oidc.serviceClients.gm-audit=audit | service_clients)"
refuses 'the chart refuses a service client without a service name' "'/oidc/serviceClients/gm-audit'" --set oidc.serviceClients.gm-audit=Audit
refuses 'the chart refuses the client of web as that of a service' 'or one of oidc.audiences, whose tokens name users' --set oidc.serviceClients.garden-manager=audit
audiences() { environment "$1" OIDC_AUDIENCES | sort -u -k3 | cut -d ' ' -f 3; }
expect 'identity and audit take the tokens of the client of web, or of the audiences of the cell' \
    'garden-manager garden-manager,mobile' \
    "$(audiences "$manifests") $(audiences "$(render --set 'oidc.audiences={garden-manager,mobile}')")"
refuses 'the chart refuses a client as that of a user and of a service' 'or one of oidc.audiences, whose tokens name users' --set 'oidc.audiences={garden-manager,mobile}' --set oidc.serviceClients.mobile=audit
refuses 'the chart refuses audiences without the client of web' 'oidc.audiences must name oidc.clientId' --set 'oidc.audiences={mobile}'
}

section_claim() {
printf '\n== Group claim\n'
group_claim() { yq -N 'select(.kind == "Deployment" and .metadata.name == "identity") | .spec.template.spec.containers[].env[] | select(.name | test("^GROUP_CLAIM_")) | .name + "=" + .value'; }
expect 'the groups of the tenants follow no claim by default' \
    "$(printf 'GROUP_CLAIM_ENABLED=false\nGROUP_CLAIM_NAME=groups\nGROUP_CLAIM_MAPPINGS=[]')" \
    "$(printf '%s\n' "$manifests" | group_claim)"
MAPPING='cell.groupClaim.mappings[0]'
expect 'identity gets the mappings of the cell as JSON' \
    "$(printf 'GROUP_CLAIM_ENABLED=true\nGROUP_CLAIM_NAME=roles\nGROUP_CLAIM_MAPPINGS=[{"group":"01JF3Q7X8Y9Z0A1B2C3D4E5G3C","tenant":"01ARZ3NDEKTSV4RRFFQ69G5FAV","value":"$$(PLOTS) $$$$ \"north\""}]')" \
    "$(render --set cell.groupClaim.enabled=true --set cell.groupClaim.name=roles --set "$MAPPING.value=\$(PLOTS) \$\$ \"north\"" --set "$MAPPING.tenant=01ARZ3NDEKTSV4RRFFQ69G5FAV" --set "$MAPPING.group=01JF3Q7X8Y9Z0A1B2C3D4E5G3C" | group_claim)"
claim() { refuses "$1" "$2" --set "$MAPPING.value=plots" --set "$MAPPING.tenant=01ARZ3NDEKTSV4RRFFQ69G5FAV" --set "$MAPPING.group=01JF3Q7X8Y9Z0A1B2C3D4E5G3C" --set "$3"; }
claim 'the chart refuses a mapping without a value' "'/cell/groupClaim/mappings/0/value'" "$MAPPING.value="
claim 'the chart refuses a tenant that is no ULID' "'/cell/groupClaim/mappings/0/tenant'" "$MAPPING.tenant=north"
claim 'the chart refuses a mapping without a group' "'/cell/groupClaim/mappings/0/group'" "$MAPPING.group="
}

section_links() {
printf '\n== Links with a token\n'
# secret_links <routers> <host> <name>: starts Traefik with an access log and the routers of web as a JSON object, and prints the
# paths it logs of requests with and without a token; an empty log says that nothing was routed.
secret_links() {
    routers=$work/routers.$3
    printf '{"http":{"routers":%s,"services":{"web":{"loadBalancer":{"servers":[{"url":"http://127.0.0.1:1"}]}}}}}' "$1" > "$routers"
    chmod 644 "$routers"
    docker run --detach --name "$traefik-$3" --volume "$routers:/routers.yaml:ro" "$TRAEFIK" \
        --providers.file.filename=/routers.yaml --entrypoints.web.address=:80 --accesslog --accesslog.format=json > /dev/null
    # Traefik answers 404, and logs it, until it has read the routers; then 502, as nothing listens behind them.
    for _ in $(seq 1 60); do
        docker exec "$traefik-$3" wget -q -O /dev/null --header "Host: $2" http://127.0.0.1/wait 2>&1 | grep -q ' 502 ' && break
        sleep 0.5
    done
    for path in '/plain' '/invitation?token=SECRET1' '/invitation?lang=en&token=SECRET2' '/invitation?%74oken=SECRET3' '/invitation?token=&token=SECRET4' '/invitation?token='; do
        docker exec "$traefik-$3" wget -q -O /dev/null --header "Host: $2" "http://127.0.0.1$path" > /dev/null 2>&1
    done
    docker logs "$traefik-$3" 2>&1 | grep -v '"RequestPath":"/wait"' | grep -o '"RequestPath":"[^"]*"\|SECRET[0-9]'
    docker rm --force "$traefik-$3" > /dev/null 2>&1
}
logged=$(printf '"RequestPath":"/plain"\n"RequestPath":"/invitation?token="')
expect 'Traefik logs no request of web with a token in a cell' "$logged" \
    "$(secret_links "$(printf '%s\n' "$manifests" | yq -o=json -I=0 'select(.kind == "IngressRoute" and .metadata.name == "web") | .spec.routes | map({"rule": .match, "service": "web"} + ({"observability": .observability} | select(.observability != null) // {})) | to_entries | map({"key": "web" + (.key | tostring), "value": .value}) | from_entries')" app.cell.example.test cell)"
expect 'nor in the development stack' "$logged" \
    "$(secret_links "$(yq -o=json -I=0 '.services.web.labels | {"web": {"rule": .["traefik.http.routers.web.rule"], "service": "web"}, "web-secret": {"rule": .["traefik.http.routers.web-secret.rule"], "service": "web", "observability": {"accessLogs": .["traefik.http.routers.web-secret.observability.accesslogs"] == "true", "tracing": .["traefik.http.routers.web-secret.observability.tracing"] == "true"}}}' apps/web/compose.yaml)" app.gm.localtest.me development)"
}

section_order() {
printf '\n== Order\n'
expect 'the migrations, those of OpenFGA and Temporal, the bootstrap and a run of the partition job are hooks of every sync, in place of those of Helm' \
    'audit-migrate Sync BeforeHookCreation
audit-partitions-sync Sync BeforeHookCreation
cell-bootstrap Sync BeforeHookCreation
identity-migrate Sync BeforeHookCreation
notification-migrate Sync BeforeHookCreation
openfga-migrate Sync BeforeHookCreation
temporal-schema-1-10-0-1 Sync BeforeHookCreation' \
    "$(printf '%s\n' "$installed" | yq -N 'select(.kind == "Job") | .metadata.name + " " + .metadata.annotations["argocd.argoproj.io/hook"] + " " + .metadata.annotations["argocd.argoproj.io/hook-delete-policy"] + (.metadata.annotations["helm.sh/hook"] // "")' | sort)"
wave() { printf '%s\n' "$installed" | yq -N "select($1) | .metadata.annotations[\"argocd.argoproj.io/sync-wave\"]" | sort -n; }
migrations=$(wave '.kind == "Job" and (.metadata.name | test("-migrate$"))' | tail -n 1)
workloads=$(printf '%s\n' "$installed" | yq -N 'select(.kind == "Deployment" and (.metadata.name | test("^(web|identity|audit|notification)")) or .kind == "CronJob") | .metadata.annotations["argocd.argoproj.io/sync-wave"]' | sort -n | head -n 1)
stores=$(printf '%s\n' "$installed" | yq -N 'select(.kind == "Cluster" or .kind == "Kafka" or .kind == "KafkaTopic" or .kind == "ExternalSecret" or .kind == "StatefulSet" or .kind == "Database" or .kind == "ObjectStore") | .metadata.annotations["argocd.argoproj.io/sync-wave"]' | sort -n | tail -n 1)
if [ "$stores" -lt "$migrations" ] && [ "$migrations" -lt "$workloads" ]; then
    ok "the databases, Kafka and the secrets (wave $stores) come before the migrations ($migrations), and these before the workloads ($workloads)"
else
    fail "the databases, Kafka and the secrets (wave $stores) come before the migrations ($migrations), and these before the workloads ($workloads)"
fi
servers=$(wave '.kind == "Deployment" and (.metadata.name | test("^(openfga|temporal-(frontend|history|matching|worker))$"))' | sort -u | paste -s -d ' ' -)
schemas=$(wave '.metadata.name | test("^(openfga-migrate|temporal-schema-.*)$")' | sort -u | paste -s -d ' ' -)
bootstrap=$(wave '.kind == "Job" and .metadata.name == "cell-bootstrap"')
expect 'the schemas of OpenFGA and Temporal come before their servers, then the bootstrap, then the workloads' \
    "0 1 2 3" "$schemas $servers $bootstrap $workloads"
expect 'the issuer of the certificates of Temporal comes after the wave of its CA, without which it fails the sync' '-3 -2' \
    "$(wave '.kind == "Certificate" and .metadata.name == "temporal-ca"') $(wave '.kind == "Issuer" and .metadata.name == "temporal-ca"')"
expect 'the bootstrap ends when OpenFGA does not answer' 600 \
    "$(printf '%s\n' "$installed" | yq -N 'select(.kind == "Job" and .metadata.name == "cell-bootstrap") | .spec.activeDeadlineSeconds')"
partition_job=$(wave '.metadata.name == "audit-partitions-sync"')
alerts=$(wave '.kind == "VMRule"' | head -n 1)
if [ "$migrations" -lt "$partition_job" ] && [ "$partition_job" -lt "$alerts" ]; then
    ok "the partition job of the sync (wave $partition_job) runs after the migrations ($migrations) and before the alerts ($alerts)"
else
    fail "the partition job of the sync (wave $partition_job) runs after the migrations ($migrations) and before the alerts ($alerts)"
fi
}

section_certificate() {
printf '\n== Certificate\n'
expect 'without a TLS Secret, the cell issues one certificate for the routes from its issuer' \
    'web-tls app.cell.example.test,traces.cell.example.test,temporal.cell.example.test letsencrypt-production' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Certificate" and .metadata.name == "web") | .spec.secretName + " " + (.spec.dnsNames | join(",")) + " " + .spec.issuerRef.name')"
expect 'every route presents it' \
    'temporal-ui web-tls
traces web-tls
web web-tls' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "IngressRoute") | .metadata.name + " " + .spec.tls.secretName' | sort)"
expect 'with a TLS Secret, the cell issues no certificate for them and every route presents that Secret' \
    'temporal-ui wildcard-tls
traces wildcard-tls
web wildcard-tls' \
    "$(printf '%s\n' "$existing" | yq -N 'select((.kind == "Certificate" and .metadata.name == "web") or .kind == "IngressRoute") | .metadata.name + " " + (.spec.tls.secretName // .kind)' | sort)"
}

section_containers() {
printf '\n== Containers\n'
# With every dependency that the chart installs, without the pods of `helm test`, which Argo CD never creates.
installed=$(printf '%s\n' "$installed" | yq 'select(.metadata.annotations["helm.sh/hook"] != "test")')
expect 'every pod of the chart runs as the user of the images, not as root' \
    'true 10001' \
    "$(printf '%s\n' "$installed" | yq -N '.. | select(has("containers")) | .securityContext as $pod | .containers[] | (.securityContext.runAsNonRoot // $pod.runAsNonRoot | tostring) + " " + (.securityContext.runAsUser // $pod.runAsUser | tostring)' | sort -u)"
expect 'no container may gain privileges, and each drops every capability' \
    'false ALL' \
    "$(printf '%s\n' "$installed" | yq -N '.. | select(has("containers")) | .containers[] | (.securityContext.allowPrivilegeEscalation | tostring) + " " + (.securityContext.capabilities.drop | join(","))' | sort -u)"
expect 'every container and every pod of an operator asks for memory and has a memory limit' \
    '' \
    "$(printf '%s\n' "$installed" | yq -N '
        (.. | select(has("containers")) | .containers[] | select(.resources.requests.memory == null or .resources.limits.memory == null) | .name),
        (select(.kind == "Cluster" or .kind == "KafkaNodePool" or .kind == "VTSingle") | select(.spec.resources.requests.memory == null or .spec.resources.limits.memory == null) | .kind + " " + .metadata.name),
        (select(.kind == "ObjectStore") | select(.spec.instanceSidecarConfiguration.resources.requests.memory == null or .spec.instanceSidecarConfiguration.resources.limits.memory == null) | .kind + " " + .metadata.name),
        (select(.kind == "Kafka") | select(.spec.entityOperator.topicOperator.resources.requests.memory == null or .spec.entityOperator.topicOperator.resources.limits.memory == null) | .metadata.name + " topic operator")')"
expect 'every container of the apps runs the image of the tag of the cell' \
    "$(printf 'ghcr.io/gardenmanager/audit-worker:%s\nghcr.io/gardenmanager/audit:%s\nghcr.io/gardenmanager/cell-bootstrap:%s\nghcr.io/gardenmanager/identity-worker:%s\nghcr.io/gardenmanager/identity:%s\nghcr.io/gardenmanager/notification:%s\nghcr.io/gardenmanager/web:%s' "$TAG" "$TAG" "$TAG" "$TAG" "$TAG" "$TAG" "$TAG")" \
    "$(printf '%s\n' "$installed" | yq -N '.. | select(has("containers")) | .containers[].image | select(test("gardenmanager"))' | sort -u)"
}

section_collector() {
printf '\n== Collector\n'
# The Collector of the cell, started with the image, arguments and configuration that the chart renders for it.
collector_config=$work/collector.yaml
printf '%s\n' "$manifests" | yq -N 'select(.kind == "ConfigMap" and .metadata.name == "otel-collector") | .data["config.yaml"]' > "$collector_config"
chmod 644 "$collector_config"
collector_pod=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .metadata.name == "otel-collector") | .spec.template.spec.containers[0] | .image + " " + .volumeMounts[0].mountPath + " " + (.args | join(" "))')
collector_image=${collector_pod%% *}
collector_args=${collector_pod#* }
collector_mount=${collector_args%% *}
collector_args=${collector_args#* }
collector_log=''
# shellcheck disable=SC2086
if docker run --detach --name "$collector" --volume "$collector_config:$collector_mount/config.yaml:ro" "$collector_image" $collector_args > /dev/null; then
    for _ in $(seq 1 30); do
        collector_log=$(docker logs "$collector" 2>&1)
        case $collector_log in *'Everything is ready'*) break ;; esac
        sleep 1
    done
fi
docker rm --force "$collector" > /dev/null 2>&1
if printf '%s\n' "$collector_log" | grep -q 'Everything is ready'; then
    ok 'the Collector starts from its rendered configuration'
else
    fail 'the Collector starts from its rendered configuration'
    printf '%s\n' "$collector_log" | tail -n 5 | sed 's/^/      /'
fi
expect 'the Collector logs no deprecated component or setting at start' \
    '' "$(printf '%s\n' "$collector_log" | grep -i 'deprecat')"

expect 'the Collector adds up the deltas of the request workers as the one of development does' \
    "$(yq -o=json -I=0 '[.processors, .service.pipelines.metrics.processors]' docker/otel-collector/config.yaml)" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "ConfigMap" and .metadata.name == "otel-collector") | .data["config.yaml"]' | yq -o=json -I=0 '[.processors, .service.pipelines.metrics.processors]')"
expect 'no two Collectors run at the same time, whose sums would mix in one series' \
    '1 Recreate' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .metadata.name == "otel-collector") | .spec.replicas + " " + .spec.strategy.type')"
}

start helm "$HELM" && start yq "$YQ" || exit 1

# The renders that several sections read, at the same time.
render > "$work/manifests" &
renders=$!
(VALUES=$DEDICATED && render) > "$work/dedicated" &
renders="$renders $!"
# shellcheck disable=SC2086
render $EXPECTED > "$work/expected" &
renders="$renders $!"
render --set routing.kind=gateway --set routing.gateway.port=8443 --set routing.gateway.internalPort=9443 > "$work/gateway" &
renders="$renders $!"
render --set web.tls.secretName=wildcard-tls > "$work/existing" &
renders="$renders $!"
render --set redis.mode=installed > "$work/installed" &
renders="$renders $!"
# Texts that YAML would read as numbers and booleans.
render --set-string 'openfga-server.podAnnotations.garden-manager/postgresql=true,temporal-server.server.podAnnotations.garden-manager/postgresql=true' --set-string cell.name=123,images.tag=1e3,oidc.clientId=456,web.host=789,web.tls.clusterIssuer=1,externalSecrets.store.name=2,externalSecrets.redisPassword.key=3,externalSecrets.redisPassword.property=true,externalSecrets.oidcClientSecret.key=4,externalSecrets.oidcClientSecret.property=null1,externalSecrets.smtpUsername.key=5,externalSecrets.smtpPassword.key=6,externalSecrets.notificationPrivateKey.key=7,postgresql.installed.name=true,postgresql.installed.storageClass=8,kafka.installed.storageClass=9,telemetry.installed.traces.storageClass=10,telemetry.installed.traces.host=11 > "$work/digits" &
renders="$renders $!"
for render in $renders; do
    if ! wait "$render"; then
        fail 'the chart renders the examples and every mode'
        exit 1
    fi
done
manifests=$(cat "$work/manifests")
dedicated=$(cat "$work/dedicated")
expected=$(cat "$work/expected")
gateway=$(cat "$work/gateway")
existing=$(cat "$work/existing")
installed=$(cat "$work/installed")
digits=$(cat "$work/digits")

section_servers() {
printf '\n== OpenFGA and Temporal\n'
# What the check of the cluster in tests/databases does not show: the settings of the official charts and the modes.
of() { printf '%s\n' "$1" | yq -N "select($2) | $3"; }
expect 'OpenFGA answers as in the development stack, from the same caches' \
    "$(yq -N 'explode(.) | .services.openfga.environment | to_entries | .[] | select(.key | test("CACHE|PLAYGROUND")) | .key + "=" + .value' compose.yaml | sort)" \
    "$(of "$manifests" '.kind == "Deployment" and .metadata.name == "openfga"' '.spec.template.spec.containers[0].env[] | select(.name | test("CACHE|PLAYGROUND_ENABLED")) | .name + "=" + .value' | sort)"
expect 'the servers are those of the development stack' \
    "$(yq -N 'explode(.) | .services | (.openfga.image, .temporal.image, .temporal-migrate.image, .temporal-ui.image)' compose.yaml | sort)" \
    "$(printf '%s\n' "$manifests" | yq -N '.. | select(has("containers")) | .containers[].image | select(test("openfga|temporalio"))' | sort -u)"
expect 'and the command line of Temporal in the image of the bootstrap comes from its tools' \
    "$(yq 'explode(.) | .services.temporal-migrate.image' compose.yaml)" "$(sed -n 's/^FROM \(temporalio[^ ]*\) AS temporal$/\1/p' docker/cell-bootstrap/Dockerfile)"
expect 'OpenFGA asks for the generated key, and the services and the bootstrap send it' \
    'preshared openfga-api-key
key openfga-api-key' \
    "$(of "$manifests" '.kind == "Deployment" and .metadata.name == "openfga"' '.spec.template.spec.containers[0].env | (.[] | select(.name == "OPENFGA_AUTHN_METHOD") | .value) + " " + (.[] | select(.name == "OPENFGA_AUTHN_PRESHARED_KEYS") | .valueFrom.secretKeyRef.name)')
$(printf '%s\n' "$manifests" | yq -N '.. | select(has("containers")) | .containers[].env[] | select(.name == "OPENFGA_API_TOKEN" or .name == "FGA_API_TOKEN") | .valueFrom.secretKeyRef | .key + " " + .name' | sort -u)"
expect 'an expected OpenFGA gets the key of its Secret, and without one no key' \
    'stores-openfga ' \
    "$(for values in stores-openfga ''; do
        # shellcheck disable=SC2086
        render $EXPECTED --set openfga.expected.secretName=$values | yq -N '.. | select(has("containers")) | .containers[].env[] | select(.name == "OPENFGA_API_TOKEN" or .name == "FGA_API_TOKEN") | .valueFrom.secretKeyRef.name' | sort -u
    done | paste -s -d ' ' -) "
# What mounts a certificate of the clients of Temporal.
clients() { printf '%s\n' "$1" | yq -N 'select(.kind == "Deployment" or .kind == "Job") | .metadata.name as $name | .spec.template.spec.volumes[] | select(.name == "temporal-tls") | $name + " " + .secret.secretName' | sort; }
expect 'the frontend of Temporal requires a certificate of its CA, which each of its clients has' \
    'true temporal-server-tls
audit-worker temporal-client-tls
cell-bootstrap temporal-client-tls
identity-starter temporal-client-tls
identity-worker temporal-client-tls
temporal-ui temporal-client-tls' \
    "$(of "$manifests" '.kind == "ConfigMap" and .metadata.name == "temporal-config"' '.data["config_template.yaml"]' | sed -n 's/^ *requireClientAuth: //p') $(of "$manifests" '.kind == "Deployment" and .metadata.name == "temporal-frontend"' '.spec.template.spec.volumes[] | select(.name == "frontend-tls") | .secret.secretName')
$(clients "$manifests")"
expect 'the clients of an expected Temporal have that of its Secret' 'stores-temporal' "$(clients "$expected" | cut -d ' ' -f 2 | sort -u)"
# shellcheck disable=SC2086
plain=$(render $EXPECTED --set temporal.expected.tlsSecretName=)
expect 'and without a Secret they connect without TLS' ' rr serve --silent' \
    "$(clients "$plain") $(of "$plain" '.kind == "Deployment" and .metadata.name == "identity-worker"' '.spec.template.spec.containers[0].command | join(" ")')$(environment "$plain" TEMPORAL_TLS_CLIENT_CERT_PATH)"
expect 'only its clients reach the frontend of Temporal, only Temporal its other ports, and everything its metrics' \
    'temporal all
identity-starter,identity-worker,audit-worker,cell-bootstrap,temporal-ui 7233
everything metrics' \
    "$(of "$manifests" '.kind == "NetworkPolicy" and .metadata.name == "temporal"' '.spec.ingress[] | ((.from // []) | map(.podSelector.matchLabels["app.kubernetes.io/name"]) | join(",") | select(. != "") // "everything") + " " + ((.ports // []) | map(.port) | join(",") | select(. != "") // "all")')"
expect 'and the namespaces that the values name, with a certificate all the same' '[{"namespaceSelector":{"matchLabels":{"kubernetes.io/metadata.name":"second"}}}]' \
    "$(render --set 'temporal.installed.clientNamespaces={second}' | yq -N 'select(.kind == "NetworkPolicy" and .metadata.name == "temporal") | .spec.ingress[1].from | map(select(has("namespaceSelector"))) | @json')"
expect 'no pod asks for a scrape by annotation, which the VMPodScrapes would double, but OpenFGA, whose chart always does' 'openfga' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .spec.template.metadata.annotations["prometheus.io/scrape"] == "true") | .metadata.name')"
expect 'the bootstrap may write the one ConfigMap of the ids, and no other pod has a token for the API of Kubernetes with rights' \
    'configmaps openfga-store get,patch cell-bootstrap' \
    "$(of "$manifests" '.kind == "Role"' '.rules[] | (.resources | join(",")) + " " + (.resourceNames | join(",")) + " " + (.verbs | join(","))') $(of "$manifests" '.kind == "RoleBinding"' '.subjects | map(.name) | join(",")')"
expect 'the store has the name of the cell' 'garden-manager-example-pooled' \
    "$(of "$manifests" '.kind == "Job" and .metadata.name == "cell-bootstrap"' '.spec.template.spec.containers[].env[] | select(.name == "OPENFGA_STORE") | .value')"
expect 'the UI of Temporal signs its users in at the provider and only reads' \
    'TEMPORAL_AUTH_CALLBACK_URL=https://temporal.cell.example.test/auth/sso/callback
TEMPORAL_AUTH_ENABLED=true
TEMPORAL_DISABLE_WRITE_ACTIONS=true' \
    "$(of "$manifests" '.kind == "Deployment" and .metadata.name == "temporal-ui"' '.spec.template.spec.containers[0].env[] | select(.name | test("AUTH_ENABLED|WRITE|CALLBACK")) | .name + "=" + .value' | sort)"
expect 'without the variables of its Service, one of which it would read as its port' 'false' \
    "$(of "$manifests" '.kind == "Deployment" and .metadata.name == "temporal-ui"' '.spec.template.spec.enableServiceLinks')"
expect 'and does not run without a host' '' "$(render --set temporal.installed.ui.host= | yq -N 'select(.metadata.name | test("^temporal-ui")) | .kind')"
refuses 'the UI requires a client of the provider' 'temporal.installed.ui.oidc.clientId is required' --set temporal.installed.ui.oidc.clientId=
refuses 'with its secret' 'externalSecrets.temporalUiClientSecret.key is required' --set externalSecrets.temporalUiClientSecret.key=
expect 'the VictoriaMetrics operator scrapes both, unless a cell turns it off' 'openfga metrics,temporal metrics' \
    "$(of "$manifests" '.kind == "VMPodScrape"' '.metadata.name + " " + .spec.podMetricsEndpoints[0].port' | sort | paste -s -d , -)$(render --set scrapes.enabled=false | yq -N 'select(.kind == "VMPodScrape") | .kind')"
}

SECTIONS='examples settings routing dependencies servers processes schemas kafka alerts databases email limits edge invitations clients claim links order certificate containers collector'
for section in $SECTIONS; do
    "section_$section" > "$work/$section.out" 2>&1 &
done
wait
for section in $SECTIONS; do
    cat "$work/$section.out"
done

printf '\n'
failures=$(cat "$work"/*.out | grep -c '^FAIL')
if [ "$failures" -gt 0 ]; then
    echo "$failures check(s) failed."
    exit 1
fi
echo 'Every check passed.'
