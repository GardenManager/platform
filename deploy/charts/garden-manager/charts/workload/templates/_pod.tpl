{{- define "workload.podSecurity" -}}
securityContext:
  runAsNonRoot: true
  runAsUser: 10001
  runAsGroup: 10001
  fsGroup: 10001
  seccompProfile:
    type: RuntimeDefault
{{- end }}

{{- define "workload.containerSecurity" -}}
securityContext:
  allowPrivilegeEscalation: false
  capabilities:
    drop: [ALL]
{{- end }}

{{/* The image of an app at the tag of the cell: dict with root and image, the name of the image. */}}
{{- define "workload.image" -}}
{{ .root.Values.images.registry }}/{{ .image }}:{{ required "images.tag is required" .root.Values.images.tag }}
{{- end }}

{{/* The pod of a workload with its one container: dict with root, name, container, image, env as YAML and resources; and
optionally command as a list, port, probes as YAML, gracePeriod in seconds, restartPolicy, and initContainers, volumes and
volumeMounts as YAML. */}}
{{- define "workload.pod" -}}
metadata:
  labels:
    {{- include "workload.selector" . | nindent 4 }}
spec:
  {{- with .restartPolicy }}
  restartPolicy: {{ . }}
  {{- end }}
  {{- with .gracePeriod }}
  terminationGracePeriodSeconds: {{ . }}
  {{- end }}
  {{- include "workload.podSecurity" . | nindent 2 }}
  {{- with .initContainers }}
  initContainers:
    {{- . | trim | nindent 4 }}
  {{- end }}
  containers:
    - name: {{ .container }}
      image: {{ include "workload.image" . | quote }}
      imagePullPolicy: {{ .root.Values.images.pullPolicy }}
      {{- with .command }}
      command: {{ toJson . }}
      {{- end }}
      {{- with .port }}
      ports:
        - {name: http, containerPort: {{ . }}}
      {{- end }}
      {{- include "workload.containerSecurity" . | nindent 6 }}
      env:
        {{- .env | trim | nindent 8 }}
      {{- with .probes }}
      {{- . | trim | nindent 6 }}
      {{- end }}
      {{- with .volumeMounts }}
      volumeMounts:
        {{- . | trim | nindent 8 }}
      {{- end }}
      resources:
        {{- toYaml .resources | nindent 8 }}
  {{- with .volumes }}
  volumes:
    {{- . | trim | nindent 4 }}
  {{- end }}
{{- end }}
