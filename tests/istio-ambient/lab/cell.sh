# shellcheck shell=bash
# Prints the manifests of a cell in small: the published images of the four services with the ports and probes of the
# chart, a service account each, and the databases and Kafka in the same namespace, as in the chart.

secret=$(cat /lab/secret 2>/dev/null || openssl rand -hex 24 | tee /lab/secret)
token_key=$(cat /lab/token-key 2>/dev/null || openssl rand -base64 32 | tee /lab/token-key)

database() {
    local s=$1
    cat <<YAML
---
apiVersion: v1
kind: Secret
metadata: {name: $s-db-owner, namespace: cell}
type: kubernetes.io/basic-auth
stringData: {username: ${s}_owner, password: "$secret"}
---
apiVersion: v1
kind: Secret
metadata: {name: $s-db-app, namespace: cell}
type: kubernetes.io/basic-auth
stringData: {username: ${s}_app, password: "$secret"}
---
apiVersion: v1
kind: Secret
metadata: {name: $s-db-system, namespace: cell}
type: kubernetes.io/basic-auth
stringData: {username: ${s}_system, password: "$secret"}
---
apiVersion: postgresql.cnpg.io/v1
kind: Cluster
metadata: {name: $s-db, namespace: cell}
spec:
  instances: 1
  imageName: ghcr.io/cloudnative-pg/postgresql:19.0-system-trixie@sha256:03e8e8594880bd73b261e6caa9da385adda269b61f1ca9dd94f53e4d1b03c57e
  smartShutdownTimeout: 15
  resources: {requests: {cpu: 50m, memory: 256Mi}, limits: {memory: 512Mi}}
  storage: {size: 1Gi}
  bootstrap:
    initdb:
      database: $s
      owner: ${s}_owner
      secret: {name: $s-db-owner}
      postInitApplicationSQL:
        - CREATE ROLE ${s}_app
        - CREATE ROLE ${s}_system
        - GRANT CONNECT ON DATABASE $s TO ${s}_app, ${s}_system
        - GRANT USAGE ON SCHEMA public TO ${s}_app, ${s}_system
        - ALTER DEFAULT PRIVILEGES FOR ROLE ${s}_owner IN SCHEMA public GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO ${s}_app, ${s}_system
        - ALTER DEFAULT PRIVILEGES FOR ROLE ${s}_owner IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO ${s}_app, ${s}_system
  managed:
    roles:
      - {name: ${s}_app, ensure: present, login: true, inherit: true, passwordSecret: {name: $s-db-app}}
      - {name: ${s}_system, ensure: present, login: true, inherit: true, bypassrls: true, passwordSecret: {name: $s-db-system}}
YAML
}

# pod <service> <role of the database> <indentation>: the container of an image of the cell.
pod() {
    local s=$1 role=$2 pad=$3
    sed "s/^/$pad/" <<YAML
image: ghcr.io/gardenmanager/$s:$CELL_TAG
securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: [ALL]}, runAsNonRoot: true, runAsUser: 10001}
envFrom: [{configMapRef: {name: cell}}]
env:
  - {name: OTEL_SERVICE_NAME, value: $s}
  - {name: DATABASE_URL, value: "postgresql://${s}_$role:$secret@$s-db-rw:5432/$s?serverVersion=19.0&charset=utf8"}
  - {name: DATABASE_SYSTEM_URL, value: "postgresql://${s}_system:$secret@$s-db-rw:5432/$s?serverVersion=19.0&charset=utf8"}
YAML
}

job() {
    local s=$1 name=$2 command=$3
    cat <<YAML
---
apiVersion: batch/v1
kind: Job
metadata: {name: $name, namespace: cell}
spec:
  backoffLimit: 10
  template:
    metadata: {labels: {app: $name}}
    spec:
      restartPolicy: Never
      containers:
        - name: job
          command: $command
$(pod "$s" owner '          ')
YAML
}

# service <name>: a deployment that answers HTTP, behind a service.
service() {
    local s=$1
    cat <<YAML
---
apiVersion: v1
kind: ServiceAccount
metadata: {name: $s, namespace: cell}
---
apiVersion: apps/v1
kind: Deployment
metadata: {name: $s, namespace: cell}
spec:
  selector: {matchLabels: {app: $s}}
  template:
    metadata: {labels: {app: $s}}
    spec:
      serviceAccountName: $s
      containers:
        - name: app
          ports: [{name: http, containerPort: 8080}]
          startupProbe: {httpGet: {path: /health/live, port: http}, periodSeconds: 2, failureThreshold: 60}
          livenessProbe: {httpGet: {path: /health/live, port: http}, periodSeconds: 10}
          readinessProbe: {httpGet: {path: /health/ready, port: http}, periodSeconds: 10}
          resources: {requests: {cpu: 50m, memory: 128Mi}, limits: {memory: 768Mi}}
$(pod "$s" app '          ')
---
apiVersion: v1
kind: Service
metadata: {name: $s, namespace: cell}
spec:
  selector: {app: $s}
  ports: [{name: http, port: 8080, targetPort: http}]
YAML
}

worker() {
    local s=$1 name=$2 command=$3
    cat <<YAML
---
apiVersion: apps/v1
kind: Deployment
metadata: {name: $name, namespace: cell}
spec:
  selector: {matchLabels: {app: $name}}
  template:
    metadata: {labels: {app: $name}}
    spec:
      serviceAccountName: $s
      containers:
        - name: worker
          command: $command
$(pod "$s" app '          ')
YAML
}

cell_config() {
    cat <<YAML
apiVersion: v1
kind: Namespace
metadata: {name: cell}
---
apiVersion: v1
kind: ConfigMap
metadata: {name: cell, namespace: cell}
data:
  APP_SECRET: "$secret"
  WEB_TOKEN_KEY: "$token_key"
  REDIS_URL: redis://valkey.cache.svc.cluster.local:6379/5
  MAILER_DSN: "null://null"
  TRUSTED_PROXIES: private_ranges
  CELL_NAMESPACE: 6f1c2d4e-8a3b-4c5d-9e7f-0a1b2c3d4e5f
  OIDC_DISCOVERY_URL: https://auth.lab.test/.well-known/openid-configuration
  OIDC_ISSUER: https://auth.lab.test/
  OIDC_AUDIENCES: garden-manager
  OIDC_SUBJECT_CLAIM: sub
  OIDC_CLIENT_ID: garden-manager
  OIDC_CLIENT_SECRET: "$secret"
  OIDC_ACCESS_TOKEN_HANDLER: oidc
  OIDC_SERVICE_CLIENTS: ""
  IDENTITY_API_BASE_URI: http://identity:8080/
  AUDIT_API_BASE_URI: http://audit:8080/
  GRAFANA_URL: ""
  GRAFANA_TRACES_DATASOURCE: ""
  WEB_BASE_URL: https://web.lab.test
  SELF_SIGNUP: "true"
  CSP_REPORT_ONLY: "false"
  GROUP_CLAIM_ENABLED: "false"
  GROUP_CLAIM_NAME: groups
  GROUP_CLAIM_MAPPINGS: "[]"
  NOTIFICATION_PUBLIC_KEY: "t3+hjv+kzGeEFuBhsP+Q1pYIiAVhDCq3FmolMUZ91HY="
  KAFKA_BROKERS: kafka-kafka-bootstrap:9092
  AUDIT_PARTITIONS_AHEAD_MONTHS: "3"
  AUDIT_RETENTION_MONTHS: "12"
  OTEL_TRACES_EXPORTER: none
  OTEL_METRICS_EXPORTER: none
  OTEL_LOGS_EXPORTER: none
  OTEL_EXPORTER_OTLP_TIMEOUT: "200"
  OTEL_PROPAGATORS: tracecontext
YAML
}

cell_kafka() {
    cat <<YAML
---
apiVersion: kafka.strimzi.io/v1
kind: KafkaNodePool
metadata: {name: dual-role, namespace: cell, labels: {strimzi.io/cluster: kafka}}
spec:
  replicas: 1
  roles: [controller, broker]
  resources: {requests: {cpu: 100m, memory: 768Mi}, limits: {memory: 1Gi}}
  jvmOptions: {-Xms: 384m, -Xmx: 384m}
  storage: {type: jbod, volumes: [{id: 0, type: persistent-claim, size: 1Gi, deleteClaim: true, kraftMetadata: shared}]}
---
apiVersion: kafka.strimzi.io/v1
kind: Kafka
metadata: {name: kafka, namespace: cell}
spec:
  kafka:
    version: 4.3.2
    listeners:
      - name: plain
        port: 9092
        type: internal
        tls: false
        networkPolicyPeers: [{podSelector: {}}]
    config:
      auto.create.topics.enable: true
      offsets.topic.replication.factor: 1
      transaction.state.log.replication.factor: 1
      transaction.state.log.min.isr: 1
      default.replication.factor: 1
      min.insync.replicas: 1
      num.partitions: 3
YAML
}

temporal_database() {
    cat <<YAML
apiVersion: v1
kind: Secret
metadata: {name: temporal-db-owner, namespace: temporal}
type: kubernetes.io/basic-auth
stringData: {username: temporal, password: "$secret"}
---
apiVersion: postgresql.cnpg.io/v1
kind: Cluster
metadata: {name: temporal-db, namespace: temporal}
spec:
  instances: 1
  imageName: ghcr.io/cloudnative-pg/postgresql:19.0-system-trixie@sha256:03e8e8594880bd73b261e6caa9da385adda269b61f1ca9dd94f53e4d1b03c57e
  resources: {requests: {cpu: 50m, memory: 256Mi}, limits: {memory: 512Mi}}
  storage: {size: 1Gi}
  bootstrap:
    initdb:
      database: temporal
      owner: temporal
      secret: {name: temporal-db-owner}
      postInitSQL: [CREATE DATABASE temporal_visibility OWNER temporal]
YAML
}
