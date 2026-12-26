# shellcheck shell=bash
# Installs, configures and removes Istio ambient. With a CNI that K3s does not bundle, containerd reads /etc/cni/net.d
# and /opt/cni/bin, so global.platform=k3s stays unset.

istio_chart() {
    local release=$1 chart=$2
    shift 2
    helm upgrade --install "$release" "istio/$chart" --version "$ISTIO_VERSION" --namespace istio-system \
        --create-namespace --set profile=ambient --wait --timeout 5m "$@" > "/lab/log/helm-$release.log" 2>&1 \
        || { cat "/lab/log/helm-$release.log" >&2; return 1; }
}

mesh_install() {
    helm repo add istio https://blob.istio.io/istio-release/charts > /dev/null
    [ -s "/cache/gateway-api-$GATEWAY_API_VERSION.yaml" ] || curl --fail --silent --location --retry 3 \
        "https://github.com/kubernetes-sigs/gateway-api/releases/download/$GATEWAY_API_VERSION/standard-install.yaml" \
        --output "/cache/gateway-api-$GATEWAY_API_VERSION.yaml"
    kubectl apply --server-side --force-conflicts -f "/cache/gateway-api-$GATEWAY_API_VERSION.yaml" > /dev/null
    istio_chart istio-base base --set defaultRevision=default
    istio_chart istiod istiod
    istio_chart istio-cni cni "$@"
    istio_chart ztunnel ztunnel
}

# The order matters: pods leave the mesh before the node agent that would take them out goes away.
mesh_remove() {
    local release
    for release in ztunnel istio-cni istiod istio-base; do
        helm uninstall "$release" --namespace istio-system --wait > /dev/null 2>&1 || true
    done
    kubectl delete namespace istio-system --wait=true > /dev/null 2>&1 || true
    kubectl get crd -o name | grep istio.io | xargs -r kubectl delete > /dev/null
}

# cilium_apply <values file>: what the playbook of a cluster like ours runs, then the seconds until every agent runs it.
cilium_apply() {
    cilium upgrade --version "$CILIUM_VERSION" --helm-values "$1" --wait > /lab/log/cilium-upgrade.log 2>&1 \
        || { tail -20 /lab/log/cilium-upgrade.log >&2; return 1; }
    kubectl -n kube-system rollout status daemonset/cilium --timeout=10m > /dev/null
    cilium status --wait --wait-duration=5m > /lab/log/cilium-status.log 2>&1
}

enrol() { kubectl label namespace "$1" istio.io/dataplane-mode=ambient --overwrite > /dev/null; }
leave() { kubectl label namespace "$1" istio.io/dataplane-mode- > /dev/null; }
