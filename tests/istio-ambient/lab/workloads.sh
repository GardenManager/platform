#!/bin/bash
# Installs what runs on the cluster before the mesh: Traefik, the operators, Temporal, a cell in small and workloads
# that stay outside.

# shellcheck source=/dev/null
. "$(dirname "$0")/lib.sh"
# shellcheck source=/dev/null
. "$(dirname "$0")/cell.sh"

chart() {
    local release=$1 namespace=$2 name=$3 version=$4
    shift 4
    helm upgrade --install "$release" "$name" --version "$version" --namespace "$namespace" --create-namespace "$@" > "/lab/log/helm-$release.log" 2>&1 \
        || { cat "/lab/log/helm-$release.log" >&2; return 1; }
}

lab_config() {
    kubectl create namespace "$1" --dry-run=client -o yaml | kubectl apply -f - > /dev/null
    kubectl -n "$1" create configmap lab --from-file=/spike/manifests/lab.py --dry-run=client -o yaml | kubectl apply -f - > /dev/null
}

log 'Operators, Traefik and the workloads outside'
helm repo add traefik https://traefik.github.io/charts > /dev/null
helm repo add cnpg https://cloudnative-pg.github.io/charts > /dev/null
helm repo add temporal https://go.temporal.io/helm-charts > /dev/null
lab_config outside
kubectl apply -f /spike/manifests/outside.yaml > /dev/null
kubectl create namespace cache > /dev/null
kubectl -n cache create deployment valkey --image=valkey/valkey:9.2.2-trixie@sha256:4f4df4329a2987d49cc51196136f523cbba2f8bd331cca23a7d85ca058e2d28d --port=6379 > /dev/null
kubectl -n cache expose deployment valkey --port=6379 > /dev/null
kubectl -n kube-system rollout status deployment/local-path-provisioner --timeout=300s > /dev/null
chart traefik traefik traefik/traefik "$TRAEFIK_CHART" --values /spike/manifests/traefik.yaml --wait --timeout 5m &
chart cnpg cnpg-system cnpg/cloudnative-pg "$CNPG_CHART" --wait --timeout 5m &
chart strimzi messaging oci://quay.io/strimzi-helm/strimzi-kafka-operator "$STRIMZI_CHART" --set watchAnyNamespace=true --wait --timeout 5m &
for job in $(jobs -p); do wait "$job"; done

log 'The cell and Temporal'
{
    cell_config
    for s in identity audit notification; do database $s; done
    cell_kafka
} | kubectl apply -f - > /dev/null
kubectl create namespace temporal > /dev/null
temporal_database | kubectl apply -f - > /dev/null
kubectl -n cell wait cluster --all --for=condition=Ready --timeout=420s > /dev/null &
kubectl -n cell wait kafka/kafka --for=condition=Ready --timeout=420s > /dev/null &
kubectl -n temporal wait cluster --all --for=condition=Ready --timeout=420s > /dev/null &
for job in $(jobs -p); do wait "$job"; done
chart temporal temporal temporal/temporal "$TEMPORAL_CHART" --values /spike/manifests/temporal.yaml --wait --timeout 5m &
temporal_installed=$!
{
    job identity identity-migrate '[php, bin/console, "doctrine:migrations:migrate", --no-interaction, --allow-no-migration]'
    job audit audit-migrate '[php, bin/console, "doctrine:migrations:migrate", --no-interaction, --allow-no-migration]'
    job notification notification-migrate '[php, bin/console, "doctrine:migrations:migrate", --no-interaction, --allow-no-migration]'
} | kubectl apply -f - > /dev/null
kubectl -n cell wait job --all --for=condition=Complete --timeout=300s > /dev/null
{
    for s in web identity audit notification; do service $s; done
    worker identity identity-relay '[php, bin/console, "outbox:relay"]'
    worker audit audit-consumer '[php, bin/console, "events:consume"]'
    job audit audit-partitions '[php, bin/console, "audit:partitions:maintain"]'
} | kubectl apply -f - > /dev/null
kubectl apply -f /spike/manifests/routes.yaml > /dev/null
kubectl -n cell wait job --all --for=condition=Complete --timeout=300s > /dev/null
kubectl -n cell wait deployment --all --for=condition=Available --timeout=300s > /dev/null
kubectl -n outside rollout status daemonset/watch --timeout=120s > /dev/null
wait $temporal_installed
log 'The workloads run'
