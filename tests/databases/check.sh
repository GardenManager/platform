#!/bin/sh
# make test-databases: installs the chart of deploy/charts with Argo CD into a K3s of one node in one container, with the
# operators of CloudNativePG, External Secrets and cert-manager, the Barman Cloud plugin and a Garage, and checks the
# databases of the cell on a real CloudNativePG: the roles with their attributes and privileges, the audit log and the
# row-level security as the app role, the direct connection of the leader lock, a synchronous standby; OpenFGA and
# Temporal with their schemas, who may call them and what the job cell-bootstrap creates there; a second cell
# that shares both; a sync without changes; an
# earlier Temporal brought to the one of the chart; a pending and a failing migration; a backup and the restore of a point
# in time into a new cluster.
# tests/databases/check.sh [up|databases|servers|expected|sync|upgrade|migrations|restore|down]
# Without an argument it does everything and removes the cluster on exit. up leaves it running for the parts, which build
# on each other in this order; down removes it. Needs the prod images of identity, audit, notification, both Temporal
# workers and cell-bootstrap.
set -eu

K3S=rancher/k3s:v1.36.7-k3s1@sha256:554a006738a9a290295ac4bcd3c14ec850e75da3bec7b112da4131d5f9ab202f
HELM=alpine/helm:4.3.2@sha256:a3b9d617c0c30a6c488cebb429c4ba83995a26dc2184599af5fd408a361b2e67
CNPG_CHART=0.29.2
BARMAN_CHART=0.9.0
ARGOCD_CHART=10.20.4
EXTERNAL_SECRETS_CHART=2.15.0
CERT_MANAGER_CHART=v1.21.3
# The Temporal that the cell starts with, the release before that of the chart, and its server.
TEMPORAL_CHART=1.9.0
TEMPORAL_SERVER=1.32.3
SERVICES='identity audit notification identity-worker audit-worker cell-bootstrap'

COMPOSE_PROJECT_NAME=${COMPOSE_PROJECT_NAME:-$(sed -n "s/^COMPOSE_PROJECT_NAME=//p" .env)}
name=$COMPOSE_PROJECT_NAME-databases
work=var/test-databases
manifests=tests/databases/manifests

step() { printf '\n== %s\n' "$*"; }
ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*" >&2; exit 1; }
# expect <description> <expected> <actual>
expect() {
    [ "$2" = "$3" ] || { printf 'FAIL  %s\n      expected: %s\n      got:      %s\n' "$1" "$2" "$3" >&2; exit 1; }
    ok "$1"
}
# wait_for <seconds> <description> <command>...
wait_for() {
    seconds=$1
    description=$2
    shift 2
    deadline=$(($(date +%s) + seconds))
    until "$@" > /dev/null 2>&1; do
        [ "$(date +%s)" -lt "$deadline" ] || fail "$description within $seconds s"
        sleep 1
    done
}
kubectl() { docker exec -i "$name" kubectl "$@"; }
# The resources of the cell $app, whose Application and namespace have its name.
cell() { kubectl --namespace "$app" "$@"; }
helm() { docker run --rm --network "container:$name" -v "$PWD/$work/kubeconfig:/kubeconfig:ro" -v "$PWD/$manifests:/manifests:ro" -e KUBECONFIG=/kubeconfig "$HELM" "$@"; }
# install <release> <namespace> <repository> <chart> <version> [arguments]
install() {
    release=$1 namespace=$2 repository=$3 chart=$4 version=$5
    shift 5
    helm install "$release" "$chart" --repo "$repository" --version "$version" --namespace "$namespace" --create-namespace \
        --wait --timeout 5m "$@" > "$work/$release.log" 2>&1 || { cat "$work/$release.log" >&2; return 1; }
}

# sql <role> <database> <statement>: runs it over the network as the role.
sql() {
    [ -s "$work/$1.password" ] || cell get secret "${1%_*}-db-${1##*_}" --output 'jsonpath={.data.password}' | base64 -d > "$work/$1.password"
    cell exec -i "$primary" --container postgres -- env "PGPASSWORD=$(cat "$work/$1.password")" "PGSSLMODE=${sslmode:-prefer}" \
        psql --no-psqlrc -XAtq -v ON_ERROR_STOP=1 -h "$cluster-rw" -U "$1" -d "$2" -c "$3" 2>&1
}
admin() { cell exec -i "$primary" --container postgres -- psql --no-psqlrc -XAtq -v ON_ERROR_STOP=1 -d "$1" -c "$2"; }
# use <cluster>: the cluster that sql and admin talk to.
use() {
    cluster=$1
    primary=$(cell get cluster "$cluster" --output 'jsonpath={.status.currentPrimary}')
}
# refused <description> <message> <role> <database> <statement>
refused() {
    if output=$(sql "$3" "$4" "$5"); then
        fail "$1: it was allowed"
    fi
    case $output in
        *"$2"*) ok "$1" ;;
        *) fail "$1, with: $2; got: $output" ;;
    esac
}

# The settings of the cell that the check changes.
settings() {
    cat << END
images: {registry: $name.test, tag: $tag}
postgresql:
  installed:
    name: $cluster
    instances: 2
    size: 1Gi
    resources: {requests: {cpu: 50m, memory: 128Mi}, limits: {memory: 512Mi}}
    backup: {enabled: true, destinationPath: "s3://backups/cell", endpointUrl: "http://garage.garage.svc:3900"}
    recovery: {from: "$recovery", targetTime: "$target"}
END
    cat << END
openfga-server: {podAnnotations: {garden-manager/postgresql: $cluster}}
temporal-server:
  server:
    podAnnotations: {garden-manager/postgresql: $cluster}
END
    [ "$temporal" = "$TEMPORAL_SERVER" ] || return 0
    cat << END
    image: {tag: $TEMPORAL_SERVER}
  admintools: {image: {tag: $TEMPORAL_SERVER}}
END
}
# commit <message>: the chart of the working tree and the settings, on main of the repository that Argo CD reads.
commit() {
    rm -rf "$work/tree/deploy" "$work/tree/docker" "$work/tree/contracts"
    mkdir -p "$work/tree/docker"
    cp -a deploy contracts "$work/tree/"
    cp -a docker/postgres docker/vmalert "$work/tree/docker/"
    cp "$manifests/cell.yaml" "$manifests/second.yaml" "$work/tree/"
    if [ "$temporal" = "$TEMPORAL_SERVER" ]; then
        rm "$work"/tree/deploy/charts/garden-manager/charts/temporal-*.tgz
        cp "$work/temporal-$TEMPORAL_CHART.tgz" "$work/tree/deploy/charts/garden-manager/charts/"
        sed -i "/name: temporal/,/version:/s/version: .*/version: $TEMPORAL_CHART/" "$work/tree/deploy/charts/garden-manager/Chart.yaml"
    fi
    settings > "$work/tree/change.yaml"
    git -C "$work/tree" add --all
    git -C "$work/tree" -c user.name=check -c user.email=check@example.test -c commit.gpgsign=false commit --quiet --allow-empty --message "$1"
    git -C "$work/tree" push --quiet origin main
}
application() { kubectl --namespace argocd get application "$app" --output "jsonpath={$1}"; }
start_sync() {
    revision=$(git -C "$work/tree" rev-parse HEAD)
    kubectl --namespace argocd annotate application "$app" argocd.argoproj.io/refresh=normal --overwrite > /dev/null
    started=$(application .status.operationState.startedAt)
    kubectl --namespace argocd patch application "$app" --type merge \
        --patch "{\"operation\": {\"sync\": {\"revision\": \"$revision\", \"prune\": true, \"syncOptions\": [\"CreateNamespace=true\", \"ServerSideApply=true\"]}}}" > /dev/null
    wait_for 60 'Argo CD starts the sync' sync_started
}
sync_started() { [ "$(application .status.operationState.startedAt)" != "$started" ]; }
sync_ended() { case $(application .status.operationState.phase) in Succeeded | Failed | Error) ;; *) return 1 ;; esac; }
# synced <seconds>: the sync ends and succeeds.
synced() {
    wait_for "$1" 'the sync ends' sync_ended
    [ "$(application .status.operationState.phase)" = Succeeded ] || fail "the sync succeeds: $(application .status.operationState.message)"
}
# compare: Argo CD compares the cell with Git anew; $difference is its answer, Synced or OutOfSync with the names of the
# resources that differ. Not for a substitution, which would hide a failure.
compare() {
    kubectl --namespace argocd annotate application "$app" argocd.argoproj.io/refresh=hard --overwrite > /dev/null
    wait_for 60 'Argo CD compares' compared
    [ -z "$(application '.status.conditions[?(@.type=="ComparisonError")].message')" ] || fail 'Argo CD compares the cell with Git'
    difference=$(application .status.sync.status)
    for resource in $(application '.status.resources[?(@.status!="Synced")].name'); do difference="$difference $resource"; done
}
compared() { refresh=$(application '.metadata.annotations') && [ -n "$refresh" ] && case $refresh in *argoproj.io/refresh*) return 1 ;; esac; }
created() { cell get "$1" "$2" --output 'jsonpath={.metadata.creationTimestamp}'; }
# The image of every pod of audit that is ready.
serving() { cell get pods --selector app.kubernetes.io/name=audit --output 'jsonpath={range .items[?(@.status.containerStatuses[0].ready==true)]}{.spec.containers[0].image}{"\n"}{end}' | sort -u | paste -s -d ' ' -; }

absent() {
    if docker container inspect "$name" > /dev/null 2>&1; then
        fail "the container $name exists already; remove it with: sh tests/databases/check.sh down"
    fi
}
up() {
    absent
    step 'A cluster of one node with the operators'
    rm -rf "$work"
    mkdir -p "$work"
    git init --quiet --bare --initial-branch=main "$work/repository.git"
    git clone --quiet "$work/repository.git" "$work/tree" 2> /dev/null
    git -C "$work/tree" switch --quiet --orphan main
    # Without br_netfilter on the host, the answer of a service on the same node misses its translation; masqueraded, it
    # passes the node.
    docker run --detach --privileged --name "$name" --hostname "$name" --tmpfs /run --tmpfs /var/run \
        -v "$PWD/$work/repository.git:/repository:ro" "$K3S" \
        server --disable=traefik,servicelb,metrics-server --disable-cloud-controller --disable-network-policy --kube-proxy-arg=masquerade-all=true > /dev/null
    images &
    images=$!
    docker run --rm -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD/$work:/work" "$HELM" \
        pull temporal --repo https://go.temporal.io/helm-charts --version "$TEMPORAL_CHART" --destination /work
    wait_for 90 'K3s starts' node_ready
    docker exec "$name" cat /etc/rancher/k3s/k3s.yaml > "$work/kubeconfig"
    install cnpg cnpg-system https://cloudnative-pg.github.io/charts cloudnative-pg "$CNPG_CHART" &
    cnpg=$!
    install external-secrets external-secrets https://charts.external-secrets.io external-secrets "$EXTERNAL_SECRETS_CHART" &
    secrets=$!
    install argocd argocd https://argoproj.github.io/argo-helm argo-cd "$ARGOCD_CHART" --values /manifests/argo-cd.yaml &
    argocd=$!
    install cert-manager cert-manager https://charts.jetstack.io cert-manager "$CERT_MANAGER_CHART" --set crds.enabled=true
    install barman cnpg-system https://cloudnative-pg.github.io/charts plugin-barman-cloud "$BARMAN_CHART"
    for job in $cnpg $secrets $argocd $images; do wait "$job"; done
    kubectl apply --server-side --filename - < "$manifests/cluster.yaml" > /dev/null
    kubectl --namespace garage rollout status deployment/garage --timeout 120s > /dev/null
    garage layout assign --zone test --capacity 1G "$(garage node id --quiet | cut -d @ -f 1)" > /dev/null
    garage layout apply --version 1 > /dev/null
    garage bucket create backups > /dev/null
    garage key import --yes GK0123456789abcdef01234567 0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef > /dev/null
    garage bucket allow --read --write backups --key GK0123456789abcdef01234567 > /dev/null
    ok 'CloudNativePG, the Barman Cloud plugin, External Secrets, Argo CD and Garage run'
}
node_ready() { kubectl wait --for=condition=Ready node --all --timeout 1s; }
garage() { kubectl --namespace garage exec deployment/garage -- /garage "$@" 2> "$work/garage.log"; }
# The prod images as version 1; version 2 of audit has a pending migration and version 3 a failing one besides.
images() {
    for service in $SERVICES; do
        for version in v1 v2 v3; do docker tag "$COMPOSE_PROJECT_NAME-$service-prod" "$name.test/$service:$version"; done
    done
    image v2 v1 Version20990101000000.php
    image v3 v2 Version20990102000000.php
    # containerd restarts while K3s starts.
    wait_for 120 'K3s starts' node_ready
    # shellcheck disable=SC2046
    docker save $(for service in $SERVICES; do for version in v1 v2 v3; do echo "$name.test/$service:$version"; done; done) |
        docker exec -i "$name" ctr --namespace k8s.io images import - > "$work/images.log"
}
image() { printf 'FROM %s\nCOPY %s /app/migrations/\n' "$name.test/audit:$2" "$3" | docker build --quiet --tag "$name.test/audit:$1" --file - tests/databases/fixture > /dev/null; }

databases() {
    step 'The first sync'
    commit 'the cell'
    kubectl apply --filename - < "$manifests/application.yaml" > /dev/null
    start_sync
    synced 420
    ok 'Argo CD creates the cluster, the databases and the roles, runs the migrations and starts the services'
    use "$cluster"

    step 'The roles'
    expect 'only system bypasses row-level security, and no role has another attribute or a membership' \
        "$(for service in audit identity notification; do printf '%s_app f\n%s_owner f\n%s_system t\n' $service $service $service; done; printf 'openfga f\ntemporal f\n')" \
        "$(admin postgres "SELECT rolname || ' ' || CASE WHEN rolbypassrls THEN 't' ELSE 'f' END FROM pg_roles r WHERE rolname ~ '(_(owner|app|system)|openfga|temporal)\$' AND rolcanlogin AND rolinherit AND rolconnlimit = -1 AND rolvaliduntil IS NULL AND NOT (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication) AND NOT EXISTS (SELECT FROM pg_auth_members WHERE r.oid IN (member, roleid)) ORDER BY 1")"
    for service in identity audit notification; do
        expect "${service}_owner owns the database $service, where only its roles have privileges" \
            "${service}_owner ${service}_app=c ${service}_owner=CTc ${service}_system=c" \
            "$(admin postgres "SELECT pg_get_userbyid(datdba) || ' ' || (SELECT string_agg(coalesce(nullif(split_part(acl::text, '/', 1), ''), 'PUBLIC'), ' ' ORDER BY acl::text) FROM unnest(datacl) AS acl) FROM pg_database WHERE datname = '$service'")"
        for role in app system; do
            refused "${service}_$role cannot create a table" 'permission denied for schema public' "${service}_$role" "$service" 'CREATE TABLE forbidden (id int)'
            refused "nor a temporary one" 'permission denied to create temporary tables' "${service}_$role" "$service" 'CREATE TEMPORARY TABLE forbidden (id int)'
            refused "nor change one" 'must be owner of table doctrine_migration_versions' "${service}_$role" "$service" 'ALTER TABLE doctrine_migration_versions ADD COLUMN forbidden int'
            refused "nor a large object" 'permission denied for function lo_create' "${service}_$role" "$service" 'SELECT lo_create(0)'
        done
    done
    for database in identity app postgres template1 openfga temporal temporal_visibility; do
        refused "no role of audit reaches the database $database" 'pg_hba.conf rejects connection' audit_owner "$database" 'SELECT 1'
    done
    sslmode=disable
    refused 'a connection without TLS is refused' 'no encryption' audit_app audit 'SELECT 1'
    sslmode=
    expect 'the services connect with TLS' 't' "$(admin postgres "SELECT bool_and(ssl) FROM pg_stat_ssl JOIN pg_stat_activity USING (pid) WHERE usename ~ '_(app|system)\$'")"

    step 'The audit log and the row-level security'
    tenant=0190a5c0-0000-7000-8000-000000000001
    sql audit_app audit "BEGIN; SELECT set_config('app.tenant_id', '$tenant', true); INSERT INTO audit_entry (id, tenant_id, source_event_id, occurred_at, actor, action, resource_type, resource_id, trace_id) VALUES ('$tenant', '$tenant', '$tenant', now(), 'service:check', 'create', 'check.row', '$tenant', repeat('0', 32)); COMMIT" > /dev/null
    for role in app system; do
        for table in audit_entry "$(admin audit "SELECT tableoid::regclass FROM audit_entry")"; do
            refused "audit_$role cannot update $table" "permission denied for table $table" "audit_$role" audit "UPDATE $table SET action = 'x'"
            refused 'nor delete from it' "permission denied for table $table" "audit_$role" audit "DELETE FROM $table"
        done
    done
    expect 'app sees no row without a tenant' 0 "$(sql audit_app audit 'SELECT count(*) FROM audit_entry')"
    expect 'nor that of another tenant' 0 "$(sql audit_app audit "BEGIN; SET LOCAL app.tenant_id = '0190a5c0-0000-7000-8000-000000000002'; SELECT count(*) FROM audit_entry; COMMIT")"
    expect 'and sees its own' 1 "$(sql audit_app audit "BEGIN; SET LOCAL app.tenant_id = '$tenant'; SELECT count(*) FROM audit_entry; COMMIT")"
    expect 'every table with a tenant forces row-level security' 't t t' \
        "$(for service in identity audit notification; do admin $service "SELECT count(*) > 0 AND bool_and(relrowsecurity AND relforcerowsecurity) FROM pg_class JOIN pg_attribute ON attrelid = pg_class.oid WHERE attname = 'tenant_id' AND relkind IN ('r', 'p') AND relnamespace = 'public'::regnamespace"; done | paste -s -d ' ' -)"

    step 'The connections'
    wait_for 60 'a relay of audit takes the leader lock' leads 1
    sleep 5
    expect 'one of two relays holds the leader lock, and keeps it' '1 2' "$(admin postgres "$leaders") $(cell get deployment audit-relay --output 'jsonpath={.status.availableReplicas}')"
    expect 'a commit waits for the standby' 'quorum' "$(admin postgres 'SELECT sync_state FROM pg_stat_replication')"
}
leaders="SELECT count(*) FROM pg_locks JOIN pg_stat_activity USING (pid) WHERE locktype = 'advisory' AND usename = 'audit_system'"
leads() { [ "$(admin postgres "$leaders")" -eq "$1" ]; }

# The versions of the schemas of OpenFGA and Temporal with their number of updates.
schemas() {
    admin openfga 'SELECT max(version_id), count(*) FROM goose_db_version'
    for database in temporal temporal_visibility; do
        admin "$database" 'SELECT curr_version, (SELECT count(*) FROM schema_update_history) FROM schema_version'
    done
}
# What the store and the namespace of the cell are.
bootstrapped() { cell get configmap openfga-store --output 'jsonpath={.data.storeId} {.data.modelId}'; }
# from_pod <script>: runs it in a pod of the image of the bootstrap, with the certificate of the clients of Temporal in
# /tls and the key of OpenFGA in $KEY.
from_pod() {
    cell delete pod check --ignore-not-found > /dev/null
    cell run check --image "$name.test/cell-bootstrap:v1" --restart Never --overrides "$(jq -n --arg image "$name.test/cell-bootstrap:v1" --arg script "$1" '{spec: {
        volumes: [{name: "tls", secret: {secretName: "temporal-client-tls"}}],
        containers: [{name: "check", image: $image, command: ["sh", "-c", $script], volumeMounts: [{name: "tls", mountPath: "/tls"}],
            env: [{name: "KEY", valueFrom: {secretKeyRef: {name: "openfga-api-key", key: "key"}}}]}]}}')" > /dev/null
    wait_for 60 'the pod of the check ends' pod_ended
    cell logs check
}
pod_ended() { case $(cell get pod check --output 'jsonpath={.status.phase}') in Succeeded | Failed) ;; *) return 1 ;; esac; }
servers() {
    step 'OpenFGA'
    use "$cluster"
    # shellcheck disable=SC2016
    expect 'it refuses a call without its key, one with another key, and answers one with it' '401 401 200' \
        "$(from_pod 'for header in "X-No: key" "Authorization: Bearer wrong" "Authorization: Bearer $KEY"; do curl --silent --output /dev/null --write-out "%{http_code}\n" --header "$header" http://openfga:8080/stores; done' | paste -s -d ' ' -)"
    expect 'the bootstrap created the one store of the cell with one model, whose ids the services get' \
        "garden-manager-databases $(bootstrapped)" \
        "$(admin openfga "SELECT string_agg(store.name || ' ' || store.id, ',') || ' ' || (SELECT string_agg(DISTINCT authorization_model_id, ',') FROM authorization_model) FROM store" )"
    cell delete job check-reconcile --ignore-not-found > /dev/null
    cell create job check-reconcile --from cronjob/identity-reconcile > /dev/null
    wait_for 60 'identity reads the tuples of the store with its key' cell wait --for condition=Complete job/check-reconcile --timeout 1s
    ok 'identity reads the tuples of the store with its key'

    step 'Temporal'
    frontend='--address temporal-frontend:7233 --tls'
    openssl req -x509 -newkey rsa:2048 -nodes -subj /CN=temporal-client -keyout "$work/own.pem" -out "$work/own.crt" 2> /dev/null
    own="$(base64 -w 0 "$work/own.crt") $(base64 -w 0 "$work/own.pem")"
    for client in 'without a certificate' 'with a certificate of its own'; do
        files=
        [ "$client" = 'without a certificate' ] || files='--tls-cert-path /tmp/own.crt --tls-key-path /tmp/own.key'
        output=$(from_pod "set -- $own; echo \$1 | base64 -d > /tmp/own.crt; echo \$2 | base64 -d > /tmp/own.key; timeout 20 temporal operator cluster health $frontend --tls-ca-path /tls/ca.crt $files" || true)
        case $output in
            *SERVING*) fail "the frontend refuses a client $client" ;;
            *certificate*) ok "the frontend refuses a client $client" ;;
            *) fail "the frontend refuses a client $client for that; got: $output" ;;
        esac
    done
    expect 'and lets in one with a certificate of the cell, which finds the namespace with its retention' '"garden-manager" "604800s"' \
        "$(from_pod "temporal operator namespace describe --namespace garden-manager --output json $frontend --tls-ca-path /tls/ca.crt --tls-cert-path /tls/tls.crt --tls-key-path /tls/tls.key" | jq '.namespaceInfo.name, .config.workflowExecutionRetentionTtl' | paste -s -d ' ' -)"
    for worker in identity-worker audit-worker; do
        expect "$worker is connected" 1 "$(cell get deployment "$worker" --output 'jsonpath={.status.availableReplicas}')"
    done
    id=0190a5c0-0000-7000-8000-000000000003
    admin identity "INSERT INTO workflow_start (tenant_id, id, workflow_type, workflow_id, task_queue, input, traceparent, created_at, next_attempt_at) VALUES ('$id', '$id', 'check', 'check/1', 'check', '[]', '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', now(), now())" > /dev/null
    wait_for 30 'the starter starts a workflow' no_start
    expect 'identity-starter starts a workflow with its certificate' '"check"' \
        "$(from_pod "temporal workflow describe --workflow-id check/1 --namespace garden-manager --output json $frontend --tls-ca-path /tls/ca.crt --tls-cert-path /tls/tls.crt --tls-key-path /tls/tls.key" | jq '.workflowExecutionInfo.type.name')"
    expect 'Temporal and OpenFGA connect with TLS' 't' "$(admin postgres "SELECT bool_and(ssl) FROM pg_stat_ssl JOIN pg_stat_activity USING (pid) WHERE usename IN ('openfga', 'temporal')")"
}

no_start() { [ "$(admin identity 'SELECT count(*) FROM workflow_start')" = 0 ]; }
expected() {
    step 'A second cell with the OpenFGA and the Temporal of the first'
    use "$cluster"
    store=$(bootstrapped)
    kubectl create namespace second > /dev/null
    for secret in openfga-api-key temporal-client-tls; do
        cell get secret "$secret" --output json | jq '{apiVersion, kind, type, data, metadata: {name: ("shared-" + .metadata.name)}}' |
            kubectl --namespace second apply --filename - > /dev/null
    done
    sed '/^kind: AppProject/,/^---/d; s/name: cell$/name: second/; s/namespace: cell}/namespace: second}/; s|/change.yaml|/change.yaml, /second.yaml|' "$manifests/application.yaml" |
        kubectl apply --filename - > /dev/null
    app=second
    start_sync
    synced 300
    ok 'Argo CD installs it'
    expect 'it brings no server of its own' '' "$(cell get deployments --selector 'app.kubernetes.io/name in (openfga,temporal)' --output name)"
    second=$(bootstrapped)
    wait_for 60 'its identity-worker connects' cell rollout status deployment/identity-worker --timeout 1s
    ok 'its identity-worker is connected with the certificate of its Secret'
    cell create job check-reconcile --from cronjob/identity-reconcile > /dev/null
    wait_for 60 'its identity reads the tuples with the key of its Secret' cell wait --for condition=Complete job/check-reconcile --timeout 1s
    ok 'its identity reads the tuples with the key of its Secret'
    app=cell
    expect 'each cell has its store' "$(printf 'garden-manager-databases %s\ngarden-manager-second %s' "${store% *}" "${second% *}")" \
        "$(admin openfga "SELECT name || ' ' || id FROM store ORDER BY name")"
    expect 'and its namespace of Temporal' 'garden-manager second' "$(admin temporal "SELECT string_agg(name, ' ' ORDER BY name) FROM namespaces WHERE name NOT LIKE 'temporal-%'")"
    kubectl --namespace argocd delete application second > /dev/null
    kubectl delete namespace second --timeout 180s > /dev/null
}

versions() { for service in identity audit notification; do admin $service 'SELECT max(executed_at), count(*) FROM doctrine_migration_versions'; done; }
generations() { cell get deployments,clusters.postgresql.cnpg.io,databases.postgresql.cnpg.io,certificates.cert-manager.io --output 'jsonpath={range .items[*]}{.kind}/{.metadata.name} {.metadata.generation}{"\n"}{end}'; }
sync() {
    step 'A sync without changes'
    use "$cluster"
    compare
    expect 'nothing differs from Git after a sync' Synced "$difference"
    admin audit 'GRANT TEMPORARY ON DATABASE audit TO audit_app; GRANT CREATE ON SCHEMA public TO audit_app' > /dev/null
    migrated=$(versions)
    schemas=$(schemas)
    bootstrapped=$(bootstrapped)
    generation=$(generations)
    job=$(created job audit-migrate)
    start_sync
    synced 180
    [ "$(created job audit-migrate)" != "$job" ] || fail 'the sync starts the migration jobs'
    expect 'the migration jobs run no migration' "$migrated" "$(versions)"
    expect 'the schema jobs change no schema of OpenFGA and Temporal' "$schemas" "$(schemas)"
    expect 'the bootstrap finds its store and its model again' "$bootstrapped" "$(bootstrapped)"
    expect 'nothing else changes' "$generation" "$(generations)"
    refused 'the jobs take back a privilege that somebody granted' 'permission denied to create temporary tables' audit_app audit 'CREATE TEMPORARY TABLE forbidden (id int)'
    refused 'and one on the schema' 'permission denied for schema public' audit_app audit 'CREATE TABLE forbidden (id int)'
    compare
    expect 'and nothing differs from Git' Synced "$difference"
}

upgrade() {
    step 'Another version of the Temporal chart'
    use "$cluster"
    expect 'the cell runs the earlier Temporal' "$TEMPORAL_SERVER v1.14" "$(temporal_servers) v$(admin temporal_visibility 'SELECT curr_version FROM schema_version')"
    temporal=
    commit 'the Temporal of the chart'
    start_sync
    synced 300
    wait_for 120 'the new servers run' temporal_rolled_out
    updated=$(admin temporal_visibility "SELECT max(extract(epoch FROM update_time))::bigint FROM schema_update_history")
    pod=$(cell get pods --selector app.kubernetes.io/name=temporal,app.kubernetes.io/component=frontend --sort-by .metadata.creationTimestamp --output 'jsonpath={.items[-1:].metadata.creationTimestamp}')
    [ "$(date -d "$pod" +%s)" -ge "$updated" ] || fail "the new pod came at $pod, before the update of the schema at $(date -u -d "@$updated" +%FT%TZ)"
    expect 'the schema has a new version' v1.15 "v$(admin temporal_visibility 'SELECT curr_version FROM schema_version')"
    ok "and got it before the first pod of the new server started, $(date -u -d "@$updated" +%FT%TZ) and $pod"
    compare
    expect 'nothing differs from Git' Synced "$difference"
}
temporal_servers() { cell get deployments --selector app.kubernetes.io/name=temporal --output 'jsonpath={range .items[*]}{.spec.template.spec.containers[0].image}{"\n"}{end}' | sed 's/^[^:]*://; s/@.*//' | sort -u | paste -s -d ' ' -; }
temporal_rolled_out() { for process in frontend history matching worker; do cell rollout status "deployment/temporal-$process" --timeout 1s || return 1; done; }

migrations() {
    step 'A pending migration'
    use "$cluster"
    temporal=
    tag=v2
    commit 'a pending migration'
    start_sync
    wait_for 120 'the migration runs' migrating
    expect 'the old pods serve while it runs' "$name.test/audit:v1" "$(serving)"
    expect 'and no new one exists' v1 "$(versions_of_pods)"
    synced 300
    completed=$(cell get job audit-migrate --output 'jsonpath={.status.completionTime}')
    pod=$(cell get pods --selector app.kubernetes.io/name=audit --output 'jsonpath={.items[0].metadata.creationTimestamp}')
    [ "$(date -d "$pod" +%s)" -ge "$(date -d "$completed" +%s)" ] || fail "the new pod came at $pod, before the migration completed at $completed"
    ok "the new pods start after the migration job succeeded, $completed and $pod"
    expect 'the migration is applied' check_pending "$(admin audit "SELECT to_regclass('check_pending')")"

    step 'A failing migration'
    tag=v3
    commit 'a failing migration'
    start_sync
    wait_for 120 'the migration job fails once' failed_once
    # The job would try again for about 10 minutes.
    cell patch job audit-migrate --patch '{"spec": {"backoffLimit": 0}}' > /dev/null
    wait_for 120 'the sync ends' sync_ended
    expect 'the sync fails' Failed "$(application .status.operationState.phase)"
    expect 'the old version runs on' "$name.test/audit:v2" "$(serving)"
    expect 'and there is no pod of the new one' v2 "$(versions_of_pods)"
    tag=v2
    commit 'back to the version that runs'
    start_sync
    synced 180
    ok 'the earlier version syncs again'
}
migrating() { [ "$(admin audit "SELECT count(*) FROM pg_stat_activity WHERE query LIKE '%pg_sleep(15)%' AND usename = 'audit_owner'")" -gt 0 ]; }
failed_once() { [ "$(cell get job audit-migrate --output 'jsonpath={.status.failed}')" -ge 1 ] && [ "$(cell get job audit-migrate --output 'jsonpath={.spec.template.spec.containers[0].image}')" = "$name.test/audit:v3" ]; }
versions_of_pods() { cell get pods --selector 'app.kubernetes.io/name in (identity,audit,notification,audit-relay)' --output 'jsonpath={range .items[*]}{.spec.containers[0].image}{"\n"}{end}' | sed 's/.*://' | sort -u | paste -s -d ' ' -; }

restore() {
    step 'A backup and its restore'
    use "$cluster"
    temporal=
    tag=v2
    wait_for 180 'the first backup completes' backed_up
    ok 'the scheduled backup starts with a base backup at once'
    admin audit 'CREATE TABLE check_restore (id int); INSERT INTO check_restore VALUES (1)' > /dev/null
    sleep 2
    target=$(admin postgres "SELECT to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')")
    sleep 2
    admin audit 'INSERT INTO check_restore VALUES (2)' > /dev/null
    segment=$(admin postgres 'SELECT pg_walfile_name(pg_switch_wal())')
    wait_for 60 'the write-ahead log is archived' archived
    # The earlier cluster is down, as when it is lost.
    cell annotate cluster "$cluster" cnpg.io/hibernation=on > /dev/null
    wait_for 180 'the earlier cluster stops' stopped
    bootstrapped=$(bootstrapped)
    recovery=$cluster
    cluster=postgresql-restored
    commit 'restore a point in time'
    start_sync
    wait_for 420 'the services roll over to the new cluster' rolled_over
    ok 'the services roll over to a new cluster while the earlier one is down'
    use "$cluster"
    expect 'the new cluster holds what was there at the time, and nothing later' 1 "$(admin audit 'SELECT string_agg(id::text, $$ $$) FROM check_restore')"
    expect 'the services connect to it' t "$(admin postgres "SELECT count(*) > 0 FROM pg_stat_activity WHERE usename ~ '_(app|system)\$'")"
    expect 'OpenFGA and Temporal connect to it' 'openfga temporal' "$(admin postgres "SELECT string_agg(DISTINCT usename, ' ' ORDER BY usename) FROM pg_stat_activity WHERE usename IN ('openfga', 'temporal')")"
    expect 'and the store is that of before' "$bootstrapped" "$(bootstrapped)"
    refused 'its privileges are those of before' 'permission denied for schema public' audit_app audit 'CREATE TABLE forbidden (id int)'
    wait_for 180 'the new cluster is backed up' backed_up
    ok 'and it has a backup of its own'
    expect 'the earlier cluster stays until somebody deletes it' "$recovery" "$(cell get cluster "$recovery" --output 'jsonpath={.metadata.name}')"
    cell delete cluster "$recovery" --timeout 120s > /dev/null
    synced 180
    compare
    expect 'and then the sync ends and nothing differs from Git' Synced "$difference"
}
stopped() { [ "$(cell get cluster "$cluster" --output 'jsonpath={.status.conditions[?(@.type=="cnpg.io/hibernation")].status}')" = True ]; }
rolled_over() {
    for service in identity audit notification; do
        case $(cell get deployment "$service" --output 'jsonpath={.spec.template.spec.containers[0].env[?(@.name=="DATABASE_URL")].value}') in
            *"@$cluster-rw:"*) cell rollout status "deployment/$service" --timeout 1s || return 1 ;;
            *) return 1 ;;
        esac
    done
}
backed_up() { cell get backups --output "jsonpath={.items[?(@.spec.cluster.name==\"$cluster\")].status.phase}" | grep -q completed; }
archived() { [ "$(admin postgres "SELECT last_archived_wal >= '$segment' FROM pg_stat_archiver")" = t ]; }

down() {
    docker rm --force --volumes "$name" > /dev/null 2>&1 || true
    # shellcheck disable=SC2046
    docker image rm --force $(docker image ls --quiet "$name.test/*" --format '{{.Repository}}:{{.Tag}}') > /dev/null 2>&1 || true
}
# What helps to find the cause of a failure.
report() {
    {
        kubectl get pods --all-namespaces
        application .status.operationState.message
        echo
        cell get clusters.postgresql.cnpg.io,databases.postgresql.cnpg.io,backups.postgresql.cnpg.io,jobs
        for job in identity audit notification; do cell logs "job/$job-migrate" --all-containers --tail 20; done
        cell get events --sort-by .lastTimestamp | tail -n 30
    } >&2 || true
}
cleanup() {
    status=$?
    trap '' HUP INT TERM
    [ "$status" -eq 0 ] || report
    down
    exit "$status"
}

app=cell
tag=v1
temporal=$TEMPORAL_SERVER
cluster=postgresql
recovery=
target=
primary=
sslmode=
case ${1:-all} in
    up | databases | servers | expected | sync | upgrade | migrations | restore) "$1" ;;
    down) down ;;
    all)
        # Before the trap, which would remove the cluster of another run.
        absent
        trap cleanup EXIT
        trap 'exit 1' HUP INT TERM
        for part in up databases servers expected sync upgrade migrations restore; do "$part"; done
        printf '\n== all checks passed\n'
        ;;
    *) sed -n '11,14p' "$0"; exit 2 ;;
esac
