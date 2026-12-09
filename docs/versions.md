# Version matrix

Verified against upstream release pages on 2026-12-09. Update this file in the same change that bumps a version.

Several of these versions are newer than most tooling and examples assume. When something behaves unexpectedly, read the upstream upgrade notes before assuming a defect in this code base.

## Application

| Component | Version | Notes |
|---|---|---|
| PHP | 8.6.0 | Released 2026-11-19. Thread-safe (ZTS) build from the FrankenPHP image; see [FrankenPHP base images](#frankenphp-base-images) |
| Symfony | 8.2 | Requires PHP 8.4+. Native `oidc_login` authenticator is new in 8.2 and has no logout support |
| API Platform | 5.0 | Breaking changes from 4.x; OpenAPI output defaults to 3.2 |
| Doctrine ORM / DBAL | 3.8 / 4.6 | |
| FrankenPHP | 1.14.1 | Caddy 2.11.9. Worker mode supported natively since Symfony 7.4; image `dunglas/frankenphp:1.14.1-php8.6.0-trixie`, pinned by digest |
| RoadRunner | 3.x | Only for Temporal workers |
| Symfony UX | 3.8 | UX Toolkit with the shadcn kit; needs Tailwind CSS v4 |
| symfonycasts/tailwind-bundle | 1.0 | Tailwind v4 without Node |
| Temporal PHP SDK | 2.21 | Workers require RoadRunner 3; `vanta/temporal-bundle` 0.5 for Symfony |
| ext-opentelemetry | 1.5.0 | `opentelemetry-auto-symfony` 1.7; flush per request in worker mode |
| Kafka client | ext-rdkafka 6.0.5 | Patched to build on PHP 8.6; librdkafka 2.8.0 from Debian 13. `koco/messenger-kafka` 0.19 or a thin own loop, decided by a spike. No official Symfony transport exists |

## FrankenPHP base images

Verified on 2026-12-09 by `GM-16` on linux/amd64 (8 cores, 30 GB RAM, Docker Engine 29.10.1). [docker/frankenphp/Dockerfile](../docker/frankenphp/Dockerfile) builds a `dev` and a `prod` target, `make build` builds both, and `make test-images` checks them from the inside. arm64 was not built.

### Base

| Component | Version | Notes |
|---|---|---|
| FrankenPHP image | `dunglas/frankenphp:1.14.1-php8.6.0-trixie` | Pinned by digest `sha256:73beb7cdadacdd8bfd1872de5c73ae8c7511a75fd07d98127ec1ac1a4560e9fe`; upstream rebuilds the tag daily. `1.14`, `php8.6` and `latest` pointed to the same image |
| PHP | 8.6.0 ZTS | Extension API `20261112` |
| Caddy | 2.11.9 | Embedded in FrankenPHP |
| Debian | 13 "trixie" | The bookworm and Alpine variants were not tried |
| install-php-extensions | 2.13.4 | Ships in the image |
| Composer (dev) | 2.11.4 | Security release of 2026-12-09. Downloaded from getcomposer.org with a SHA-256 check, because no `composer/composer:2.11.4` image existed yet |

### Extensions and decisions

| Extension | Version | Library | Decision | Reason | Lift the pin or patch when |
|---|---|---|---|---|---|
| `intl` | 8.6.0, bundled | ICU 76.1 | Use as is | | |
| `pdo_pgsql` | 8.6.0, bundled | libpq 17.12 | Use as is | Debian 13 ships libpq 17. A connection to PostgreSQL 19 was not tested here | |
| `mbstring` | 8.6.0, bundled | | Use as is, added | The PHP 8.6 images no longer enable it, and PHPUnit requires it | |
| `opentelemetry` | 1.5.0 | | Use as is | | |
| `redis` | 6.4.0RC3 | | Pin | 6.3.0, the latest stable release, does not compile. 6.4.0RC1 brought the PHP 8.6 fixes, including session handlers and INI APIs | 6.4.0 is released |
| `rdkafka` | 6.0.5 | librdkafka 2.8.0 | Patch | 6.0.5, 7.0.0alpha1 and the head of the `7.x` branch (`1686d4b`) all fail to compile. No upstream work on PHP 8.6 is visible: the last commit on any branch is from 2026-04-20, and the repository has no issue tracker | A release compiles on PHP 8.6 |
| `protobuf` | 5.36.2 | | Patch | 5.36.2 and 5.37.0 fail to compile. Fixed on `main` by protocolbuffers/protobuf#31752 (2026-11-24), first in v38.0-rc1 | 5.38.0 is on PECL |
| `xdebug` (dev only) | 3.6.0alpha1 | | Pin | 3.5.3 declares PHP ≤ 8.5.99, so PECL refuses it. 3.6.0alpha1 supports 8.6 but exists only as a GitHub tag; it is built from commit `7377b07` | A 3.6 release is on PECL |

The patch is [docker/frankenphp/php86-compat.h](../docker/frankenphp/php86-compat.h). PHP 8.6 removed the `XtOffsetOf()`, `zval_dtor()` and `EMPTY_SWITCH_DEFAULT_CASE()` aliases from its C API (php-src `UPGRADING.INTERNALS`); the header defines them again and is force-included through `CFLAGS` for the rdkafka and protobuf builds only. With it, both compile (rdkafka with two deprecation warnings about the librdkafka API, unrelated to PHP 8.6) and load without startup warnings, in the CLI and in FrankenPHP worker threads. Loading is all this story proves: the Kafka and OpenTelemetry stories exercise them.

protobuf is 5.36.2 rather than 5.37.0: 5.37.0 reached PECL on 2026-12-09, and the same evening `pecl install protobuf-5.37.0` was still refused because the channel reported 5.37.0RC3 as the latest release. 5.37.0 would need the same patch.

### Fallback for an extension that is not ready

Try in this order:

1. Pin a pre-release or a tagged commit that builds (done for redis and Xdebug).
2. Build the newest stable release with `php86-compat.h` when only the removed aliases break it (done for rdkafka and protobuf), and confirm with `make test-images`.
3. Leave the extension out of the base image until a service needs it. protobuf has a pure PHP runtime, `google/protobuf`, which the OpenTelemetry OTLP exporter can use at a lower throughput. rdkafka has no substitute, so the Kafka stories would be blocked.
4. Go back to PHP 8.5: `dunglas/frankenphp:1.14.1-php8.5-trixie` exists. A last resort, because the stack targets 8.6.

### Image setup

| | `dev` | `prod` |
|---|---|---|
| php.ini | `php.ini-development` | `php.ini-production`; OPcache with 256 MB, 32 MB interned strings, 32531 files and no timestamp validation |
| User | root, so the mkcert hook can update the trust store | `app`, uid and gid 10001, set numerically for Kubernetes `runAsNonRoot` |
| Capabilities | Upstream default: `cap_net_bind_service` on `frankenphp` | None |
| Listens on | `:8080`, plain HTTP (`SERVER_NAME`) | `:8080`, plain HTTP |
| Tooling | Xdebug (`XDEBUG_MODE=off` by default), Composer, Git, unzip, the upstream build toolchain | No Composer or Git; the build toolchain (`PHPIZE_DEPS`) is purged |
| Entrypoint | `dev-entrypoint`: trusts the root CA mounted at `$MKCERT_ROOT_CA` (default `/usr/local/share/mkcert/rootCA.pem`), then runs the upstream entrypoint | Upstream `docker-php-entrypoint` |

Shared by both: `expose_php` off, UTC, a 4 MB realpath cache, and the upstream health check (`curl http://localhost:2019/metrics`), which works as the non-root user. Worker mode, the Caddyfile and `opcache.preload` are left to the service images.

### Size and build time

Measured on 2026-12-09 and 2026-12-10 on the machine above, two runs per cold build.

| Image | Size | Cold build | Cached build |
|---|---|---|---|
| `dunglas/frankenphp:1.14.1-php8.6.0-trixie` (upstream) | 872 MB | 8 s to pull | |
| `dev` (`gm-frankenphp-dev`) | 1,020 MB (+148 MB) | 142 s, 120 s | 1.1 s |
| `prod` (`gm-frankenphp-prod`) | 1,039 MB (+167 MB) | 118 s, 106 s | 1.1 s |
| Both, as `make build` builds them | | 124 s, 122 s | 1.0 to 1.5 s |

- Size is the uncompressed size that `docker image inspect` reports with the containerd image store.
- Cold is `docker compose --profile '*' build --no-cache [service]`: no build cache, the upstream image already pulled. It includes the downloads from PECL, GitHub, Debian and getcomposer.org, so it varies with the network.
- Cached is the same command without `--no-cache` and without any change, which is what `make build` and `make test-images` do on every run.
- In a cold build of both, the bundled extensions with opentelemetry and redis take about 80 s (the C++ build of intl dominates), rdkafka and protobuf about 30 s, and the dev layer with Git and Xdebug about 20 s. `make build` builds the two targets in parallel and shares the `base` stage, so building both costs little more than building one.
- `prod` is larger than `dev` because `setcap -r` copies the 60 MB `frankenphp` binary into a new layer (changing a file's capabilities rewrites the whole file in an overlay filesystem). Purging the build toolchain adds 0.5 MB.

### Surprises

- The PHP 8.6 images ship neither `mbstring` nor PECL. install-php-extensions installs PEAR on its first PECL build, and `mbstring` has to be installed explicitly.
- PHP 8.6 removed long-deprecated C API aliases, which breaks every PECL extension that still uses them, including the latest stable releases of rdkafka, redis and protobuf.
- Xdebug's PECL package caps the PHP version in its metadata, so `pecl install xdebug` fails on a new PHP minor before compiling anything.
- PECL lags: a release can be listed by the REST API and still be refused by `pecl install` for hours.
- The upstream Debian image keeps the extension build toolchain (`PHPIZE_DEPS`, a 366 MB layer). Purging it in `prod` removes the compiler from the container but saves no space; a smaller image needs a distroless runtime stage, which FrankenPHP documents and this story did not try.
- Removing the file capability from `frankenphp`, as the FrankenPHP documentation recommends for running without capabilities, adds 60 MB to the image.
- OPcache is always loaded since PHP 8.5; there is no `opcache.ini` to enable it.
- Setting `ENTRYPOINT` in a Dockerfile clears the `CMD` inherited from the base image; the `dev` target repeats the upstream `CMD`.
- `update-ca-certificates` always warns that `ca-certificates.crt` holds more than one certificate; the dev entrypoint only prints its output on failure.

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

- Whether librdkafka 2.8.0, the version in Debian 13, works with Apache Kafka 4.3 (the Kafka spike)
- Whether the `oidc_login` authenticator allows more than one provider per firewall
- Whether Authentik's access token `aud` claim equals the client id
- PostGIS support for PostgreSQL 19
- Traefik enrolled in an Istio ambient mesh
