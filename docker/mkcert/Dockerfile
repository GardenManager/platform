# syntax=docker/dockerfile:1

FROM golang:1.27.5-alpine@sha256:373193bcdbf03ded14f4fce730caddd5fd877bebf719d7829c50a75589e45c8d AS build

ARG MKCERT_VERSION=1.4.4

RUN CGO_ENABLED=0 go install -trimpath \
        -ldflags "-s -w -X main.Version=v${MKCERT_VERSION}" \
        "filippo.io/mkcert@v${MKCERT_VERSION}"


FROM scratch

COPY --from=build /go/bin/mkcert /mkcert

ENTRYPOINT ["/mkcert"]
