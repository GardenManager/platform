#!/bin/sh
# make test-chart: lints the chart of deploy/charts with the values of every cell of deploy/environments, validates what
# it renders and the Argo CD manifests of deploy/argocd against the schemas of their kinds, and checks the contract of
# the chart: the topics of contracts/events/topics.csv, the alerts of docker/vmalert/rules, the roles of the databases,
# the order of migrations and workloads, the containers' security and the settings it refuses to render without.
# Helm, kubeconform and yq run in containers. Run from the repository root.
set -u

HELM=alpine/helm:3.19.0@sha256:aef9b56f64e866207d9591d0abd8f6d767b36aadd12edf68f8a719716d9d29c9
KUBECONFORM=ghcr.io/yannh/kubeconform:v0.7.0@sha256:85dbef6b4b312b99133decc9c6fc9495e9fc5f92293d4ff3b7e1b30f5611823c
YQ=mikefarah/yq:4.50.1@sha256:4facc66fdcc785ec961ef7f2185f53f862f462eefe1d50c2eb311c2bb26823e3
# The JSON schemas of the custom resources, at a fixed commit of the catalog.
CRDS='https://raw.githubusercontent.com/datreeio/CRDs-catalog/c8d113b36f975e6aa942b34a80a2074d242dea08/{{.Group}}/{{.ResourceKind}}_{{.ResourceAPIVersion}}.json'
CHART=deploy/charts/garden-manager
TAG=0123456789abcdef0123456789abcdef01234567

failures=0
ok() { printf 'ok    %s\n' "$*"; }
fail() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }

run() {
    image=$1
    shift
    docker run --rm -i -u "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD:/repo:ro" -w /repo "$image" "$@"
}
helm() { run "$HELM" "$@" 2>&1 | grep -v 'found symbolic link in path'; }
yq() { run "$YQ" "$@"; }

# render <values file> [helm arguments]: the manifests of the chart for a cell.
render() {
    values=$1
    shift
    run "$HELM" template garden-manager "$CHART" --namespace garden-manager --values "$values" --set images.tag="$TAG" "$@" 2> /dev/null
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

cells=$(ls deploy/environments/*/values.yaml)
for values in $cells; do
    cell=${values#deploy/environments/}
    cell=${cell%/values.yaml}
    printf '\n== Cell %s\n' "$cell"
    if output=$(helm lint --strict "$CHART" --values "$values" --set images.tag="$TAG"); then
        ok 'helm lint --strict'
    else
        fail 'helm lint --strict'
        printf '%s\n' "$output" | sed 's/^/      /'
    fi
    if output=$(render "$values" | run "$KUBECONFORM" -strict -summary -schema-location default -schema-location "$CRDS" -); then
        ok "the manifests match their schemas: $(printf '%s\n' "$output" | tail -n 1)"
    else
        fail 'the manifests match their schemas'
        printf '%s\n' "$output" | sed 's/^/      /'
    fi
done

values=deploy/environments/homelab/values.yaml
manifests=$(render "$values")

printf '\n== Argo CD\n'
if output=$(run "$KUBECONFORM" -strict -summary -schema-location default -schema-location "$CRDS" deploy/argocd); then
    ok "the Argo CD manifests match their schemas: $(printf '%s\n' "$output" | tail -n 1)"
else
    fail 'the Argo CD manifests match their schemas'
    printf '%s\n' "$output" | sed 's/^/      /'
fi
expect 'the application of the cell deploys the chart with the values of its cell' \
    "deploy/charts/garden-manager ../../environments/homelab/values.yaml" \
    "$(yq '.spec.source.path + " " + .spec.source.helm.valueFiles[0]' deploy/argocd/garden-manager.yaml)"
expect 'the application of the cell syncs automatically and prunes' \
    'true true' "$(yq '(.spec.syncPolicy.automated.prune | tostring) + " " + (.spec.syncPolicy.automated.selfHeal | tostring)' deploy/argocd/garden-manager.yaml)"

printf '\n== Topics\n'
expected=$(tail -n +2 contracts/events/topics.csv | grep -v '^$' | sort)
actual=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "KafkaTopic") | .spec.topicName + "," + (.spec.partitions | tostring) + "," + (.spec.config["retention.ms"] | tostring) + "," + .spec.config["cleanup.policy"]' | sort)
expect 'every topic of contracts/events/topics.csv is a KafkaTopic with its partitions, retention and cleanup policy' \
    "$expected" "$actual"
expect 'every topic belongs to the Kafka cluster of the cell' \
    'kafka' "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "KafkaTopic") | .metadata.labels["strimzi.io/cluster"]' | sort -u)"

printf '\n== Alerts\n'
expect 'the VMRule holds the alerts of docker/vmalert/rules/audit.yaml' \
    "$(yq -N '.groups[].rules[].alert' docker/vmalert/rules/audit.yaml)" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "VMRule") | .spec.groups[].rules[].alert')"

printf '\n== Databases\n'
expect 'app is subject to row-level security and system bypasses it, in each database' \
    "$(printf 'audit_app false\naudit_system true\nidentity_app false\nidentity_system true')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Cluster") | .spec.managed.roles[] | .name + " " + (.bypassrls | tostring)' | sort)"
expect 'the owner of each database is the role of its initdb' \
    "$(printf 'audit audit_owner\nidentity identity_owner')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Cluster") | .spec.bootstrap.initdb.database + " " + .spec.bootstrap.initdb.owner' | sort)"
expect 'only the migrations and the partition job read the passwords of the owners' \
    "$(printf 'CronJob audit-partitions\nJob audit-migrate\nJob identity-migrate')" \
    "$(printf '%s\n' "$manifests" | yq -N 'select(.. | select(has("secretKeyRef")) | .secretKeyRef.name | test("-db-owner$")) | .kind + " " + .metadata.name' | sort -u)"

printf '\n== Order\n'
expect 'the migrations are hooks of every sync' \
    'Sync' "$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Job") | .metadata.annotations["argocd.argoproj.io/hook"]' | sort -u)"
migrations=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Job") | .metadata.annotations["argocd.argoproj.io/sync-wave"]' | sort -n | tail -n 1)
workloads=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Deployment" and (.metadata.name | test("^(web|identity|audit)")) or .kind == "CronJob") | .metadata.annotations["argocd.argoproj.io/sync-wave"]' | sort -n | head -n 1)
stores=$(printf '%s\n' "$manifests" | yq -N 'select(.kind == "Cluster" or .kind == "Kafka" or .kind == "KafkaTopic" or .kind == "ExternalSecret") | .metadata.annotations["argocd.argoproj.io/sync-wave"]' | sort -n | tail -n 1)
if [ "$stores" -lt "$migrations" ] && [ "$migrations" -lt "$workloads" ]; then
    ok "the databases, Kafka and the secrets (wave $stores) come before the migrations ($migrations), and these before the workloads ($workloads)"
else
    fail "the databases, Kafka and the secrets (wave $stores) come before the migrations ($migrations), and these before the workloads ($workloads)"
fi

printf '\n== Containers\n'
expect 'every pod of the chart runs as the user of the images, not as root' \
    'true 10001' \
    "$(printf '%s\n' "$manifests" | yq -N '.. | select(has("containers")) | (.securityContext.runAsNonRoot | tostring) + " " + (.securityContext.runAsUser | tostring)' | sort -u)"
expect 'no container may gain privileges, and each drops every capability' \
    'false ALL' \
    "$(printf '%s\n' "$manifests" | yq -N '.. | select(has("containers")) | .containers[] | (.securityContext.allowPrivilegeEscalation | tostring) + " " + (.securityContext.capabilities.drop | join(","))' | sort -u)"
expect 'every container of the apps runs the image of the tag of the cell' \
    "$(printf 'ghcr.io/gardenmanager/audit:%s\nghcr.io/gardenmanager/identity:%s\nghcr.io/gardenmanager/web:%s' "$TAG" "$TAG" "$TAG")" \
    "$(printf '%s\n' "$manifests" | yq -N '.. | select(has("containers")) | .containers[].image | select(test("gardenmanager"))' | sort -u)"

printf '\n== Settings\n'
defaults=$(render "$values" --set interim.allowAllPermissions=false --set interim.allTenantsActive=false)
expect 'without the interim settings, identity and audit keep every permission and tenant closed' \
    'false' \
    "$(printf '%s\n' "$defaults" | yq -N '.. | select(has("env")) | .env[] | select(.name == "INTERIM_ALLOW_ALL_PERMISSIONS" or .name == "INTERIM_ALL_TENANTS_ACTIVE") | .value' | sort -u)"
expect 'the chart closes them by default' \
    'false false' "$(yq '(.interim.allowAllPermissions | tostring) + " " + (.interim.allTenantsActive | tostring)' "$CHART/values.yaml")"
for required in images.tag web.host oidc.issuer cell.namespace audit.partitions.retentionMonths; do
    if output=$(run "$HELM" template garden-manager "$CHART" --values "$values" --set images.tag="$TAG" --set "$required=" 2>&1); then
        fail "the chart refuses to render without $required"
    elif printf '%s\n' "$output" | grep -qF "$required is required"; then
        ok "the chart refuses to render without $required"
    else
        fail "the chart refuses to render without $required, naming it"
        printf '%s\n' "$output" | tail -n 3 | sed 's/^/      /'
    fi
done

printf '\n'
if [ "$failures" -gt 0 ]; then
    echo "$failures check(s) failed."
    exit 1
fi
echo 'Every check passed.'
