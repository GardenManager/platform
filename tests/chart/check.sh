#!/bin/sh
# make test-chart: lints the chart of deploy/charts with the values of a cell of no real cluster, tests/chart/cell.yaml,
# validates what it renders against the schemas of their kinds, and checks the contract of the chart: the topics of
# contracts/events/topics.csv, the alerts of docker/vmalert/rules, the roles of the databases and of the replay of the
# audit dead letters, the order of migrations, partition job, workloads and alerts, the certificate of the routes, the
# containers' security, the start of the Collector without a deprecation, its sums of the deltas of the request
# workers, the limit of a client at Traefik, its access log for a link with a token and the settings it refuses to
# render without.
# kubeconform downloads the schemas from GitHub and runs again, with waits of 225 s in all, while a download
# fails.
# Helm, at the version Argo CD renders with, kubeconform, yq, the Collector and Traefik run in containers. Run from the
# repository root.
set -u

HELM=alpine/helm:4.3.2@sha256:a3b9d617c0c30a6c488cebb429c4ba83995a26dc2184599af5fd408a361b2e67
KUBECONFORM=ghcr.io/yannh/kubeconform:v0.7.0@sha256:85dbef6b4b312b99133decc9c6fc9495e9fc5f92293d4ff3b7e1b30f5611823c
YQ=mikefarah/yq:4.50.1@sha256:4facc66fdcc785ec961ef7f2185f53f862f462eefe1d50c2eb311c2bb26823e3
# The Traefik of the development stack.
TRAEFIK=$(sed -n 's/^    image: \(traefik:.*\)$/\1/p' compose.yaml)
# The JSON schemas of the custom resources, at a fixed commit of the catalog.
CRDS='https://raw.githubusercontent.com/datreeio/CRDs-catalog/c8d113b36f975e6aa942b34a80a2074d242dea08/{{.Group}}/{{.ResourceKind}}_{{.ResourceAPIVersion}}.json'
CHART=deploy/charts/garden-manager
VALUES=tests/chart/cell.yaml
TAG=0123456789abcdef0123456789abcdef01234567
# The seconds to wait before each further download of the schemas, shared by every validation.
waits='15 30 60 120'
# The Docker network of kubeconform, the default one when empty.
network=
schemas=$(mktemp -d)
trap 'rm -rf "$schemas"' EXIT
trap 'exit 1' HUP INT TERM

failures=0
ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }

run() {
    image=$1
    shift
    docker run --rm -i -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD:/repo:ro" -w /repo "$image" "$@"
}
# helm [arguments]: Helm with its exit status, without its warning about the links of files/.
helm() {
    helm_status=0
    helm_output=$(run "$HELM" "$@" 2>&1) || helm_status=$?
    printf '%s\n' "$helm_output" | grep -v 'found symbolic link in path'
    return "$helm_status"
}
yq() { run "$YQ" "$@"; }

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

# render [helm arguments]: the manifests of the chart for the cell; Helm's errors go to the standard error.
render() {
    render_errors=$(mktemp)
    render_status=0
    run "$HELM" template garden-manager "$CHART" --namespace garden-manager --values "$VALUES" --set images.tag="$TAG" "$@" 2> "$render_errors" || render_status=$?
    grep -v 'found symbolic link in path' "$render_errors" >&2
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

# The cell issues its certificate, or names the TLS Secret of its namespace, such as a reflected wildcard.
for tls in issued existing; do
    printf '\n== Cell with an %s certificate\n' "$tls"
    set -- --set images.tag="$TAG"
    [ "$tls" = existing ] && set -- "$@" --set web.tls.secretName=wildcard-tls
    if output=$(helm lint --strict "$CHART" --values "$VALUES" "$@"); then
        ok 'helm lint --strict'
    else
        fail 'helm lint --strict'
        printf '%s\n' "$output" | sed 's/^/      /'
    fi
    if ! rendered=$(render "$@"); then
        fail 'the chart renders'
    elif validate "$rendered"; then
        ok "the manifests match their schemas: $(printf '%s\n' "$output" | tail -n 1)"
    else
        fail 'the manifests match their schemas'
        printf '%s\n' "$output" | sed 's/^/      /'
    fi
done

if ! manifests=$(render); then
    fail 'the chart renders'
    exit 1
fi

printf '\n== Schemas\n'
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

printf '\n== Kafka\n'
expected=$(tail -n +2 contracts/events/topics.csv | grep -v '^$' | sort)
actual=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "KafkaTopic") | .spec.topicName + "," + (.spec.partitions | tostring) + "," + (.spec.config["retention.ms"] | tostring) + "," + (.spec.config["segment.ms"] | tostring) + "," + .spec.config["cleanup.policy"]' | sort)
expect 'every topic of contracts/events/topics.csv is a KafkaTopic with its partitions, retention, segment time and cleanup policy' \
    "$expected" "$actual"
expect 'only the pods of the namespace of the cell reach the listener of Kafka' \
    '{"name":"plain","peers":[{"podSelector":{}}]}' \
    "$(printf '%s\n' "$manifests" | yq -o=json -I=0 'select(.kind == "Kafka") | .spec.kafka.listeners[] | {"name": .name, "peers": .networkPolicyPeers}')"
expect 'every topic belongs to the Kafka cluster of the cell' \
    'kafka' "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "KafkaTopic") | .metadata.labels["strimzi.io/cluster"]' | sort -u)"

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

printf '\n== Databases\n'
expect 'over the network only the roles of each service reach its database, and nothing reaches postgres or template1' \
    "$(printf 'audit-db host audit audit_owner,audit_app,audit_system all scram-sha-256|host all all all reject\nidentity-db host identity identity_owner,identity_app,identity_system all scram-sha-256|host all all all reject\nnotification-db host notification notification_owner,notification_app,notification_system all scram-sha-256|host all all all reject')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Cluster") | .metadata.name + " " + (.spec.postgresql.pg_hba | join("|"))' | sort)"
expect 'a restart of each database cuts the open sessions after 15 s' \
    '15
15
15' "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Cluster") | .spec.smartShutdownTimeout')"
expect 'app is subject to row-level security and system bypasses it, in each database' \
    "$(printf 'audit_app false\naudit_system true\nidentity_app false\nidentity_system true\nnotification_app false\nnotification_system true')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Cluster") | .spec.managed.roles[] | .name + " " + (.bypassrls | tostring)' | sort)"
expect 'the owner of each database is the role of its initdb' \
    "$(printf 'audit audit_owner\nidentity identity_owner\nnotification notification_owner')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Cluster") | .spec.bootstrap.initdb.database + " " + .spec.bootstrap.initdb.owner' | sort)"
expect 'only the migrations and the partition job read the passwords of the owners' \
    "$(printf 'CronJob audit-partitions\nJob audit-migrate\nJob audit-partitions-sync\nJob identity-migrate\nJob notification-migrate')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.. | select(has("secretKeyRef")) | .secretKeyRef.name | test("-db-owner$")) | .kind + " " + .metadata.name' | sort -u)"

expect 'the purge of the idempotency keys of identity runs every hour and connects as the system role' \
    "$(printf '7 * * * *\nDATABASE_SYSTEM_URL_PASSWORD=identity-db-system')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "CronJob" and .metadata.name == "identity-idempotency-purge") | .spec.schedule, (.spec.jobTemplate.spec.template.spec.containers[] | select(.command[2] == "idempotency:purge") | .env[] | select(.name == "DATABASE_SYSTEM_URL_PASSWORD") | .name + "=" + .valueFrom.secretKeyRef.name)')"
expect 'the replay of the audit dead letters connects as the app role, reaches Kafka, keeps the retention of the partition job and exports the counts of each run' \
    "$(printf 'AUDIT_RETENTION_MONTHS=12\nDATABASE_URL_PASSWORD=audit-db-app\nKAFKA_BROKERS=kafka-kafka-bootstrap:9092\nOTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "CronJob" and .metadata.name == "audit-replay") | .spec.jobTemplate.spec.template.spec.containers[].env[] | select(.name == "DATABASE_URL_PASSWORD" or .name == "KAFKA_BROKERS" or .name == "AUDIT_RETENTION_MONTHS" or .name == "OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE") | .name + "=" + (.value // .valueFrom.secretKeyRef.name)' | sort)"

for service in identity audit; do
    expect "$service sends its standard reads to Kafka" 'kafka-kafka-bootstrap:9092' \
        "$(printf '%s\n' "$manifests" | yq -N "select(.kind == \"Deployment\" and .metadata.name == \"$service\") | .spec.template.spec.containers[].env[] | select(.name == \"KAFKA_BROKERS\") | .value")"
done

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
    if output=$(render --set "$limit=0" 2>&1); then
        fail "the chart refuses 0 as $limit"
    elif printf '%s\n' "$output" | grep -qF "$limit must be at least 1"; then
        ok "the chart refuses 0 as $limit"
    else
        fail "the chart refuses 0 as $limit, naming it"
    fi
done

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

printf '\n== Invitations\n'
expect 'identity knows the address of web, the public key of notification and the limits of the emails' \
    "$(printf 'INVITATION_EMAILS_PER_TENANT_AND_DAY=100\nINVITATION_EMAILS_PER_USER_AND_HOUR=20\nNOTIFICATION_PUBLIC_KEY=%s\nWEB_BASE_URL=https://app.cell.example.test' "$(yq '.notification.publicKey' "$VALUES")")" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .metadata.name == "identity") | .spec.template.spec.containers[].env[] | select(.name | test("^(INVITATION_EMAILS_|NOTIFICATION_|WEB_)")) | .name + "=" + .value' | sort)"
expect 'only the consumer of notification holds the private key' \
    'notification-consumer' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.. | select(has("secretKeyRef")) | .secretKeyRef.name == "notification-private-key") | .metadata.name' | sort -u)"

printf '\n== Service clients\n'
service_clients() { yq -N 'select(.kind == "Deployment" and (.metadata.name == "identity" or .metadata.name == "audit")) | .metadata.name + " " + (.spec.template.spec.containers[].env[] | select(.name == "OIDC_SERVICE_CLIENTS") | .value)' | sort; }
expect 'identity and audit accept the token of no service by default' \
    "$(printf 'audit \nidentity ')" \
    "$(printf '%s\n' "$manifests" | service_clients)"
expect 'identity and audit get the clients of the services' \
    "$(printf 'audit gm-audit=audit,gm-identity=identity\nidentity gm-audit=audit,gm-identity=identity')" \
    "$(render --set oidc.serviceClients.gm-identity=identity --set oidc.serviceClients.gm-audit=audit | service_clients)"
if render --set oidc.serviceClients.gm-audit=Audit > /dev/null 2>&1; then
    fail 'the chart refuses a service client without a service name'
else
    ok 'the chart refuses a service client without a service name'
fi
if render --set oidc.serviceClients.garden-manager=audit > /dev/null 2>&1; then
    fail 'the chart refuses the client of web as that of a service'
else
    ok 'the chart refuses the client of web as that of a service'
fi

printf '\n== Group claim\n'
group_claim() { yq -N 'select(.kind == "Deployment" and .metadata.name == "identity") | .spec.template.spec.containers[].env[] | select(.name | test("^GROUP_CLAIM_")) | .name + "=" + .value'; }
expect 'the groups of the tenants follow no claim by default' \
    "$(printf 'GROUP_CLAIM_ENABLED=false\nGROUP_CLAIM_NAME=groups\nGROUP_CLAIM_MAPPINGS=[]')" \
    "$(printf '%s\n' "$manifests" | group_claim)"
MAPPING='cell.groupClaim.mappings[0]'
expect 'identity gets the mappings of the cell as JSON' \
    "$(printf 'GROUP_CLAIM_ENABLED=true\nGROUP_CLAIM_NAME=roles\nGROUP_CLAIM_MAPPINGS=[{"group":"01JF3Q7X8Y9Z0A1B2C3D4E5G3C","tenant":"01ARZ3NDEKTSV4RRFFQ69G5FAV","value":"$$(PLOTS) $$$$ \"north\""}]')" \
    "$(render --set cell.groupClaim.enabled=true --set cell.groupClaim.name=roles --set "$MAPPING.value=\$(PLOTS) \$\$ \"north\"" --set "$MAPPING.tenant=01ARZ3NDEKTSV4RRFFQ69G5FAV" --set "$MAPPING.group=01JF3Q7X8Y9Z0A1B2C3D4E5G3C" | group_claim)"
for wrong in "$MAPPING.value=:$MAPPING.value is required" "$MAPPING.tenant=north:$MAPPING.tenant is not a ULID" "$MAPPING.group=:$MAPPING.group is not a ULID"; do
    if output=$(run "$HELM" template garden-manager "$CHART" --values "$VALUES" --set images.tag="$TAG" --set "$MAPPING.value=plots" --set "$MAPPING.tenant=01ARZ3NDEKTSV4RRFFQ69G5FAV" --set "$MAPPING.group=01JF3Q7X8Y9Z0A1B2C3D4E5G3C" --set "${wrong%%:*}" 2>&1); then
        fail "the chart refuses ${wrong%%:*}"
    elif printf '%s\n' "$output" | grep -qF "${wrong#*:}"; then
        ok "the chart refuses ${wrong%%:*}: ${wrong#*:}"
    else
        fail "the chart refuses ${wrong%%:*}, naming it"
        printf '%s\n' "$output" | tail -n 3 | sed 's/^/      /'
    fi
done

# secret_links <routers>: starts Traefik with an access log and the routers of web as a JSON object, and prints the
# paths it logs of requests with and without a token; an empty log says that nothing was routed.
secret_links() {
    routers=$(mktemp)
    chmod 644 "$routers"
    printf '{"http":{"routers":%s,"services":{"web":{"loadBalancer":{"servers":[{"url":"http://127.0.0.1:1"}]}}}}}' "$1" > "$routers"
    traefik=gm-chart-traefik-$$
    docker run --detach --name "$traefik" --volume "$routers:/routers.yaml:ro" "$TRAEFIK" \
        --providers.file.filename=/routers.yaml --entrypoints.web.address=:80 --ping --accesslog --accesslog.format=json > /dev/null
    for _ in $(seq 1 30); do
        docker exec "$traefik" traefik healthcheck --ping > /dev/null 2>&1 && break
        sleep 1
    done
    for path in '/plain' '/invitation?token=SECRET1' '/invitation?lang=en&token=SECRET2' '/invitation?%74oken=SECRET3' '/invitation?token=&token=SECRET4' '/invitation?token='; do
        docker exec "$traefik" wget -q -O /dev/null --header "Host: $2" "http://127.0.0.1$path" > /dev/null 2>&1
    done
    docker logs "$traefik" 2>&1 | grep -o '"RequestPath":"[^"]*"\|SECRET[0-9]'
    docker rm --force "$traefik" > /dev/null 2>&1
    rm -f "$routers"
}
logged=$(printf '"RequestPath":"/plain"\n"RequestPath":"/invitation?token="')
expect 'Traefik logs no request of web with a token in a cell' "$logged" \
    "$(secret_links "$(printf '%s\n' "$manifests" | yq -o=json -I=0 'select(.kind == "IngressRoute" and .metadata.name == "web") | .spec.routes | map({"rule": .match, "service": "web"} + ({"observability": .observability} | select(.observability != null) // {})) | to_entries | map({"key": "web" + (.key | tostring), "value": .value}) | from_entries')" app.cell.example.test)"
expect 'nor in the development stack' "$logged" \
    "$(secret_links "$(yq -o=json -I=0 '.services.web.labels | {"web": {"rule": .["traefik.http.routers.web.rule"], "service": "web"}, "web-secret": {"rule": .["traefik.http.routers.web-secret.rule"], "service": "web", "observability": {"accessLogs": .["traefik.http.routers.web-secret.observability.accesslogs"] == "true", "tracing": .["traefik.http.routers.web-secret.observability.tracing"] == "true"}}}' apps/web/compose.yaml)" app.gm.localtest.me)"

printf '\n== Order\n'
expect 'the migrations and a run of the partition job are hooks of every sync' \
    'audit-migrate Sync
audit-partitions-sync Sync
identity-migrate Sync
notification-migrate Sync' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Job") | .metadata.name + " " + .metadata.annotations["argocd.argoproj.io/hook"]' | sort)"
wave() { printf '%s\n' "$manifests" | yq -N "select($1) | .metadata.annotations[\"argocd.argoproj.io/sync-wave\"]" | sort -n; }
migrations=$(wave '.kind == "Job" and (.metadata.name | test("-migrate$"))' | tail -n 1)
workloads=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and (.metadata.name | test("^(web|identity|audit|notification)")) or .kind == "CronJob") | .metadata.annotations["argocd.argoproj.io/sync-wave"]' | sort -n | head -n 1)
stores=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Cluster" or .kind == "Kafka" or .kind == "KafkaTopic" or .kind == "ExternalSecret") | .metadata.annotations["argocd.argoproj.io/sync-wave"]' | sort -n | tail -n 1)
if [ "$stores" -lt "$migrations" ] && [ "$migrations" -lt "$workloads" ]; then
    ok "the databases, Kafka and the secrets (wave $stores) come before the migrations ($migrations), and these before the workloads ($workloads)"
else
    fail "the databases, Kafka and the secrets (wave $stores) come before the migrations ($migrations), and these before the workloads ($workloads)"
fi
partitions=$(wave '.metadata.name == "audit-partitions-sync"')
alerts=$(wave '.kind == "VMRule"' | head -n 1)
if [ "$migrations" -lt "$partitions" ] && [ "$partitions" -lt "$alerts" ]; then
    ok "the partition job of the sync (wave $partitions) runs after the migrations ($migrations) and before the alerts ($alerts)"
else
    fail "the partition job of the sync (wave $partitions) runs after the migrations ($migrations) and before the alerts ($alerts)"
fi

printf '\n== Certificate\n'
expect 'without a TLS Secret, the cell issues one certificate for web and the traces route from its issuer' \
    'web-tls app.cell.example.test,traces.cell.example.test letsencrypt-production' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Certificate") | .spec.secretName + " " + (.spec.dnsNames | join(",")) + " " + .spec.issuerRef.name')"
expect 'the routes of web and the traces present it' \
    'traces web-tls
web web-tls' \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "IngressRoute") | .metadata.name + " " + .spec.tls.secretName' | sort)"
existing=$(render --set web.tls.secretName=wildcard-tls)
expect 'with a TLS Secret, the cell issues no certificate and both routes present that Secret' \
    'traces wildcard-tls
web wildcard-tls' \
    "$(printf '%s\n' "$existing" | yq -N 'select(.kind == "Certificate" or .kind == "IngressRoute") | .metadata.name + " " + (.spec.tls.secretName // .kind)' | sort)"

printf '\n== Containers\n'
expect 'every pod of the chart runs as the user of the images, not as root' \
    'true 10001' \
    "$(printf '%s\n' "$manifests" | yq -N '.. | select(has("containers")) | (.securityContext.runAsNonRoot | tostring) + " " + (.securityContext.runAsUser | tostring)' | sort -u)"
expect 'no container may gain privileges, and each drops every capability' \
    'false ALL' \
    "$(printf '%s\n' "$manifests" | yq -N '.. | select(has("containers")) | .containers[] | (.securityContext.allowPrivilegeEscalation | tostring) + " " + (.securityContext.capabilities.drop | join(","))' | sort -u)"
expect 'every container and every pod of an operator asks for memory and has a memory limit' \
    '' \
    "$(printf '%s\n' "$manifests" | yq -N '
        (.. | select(has("containers")) | .containers[] | select(.resources.requests.memory == null or .resources.limits.memory == null) | .name),
        (select(.kind == "Cluster" or .kind == "KafkaNodePool" or .kind == "VTSingle") | select(.spec.resources.requests.memory == null or .spec.resources.limits.memory == null) | .kind + " " + .metadata.name),
        (select(.kind == "Kafka") | select(.spec.entityOperator.topicOperator.resources.requests.memory == null or .spec.entityOperator.topicOperator.resources.limits.memory == null) | .metadata.name + " topic operator")')"
expect 'every container of the apps runs the image of the tag of the cell' \
    "$(printf 'ghcr.io/gardenmanager/audit:%s\nghcr.io/gardenmanager/identity:%s\nghcr.io/gardenmanager/notification:%s\nghcr.io/gardenmanager/web:%s' "$TAG" "$TAG" "$TAG" "$TAG")" \
    "$(printf '%s\n' "$manifests" | yq -N '.. | select(has("containers")) | .containers[].image | select(test("gardenmanager"))' | sort -u)"

printf '\n== Collector\n'
# The Collector of the cell, started with the image, arguments and configuration that the chart renders for it.
collector_config=$(mktemp)
chmod 644 "$collector_config"
printf '%s\n' "$manifests" | yq -N 'select(.kind == "ConfigMap" and .metadata.name == "otel-collector") | .data["config.yaml"]' > "$collector_config"
collector_pod=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and .metadata.name == "otel-collector") | .spec.template.spec.containers[0] | .image + " " + .volumeMounts[0].mountPath + " " + (.args | join(" "))')
collector_image=${collector_pod%% *}
collector_args=${collector_pod#* }
collector_mount=${collector_args%% *}
collector_args=${collector_args#* }
collector=gm-chart-collector-$$
trap 'docker rm --force "$collector" "gm-chart-traefik-$$" > /dev/null 2>&1; rm -rf "$collector_config" "$schemas"' EXIT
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

printf '\n== Settings\n'
defaults=$(render --set interim.allTenantsActive=false)
expect 'without the interim setting, audit keeps every tenant closed' \
    'false' \
    "$(printf '%s\n' "$defaults" | yq -N '.. | select(has("env")) | .env[] | select(.name == "INTERIM_ALL_TENANTS_ACTIVE") | .value' | sort -u)"
expect 'the chart closes it by default' \
    'false' "$(yq '.interim.allTenantsActive | tostring' "$CHART/values.yaml")"
expect 'browsers enforce the Content Security Policy of web, and only report it with the setting' \
    'false true' \
    "$(for values in false true; do
        render --set "web.contentSecurityPolicy.reportOnly=$values" | yq -N 'select(.kind == "Deployment" and .metadata.name == "web") | .spec.template.spec.containers[0].env[] | select(.name == "CSP_REPORT_ONLY") | .value'
    done | paste -s -d ' ' -)"
expect 'the chart enforces it by default' \
    'false' "$(yq '.web.contentSecurityPolicy.reportOnly | tostring' "$CHART/values.yaml")"
for required in images.tag web.host oidc.issuer cell.namespace audit.partitions.retentionMonths telemetry.traces.entryPoints mailer.host mailer.from externalSecrets.smtpPassword.key notification.publicKey externalSecrets.notificationPrivateKey.key; do
    if output=$(run "$HELM" template garden-manager "$CHART" --values "$VALUES" --set images.tag="$TAG" --set "$required=" 2>&1); then
        fail "the chart refuses to render without $required"
    elif printf '%s\n' "$output" | grep -qF "$required is required"; then
        ok "the chart refuses to render without $required"
    else
        fail "the chart refuses to render without $required, naming it"
        printf '%s\n' "$output" | tail -n 3 | sed 's/^/      /'
    fi
done

if helm lint --strict "$CHART" --values "$VALUES" --set images.tag= > /dev/null; then
    fail 'helm lint fails on values the chart refuses'
else
    ok 'helm lint fails on values the chart refuses'
fi
if render --set images.tag= > /dev/null 2>&1; then
    fail 'the render fails on values the chart refuses'
else
    ok 'the render fails on values the chart refuses'
fi

printf '\n'
if [ "$failures" -gt 0 ]; then
    echo "$failures check(s) failed."
    exit 1
fi
echo 'Every check passed.'
