# Version matrix

Verified against upstream release pages on 2026-12-09. Update this file in the same change that bumps a version.

Several of these versions are newer than most tooling and examples assume. When something behaves unexpectedly, read the upstream upgrade notes before assuming a defect in this code base.

## Application

| Component | Version | Notes |
|---|---|---|
| PHP | 8.6 | Released 2026-11-19 |
| Symfony | 8.2 | Requires PHP 8.4+. Native `oidc_login` authenticator is new in 8.2 and has no logout support |
| API Platform | 5.0 | Breaking changes from 4.x; OpenAPI output defaults to 3.2 |
| Doctrine ORM / DBAL | 3.8 / 4.6 | |
| FrankenPHP | 1.14 | Worker mode supported natively since Symfony 7.4; image `dunglas/frankenphp` |
| RoadRunner | 3.x | Only for Temporal workers |
| Symfony UX | 3.8 | UX Toolkit with the shadcn kit; needs Tailwind CSS v4 |
| symfonycasts/tailwind-bundle | 1.0 | Tailwind v4 without Node |
| Temporal PHP SDK | 2.21 | Workers require RoadRunner 3; `vanta/temporal-bundle` 0.5 for Symfony |
| ext-opentelemetry | 1.5 | `opentelemetry-auto-symfony` 1.7; flush per request in worker mode |
| Kafka client | ext-rdkafka | `koco/messenger-kafka` 0.19 or a thin own loop, decided by a spike. No official Symfony transport exists |

## Platform

| Component | Version | Notes |
|---|---|---|
| PostgreSQL | 19 | Native `uuidv7()`. PostGIS 3.7 compatibility with 19 is unconfirmed |
| Apache Kafka | 4.3.x | KRaft only. Strimzi 1.3 does not support 4.4 |
| Strimzi | 1.3 | Needs Kubernetes 1.32+; v1 CRDs only |
| Temporal server / Helm chart | 1.32 / 1.9 | PostgreSQL is sufficient for visibility. Schema setup uses Helm hooks |
| OpenFGA | pin at implementation | No official PHP SDK |
| Authentik | 2026.11 | No Redis since 2025.10. Issuer is per provider unless issuer mode is global |
| Istio | 1.32 | Ambient mode is GA. See Confluence for the Cilium prerequisites |
| VictoriaTraces | 0.13 | Not GA; storage format not frozen |
| mkcert | 1.4.4 | No official container image |

## Host tooling

The only software the host needs. The Makefile relies on `docker compose up --wait` and on `--profile '*'`.

| Component | Version | Notes |
|---|---|---|
| Docker Engine | 29.10 | Version the local stack was verified with (`GM-13`); older versions are untested |
| Docker Compose plugin | 5.1 | Same; the standalone `docker-compose` v1 binary is not supported |
| GNU Make | 4.4 | The Makefile uses GNU Make functions |

## Unverified at kickoff

These were not confirmed from an official source and must be checked by the story that first depends on them:

- Whether the PHP extensions above build on the FrankenPHP (ZTS) image for PHP 8.6
- Whether the `oidc_login` authenticator allows more than one provider per firewall
- Whether Authentik's access token `aud` claim equals the client id
- PostGIS support for PostgreSQL 19
- Traefik enrolled in an Istio ambient mesh
