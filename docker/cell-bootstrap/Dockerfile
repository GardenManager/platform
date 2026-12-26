# syntax=docker/dockerfile:1

# What the job cell-bootstrap of the chart runs, built from the repository root: the scripts that create the store of
# OpenFGA with the model of contracts/authz and the namespace of Temporal in development. The build context fga is the
# image of the fga CLI.

FROM temporalio/admin-tools:1.33.0@sha256:6a92ffde3fd4d949204e3216b0c749bcc536b2902ec808ea665059762fcca27f AS temporal

FROM fga AS prod
RUN apk add --no-cache curl
COPY --from=temporal /usr/local/bin/temporal /usr/local/bin/temporal
COPY docker/cell-bootstrap/store.sh docker/openfga/apply.sh docker/temporal/namespace.sh /bootstrap/
COPY contracts/authz /contracts/authz
USER 10001:10001
