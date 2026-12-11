# syntax=docker/dockerfile:1

# Grafana with the VictoriaLogs data source installed at build time, so that a start needs no network.
FROM grafana/grafana:13.2.8@sha256:21cd774902828eb975f41b9364031b109bddd60f497f7372162eb7727aaccbc4

RUN grafana cli --pluginsDir "$GF_PATHS_PLUGINS" plugins install victoriametrics-logs-datasource 0.34.0

COPY --link provisioning/ /etc/grafana/provisioning/
