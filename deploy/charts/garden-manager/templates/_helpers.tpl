{{- define "gm.labels" -}}
app.kubernetes.io/name: {{ .name }}
app.kubernetes.io/instance: {{ .root.Release.Name }}
app.kubernetes.io/part-of: garden-manager
app.kubernetes.io/managed-by: {{ .root.Release.Service }}
helm.sh/chart: {{ printf "%s-%s" .root.Chart.Name .root.Chart.Version }}
{{- end }}

{{- define "gm.selector" -}}
app.kubernetes.io/name: {{ .name }}
app.kubernetes.io/instance: {{ .root.Release.Name }}
{{- end }}

{{- define "gm.wave" -}}
argocd.argoproj.io/sync-wave: {{ . | quote }}
{{- end }}

{{- define "gm.image" -}}
{{ .root.Values.images.registry }}/{{ .app }}:{{ required "images.tag is required" .root.Values.images.tag }}
{{- end }}

{{- define "gm.tlsSecret" -}}
{{ .Values.web.tls.secretName | default "web-tls" }}
{{- end }}

{{- define "gm.podSecurity" -}}
securityContext:
  runAsNonRoot: true
  runAsUser: 10001
  runAsGroup: 10001
  fsGroup: 10001
  seccompProfile:
    type: RuntimeDefault
{{- end }}

{{- define "gm.containerSecurity" -}}
securityContext:
  allowPrivilegeEscalation: false
  capabilities:
    drop: [ALL]
{{- end }}

{{/* The connection URL of a role of the database of a service: dict with root, service, role and the env name. */}}
{{- define "gm.databaseEnv" -}}
- name: {{ .env }}_PASSWORD
  valueFrom:
    secretKeyRef:
      name: {{ .service }}-db-{{ .role }}
      key: password
- name: {{ .env }}
  value: postgresql://{{ .service }}_{{ .role }}:$({{ .env }}_PASSWORD)@{{ .service }}-db-rw:5432/{{ .service }}?serverVersion=19.0&charset=utf8
{{- end }}

{{/* The OpenTelemetry settings of a container: dict with root and service. */}}
{{- define "gm.otelEnv" -}}
- name: OTEL_SERVICE_NAME
  value: {{ .service }}
- name: OTEL_RESOURCE_ATTRIBUTES
  value: service.namespace=garden-manager,deployment.environment.name={{ required "cell.name is required" .root.Values.cell.name }}
- name: OTEL_EXPORTER_OTLP_ENDPOINT
  value: http://otel-collector:4318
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
{{ include "gm.databaseEnv" (dict "service" .service "role" (.role | default "app") "env" "DATABASE_URL") }}
{{ include "gm.otelEnv" . }}
{{- end }}

{{/* The settings that identity and audit share: dict with root, service and the role of DATABASE_URL, app by default. */}}
{{- define "gm.serviceEnv" -}}
{{- $v := .root.Values -}}
- name: REDIS_URL
  valueFrom:
    secretKeyRef:
      name: redis-url
      key: url
- name: MAILER_DSN
  value: null://null
- name: OIDC_DISCOVERY_URL
  value: {{ required "oidc.discoveryUrl is required" $v.oidc.discoveryUrl | quote }}
- name: OIDC_ISSUER
  value: {{ required "oidc.issuer is required" $v.oidc.issuer | quote }}
- name: OIDC_AUDIENCES
  value: {{ required "oidc.clientId is required" $v.oidc.clientId | quote }}
- name: OIDC_SUBJECT_CLAIM
  value: {{ $v.oidc.subjectClaim | quote }}
- name: OIDC_ACCESS_TOKEN_HANDLER
  value: {{ $v.oidc.accessTokenHandler | quote }}
- name: OIDC_SERVICE_CLIENTS
{{- $clients := list }}
{{- range $clientId, $service := $v.oidc.serviceClients }}
{{- if not (regexMatch "^[a-z][a-z0-9-]*$" (toString $service)) }}
{{- fail (printf "oidc.serviceClients: %q is no service name" (toString $service)) }}
{{- end }}
{{- if eq $clientId $v.oidc.clientId }}
{{- fail (printf "oidc.serviceClients: %q is oidc.clientId, whose tokens name users" $clientId) }}
{{- end }}
{{- $clients = append $clients (printf "%s=%s" $clientId $service) }}
{{- end }}
  value: {{ join "," $clients | quote }}
- name: CELL_NAMESPACE
  value: {{ required "cell.namespace is required" $v.cell.namespace | quote }}
{{ include "gm.databaseServiceEnv" . }}
{{- end }}

{{/* The pod of the partition job of audit, as the owner role: the root context. */}}
{{- define "gm.partitionsPod" -}}
metadata:
  labels:
    {{- include "gm.selector" (dict "root" . "name" "audit-partitions") | nindent 4 }}
spec:
  restartPolicy: Never
  {{- include "gm.podSecurity" . | nindent 2 }}
  containers:
    - name: partitions
      image: {{ include "gm.image" (dict "root" . "app" "audit") }}
      imagePullPolicy: {{ .Values.images.pullPolicy }}
      command: [php, bin/console, audit:partitions:maintain]
      {{- include "gm.containerSecurity" . | nindent 6 }}
      env:
        {{- include "gm.serviceEnv" (dict "root" . "service" "audit" "role" "owner") | nindent 8 }}
        {{- include "gm.partitionsEnv" . | nindent 8 }}
      resources:
        requests: {cpu: 20m, memory: 96Mi}
        limits: {memory: 256Mi}
{{- end }}

{{/* The settings of the partitions of audit, for its partition job and its replay of dead letters: the root context. */}}
{{- define "gm.partitionsEnv" -}}
{{- $partitions := .Values.audit.partitions -}}
- name: AUDIT_PARTITIONS_AHEAD_MONTHS
  value: {{ $partitions.monthsAhead | quote }}
- name: AUDIT_RETENTION_MONTHS
  value: {{ required "audit.partitions.retentionMonths is required" $partitions.retentionMonths | quote }}
# Without the host and process attributes every run reports to the same series of its metrics.
- name: OTEL_PHP_DETECTORS
  value: none
{{- end }}

{{/* The group claim of the cell for identity, which checks the mappings again when it starts: the root context. */}}
{{- define "gm.groupClaimEnv" -}}
{{- $claim := .Values.cell.groupClaim -}}
{{- $ulid := "^[0-7][0-9A-HJKMNP-TV-Z]{25}$" -}}
{{- range $index, $mapping := $claim.mappings -}}
{{- if not (and (kindIs "map" $mapping) (kindIs "string" $mapping.value) $mapping.value) -}}
{{- fail (printf "cell.groupClaim.mappings[%d].value is required, as a string" $index) -}}
{{- end -}}
{{- range $field := list "tenant" "group" -}}
{{- if not (regexMatch $ulid (toString (get $mapping $field))) -}}
{{- fail (printf "cell.groupClaim.mappings[%d].%s is not a ULID" $index $field) -}}
{{- end -}}
{{- end -}}
{{- end -}}
- name: GROUP_CLAIM_ENABLED
  value: {{ $claim.enabled | quote }}
- name: GROUP_CLAIM_NAME
  value: {{ required "cell.groupClaim.name is required" $claim.name | quote }}
- name: GROUP_CLAIM_MAPPINGS
  value: {{ $claim.mappings | toJson | replace "$" "$$" | quote }}
{{- end }}

{{- define "gm.kafkaEnv" -}}
- name: KAFKA_BROKERS
  value: kafka-kafka-bootstrap:9092
{{- end }}

{{/* The outbox relay and the consumer of a service also reach the system role and Kafka. */}}
{{- define "gm.workerEnv" -}}
{{ include "gm.databaseEnv" (dict "service" .service "role" "system" "env" "DATABASE_SYSTEM_URL") }}
{{ include "gm.kafkaEnv" . }}
{{- end }}

{{/* The FrankenPHP worker of a service with its number of workers: dict with service values. */}}
{{- define "gm.frankenphp" -}}
- name: FRANKENPHP_CONFIG
  value: |
    worker {
        file ./public/index.php
        num {{ .workers }}
    }
{{- end }}

{{- define "gm.probes" -}}
startupProbe:
  httpGet: {path: /health/live, port: http}
  periodSeconds: 2
  failureThreshold: 60
livenessProbe:
  httpGet: {path: /health/live, port: http}
  periodSeconds: 10
readinessProbe:
  httpGet: {path: /health/ready, port: http}
  periodSeconds: 10
{{- end }}

{{/* A rate limit of the values, which the apps take from 1 on: dict with name and value. */}}
{{- define "gm.rateLimit" -}}
{{- if lt (int .value) 1 }}{{ fail (printf "%s must be at least 1" .name) }}{{ end -}}
{{ .value | toString | quote }}
{{- end }}
