# The machine room of the spike: three QEMU nodes, the router they peer with over BGP, registry caches and every client.
FROM alpine/helm:4.3.2@sha256:a3b9d617c0c30a6c488cebb429c4ba83995a26dc2184599af5fd408a361b2e67 AS helm

FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979
RUN apt-get update \
    && apt-get install --yes --no-install-recommends \
        bird2 ca-certificates curl docker-registry iproute2 iptables iputils-ping jq netcat-openbsd openssh-client \
        openssl procps python3 qemu-system-x86 qemu-utils xorriso \
    && rm -rf /var/lib/apt/lists/*
COPY --from=helm /usr/bin/helm /usr/local/bin/helm
ENV KUBECONFIG=/lab/kubeconfig HELM_CACHE_HOME=/cache/helm PATH=/lab/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
WORKDIR /spike
CMD ["sleep", "infinity"]
