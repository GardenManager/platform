#!/bin/bash
# The questions of the spike as assertions, on the cluster of up.sh with the workloads of workloads.sh. A check that
# fails says that Cilium, Istio, Traefik or an operator behaves differently from what the Service Mesh page records.

# shellcheck source=/dev/null
. "$(dirname "$0")/lib.sh"
# shellcheck source=/dev/null
. "$(dirname "$0")/mesh.sh"
# shellcheck source=/dev/null
. "$(dirname "$0")/probes.sh"
set +e

failures=0
section() { printf '\n%s == %s\n' "$(date +%H:%M:%S)" "$1"; }
measured() { printf '  measured  %s: %s\n' "$1" "$2"; }
# check <text> <command...>
check() {
    local text=$1 output
    shift
    if output=$("$@" 2>&1); then
        printf '  ok        %s\n' "$text"
    else
        printf '  FAILED    %s\n%s\n' "$text" "$(printf '%s' "$output" | tail -5 | cut -c1-400 | sed 's/^/            /')"
        failures=$((failures + 1))
    fi
}
is() { [ "$1" = "$2" ] || { echo "got '$1' instead of '$2'"; return 1; }; }
between() {
    [[ $1 =~ ^[0-9]+$ ]] || { echo "no measurement: '$1'"; return 1; }
    if [ "$1" -lt "$2" ] || [ "$1" -gt "$3" ]; then echo "$1 is not between $2 and $3"; return 1; fi
}
# becomes <seconds> <expected> <command...>: polls until the command prints the expected text.
becomes() {
    local deadline=$((SECONDS + $1)) expected=$2 got
    shift 2
    until got=$("$@" 2>/dev/null) && [ "$got" = "$expected" ]; do
        [ $SECONDS -lt $deadline ] || { echo "got '$got' instead of '$expected'"; return 1; }
        sleep 0.5
    done
}
says() {
    local text=$1 output
    shift
    output=$("$@" 2>&1)
    grep -qE -- "$text" <<< "$output" || { echo "$output"; return 1; }
}

cilium_setting() { kubectl -n kube-system get configmap cilium-config -o "jsonpath={.data.$1}"; }
# What is in force in every agent, and whether Cilium owns the CNI configuration: one line while the agents agree.
cilium_state() {
    local pod
    for pod in $(kubectl -n kube-system get pods -l k8s-app=cilium -o name); do
        kubectl -n kube-system exec "$pod" -c cilium-agent -- cilium-dbg status --verbose 2>/dev/null | awk -v exclusive="$(cilium_setting cni-exclusive)" '
            /^Routing:/ { routing = $NF } /^Masquerading:/ { masquerading = $2 } /Socket LB Coverage:/ { sockets = $NF }
            END { print "masquerading", masquerading, "routing", routing, "sockets", sockets, "exclusive", exclusive }'
    done | sort -u
}
before_mesh='masquerading BPF routing BPF sockets Full exclusive true'
cilium_roll() {
    kubectl -n kube-system rollout restart daemonset/cilium deployment/cilium-operator > /dev/null
    kubectl -n kube-system rollout status daemonset/cilium --timeout=5m > /dev/null
    kubectl -n kube-system rollout status deployment/cilium-operator --timeout=2m > /dev/null
    # The outage of the pods on the last node.
    sleep 20
}
# Both fail as well when the cluster does not answer.
only_cilium_changed() {
    local states changed
    states=$(pod_states)
    [ -n "$states" ] || { echo 'no pods read'; return 1; }
    changed=$(comm -13 /lab/pods-before - <<< "$states" | grep -v '^kube-system/cilium')
    is "$changed" ''
}
istio_gone() {
    local namespaces
    namespaces=$(kubectl get namespaces -o name) || return 1
    [ -n "$namespaces" ] || return 1
    kubectl get crd > /dev/null || return 1
    is "$(grep istio-system <<< "$namespaces")$(new_crds)" ''
}
chained() { local n; for n in $NODES; do node_ssh "$n" 'grep -q istio-cni /etc/cni/net.d/05-cilium.conflist && printf yes || printf no'; done; }
xff() { client "$@" | jq -r .xff; }
edge() { client_status 10.92.0.10 web.lab.test /health/ready; }
protocols() { istioctl ztunnel-config workloads | awk -v namespace="$1" '$1 == namespace { print $NF }' | sort -u | tr '\n' ' '; }
# member <deployment> <ambient|none>: through the pod template, as a chart would.
member() {
    local value='"ambient"'
    [ "$2" = ambient ] || value=null
    kubectl -n cell patch deployment "$1" --type=merge -p "{\"spec\":{\"template\":{\"metadata\":{\"labels\":{\"istio.io/dataplane-mode\":$value}}}}}" > /dev/null
    kubectl -n cell rollout status "deployment/$1" --timeout=120s > /dev/null
}
matrix() {
    local from to
    for from in web identity audit notification; do
        for to in web identity audit notification; do
            [ $from = $to ] || printf '%s>%s:%s ' $from $to "$(call cell deployment/$from http://$to:8080/health/live)"
        done
    done
}
without_web() { printf '%s' "$1" | sed 's/[a-z]*>web:[0-9]* //g'; }
restart_cell() {
    local d
    kubectl -n cell rollout restart deployment > /dev/null
    for d in web identity audit notification identity-relay audit-consumer; do
        kubectl -n cell rollout status "deployment/$d" --timeout=120s > /dev/null
    done
}
# pod_starts <namespace>: whether a new pod on node-1 gets its network within 15 s.
pod_starts() {
    kubectl -n "$1" delete pod starts --ignore-not-found --now > /dev/null 2>&1
    kubectl -n "$1" run starts --image=python:3.13-alpine@sha256:2dafa4c95926379dcc636436837cce19e084c7c42cf65f141e011529febca06e \
        --restart=Never --overrides='{"spec":{"nodeName":"node-1","terminationGracePeriodSeconds":1}}' -- sleep 600 > /dev/null 2>&1
    kubectl -n "$1" wait pod/starts --for=condition=Ready --timeout=15s > /dev/null 2>&1 && echo yes || echo no
}
park() { kubectl -n istio-system patch daemonset "$1" --type=merge -p '{"spec":{"template":{"spec":{"nodeSelector":{"parked":"true"}}}}}' > /dev/null 2>&1; }
unpark() {
    kubectl -n istio-system patch daemonset "$1" --type=json -p '[{"op":"remove","path":"/spec/template/spec/nodeSelector/parked"}]' > /dev/null 2>&1
    kubectl -n istio-system rollout status "daemonset/$1" --timeout=90s > /dev/null
}

if kubectl get namespace guarded > /dev/null 2>&1; then
    echo 'These checks ran on this cluster already; build another one.' >&2
    exit 1
fi

section 'Without the mesh'
kubectl create namespace guarded > /dev/null
kubectl -n guarded create configmap lab --from-file=/spike/manifests/lab.py > /dev/null
kubectl apply -f /spike/manifests/guarded.yaml > /dev/null 2>&1
kubectl label namespace guarded istio.io/dataplane-mode- > /dev/null
kubectl -n guarded rollout status deployment/echo --timeout=90s > /dev/null
kubectl -n guarded rollout status daemonset/watch --timeout=90s > /dev/null
check 'web answers through Traefik' becomes 60 200 edge
check 'Traefik passes the address of the client on' is "$(xff 10.92.0.10 echo.lab.test) $(xff 10.92.0.11 echo.lab.test)" '10.92.0.10 10.92.0.11'
check 'an event of identity reaches the audit log over PostgreSQL and Kafka' application_event 90
check 'Cilium masquerades and routes in eBPF, balances in the sockets of the pods and owns the CNI configuration' is "$(cilium_state)" "$before_mesh"
check 'no encryption of Cilium is on' is "$(kubectl -n kube-system get configmap cilium-config -o json | jq -r '[.data | to_entries[] | select(.key | test("^enable-(wireguard|ipsec|ztunnel)$")) | select(.value == "true")] | length')" 0
check 'no policy of Cilium exists, of layer 7 or any other' is "$(kubectl get ciliumnetworkpolicies,ciliumclusterwidenetworkpolicies -A -o name | wc -l)" 0

section 'The Cilium settings that Istio ambient needs'
pod_states > /lab/pods-before
cilium_apply /spike/cilium/values-ambient.yaml
check 'cilium upgrade writes the settings' is "$(cilium_setting cni-exclusive) $(cilium_setting bpf-lb-sock-hostns-only) $(cilium_setting enable-bpf-masquerade)" 'false true false'
check 'but restarts no agent, so none is in force' is "$(cilium_state)" 'masquerading BPF routing BPF sockets Full exclusive false'
(while :; do client_status 10.92.0.10 echo.lab.test; birdc show route for 10.91.0.30 all | grep -c 'via 10.90' | sed 's/^/ /'; sleep 0.1; done > /lab/external.log 2> /dev/null) &
external=$!
since=$(now)
cilium_roll
kill $external
# Its last line may be cut off.
sed -i '$d' /lab/external.log
measured 'rollout of the agents' "$(($(now) - since)) ms"
measured 'longest outages of pods' "$(outages "$since")"
check 'the settings are in force and move the routing on the host out of eBPF' is "$(cilium_state)" 'masquerading IPTables routing Legacy sockets Hostns-only exclusive false'
check 'pods cannot open connections to services meanwhile, node by node' between "$(outages "$since" outside service)" 2000 30000
check 'open connections survive' is "$(outages "$since" outside session)" 0
failed=$(grep -vc '^200 ' /lab/external.log)
measured 'failed requests of clients outside' "$failed of $(wc -l < /lab/external.log)"
check 'the router keeps the routes to every node' is "$(cut -d' ' -f2 /lab/external.log | sort -u)" 3
check 'clients outside lose a few new connections at most' between "$((failed * 100 / $(wc -l < /lab/external.log)))" 0 20
check 'no other pod restarts, nor a container of one' only_cilium_changed

section 'Istio ambient'
# The rollback needs open connections from after the switch.
kubectl -n outside rollout restart daemonset/watch > /dev/null
kubectl -n outside rollout status daemonset/watch --timeout=90s > /dev/null
sleep 3
since=$(now)
mesh_install || exit 1
measured 'installation' "$(($(now) - since)) ms"
check 'its CNI plugin joins the configuration of Cilium' becomes 30 yesyesyes chained
check 'no pod outside has an outage of a second' between "$(outages "$since" outside service)" 0 1000
since=$(now)
cilium_roll
check 'the chain survives a restart of the Cilium agents' becomes 30 yesyesyes chained
measured 'longest outages of pods without a changed setting' "$(outages "$since")"
check 'and that restart, without a changed setting, causes no outage of a second' between "$(outages "$since" outside service)" 0 1000

section 'Network policies that deny by default'
enrol guarded
check 'the namespace joins without a restart' becomes 30 'HBONE ' protocols guarded
check 'its probes pass' becomes 30 3/3 ready guarded echo
inside() { call guarded deployment/client http://echo:8080/; }
from_outside() { call outside daemonset/watch http://echo.guarded:8080/; }
policy policies.yaml deny-ingress
check 'a denied ingress stops the probes, which come from 169.254.7.127' becomes 90 /3 ready guarded echo
policy policies.yaml allow-probes
check 'a rule for 169.254.7.127/32 brings the probes back' becomes 60 3/3 ready guarded echo
policy policies.yaml allow-http
sleep 3
check 'a rule for the port of the service lets no mesh traffic in' is "$(inside)" 000
policy policies.yaml allow-hbone
check 'a rule for port 15008 does' becomes 15 200 inside
check 'and opens every other port of the pod to the same peer' says '^echo-' kubectl -n guarded exec deployment/client -- python -c 'import socket; print(socket.create_connection(("echo", 9000), 3).recv(99).decode())'
check 'a caller outside the mesh stays out' is "$(from_outside)" 000
policy policies.yaml deny-egress allow-egress-http
sleep 3
check 'a denied egress needs port 15008 too' is "$(inside)" 000
policy policies.yaml allow-egress-hbone
check 'and passes with it' becomes 15 200 inside
kubectl -n guarded delete networkpolicy --all > /dev/null

section 'Traefik in the mesh'
since=$(now)
enrol traefik
check 'its namespace joins without a restart' becomes 30 'HBONE ' protocols traefik
sleep 3
measured 'longest outages of pods meanwhile' "$(outages "$since")"
check 'which costs its callers at most a moment' between "$(outages "$since" outside ingress)" 0 3000
check 'it still passes the address of the client on' is "$(xff 10.92.0.10 echo.lab.test) $(xff 10.92.0.11 mesh.lab.test)" '10.92.0.10 10.92.0.11'
check 'also that of the PROXY protocol' is "$(curl --silent --max-time 5 --interface 10.92.0.10 --haproxy-clientip 203.0.113.7 http://10.91.0.30:8081/ | jq -r .xff)" 203.0.113.7
check 'and with nativeLB' is "$(xff 10.92.0.10 native.lab.test)" 10.92.0.10
check 'which goes through the address of the service' says "\"RequestHost\":\"native.lab.test\".*\"ServiceAddr\":\"$(kubectl -n guarded get service echo -o jsonpath='{.spec.clusterIP}'):8080\"" kubectl -n traefik logs -l app.kubernetes.io/name=traefik --since=30s --tail=-1
policy authorization.yaml strict-traefik
check 'STRICT on its namespace drops every client' becomes 15 000 client_status 10.92.0.10 echo.lab.test
kubectl -n traefik delete peerauthentication --all > /dev/null
check 'without it they are back' becomes 15 200 client_status 10.92.0.10 echo.lab.test

section 'The services of a cell, one at a time'
flows() { echo "$(edge) $(call cell deployment/web http://identity:8080/health/ready) $(call cell deployment/web http://audit:8080/health/ready) $(call cell deployment/identity http://notification:8080/health/ready)"; }
for s in web identity audit notification; do
    member "$s" ambient
    # Traefik keeps a request to the pod it replaced for a few seconds, with and without a mesh.
    check "with $s in the mesh every call passes" becomes 60 '200 200 200 200' flows
done
member identity-relay ambient
member audit-consumer ambient
check 'the event passes with PostgreSQL and Kafka outside' application_event 90
outsider() { call outside daemonset/watch http://identity.cell:8080/health/live; }
check 'without policies a caller outside the mesh gets in' is "$(outsider)" 200
policy authorization.yaml strict web identity audit notification
expected='web>identity:200 web>audit:200 web>notification:000 identity>web:000 identity>audit:200 identity>notification:000 audit>web:000 audit>identity:200 audit>notification:000 notification>web:000 notification>identity:000 notification>audit:000 '
check 'the policies tell the services apart by their service accounts' becomes 40 "$expected" matrix
check 'the edge and the event pass under them' eval '[ "$(edge)" = 200 ] && application_event 60'
check 'nobody outside the mesh gets in' is "$(outsider)" 000
# A readiness probe fails for good after three periods of 10 s.
sleep 35
check 'the probes pass all the same' is "$(kubectl -n cell get deployments -o json | jq '[.items[] | select(.status.readyReplicas != .spec.replicas)] | length')" 0
kubectl -n guarded run temporal --image=temporalio/admin-tools:1.33.0 --restart=Never --command -- sleep 900 > /dev/null
kubectl -n guarded wait pod/temporal --for=condition=Ready --timeout=120s > /dev/null
check 'a pod in the mesh reaches Temporal outside' says SERVING kubectl -n guarded exec temporal -- temporal operator cluster health --address temporal-frontend.temporal:7233
kubectl -n guarded delete pod temporal --now > /dev/null

section 'The databases and Kafka caught by the label of the namespace'
enrol cell
check 'they join too' becomes 30 'HBONE ' protocols cell
check 'identity still writes the event, which does not arrive' eval 'application_event 25; [ $? = 2 ]'
check 'while Kafka and its pod report that they are ready' is "$(kubectl -n cell get kafka kafka -o json | jq -r '.status.conditions[] | select(.type == "Ready").status') $(kubectl -n cell get pod kafka-dual-role-0 -o json | jq -r '.status.conditions[] | select(.type == "Ready").status')" 'True True'
policy policies.yaml kafka-hbone
check 'it does with a rule for port 15008, which the network policy of Strimzi lacks' application_event 90
kubectl -n cell delete networkpolicy kafka-hbone > /dev/null
leave cell
check 'and without that rule once they are out' application_event 90
for s in identity audit notification; do
    kubectl -n cell patch cluster "$s-db" --type=merge -p '{"spec":{"inheritedMetadata":{"labels":{"istio.io/dataplane-mode":"none"}}}}' > /dev/null
done
kubectl -n cell patch kafka kafka --type=merge -p '{"spec":{"kafka":{"template":{"pod":{"metadata":{"labels":{"istio.io/dataplane-mode":"none"}}}}}}}' > /dev/null
opted_out() { kubectl -n cell get pods -l istio.io/dataplane-mode=none -o json | jq '[.items[] | select(all(.status.containerStatuses[]; .ready))] | length'; }
check 'the operators take the label that keeps their pods out' becomes 180 4 opted_out
enrol cell
sleep 5
check 'with it the label of the namespace is safe' application_event 90
leave cell

section 'When a part of the mesh is missing'
since=$(now)
kubectl -n istio-system rollout restart daemonset/ztunnel > /dev/null
kubectl -n istio-system rollout status daemonset/ztunnel --timeout=3m > /dev/null
sleep 5
measured 'rollout of ztunnel, seen from the mesh' "$(outages "$since" guarded)"
check 'a rollout of ztunnel causes no outage of a second for new connections' between "$(outages "$since" guarded service)" 0 1000
check 'but closes the open ones of the mesh' says 'closed by the peer|reset' eval "kubectl -n guarded logs -l app=watch --tail=-1 --max-log-requests 9 | awk '\$1 > $since && \$2 == \"session\"'"
park ztunnel
check 'without ztunnel Traefik in the mesh serves nobody, not even workloads outside' becomes 40 000 client_status 10.92.0.10 echo.lab.test
check 'workloads outside still reach each other' is "$(call outside daemonset/watch http://echo.outside:8080/)" 200
unpark ztunnel
check 'and it serves again with ztunnel' becomes 40 200 client_status 10.92.0.10 echo.lab.test
park istio-cni-node
sleep 10
check 'without the node agent of Istio no new pod starts, in the mesh or outside' is "$(pod_starts guarded) $(pod_starts outside)" 'no no'
check 'running pods go on' is "$(edge)" 200
unpark istio-cni-node
check 'new pods start again with it' is "$(pod_starts guarded) $(pod_starts outside)" 'yes yes'
kubectl -n guarded delete pod starts --now > /dev/null
kubectl -n outside delete pod starts --now > /dev/null
# A worker of the services whose database connection breaks within a transaction keeps answering 500.
restart_cell

section 'A gateway of Istio behind or beside Traefik'
kubectl apply -f /spike/manifests/gateway.yaml > /dev/null 2>&1
kubectl -n cell wait gateway --all --for=condition=Programmed --timeout=120s > /dev/null
kubectl -n cell patch service gateway-beside-istio -p '{"spec":{"externalTrafficPolicy":"Local"}}' > /dev/null
check 'behind Traefik it reaches web and appends the address of Traefik to that of the client' eval 'becomes 60 200 client_status 10.92.0.10 gw.lab.test /health/ready && becomes 30 200 client_status 10.92.0.10 gwecho.lab.test && says "^10.92.0.10, ?10.42" xff 10.92.0.10 gwecho.lab.test'
beside() { curl --silent --max-time 5 --interface "$1" --header 'Host: gwecho.lab.test' "${@:2}" http://10.91.0.40/ | jq -r .xff; }
check 'beside Traefik it passes the address of the client on' becomes 30 10.92.0.11 beside 10.92.0.11
check 'and keeps an X-Forwarded-For that a client made up, unlike Traefik' is "$(beside 10.92.0.10 --header 'X-Forwarded-For: 203.0.113.9') $(xff 10.92.0.10 mesh.lab.test / --header 'X-Forwarded-For: 203.0.113.9')" '203.0.113.9,10.92.0.10 10.92.0.10'
measured 'Traefik in the mesh to a pod in the mesh' "$(latency 10.91.0.30 mesh.lab.test)"
measured 'Traefik in the mesh, the gateway, a pod in the mesh' "$(latency 10.91.0.30 gwecho.lab.test)"
measured 'the gateway beside Traefik to a pod in the mesh' "$(latency 10.91.0.40 gwecho.lab.test)"
measured 'memory' "$(kubectl top pods -A --no-headers | awk '/istio-system|gateway-/ { sub(/-[a-z0-9]+(-[a-z0-9]+)?$/, "", $2); print $2, $4 }' | sort | uniq | tr '\n' ',')"

section 'Traefik outside the mesh'
leave traefik
check 'under the policy that names Traefik web refuses it' becomes 30 502 edge
check 'through the gateway behind it web answers' becomes 15 200 client_status 10.92.0.10 gw.lab.test /health/ready
measured 'Traefik outside to a pod in the mesh, in plain text' "$(latency 10.91.0.30 mesh.lab.test)"
policy authorization.yaml web-plain
check 'web answers it once its port takes plain connections' becomes 15 200 edge
check 'but so does everybody else, until a network policy' is "$(call outside daemonset/watch http://web.cell:8080/health/live)" 200
policy authorization.yaml web-from-traefik
check 'that lets in Traefik and the probes only' becomes 30 '200 000 000' eval 'echo "$(edge) $(call outside daemonset/watch http://web.cell:8080/health/live) $(call guarded deployment/client http://web.cell:8080/health/live)"'
sleep 35
check 'with it web stays ready' is "$(ready cell web)" 1/1
check 'while the calls between the services stay in the mesh' becomes 40 "$(without_web "$expected")" eval 'without_web "$(matrix)"'
kubectl delete -f /spike/manifests/gateway.yaml > /dev/null 2>&1

section 'Rollback'
start=$(now)
kubectl -n cell delete authorizationpolicies,peerauthentications --all > /dev/null
kubectl -n cell delete networkpolicy web-from-traefik > /dev/null
for d in web identity audit notification identity-relay audit-consumer; do member $d none & done
wait
check 'the application works with the mesh off' eval 'becomes 30 200 edge && application_event 90'
measured 'the cell is out of the mesh' "$(($(now) - start)) ms"
check 'Istio goes' mesh_remove
measured 'Istio is removed' "$(($(now) - start)) ms"
check 'with its namespace and every custom resource definition' istio_gone
check 'its plugin is gone from the configuration of Cilium' is "$(chained)" nonono
check 'a namespace that was still enrolled is cut off' is "$(inside) $(from_outside)" '000 000'
cilium_apply /spike/cilium/values.yaml
check 'the earlier values do not unset a setting they lack' is "$(cilium_setting bpf-lb-sock-hostns-only)" true
cilium_apply /spike/cilium/values-rollback.yaml
since=$(now)
cilium_roll
measured 'Cilium is back' "$(($(now) - start)) ms"
check 'the settings are those from before' is "$(cilium_state)" "$before_mesh"
check 'connections to services opened since the switch hang, also of pods that never were in the mesh' says TimeoutError eval "kubectl -n outside logs -l app=watch --tail=-1 --max-log-requests 9 | awk '\$1 > $since && \$2 == \"session\"'"
kubectl -n guarded rollout restart deployment > /dev/null
restart_cell
check 'after a restart of the workloads the application works' eval 'becomes 60 200 edge && application_event 120'
measured 'the application works as before' "$(($(now) - start)) ms"
kubectl -n guarded rollout status deployment/echo --timeout=60s > /dev/null
kubectl -n guarded rollout status deployment/client --timeout=60s > /dev/null
check 'and new pods bring the namespace back that was cut off' becomes 30 '200 200' eval 'echo "$(inside) $(from_outside)"'

section 'bpf.masquerade: true with the mesh'
sed 's/  masquerade: false/  masquerade: true/' /spike/cilium/values-ambient.yaml > /lab/values-masquerade.yaml
kubectl label namespace guarded istio.io/dataplane-mode- > /dev/null
cilium_apply /lab/values-masquerade.yaml
cilium_roll
mesh_install || exit 1
check 'the probes pass before the namespace joins' becomes 30 3/3 ready guarded echo
enrol guarded
check 'and fail once it did' becomes 40 /3 ready guarded echo
check 'while its traffic passes' is "$(inside)" 200
istio_chart istio-cni cni --set env.AMBIENT_ENABLE_HOST_PROBE_LOCAL_ROUTE=true
check 'with the experimental AMBIENT_ENABLE_HOST_PROBE_LOCAL_ROUTE of Istio they pass' becomes 60 3/3 ready guarded echo
sed 's/  exclusive: false/  exclusive: true/' /lab/values-masquerade.yaml > /lab/values-exclusive.yaml
cilium_apply /lab/values-exclusive.yaml
cilium_roll
fights() { for _ in $(seq 60); do case $(chained) in *no*) echo yes; return ;; esac; sleep 1; done; echo no; }
check 'with cni.exclusive: true Cilium throws the plugin of Istio out of a running mesh' is "$(fights)" yes

if [ $failures -gt 0 ]; then
    printf '\n%s checks failed.\n' $failures
    exit 1
fi
printf '\nEvery check passed.\n'
