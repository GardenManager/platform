{{/* A Deployment in the wave of the workloads: the dict of workload.pod with replicas. With more than one replica, a
drain of a node takes one pod at a time. */}}
{{- define "workload.deployment" -}}
apiVersion: apps/v1
kind: Deployment
metadata:
  {{- include "workload.metadata" (merge (dict "wave" 3) .) | nindent 2 }}
spec:
  replicas: {{ .replicas }}
  selector:
    matchLabels:
      {{- include "workload.selector" . | nindent 6 }}
  template:
    {{- include "workload.pod" . | nindent 4 }}
{{- if gt (int .replicas) 1 }}
---
apiVersion: policy/v1
kind: PodDisruptionBudget
metadata:
  {{- include "workload.metadata" (merge (dict "wave" 3) .) | nindent 2 }}
spec:
  maxUnavailable: 1
  selector:
    matchLabels:
      {{- include "workload.selector" . | nindent 6 }}
{{- end }}
{{- end }}

{{/* A Deployment that serves HTTP on port 8080 with the health endpoints of platform-api, and its Service: the dict of
workload.deployment. */}}
{{- define "workload.httpDeployment" -}}
{{ include "workload.deployment" (merge (dict "port" 8080 "probes" (include "workload.httpProbes" .)) .) }}
---
apiVersion: v1
kind: Service
metadata:
  {{- include "workload.metadata" (merge (dict "wave" 3) .) | nindent 2 }}
spec:
  selector:
    {{- include "workload.selector" . | nindent 4 }}
  ports:
    - {name: http, port: 8080, targetPort: http}
{{- end }}

{{- define "workload.httpProbes" -}}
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

{{/* A Job that Argo CD runs at every sync: the dict of workload.pod with wave, backoffLimit and optionally resource. */}}
{{- define "workload.syncJob" -}}
apiVersion: batch/v1
kind: Job
metadata:
  {{- include "workload.metadata" (merge (dict "annotations" "argocd.argoproj.io/hook: Sync\nargocd.argoproj.io/hook-delete-policy: BeforeHookCreation") .) | nindent 2 }}
spec:
  backoffLimit: {{ .backoffLimit }}
  template:
    {{- include "workload.pod" (merge (dict "restartPolicy" "Never") .) | nindent 4 }}
{{- end }}

{{/* A CronJob whose runs never overlap: the dict of workload.pod with schedule. */}}
{{- define "workload.cronJob" -}}
apiVersion: batch/v1
kind: CronJob
metadata:
  {{- include "workload.metadata" (merge (dict "wave" 3) .) | nindent 2 }}
spec:
  schedule: {{ .schedule | quote }}
  concurrencyPolicy: Forbid
  startingDeadlineSeconds: 600
  successfulJobsHistoryLimit: 3
  failedJobsHistoryLimit: 3
  jobTemplate:
    spec:
      backoffLimit: 0
      template:
        {{- include "workload.pod" (merge (dict "restartPolicy" "Never") .) | nindent 8 }}
{{- end }}
