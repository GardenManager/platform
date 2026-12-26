{{/* The labels of a resource: dict with root and name. */}}
{{- define "workload.labels" -}}
{{ include "workload.selector" . }}
app.kubernetes.io/part-of: garden-manager
app.kubernetes.io/managed-by: {{ .root.Release.Service }}
helm.sh/chart: {{ printf "%s-%s" .root.Chart.Name .root.Chart.Version }}
garden-manager/cell: {{ required "cell.name is required" .root.Values.cell.name | quote }}
garden-manager/cell-mode: {{ required "cell.mode is required: pooled or dedicated" .root.Values.cell.mode | quote }}
{{- end }}

{{/* The labels that select the pods of a workload: dict with root and name. */}}
{{- define "workload.selector" -}}
app.kubernetes.io/name: {{ .name }}
app.kubernetes.io/instance: {{ .root.Release.Name }}
{{- end }}

{{/* The sync wave of Argo CD. */}}
{{- define "workload.wave" -}}
argocd.argoproj.io/sync-wave: {{ . | quote }}
{{- end }}

{{/* The metadata of a resource: dict with root, name, wave and, where they differ, the name of the resource and more
annotations as YAML. */}}
{{- define "workload.metadata" -}}
name: {{ .resource | default .name }}
labels:
  {{- include "workload.labels" . | nindent 2 }}
annotations:
  {{- include "workload.wave" .wave | nindent 2 }}
  {{- with .annotations }}
  {{- . | nindent 2 }}
  {{- end }}
{{- end }}
