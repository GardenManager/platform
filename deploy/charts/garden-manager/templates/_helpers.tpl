{{/* The mode of a dependency, installed by the chart or expected in the cluster: dict with root and name. Helm turns an
official chart on by a setting of its own, which has to agree. */}}
{{- define "gm.installed" -}}
{{- $installed := eq (index .root.Values .name).mode "installed" -}}
{{- if has .name (list "openfga" "temporal") -}}
{{- $chart := printf "%s-server" .name -}}
{{- if ne $installed (index .root.Values $chart).enabled -}}
{{- fail (printf "%s.mode %s: set %s.enabled to %t" .name (index .root.Values .name).mode $chart $installed) -}}
{{- end -}}
{{- end -}}
{{- if $installed }}true{{ end -}}
{{- end }}

{{/* A setting that an expected dependency requires: dict with root, name and setting. */}}
{{- define "gm.expected" -}}
{{- $value := index .root.Values .name "expected" .setting -}}
{{- required (printf "%s.expected.%s is required with %s.mode expected" .name .setting .name) $value -}}
{{- end }}

{{/* The Secret with the TLS certificate of the routes. */}}
{{- define "gm.tlsSecret" -}}
{{ .Values.web.tls.secretName | default "web-tls" }}
{{- end }}

{{/* The databases of the cell, each with the roles <name>_owner, <name>_app and <name>_system: a JSON list. */}}
{{- define "gm.databases" -}}
{{- list "identity" "audit" "notification" | toJson -}}
{{- end }}

{{/* The databases of the installed OpenFGA and Temporal, whose one role owns them and has the name of the key: a JSON
object, the root context. */}}
{{- define "gm.serverDatabases" -}}
{{- $databases := dict -}}
{{- if include "gm.installed" (dict "root" . "name" "openfga") -}}
{{- $_ := set $databases "openfga" (list "openfga") -}}
{{- end -}}
{{- if include "gm.installed" (dict "root" . "name" "temporal") -}}
{{- $_ := set $databases "temporal" (list "temporal" "temporal_visibility") -}}
{{- end -}}
{{- $databases | toJson -}}
{{- end }}

{{/* Where a role of the database of a service connects, as JSON with host, port and secretName: dict with root, service and
role. Always the primary itself, never a pooler: the relays and the starter hold a session-level lock. */}}
{{- define "gm.database" -}}
{{- $postgresql := .root.Values.postgresql -}}
{{- if include "gm.installed" (dict "root" .root "name" "postgresql") -}}
{{- dict "host" (printf "%s-rw" $postgresql.installed.name) "port" 5432 "secretName" (printf "%s-db-%s" .service .role) | toJson -}}
{{- else -}}
{{- $host := include "gm.expected" (dict "root" .root "name" "postgresql" "setting" "host") -}}
{{- $path := printf "postgresql.expected.secretNames.%s.%s" .service .role -}}
{{- $secret := required (printf "%s is required with postgresql.mode expected" $path) (index $postgresql.expected.secretNames .service .role) -}}
{{- dict "host" $host "port" $postgresql.expected.port "secretName" $secret | toJson -}}
{{- end -}}
{{- end }}

{{/* The connection URL of a role of the database of a service: dict with root, service, role and the env name. */}}
{{- define "gm.databaseEnv" -}}
{{- $database := include "gm.database" . | fromJson -}}
- name: {{ .env }}_PASSWORD
  valueFrom:
    secretKeyRef:
      name: {{ $database.secretName | quote }}
      key: password
- name: {{ .env }}
  value: postgresql://{{ .service }}_{{ .role }}:$({{ .env }}_PASSWORD)@{{ $database.host }}:{{ $database.port }}/{{ .service }}?serverVersion=19.0&charset=utf8
{{- end }}

{{/* Where the Redis of the cell is, as JSON with host, port, database and secretName: the root context. Traefik reaches it
from its own namespace. */}}
{{- define "gm.redis" -}}
{{- if include "gm.installed" (dict "root" . "name" "redis") -}}
{{- dict "host" (printf "redis.%s.svc" .Release.Namespace) "port" 6379 "database" 0 "secretName" "redis-credentials" | toJson -}}
{{- else -}}
{{- $expected := .Values.redis.expected -}}
{{- dict "host" (include "gm.expected" (dict "root" . "name" "redis" "setting" "host")) "port" $expected.port "database" $expected.database "secretName" ($expected.secretName | default "redis-credentials") | toJson -}}
{{- end -}}
{{- end }}

{{- define "gm.redisEnv" -}}
{{- $redis := include "gm.redis" . | fromJson -}}
- name: REDIS_PASSWORD
  valueFrom:
    secretKeyRef:
      name: {{ $redis.secretName | quote }}
      key: password
- name: REDIS_URL
  value: redis://:$(REDIS_PASSWORD)@{{ $redis.host }}:{{ $redis.port }}/{{ $redis.database }}
{{- end }}

{{- define "gm.kafkaEnv" -}}
- name: KAFKA_BROKERS
{{- if include "gm.installed" (dict "root" . "name" "kafka") }}
  value: kafka-kafka-bootstrap:9092
{{- else }}
  value: {{ include "gm.expected" (dict "root" . "name" "kafka" "setting" "brokers") | quote }}
{{- end }}
{{- end }}

{{/* Where OpenFGA is and the Secret with its preshared key, empty without authentication, as JSON with apiUrl and
secretName: the root context. */}}
{{- define "gm.openfga" -}}
{{- if include "gm.installed" (dict "root" . "name" "openfga") -}}
{{- dict "apiUrl" "http://openfga:8080" "secretName" "openfga-api-key" | toJson -}}
{{- else -}}
{{- dict "apiUrl" (include "gm.expected" (dict "root" . "name" "openfga" "setting" "apiUrl")) "secretName" .Values.openfga.expected.secretName | toJson -}}
{{- end -}}
{{- end }}

{{/* For the processes that check permissions or write tuples: the root context. The job cell-bootstrap wrote the ids. */}}
{{- define "gm.openfgaEnv" -}}
{{- $openfga := include "gm.openfga" . | fromJson -}}
- name: OPENFGA_API_URL
  value: {{ $openfga.apiUrl | quote }}
- name: OPENFGA_STORE_ID
  valueFrom:
    configMapKeyRef: {name: openfga-store, key: storeId}
- name: OPENFGA_MODEL_ID
  valueFrom:
    configMapKeyRef: {name: openfga-store, key: modelId}
{{- with $openfga.secretName }}
- name: OPENFGA_API_TOKEN
  valueFrom:
    secretKeyRef:
      name: {{ . | quote }}
      key: key
{{- end }}
{{- end }}

{{/* Where Temporal is, as JSON with address, namespace and tlsSecretName, empty without TLS: the root context. */}}
{{- define "gm.temporal" -}}
{{- if include "gm.installed" (dict "root" . "name" "temporal") -}}
{{- dict "address" "temporal-frontend:7233" "namespace" "garden-manager" "tlsSecretName" "temporal-client-tls" | toJson -}}
{{- else -}}
{{- $address := include "gm.expected" (dict "root" . "name" "temporal" "setting" "address") -}}
{{- $namespace := include "gm.expected" (dict "root" . "name" "temporal" "setting" "namespace") -}}
{{- dict "address" $address "namespace" $namespace "tlsSecretName" .Values.temporal.expected.tlsSecretName | toJson -}}
{{- end -}}
{{- end }}

{{/* For the workflow starter, the workers and the CLI of the bootstrap: the root context. The files are those of
gm.temporalVolumes. */}}
{{- define "gm.temporalEnv" -}}
{{- $temporal := include "gm.temporal" . | fromJson -}}
- name: TEMPORAL_ADDRESS
  value: {{ $temporal.address | quote }}
- name: TEMPORAL_NAMESPACE
  value: {{ $temporal.namespace | quote }}
{{- if $temporal.tlsSecretName }}
- name: TEMPORAL_TLS_SERVER_CA_CERT_PATH
  value: /etc/temporal-tls/ca.crt
- name: TEMPORAL_TLS_CLIENT_CERT_PATH
  value: /etc/temporal-tls/tls.crt
- name: TEMPORAL_TLS_CLIENT_KEY_PATH
  value: /etc/temporal-tls/tls.key
{{- end }}
{{- end }}

{{/* The certificate of the clients of Temporal, empty without TLS: the root context. */}}
{{- define "gm.temporalVolumes" -}}
{{- with (include "gm.temporal" . | fromJson).tlsSecretName -}}
- name: temporal-tls
  secret:
    secretName: {{ . | quote }}
{{- end }}
{{- end }}
{{- define "gm.temporalVolumeMounts" -}}
{{- if (include "gm.temporal" . | fromJson).tlsSecretName -}}
- {name: temporal-tls, mountPath: /etc/temporal-tls, readOnly: true}
{{- end }}
{{- end }}

{{/* The command of a Temporal worker as a JSON list, that of its image with TLS: the root context. RoadRunner reads the
certificate again for each connection. */}}
{{- define "gm.temporalWorkerCommand" -}}
{{- $command := list "rr" "serve" "--silent" -}}
{{- if (include "gm.temporal" . | fromJson).tlsSecretName -}}
{{- range $setting := list "root_ca=/etc/temporal-tls/ca.crt" "cert=/etc/temporal-tls/tls.crt" "key=/etc/temporal-tls/tls.key" -}}
{{- $command = concat $command (list "-o" (printf "temporal.tls.%s" $setting)) -}}
{{- end -}}
{{- end -}}
{{- $command | toJson -}}
{{- end }}

{{/* The OpenTelemetry settings of a container: dict with root and service. */}}
{{- define "gm.otelEnv" -}}
- name: OTEL_SERVICE_NAME
  value: {{ .service }}
- name: OTEL_RESOURCE_ATTRIBUTES
  value: service.namespace=garden-manager,deployment.environment.name={{ .root.Values.cell.name }}
- name: OTEL_EXPORTER_OTLP_ENDPOINT
{{- if include "gm.installed" (dict "root" .root "name" "telemetry") }}
  value: http://otel-collector:4318
{{- else }}
  value: {{ include "gm.expected" (dict "root" .root "name" "telemetry" "setting" "endpoint") | quote }}
{{- end }}
- name: OTEL_EXPORTER_OTLP_PROTOCOL
  value: http/protobuf
- name: OTEL_EXPORTER_OTLP_TIMEOUT
  value: "1000"
- name: OTEL_PROPAGATORS
  value: tracecontext
- name: OTEL_TRACES_SAMPLER
  value: parentbased_always_on
# The log shipper of the cluster collects the standard output.
- name: OTEL_LOGS_EXPORTER
  value: none
{{- end }}

{{/* The settings of every service with a database: dict with root, service and the role of DATABASE_URL, app by default. */}}
{{- define "gm.databaseServiceEnv" -}}
- name: APP_SECRET
  valueFrom:
    secretKeyRef:
      name: {{ .service }}-app-secret
      key: secret
- name: TRUSTED_PROXIES
  value: private_ranges
{{ include "gm.databaseEnv" (dict "root" .root "service" .service "role" (.role | default "app") "env" "DATABASE_URL") }}
{{ include "gm.otelEnv" . }}
{{- end }}

{{/* The settings of the provider that web, identity and audit share: the root context. */}}
{{- define "gm.oidcEnv" -}}
- name: OIDC_DISCOVERY_URL
  value: {{ required "oidc.discoveryUrl is required" .Values.oidc.discoveryUrl | quote }}
- name: OIDC_ISSUER
  value: {{ required "oidc.issuer is required" .Values.oidc.issuer | quote }}
- name: OIDC_SUBJECT_CLAIM
  value: {{ .Values.oidc.subjectClaim | quote }}
- name: CELL_NAMESPACE
  value: {{ required "cell.namespace is required" .Values.cell.namespace | quote }}
{{- end }}

{{/* The settings that identity and audit share: dict with root, service and the role of DATABASE_URL, app by default. */}}
{{- define "gm.serviceEnv" -}}
{{- $oidc := .root.Values.oidc -}}
{{- $clientId := required "oidc.clientId is required" $oidc.clientId -}}
{{- $audiences := $oidc.audiences | default (list $clientId) -}}
{{- if not (has $clientId $audiences) -}}
{{- fail (printf "oidc.audiences must name oidc.clientId, %q, whose tokens web sends" $clientId) -}}
{{- end -}}
{{ include "gm.redisEnv" .root }}
- name: MAILER_DSN
  value: null://null
{{ include "gm.oidcEnv" .root }}
- name: OIDC_AUDIENCES
  value: {{ $audiences | join "," | quote }}
- name: OIDC_ACCESS_TOKEN_HANDLER
  value: {{ $oidc.accessTokenHandler | quote }}
- name: OIDC_SERVICE_CLIENTS
{{- $clients := list }}
{{- range $client, $service := $oidc.serviceClients }}
{{- if has $client $audiences }}
{{- fail (printf "oidc.serviceClients: %q is oidc.clientId or one of oidc.audiences, whose tokens name users" $client) }}
{{- end }}
{{- $clients = append $clients (printf "%s=%s" $client $service) }}
{{- end }}
  value: {{ join "," $clients | quote }}
{{ include "gm.databaseServiceEnv" . }}
{{- end }}

{{/* What the processes of identity that run its commands share: the root context. */}}
{{- define "gm.identityEnv" -}}
{{ include "gm.serviceEnv" (dict "root" . "service" "identity") }}
{{ include "gm.openfgaEnv" . }}
- name: SELF_SIGNUP
  value: {{ include "gm.selfSignup" . | quote }}
- name: WEB_BASE_URL
  value: https://{{ required "web.host is required" .Values.web.host }}
- name: NOTIFICATION_PUBLIC_KEY
  value: {{ required "notification.publicKey is required" .Values.notification.publicKey | quote }}
{{- end }}

{{/* Whether a user may sign up without an invitation, which a dedicated cell never allows: the root context. */}}
{{- define "gm.selfSignup" -}}
{{- if and .Values.cell.selfSignup (eq .Values.cell.mode "dedicated") -}}
{{- fail "cell.mode dedicated: such a cell is invite-only, set cell.selfSignup to false" -}}
{{- end -}}
{{ .Values.cell.selfSignup }}
{{- end }}

{{/* The settings of the partitions of audit, for its partition job and its replay of dead letters: the root context. */}}
{{- define "gm.partitionsEnv" -}}
{{- $partitions := .Values.audit.partitions -}}
- name: AUDIT_PARTITIONS_AHEAD_MONTHS
  value: {{ $partitions.monthsAhead | quote }}
- name: AUDIT_RETENTION_MONTHS
  value: {{ required "audit.partitions.retentionMonths is required" $partitions.retentionMonths | quote }}
{{ include "gm.oneSeriesEnv" . }}
{{- end }}

{{/* Without the host and process attributes every run and every process reports to the same series of its metrics. */}}
{{- define "gm.oneSeriesEnv" -}}
- name: OTEL_PHP_DETECTORS
  value: none
{{- end }}

{{/* The group claim of the cell for identity, which checks the mappings again when it starts: the root context. */}}
{{- define "gm.groupClaimEnv" -}}
{{- $claim := .Values.cell.groupClaim -}}
- name: GROUP_CLAIM_ENABLED
  value: {{ $claim.enabled | quote }}
- name: GROUP_CLAIM_NAME
  value: {{ $claim.name | quote }}
- name: GROUP_CLAIM_MAPPINGS
  value: {{ $claim.mappings | toJson | replace "$" "$$" | quote }}
{{- end }}

{{/* The system role, for the relays, the consumers, the starter and the purges: dict with root and service. */}}
{{- define "gm.systemDatabaseEnv" -}}
{{ include "gm.databaseEnv" (dict "root" .root "service" .service "role" "system" "env" "DATABASE_SYSTEM_URL") }}
{{- end }}

{{/* What a Temporal worker adds to the settings of its service: the root context. Its processes send deltas of one series,
which the Collector adds up, and export at the end of a task only, not after a delay in milliseconds or 512 spans. */}}
{{- define "gm.temporalWorkerEnv" -}}
{{ include "gm.temporalEnv" . }}
{{ include "gm.oneSeriesEnv" . }}
- name: OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE
  value: delta
{{- range $queue := list "BSP" "BLRP" }}
- name: OTEL_{{ $queue }}_SCHEDULE_DELAY
  value: "600000"
- name: OTEL_{{ $queue }}_MAX_QUEUE_SIZE
  value: "8192"
- name: OTEL_{{ $queue }}_MAX_EXPORT_BATCH_SIZE
  value: "8192"
{{- end }}
{{- end }}

{{/* The status endpoint of RoadRunner in .rr.yaml. */}}
{{- define "gm.temporalWorkerProbes" -}}
startupProbe:
  httpGet: {path: "/health?plugin=temporal", port: http}
  periodSeconds: 2
  failureThreshold: 60
livenessProbe:
  httpGet: {path: "/health?plugin=temporal", port: http}
  periodSeconds: 10
readinessProbe:
  httpGet: {path: "/ready?plugin=temporal", port: http}
  periodSeconds: 10
{{- end }}

{{/* A console command after another, each also when one before it failed: a list of lists of arguments. */}}
{{- define "gm.commands" -}}
{{- $script := "status=0" -}}
{{- range . -}}
{{- $script = printf "%s; php bin/console %s || status=1" $script . -}}
{{- end -}}
{{- list "sh" "-c" (printf "%s; exit $status" $script) | toJson -}}
{{- end }}

{{/* The FrankenPHP worker of a service with its number of workers: the values of the service. */}}
{{- define "gm.frankenphp" -}}
- name: FRANKENPHP_CONFIG
  value: |
    worker {
        file ./public/index.php
        num {{ .workers }}
    }
{{- end }}
