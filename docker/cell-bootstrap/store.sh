#!/bin/sh
# Creates the store $OPENFGA_STORE with the model of /contracts/authz in the OpenFGA at $FGA_API_URL as apply.sh does, and
# writes both ids to the ConfigMap openfga-store of the namespace of the pod.
set -eu

account=/var/run/secrets/kubernetes.io/serviceaccount
export OPENFGA_IDS_FILE=/tmp/openfga.env

# Connections that OpenFGA refuses while it starts.
i=0
until curl --silent --fail --max-time 5 --output /dev/null "$FGA_API_URL/healthz"; do
    i=$((i + 1))
    if [ "$i" -ge 60 ]; then
        echo "OpenFGA at $FGA_API_URL does not answer" >&2
        exit 1
    fi
    sleep 1
done
sh /bootstrap/apply.sh

# shellcheck source=/dev/null
. "$OPENFGA_IDS_FILE"
namespace=$(cat "$account/namespace")
jq -n --arg store "$OPENFGA_STORE_ID" --arg model "$OPENFGA_MODEL_ID" \
    '{apiVersion: "v1", kind: "ConfigMap", metadata: {name: "openfga-store"}, data: {storeId: $store, modelId: $model}}' |
    curl --silent --show-error --fail-with-body --max-time 30 --output /tmp/answer --cacert "$account/ca.crt" \
        --header "Authorization: Bearer $(cat "$account/token")" --header 'Content-Type: application/apply-patch+yaml' \
        --request PATCH --data-binary @- \
        "https://kubernetes.default.svc/api/v1/namespaces/$namespace/configmaps/openfga-store?fieldManager=cell-bootstrap&force=true" || {
    cat /tmp/answer >&2
    exit 1
}
echo 'Wrote the ids to the ConfigMap openfga-store.'
