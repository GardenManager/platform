#!/bin/bash
# Builds the cluster: three Ubuntu 24.04 nodes with K3s and the Cilium values of a cluster configured like ours, and a
# router that peers with them over BGP.

# shellcheck source=/dev/null
. "$(dirname "$0")/lib.sh"

fetch() {
    local url=$1 sum=$2 file=/cache/$3
    if ! echo "$sum  $file" | sha256sum --check --status 2>/dev/null; then
        curl --fail --silent --show-error --location --retry 3 "$url" --output "$file.part"
        echo "$sum  $file.part" | sha256sum --check --status || { echo "$url: wrong checksum" >&2; return 1; }
        mv "$file.part" "$file"
    fi
}

log 'Downloads'
mkdir -p /lab/bin /lab/log
fetch "https://cloud-images.ubuntu.com/releases/noble/$UBUNTU_RELEASE/ubuntu-24.04-server-cloudimg-amd64.img" "$UBUNTU_SHA256" ubuntu.img &
fetch "https://github.com/k3s-io/k3s/releases/download/${K3S_VERSION/+/%2B}/k3s" "$K3S_SHA256" k3s &
fetch "https://github.com/cilium/cilium-cli/releases/download/$CILIUM_CLI_VERSION/cilium-linux-amd64.tar.gz" "$CILIUM_CLI_SHA256" cilium.tar.gz &
fetch "https://github.com/istio/istio/releases/download/$ISTIO_VERSION/istioctl-$ISTIO_VERSION-linux-amd64.tar.gz" "$ISTIOCTL_SHA256" istioctl.tar.gz &
for job in $(jobs -p); do wait "$job"; done
tar -xzf /cache/cilium.tar.gz -C /lab/bin cilium
tar -xzf /cache/istioctl.tar.gz -C /lab/bin istioctl
install -m 755 /cache/k3s /lab/bin/k3s
ln -sf k3s /lab/bin/kubectl

log 'Router: bridge, NAT, BGP, two client addresses and the registry caches'
ip link add br0 type bridge
ip addr add "$ROUTER/24" dev br0
ip link set br0 up
ip link add lan0 type dummy
ip addr add 10.92.0.10/24 dev lan0
ip addr add 10.92.0.11/24 dev lan0
ip link set lan0 up
iptables -t nat -A POSTROUTING -s 10.90.0.0/24 -o eth0 -j MASQUERADE
openssl rand -hex 16 > /lab/bgp-password
openssl rand -hex 16 > /lab/k3s-token
cat > /lab/bird.conf <<BIRD
log "/lab/log/bird.log" all;
router id $ROUTER;
protocol device { scan time 5; }
protocol kernel { ipv4 { import none; export all; }; merge paths yes; }
$(for n in $NODES; do cat <<PEER
protocol bgp node$n {
  local $ROUTER as 64512;
  neighbor 10.90.0.1$n as 64513;
  authentication md5;
  password "$(cat /lab/bgp-password)";
  graceful restart on;
  ipv4 { import all; export none; };
}
PEER
done)
BIRD
mkdir -p /run/bird
bird -c /lab/bird.conf
port=5000
for registry in $REGISTRIES; do
    port=$((port + 1))
    mkdir -p "/cache/registry/${registry%%=*}"
    cat > "/lab/registry-$port.yaml" <<CACHE
version: 0.1
log: {level: error, accesslog: {disabled: true}}
storage: {filesystem: {rootdirectory: "/cache/registry/${registry%%=*}"}}
http: {addr: "$ROUTER:$port"}
proxy: {remoteurl: "${registry#*=}"}
CACHE
    docker-registry serve "/lab/registry-$port.yaml" > "/lab/log/registry-${registry%%=*}.log" 2>&1 &
done
{
    echo 'mirrors:'
    port=5000
    for registry in $REGISTRIES; do
        port=$((port + 1))
        printf '  %s:\n    endpoint: ["http://%s:%s"]\n' "${registry%%=*}" "$ROUTER" $port
    done
} > /lab/registries.yaml

log 'Nodes'
ssh-keygen -q -t ed25519 -N '' -f /lab/id
for n in $NODES; do
    dir=/lab/node$n
    mkdir -p "$dir"
    printf 'instance-id: node-%s\nlocal-hostname: node-%s\n' "$n" "$n" > "$dir/meta-data"
    cat > "$dir/user-data" <<USER
#cloud-config
disable_root: false
ssh_authorized_keys: ["$(cat /lab/id.pub)"]
package_update: false
write_files:
  - path: /etc/modules-load.d/k8s.conf
    content: "overlay\nbr_netfilter\n"
  - path: /etc/sysctl.d/90-k8s.conf
    content: |
      net.ipv4.ip_forward=1
      net.bridge.bridge-nf-call-iptables=1
      net.bridge.bridge-nf-call-ip6tables=1
      fs.inotify.max_user_instances=512
      fs.inotify.max_user_watches=524288
runcmd:
  - systemctl restart systemd-modules-load
  - sysctl --system
  - systemctl disable --now unattended-upgrades apt-daily.timer apt-daily-upgrade.timer snapd multipathd
  - touch /run/lab-ready
USER
    cat > "$dir/network-config" <<NET
version: 2
ethernets:
  nic:
    match: {macaddress: "52:54:00:90:00:1$n"}
    addresses: [10.90.0.1$n/24]
    routes: [{to: default, via: $ROUTER}]
    nameservers: {addresses: [1.1.1.1, 8.8.8.8]}
NET
    xorriso -as mkisofs -quiet -V cidata -J -r -o "$dir/seed.iso" "$dir/user-data" "$dir/meta-data" "$dir/network-config" 2>/dev/null
    qemu-img create -q -f qcow2 -b /cache/ubuntu.img -F qcow2 "$dir/disk.qcow2" 40G
    ip tuntap add "tap$n" mode tap
    ip link set "tap$n" master br0 up
    qemu-system-x86_64 -name "node-$n" -enable-kvm -cpu host -smp "${NODE_CPUS:-3}" -m "${NODE_MEMORY:-4096}" -display none -daemonize \
        -drive "file=$dir/disk.qcow2,if=virtio,cache=unsafe,discard=unmap" -drive "file=$dir/seed.iso,if=virtio,format=raw,readonly=on" \
        -netdev "tap,id=nic,ifname=tap$n,script=no,downscript=no" -device "virtio-net-pci,netdev=nic,mac=52:54:00:90:00:1$n" \
        -device virtio-rng-pci -serial "file:/lab/log/node-$n.log" -pidfile "$dir/pid"
done
for n in $NODES; do wait_for 180 "node-$n" node_ssh "$n" test -f /run/lab-ready; done

log "K3s $K3S_VERSION"
install_k3s() {
    local n=$1 first=$2
    scp -q -i /lab/id -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null /cache/k3s "root@10.90.0.1$n:/usr/local/bin/k3s"
    node_ssh "$n" 'chmod 755 /usr/local/bin/k3s; ln -sf k3s /usr/local/bin/kubectl; mkdir -p /etc/rancher/k3s; cat > /etc/rancher/k3s/registries.yaml' < /lab/registries.yaml
    node_ssh "$n" 'cat > /etc/rancher/k3s/config.yaml' <<K3S
$first
token: $(cat /lab/k3s-token)
node-ip: 10.90.0.1$n
write-kubeconfig-mode: "0644"
disable: [servicelb, traefik]
flannel-backend: none
disable-network-policy: true
disable-kube-proxy: true
cluster-cidr: 10.42.0.0/16
service-cidr: 10.96.0.0/16
secrets-encryption: true
K3S
    node_ssh "$n" 'cat > /etc/systemd/system/k3s.service && systemctl daemon-reload && systemctl enable --quiet k3s && systemctl start k3s' <<'UNIT'
[Unit]
Wants=network-online.target
After=network-online.target
[Service]
Type=notify
ExecStart=/usr/local/bin/k3s server
KillMode=process
Delegate=yes
LimitNOFILE=1048576
LimitNPROC=infinity
LimitCORE=infinity
TasksMax=infinity
TimeoutStartSec=0
Restart=always
RestartSec=5s
[Install]
WantedBy=multi-user.target
UNIT
}
install_k3s 1 'cluster-init: true'
node_ssh 1 cat /etc/rancher/k3s/k3s.yaml | sed 's/127.0.0.1/10.90.0.11/' > "$KUBECONFIG"
chmod 600 "$KUBECONFIG"
# etcd takes one new member at a time.
for n in 2 3; do install_k3s "$n" 'server: https://10.90.0.11:6443'; done
wait_for 120 'three nodes' sh -c '[ "$(kubectl get nodes --no-headers | wc -l)" = 3 ]'

log "Cilium $CILIUM_VERSION with the values of a cluster configured like ours"
cilium install --version "$CILIUM_VERSION" --namespace kube-system --helm-values /spike/cilium/values.yaml > /lab/log/cilium-install.log 2>&1
kubectl wait --for=condition=Ready nodes --all --timeout=300s > /dev/null
cilium status --wait --wait-duration=5m > /lab/log/cilium-status.log 2>&1
kubectl get namespace cilium-secrets > /dev/null 2>&1 || kubectl create namespace cilium-secrets > /dev/null
kubectl -n cilium-secrets create secret generic bgp-peer-password --from-literal=password="$(cat /lab/bgp-password)" > /dev/null
kubectl apply -f /spike/cilium/bgp.yaml > /dev/null
wait_for 90 'the BGP sessions' sh -c '[ "$(birdc show protocols | grep -c Established)" = 3 ]'
log 'The cluster is up'
