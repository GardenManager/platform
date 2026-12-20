# The fga CLI with a shell, jq and yq, for make fga-apply and make fga-test.
FROM openfga/cli:v0.9.0@sha256:7a7f9fb0a27a788a0fa7907eb5fc751c3134ca0776245578308e011606b61091 AS cli

FROM alpine:3.25.1@sha256:deacde40308b959536d03736c06b3d40e090189155a25fe244ec5c606cf9dc2e
RUN apk add --no-cache jq yq-go
COPY --from=cli /fga /usr/local/bin/fga
