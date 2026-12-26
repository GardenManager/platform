# Version matrix

Verified against upstream release pages on 2026-12-09. Update this file in the same change that bumps a version.

Several of these versions are newer than most tooling and examples assume. When something behaves unexpectedly, read the upstream upgrade notes before assuming a defect in this code base.

## Application

| Component | Version | Notes |
|---|---|---|
| PHP | 8.6.0 | Released 2026-11-19. Thread-safe (ZTS) build from the FrankenPHP image; see [FrankenPHP base images](#frankenphp-base-images) |
| Symfony | 8.2.2 | The components with a security fix in 8.2.2; the others stay at the version they had, see [Security advisories](#security-advisories). Requires PHP 8.4+. Native `oidc_login` authenticator is new in 8.2; see [Symfony security and OIDC](#symfony-security-and-oidc). Bundle and kernel base classes moved to `Symfony\Component\DependencyInjection\Kernel` in 8.1; see [platform-cqrs](#platform-cqrs) |
| API Platform | 5.0.13 | Breaking changes from 4.x; OpenAPI output defaults to 3.2. `api-platform/symfony`; see [Service template](#service-template) |
| Doctrine ORM / DBAL | 3.8.0 / 4.6.0 | |
| DoctrineBundle | 3.4.2 | |
| DoctrineMigrationsBundle / Doctrine Migrations | 4.0.1 / 3.10.0 | |
| FrankenPHP | 1.14.1 | Caddy 2.11.9. Worker mode supported natively since Symfony 7.4; image `dunglas/frankenphp:1.14.1-php8.6.0-trixie`, pinned by digest |
| RoadRunner | 3.5.1 | Only for Temporal workers; see [Temporal workers](#temporal-workers) |
| Symfony UX | 3.9.1 | Turbo, LiveComponent, TwigComponent, Icons and the UX Toolkit with the shadcn kit; StimulusBundle 3.9.0; pinned to 3.x by ADR-007. See [Web assets and design system](#web-assets-and-design-system) |
| symfonycasts/tailwind-bundle | 1.0.0 | Tailwind CSS 4.3.5 without Node, from the standalone binary in the image of web |
| Temporal PHP SDK | 2.22 | Requires RoadRunner 3. With `vanta/temporal-bundle` 0.5, both unpatched; see [Temporal workers](#temporal-workers) |
| ext-opentelemetry | 1.5.0 | With the SDK 1.19.0 and `opentelemetry-auto-symfony` 1.7.2; see [Observability](#observability) |
| Monolog | 3.13.0 | With MonologBundle 4.1.0; JSON lines on the standard output and OTLP log records, see [Logs](#logs) |
| Kafka client | ext-rdkafka 6.0.5 | Patched to build on PHP 8.6; librdkafka 2.8.0 from Debian 13. [Direct producer and consumer loops](#kafka-client-probe): the [outbox relay](#outbox-relay) and the [consumer runtime](#consumer-runtime). Koco 0.19 is a test dependency only |

## FrankenPHP base images

Verified on 2026-12-09 by `GM-16` on linux/amd64 (8 cores, 30 GB RAM, Docker Engine 29.10.1). [docker/frankenphp/Dockerfile](../docker/frankenphp/Dockerfile) builds a `dev` and a `prod` target, `make build` builds both, and `make test-images` checks them from the inside. arm64 was not built.

### Base

| Component | Version | Notes |
|---|---|---|
| FrankenPHP image | `dunglas/frankenphp:1.14.1-php8.6.0-trixie` | Pinned by digest `sha256:73beb7cdadacdd8bfd1872de5c73ae8c7511a75fd07d98127ec1ac1a4560e9fe`; upstream checks daily and rebuilds the tag when the official PHP image changed (last pushed 2026-12-03). `1.14`, `php8.6` and `latest` pointed to the same image |
| PHP | 8.6.0 ZTS | Extension API `20261112` |
| Caddy | 2.11.9 | Embedded in FrankenPHP |
| Debian | 13 "trixie" | The bookworm and Alpine variants were not tried |
| install-php-extensions | 2.13.4 | Ships in the image. It would download PEAR from pear.php.net, which serves it empty; see [PEAR](#pear) |
| PEAR | 1.10.18 | Installed by `install-pear-nozlib.phar` of release 1.10.26 of pear/pearweb_phars, commit `72aa5f771f56aaf826641b21159453f993e44450`, from `raw.githubusercontent.com` with the SHA-256 `a71349da29f1a6e3f0792695b167e582375a93c70c0e9d35e7c4675697c5f039`; with Archive_Tar 1.6.0, Console_Getopt 1.4.3, Structures_Graph 1.2.0 and XML_Util 1.4.5 from inside the phar |
| Composer (dev) | 2.11.4 | Security release of 2026-12-09. Downloaded from getcomposer.org with a SHA-256 check, because no `composer/composer:2.11.4` image existed yet |

### Extensions and decisions

| Extension | Version | Library | Decision | Reason | Lift the pin or patch when |
|---|---|---|---|---|---|
| `intl` | 8.6.0, bundled | ICU 76.1 | Use as is | | |
| `pdo_pgsql` | 8.6.0, bundled | libpq 17.12 | Use as is | Debian 13 ships libpq 17. It connects to PostgreSQL 19.0 with SCRAM authentication; `make test-infra` checks it | |
| `mbstring` | 8.6.0, bundled | | Use as is, added | The PHP 8.6 images no longer enable it, and PHPUnit requires it | |
| `sockets` | 8.6.0, bundled | | Use as is, added | `roadrunner/goridge`, which the Temporal SDK requires, needs it, and Composer installs the packages of `identity` in the `qa` container (GM-80) | |
| `pcntl` | 8.6.0, bundled | | Use as is, added | The outbox relay stops on SIGTERM through the signal handling of Symfony Console, which needs it (GM-65). It loads in the CLI and in FrankenPHP worker threads without warnings | |
| `opentelemetry` | 1.5.0 | | Use as is | | |
| `redis` | 6.4.0RC3 | | Pin | 6.3.0, the latest stable release, does not compile. 6.4.0RC1 brought the PHP 8.6 fixes, including session handlers and INI APIs | 6.4.0 is released |
| `rdkafka` | 6.0.5 | librdkafka 2.8.0 | Patch | 6.0.5, 7.0.0alpha1 and the head of the `7.x` branch (`1686d4b`) all fail to compile. No upstream work on PHP 8.6 is visible: the last commit on any branch is from 2026-04-20, and the repository has no issue tracker. `KafkaConsumer::close()` never destroys its handle, see [Exit of a process with a Kafka consumer](#exit-of-a-process-with-a-kafka-consumer) | A release compiles on PHP 8.6; a release whose `KafkaConsumer::close()` destroys the handle lifts the rule against calling it |
| `protobuf` | 5.37.0 | | Patch | 5.37.0, the latest stable release, and 5.36.2 fail to compile. The fix, protocolbuffers/protobuf#31752, is in 5.38.0RC1, which could not be installed reliably yet (see below) | 5.38.0 is released |
| `grpc` (worker only) | 1.86.1 | bundled gRPC core | Patch | No release compiles on PHP 8.6. The fix, grpc/grpc#43991, is on `master` only; its backport grpc/grpc#44296 is open. In the target `worker` of the Dockerfile only, by the owner's decision, see [Temporal workers](#temporal-workers) | A release has the fix |
| `xdebug` (dev only) | 3.6.0alpha1 | | Pin | 3.5.3 declares PHP ≤ 8.5.99, so PECL refuses it. 3.6.0alpha1 supports 8.6 but exists only as a GitHub tag; it is built from the tag's commit `653e044` | A 3.6 release is on PECL |

The patch is [docker/frankenphp/php86-compat.h](../docker/frankenphp/php86-compat.h). PHP 8.6 removed the `XtOffsetOf()`, `zval_dtor()` and `EMPTY_SWITCH_DEFAULT_CASE()` aliases from its C API (php-src `UPGRADING.INTERNALS`); the header defines them again and is force-included through `CFLAGS` for the rdkafka and protobuf builds, and through `CPPFLAGS` for grpc, whose `config.m4` overrides `CFLAGS`. With it, both compile (rdkafka with two deprecation warnings about the librdkafka API, unrelated to PHP 8.6) and load without startup warnings, in the CLI and in FrankenPHP worker threads. Loading is all this story proves for rdkafka and protobuf: the Kafka and OpenTelemetry stories exercise them.

protobuf 5.38.0RC1, the first release with the upstream fix, reached PECL late on 2026-12-09. The fallback order below prefers such a pre-release to a patch, but for the rest of that night `pecl install protobuf-5.38.0RC1` failed at random, because the PECL channel still answered that 5.37.0 was the latest release; one of three cold builds failed that way. Installing from the release archive does not help: given the archive's URL, install-php-extensions 2.13.4 failed on both the protobuf and the opentelemetry archive, because pecl then looks for the files next to `package.xml`. So the image patches 5.37.0, the latest stable release, until 5.38.0 is out.

ICU, libpq and librdkafka come from the Debian 13 mirror at build time, not from the pinned image, so a rebuild can bring newer patch releases. `make test-images` prints the versions it finds.

### PEAR

Verified on 2026-12-21 by `GM-141`. The PHP 8.6 images ship no PEAR, since docker-library/php#1654 dropped `--with-pear` for PHP 8.6, and install-php-extensions installs it before its first PECL build: it downloads `https://pear.php.net/install-pear-nozlib.phar` with `curl -sSLf` and runs it with `php`. Since 2026-12-16, by the cache times of its CDN, pear.php.net answers that URL and `go-pear.phar` with `200`, `Content-Length: 0`; its home page says "PEAR is discontinued" and calls the site a static archive. install-php-extensions 2.13.4 runs the empty file, which exits with 0, prints `pear: not found` and `pecl: not found`, builds the bundled extensions and fails at `pecl install` of opentelemetry with exit code 127. Only a build without a layer cache ran the step; the caches of CI and of the local builders held its layer from before. No release of install-php-extensions after 2.13.4 and no issue upstream dealt with it on 2026-12-20.

The `pear` stage of the Dockerfile downloads the same installer with `ADD --checksum` from release 1.10.26 of pear/pearweb_phars, a repository archived on 2026-02-01, so read-only, and the first step of `base` runs it with the options of install-php-extensions. install-php-extensions then finds `pecl` and downloads no installer; `pecl version` fails the step when no PEAR was installed. The installer installs its packages from inside the phar, without the network, and warns that Archive_Tar 1.6.0 and Structures_Graph 1.2.0 are newer than PEAR 1.10.18 recommends. PECL itself, its REST API, `channel.xml` and the archives of `pecl.php.net`, still answers, and install-php-extensions downloads the extensions from it as before.

Decided by the owner on 2026-12-21: the installer pinned from GitHub, not a copy in the repository, a patch of install-php-extensions or PIE in place of PECL; the extension versions stay, as no condition of the table above is met; a weekly build without a layer cache in CI, also for a pull request that changes the base images (see [The cold build](#the-cold-build)); no report upstream.

Lift when install-php-extensions installs PEAR from a source that works and fails on an empty download, or when the base images no longer need PECL.

### Downloads

What a build of both targets without a layer cache downloads, as seen on 2026-12-21:

| Download | Version | From | Pinned by |
|---|---|---|---|
| Dockerfile frontend | 1.29.0: `docker/dockerfile:1` was `sha256:572cebbc2b15e6f84c077742952674889cb63cd5e9b80abdffcbe587b6f19183` on 2026-12-21 | Docker Hub | Nothing: the tag `1` of the `# syntax` line moves with each release |
| FrankenPHP image | 1.14.1 with PHP 8.6.0 on Debian 13 | Docker Hub | Digest |
| PEAR installer | Release 1.10.26 of pear/pearweb_phars, PEAR 1.10.18 | `raw.githubusercontent.com` | Commit and SHA-256 |
| Debian package lists | trixie, trixie-updates and trixie-security | `deb.debian.org` | Nothing: the mirror of the day |
| Libraries the extensions build against | ICU 76.1-4, libpq 17.12-0+deb13u1, librdkafka 2.8.0-1, Oniguruma 6.9.9-1+b1, libcurl 8.14.1-2+deb13u7, OpenSSL 3.5.10-1~deb13u1, zstd 1.5.7+dfsg-1+deb13u1 and LZ4 1.10.0-4, with the `-dev` packages, xxHash 0.8.3-2 among them as a dependency of `liblz4-dev`, that install-php-extensions removes afterwards | `deb.debian.org` | Nothing |
| PECL channel | `channel.xml` and the REST API | `pecl.php.net` | Nothing |
| opentelemetry, redis, rdkafka, protobuf | 1.5.0, 6.4.0RC3, 6.0.5, 5.37.0 | `pecl.php.net` | Version |
| Git and unzip (dev only) | 1:2.47.3-0+deb13u1 and 6.0-29+deb13u1 | `deb.debian.org` | Nothing |
| Xdebug (dev only) | 3.6.0alpha1 | `codeload.github.com` | Commit `653e044` |
| Composer (dev only) | 2.11.4 | `getcomposer.org` | SHA-256 |

Measured on 2026-12-21 on the machine above, each time on a fresh `docker:28.0.4-dind` engine, the runners' engine, with the containerd image store: `tools/build frankenphp-dev frankenphp-prod` took 190 s, and `make test-images` 152 s with its checks, which all passed. In each, pulling the upstream image took 7 s, installing PEAR 1 s, the bundled extensions with opentelemetry and redis 82 to 103 s, rdkafka and protobuf 33 to 39 s, and the dev layer 20 to 21 s. The base layers of `frankenphp-prod` show as `CACHED` there: BuildKit builds the shared `base` stage once for both targets.

### Fallback for an extension that is not ready

Try in this order:

1. Pin a pre-release or a tagged commit that builds and installs reliably (done for redis and Xdebug).
2. Build the newest stable release with `php86-compat.h` when only the removed aliases break it (done for rdkafka and protobuf), and confirm with `make test-images`.
3. Leave the extension out of the base image until a service needs it. protobuf has a pure PHP runtime, `google/protobuf`, which the OpenTelemetry OTLP exporter can use at a lower throughput. rdkafka has no substitute, so the Kafka stories would be blocked.
4. Go back to PHP 8.5: `dunglas/frankenphp:1.14.1-php8.5-trixie` exists. A last resort, because the stack targets 8.6.

### Image setup

| | `dev` | `prod` |
|---|---|---|
| php.ini | `php.ini-development` | `php.ini-production`; OPcache with 256 MB, 32 MB interned strings, 32531 files and no timestamp validation |
| User | root by default; any other uid works, because the trust store and the Caddy state directories are writable for everyone | `app`, uid and gid 10001, set numerically for Kubernetes `runAsNonRoot` |
| Capabilities | Upstream default: `cap_net_bind_service` on `frankenphp` | None |
| Listens on | `:8080`, plain HTTP (`SERVER_NAME`) | `:8080`, plain HTTP |
| Tooling | Xdebug (`XDEBUG_MODE=off` by default), Composer, Git, unzip, the upstream build toolchain | No Composer or Git. The build toolchain is purged: `PHPIZE_DEPS`, gcc, g++, cpp, binutils and the C library headers. The PHP headers, phpize and PEAR stay, but cannot build anything without a compiler |
| Entrypoint | `dev-entrypoint`: adds the root CA mounted at `$MKCERT_ROOT_CA` (default `/usr/local/share/mkcert/rootCA.pem`) to the system trust store with `update-ca-certificates`, then runs the upstream entrypoint | Upstream `docker-php-entrypoint` |

Shared by both: `expose_php` off, UTC, and the upstream health check (`curl http://localhost:2019/metrics`), which works as the non-root user. `prod` also keeps resolved paths for 600 s in a 4 MB realpath cache. Worker mode, the Caddyfile and `opcache.preload` are left to the service images.

Trade-offs that later stories have to take into account:

- **dev runs as root unless the service sets `user:`.** As root, files the container writes into a bind mount (`vendor/`, `var/`) belong to root on a Linux host. `GM-27` made the image usable as any uid: `/etc/ssl/certs`, `/usr/local/share/ca-certificates`, `/config/caddy` and `/data/caddy` are world-writable in `dev`, so the mkcert hook and Caddy work without root. `make test-edge` runs the image as uid 10000. The services of the service template (`GM-29`) run as the uid and gid of the developer, which the Makefile passes in `HOST_UID` and `HOST_GID`; a uid without a passwd entry has no home directory, so Composer runs in the `qa` container, with `HOME` set.
- **The dev trust store is writable by every process in the container.** That is acceptable for a development image and is the reason `prod` does not get the hook. The alternative, a CA bundle in a writable path, was measured and rejected: with only `SSL_CERT_FILE` set, curl and PHP streams trust the CA but the PHP curl extension does not; it needs `curl.cainfo` as well, and every further client needs its own setting.
- **`additional_contexts: base: service:frankenphp-dev` needs the `core` profile.** Compose only knows the base services when `core` is enabled, so a service in another profile that builds on them fails to build or start with `profiles=events` alone; `make build` enables every profile and works. The services of the service template (`GM-29`) are in `core`; the first service of another profile has to decide between starting that profile together with `core` and taking the base services out of the profile rule.
- **The first `make up` builds both base images** (about two minutes, with network access), because Compose builds a service's image even when `scale: 0` keeps it from starting.

### Size and build time

Measured on 2026-12-10 on the machine above with the final Dockerfile. Two earlier runs with the first version of this change (protobuf 5.36.2, the smaller toolchain purge) gave the ranges in brackets.

| Image | Size | Cold build | Cached build |
|---|---|---|---|
| `dunglas/frankenphp:1.14.1-php8.6.0-trixie` (upstream) | 872 MB | 8 s to pull | |
| `dev` (`gm-frankenphp-dev`) | 1,020 MB (+148 MB) | 128 s (120–142 s) | 1.1 s |
| `prod` (`gm-frankenphp-prod`) | 1,039 MB (+167 MB) | 117 s (106–118 s) | 1.1 s |
| Both, as `make build` builds them | | 133 s (122–124 s) | 1.0 to 1.5 s |

- Size is the uncompressed size that `docker image inspect` reports with the containerd image store.
- Cold is `docker compose --profile '*' build --no-cache [service]`: no build cache, the upstream image already pulled. It includes the downloads from PECL, GitHub, Debian and getcomposer.org, so it varies with the network.
- Cached is the same command without `--no-cache` and without any change, which is what `make build` and `make test-images` do on every run.
- In a cold build of both, the bundled extensions with opentelemetry and redis take about 78 s (the C++ build of intl dominates), rdkafka and protobuf about 34 s, and the dev layer with Git and Xdebug about 18 s. `make build` builds the two targets in parallel and shares the `base` stage, so building both costs little more than building one.
- `prod` is larger than `dev` because `setcap -r` copies the 60 MB `frankenphp` binary into a new layer (changing a file's capabilities rewrites the whole file in an overlay filesystem). Purging the build toolchain adds less than 1 MB.

### Surprises

- The PHP 8.6 images ship neither `mbstring` nor PEAR, and so no `pecl`. `mbstring` has to be installed explicitly, and PEAR before install-php-extensions (see [PEAR](#pear)).
- pear.php.net answers its PEAR installers with `200` and an empty body, which `curl -f` takes for a success, and `php` runs an empty file with exit code 0. install-php-extensions 2.13.4 then goes on without PEAR and fails at its first `pecl`.
- A layer cache hides a download that broke: the base images failed to build only without a cache, for days, while CI and every local builder still held the base layers.
- PHP 8.6 removed long-deprecated C API aliases, which breaks every PECL extension that still uses them, including the latest stable releases of rdkafka, redis and protobuf.
- Xdebug's PECL package caps the PHP version in its metadata, so `pecl install xdebug` fails on a new PHP minor before compiling anything.
- PECL lags: a release can be listed by the REST API and still be refused by `pecl install` for hours.
- The upstream Debian image keeps the extension build toolchain (`PHPIZE_DEPS`, a 366 MB layer). install-php-extensions marks every package it finds as manually installed, so `apt-get purge --auto-remove $PHPIZE_DEPS` leaves `gcc-14`, `cpp-14` and binutils behind; they have to be purged by name. Purging removes the compiler from the container but saves no space; a smaller image needs a distroless runtime stage, which FrankenPHP documents and this story did not try.
- Removing the file capability from `frankenphp`, as the FrankenPHP documentation recommends for running without capabilities, adds 60 MB to the image.
- OPcache is always loaded since PHP 8.5; there is no `opcache.ini` to enable it.
- Setting `ENTRYPOINT` in a Dockerfile clears the `CMD` inherited from the base image; the `dev` target repeats the upstream `CMD`.
- `update-ca-certificates` always warns that `ca-certificates.crt` holds more than one certificate; the dev entrypoint only prints its output on failure.

## QA toolchain

Verified on 2026-12-10 by `GM-43` against Packagist and the upstream release pages, and run on PHP 8.6.0 by `make test-qa`. Each tool is its own Composer project under `tools/` with a committed lockfile; `tools/qa` installs it on first use.

| Component | Version | Notes |
|---|---|---|
| PHPStan | 2.4.0 | Level `max` (10), `bleedingEdge`. Supports PHP 8.6 since 2.3.6, partial function application included |
| phpstan-strict-rules / -deprecation-rules / -phpunit / -symfony / -doctrine | 2.1.3 / 2.0.7 / 2.1.10 / 2.1.3 / 2.1.8 | phpstan-phpunit 2.1.10 requires PHPStan 2.4. Whether phpstan-symfony knows Symfony 8.2 specifically was not checked |
| PHPat | 0.12.5 | PHPStan extension for the architecture tests. Its PHP 8.6 issue (#399) is open; the rules used so far work |
| PHP-CS-Fixer | 3.95.33 | **Does not support PHP 8.6 yet**: its syntax support ends at 8.5. Runs with `setUnsupportedPhpVersionAllowed(true)` and prints a warning on every run. Rule sets `@PER-CS3x0`, `@PER-CS3x0:risky`, `@PHP8x5Migration` and `@PHP8x5Migration:risky` |
| Rector | 2.9.4 | `withPhpSets(php86: true)`; the Symfony, Doctrine, PHPUnit and Twig rules come from `withComposerBased()`, matched to the project's installed versions. Runs with `zend.assertions=0` (see below) |
| Deptrac | 4.7.3 | `deptrac/deptrac`; `qossmic/deptrac` ended at 2.0.4. Configured in PHP (`deptrac.php`). Not a scoped build: it depends on Symfony components. PHP 8.6 is not stated upstream; it works here |
| ShellCheck | 0.10.0 | Debian 13 package `shellcheck` 0.10.0-1 in the `qa` image, so its version follows the Debian mirror at build time. `SC2016` is off in `.shellcheckrc`, because the scripts pass PHP code in single quotes |
| PHPUnit | 13.5.2 | Installed per project. Requires PHP 8.4.1+, tested upstream on 8.6. PHPUnit 14 is planned for 2027-02-05 |

Lift the workaround or add the set when:

| Item | Today | Lift when |
|---|---|---|
| PHP-CS-Fixer on PHP 8.6 | `setUnsupportedPhpVersionAllowed(true)`; no `@PHP8x6Migration`, which exists only on the master branch | A release supports PHP 8.6: remove the flag, use `@PHP8x6Migration` |
| Rector and partial function application | Rector 2.9.4 crashes on such code when `zend.assertions=1` (the development `php.ini`). `tools/qa` adds `docker/qa/rector.ini` with `zend.assertions=0` through `PHP_INI_SCAN_DIR`, which Rector's parallel workers inherit; `make test-qa` runs Rector on such code. The fix, rector-src #9193, was merged on 2026-12-08 | A Rector release after 2.9.4 contains it: remove `rector.ini` and `PHP_INI_SCAN_DIR` |

### Surprises

- The `create()` methods of Deptrac's PHP collector configurations double every backslash in a pattern, and nothing reverses it. A namespace regex then matches nothing, and Deptrac reports zero violations because no class is in any layer. `deptrac.base.php` passes patterns through its own collector configuration instead, and `make test-qa` fails if the valid fixture app has no allowed dependency between layers.
- A `use Doctrine\ORM\Mapping as ORM;` import is a Deptrac dependency on the namespace `Doctrine\ORM\Mapping` itself, so namespace allowlists match the exact name as well as everything below it.
- PHP-CS-Fixer reads the PHP version of the code from the `composer.json` of its working directory and warns when there is none; `tools/qa` runs it in `tools/php-cs-fixer`, whose `composer.json` requires PHP 8.6.
- `SymfonySetList::SYMFONY_82` and `withSymfonySets()` do not exist in Rector 2.9; `LevelSetList::UP_TO_PHP_86` exists but is deprecated.
- PHPat's `shouldBeFinal()` and similar shortcuts are deprecated in favour of `should()->beFinal()`; the deprecation rules report them.
- `docker compose run` rebuilds the image of a `service:` build context on every run (about one second when cached).
- Deptrac records a call to a function only when the function is defined in the analysed code, so calls to vendor functions such as `Symfony\Component\String\u()` are not checked against the layer rules.
- Deptrac reports dependencies, not classes: a class without dependencies passes any rule. `deptrac.base.php` therefore checks the directory layout itself when Deptrac loads it, and stops on a stray directory in a module or a `Domain` directory in a package.
- Rector runs in parallel by default, and its workers start a bare PHP binary: options given with `php -d` do not reach them, an ini file in `PHP_INI_SCAN_DIR` does.
- PHP-CS-Fixer 3.95.33 leaves partial function application (`trim(?, ' ')`) unchanged; only that one form was tried.
- Deptrac counts every class and function of a loaded extension as PHP. `deptrac.base.php` lists the I/O extensions by name and reads their classes and functions from the running PHP, so it has to run in the `qa` container, where all of them are loaded.
- PHPUnit 13 fails a run without tests. `make test suite=<name>` passes `--do-not-fail-on-empty-test-suite`, so a project without tests in that suite passes; `make test` without a suite still fails for a project without any test.
- `phpstan dump-parameters --json` prints the resolved configuration, includes merged; `tools/qa` uses it to refuse `ignoreErrors`.

## Platform

| Component | Version | Notes |
|---|---|---|
| PostgreSQL | 19.0 | Image `postgres:19.0-trixie`, pinned by digest; see [Data services](#data-services). Native `uuidv7()`. PostGIS 3.7 compatibility with 19 is unconfirmed |
| Valkey | 9.2.2 | Image `valkey/valkey:9.2.2-trixie`, pinned by digest. Development stand-in for the Redis cluster that runs on the Kubernetes cluster |
| Mailpit | 1.34.1 | Image `axllent/mailpit:v1.34.1`, pinned by digest. Development only |
| PgBouncer | 1.26.1 | Image `ghcr.io/cloudnative-pg/pgbouncer:1.26.1`, pinned by digest, the image of the CloudNativePG Pooler. Transaction mode, in the isolation suite only; see [Tenant isolation](#tenant-isolation) |
| k6 | 2.4.0 | Image `grafana/k6:2.4.0`, pinned by digest. The load of the isolation suite and of `make bench-authz`; see [Tenant isolation](#tenant-isolation) and [Authorization](#authorization) |
| Apache Kafka | 4.3.2 | [JVM image](https://kafka.apache.org/43/getting-started/docker/) `apache/kafka:4.3.2`, pinned by digest. KRaft only. The Kafka of a cell runs the same version through Strimzi |
| Kafbat UI | 1.5.1 | [Image](https://github.com/kafbat/kafka-ui/releases/tag/v1.5.1) `ghcr.io/kafbat/kafka-ui:v1.5.1`, pinned by digest. [Read-only mode](https://ui.docs.kafbat.io/configuration/misc-configuration-properties) in development |
| Strimzi | 1.4.0 | The operator of the cluster, not of the chart: the homelab runs chart 1.4.0 in `messaging`, watching every namespace. Needs Kubernetes 1.32+; v1 CRDs only. Runs Kafka 4.3.0 to 4.4.0; 1.3.1 ran 4.2.0 to 4.3.2 |
| Temporal server | 1.33.0 | Images `temporalio/server:1.33.0` and `temporalio/admin-tools:1.33.0`, pinned by digest, on a PostgreSQL 19.0 of its own; see [Temporal workers](#temporal-workers). A cell takes the same images through the official Helm chart 1.10.0, see [OpenFGA and Temporal of a cell](#openfga-and-temporal-of-a-cell); chart 1.9.0 runs 1.32.3 |
| Temporal UI | 2.61.0 | Image `temporalio/ui:2.61.0`, pinned by digest, in development and in a cell |
| OpenFGA | 1.23.1 | Image `openfga/openfga:v1.23.1`, pinned by digest, with a PostgreSQL 19.0 of its own; a cell takes it through the official Helm chart 0.4.4. Modular models (schema 1.2) need no flag. No official PHP SDK: `packages/platform-authz` is the client. See [Authorization](#authorization) |
| OpenFGA CLI | 0.9.0 | `fga` from the image `openfga/cli:v0.9.0`, pinned by digest, in [docker/openfga/Dockerfile](../docker/openfga/Dockerfile) on `alpine:3.25.1` (pinned by digest) with jq 1.8.2 and yq 4.54.1 (`yq-go`) from Alpine |
| Authentik | 2026.11.0 | Image `ghcr.io/goauthentik/server:2026.11.0`, pinned by digest, with a PostgreSQL 18.7 of its own; see [Authentik](#authentik). No Redis since 2025.10. Issuer is per provider unless issuer mode is global |
| Istio | 1.32.2 | Ambient mode is GA. Not on any cluster: the owner decided on 2026-12-26 against it for now, see [Istio ambient on Cilium](#istio-ambient-on-cilium). Supports Kubernetes 1.33 to 1.37. The charts are at `https://blob.istio.io/istio-release/charts`; the project behind `gcr.io/istio-release` is deleted |
| VictoriaTraces | 0.13.0 | Not GA; storage format not frozen. See [Observability](#observability) |
| Traefik | 3.8.1 | Image `traefik:v3.8.1`, pinned by digest. Configured by command-line flags only: Traefik reads its static configuration from one source, and the flags can take `COMPOSE_PROJECT_NAME` |
| mkcert | 1.4.4 | No official container image. `make certs` uses the host's binary, or builds [docker/mkcert/Dockerfile](../docker/mkcert/Dockerfile) with `go install filippo.io/mkcert@v1.4.4` on `golang:1.27.5-alpine` (pinned by digest) into a 7 MB image from scratch. The Go checksum database verifies the source, so no per-architecture binary and checksum are needed; arm64 was not built |

## Local Kafka

For GM-53 the owner chose a single combined broker and controller without a host port, and read-only Kafbat UI through Traefik. The two initial topics are `audit.events.v1` (7 days) and `audit.events.v1.dlq` (14 days), both with three partitions, one replica locally and the `delete` policy. A partition count change can move an aggregate to a different partition, so `make topics` stops before applying the catalog on a mismatch. The identity topics belong to GM-71. The email command topic and its dead letters came with GM-24, before the access controls that will restrict reads to `notification`: [Emails](#emails).

The CLI check uses `--sync` and a bounded `max.block.ms` to surface an unknown topic as a nonzero producer exit. Kafbat UI 1.5.1 answers the original messages endpoint with HTTP 400. Its [v2 endpoint](https://github.com/kafbat/kafka-ui/blob/v1.5.1/contract-typespec/api/messages.tsp) streams the record with `mode=EARLIEST`.

## Authorization

For GM-96 the owner chose OpenFGA with a PostgreSQL of its own in the `authz` profile, outside the role model of the services' PostgreSQL, so that `docker compose --profile authz up -d` starts it alone; the ids of the store and the model in a git-ignored file per Compose project, `var/openfga/<project>.env`, which `make fga-apply` writes and `identity`, `audit` and the template read with `env_file`; `authz` among the default profiles, and `make up` applying the store and the model before it starts the services; one module per service, `audit` extending `tenant` with `can_view_audit_log`; and a mutation check that fails `make fga-test` when a part of a relation can change without failing a test. He also had the model define the three permissions that `identity` declared before it existed: `can_create_tenant: admin` and `can_view_organization: member` on `organization`, `can_view_tenant: member or admin` on `tenant`. The chart gets OpenFGA in a later story. [contracts/authz](../contracts/authz) holds the model and its tests.

- OpenFGA 1.23.1 migrates and runs on PostgreSQL 19.0; its six migrations of `postgres` apply cleanly.
- OpenFGA generates the ids of a store and of a model, so they cannot be fixed. `make fga-apply` finds the store `garden-manager` by name (`fga store list --name`, since CLI 0.8.0) and writes the model only when the DSL of the latest model of the store differs from the DSL of `fga.mod`; `fga model write` stores an identical model as a new one.
- The DSL that `fga model get --format fga` prints, with its comments of module and file, equals the one `fga model transform --output-format fga` gives for `fga.mod`. The JSON does not: the stored model carries defaults, such as empty `relations` and a `condition` of `""`, that the transformed one leaves out.
- `fga model test` evaluates the model in an OpenFGA of its own process, so `make fga-test` needs no server. A tuple that the model does not allow ends the run with an error and exit code 1 instead of a failed check. `fga model validate` prints `{"is_valid":false,"error":…}` for an invalid model and an error line on the standard error.
- The mutation check derives its mutants from the JSON of the model with jq: it drops each operand of a union or intersection, the subtracted part of an exclusion and each of several allowed types, and lets a relation that is only one allowed type allow another type instead, taking the first that makes a valid model. It runs each mutant on the test files converted to JSON by yq, with their tuple files inlined and without the tuples the mutant does not allow: otherwise a tuple of a dropped type ends the run with an error, and a tuple without an assertion would pin the type. Changing a computed relation into another one is left out, because aliases such as `can_manage_tenant: admin` make such mutants equivalent to the model; the negative assertions catch those changes. Of 28 mutants of the model, 4 are invalid.
- Since CLI 0.8.0 a test file may refer only to files in its own directory unless `--allow-external-files` is given, so the tests and `tuples.yaml` stay next to `fga.mod`.

### Measured

| | Time |
|---|---|
| `docker compose --profile authz up -d --wait` on a fresh volume | 9 s |
| `make fga-test`: 101 checks, the assertions and 28 mutants | 8.5 s |
| `make test-authz` | 57 s |

### Surprises

- `docker compose --profile authz` replaces `COMPOSE_PROFILES` of `.env` instead of adding to it, and a service of `authz` that depends on one of `core` makes Compose refuse the project: `depends on undefined service`.
- Compose 5.1.3 lets `up --wait` pass a one-off service that exited with 0 when another depends on it with `service_completed_successfully`, and starts it again at every `up`; `openfga-migrate` therefore runs the migrations before every start of `openfga`.
- Neither the OpenFGA image nor the CLI image has a shell. The server image ships `/usr/local/bin/grpc_health_probe`, which the health check runs against the gRPC port.
- The CLI retries a request to an API it cannot reach without end, a lookup that fails included; `apply.sh` gives each call 30 s.
- Docker creates a missing bind mount source as root. `make fga-apply` therefore creates `var/openfga` itself, and the bind mount of `fga` refuses to create it.

### The client, caching and consistency

Decided by the owner on 2026-12-20 for GM-99: the client is a package of its own, `packages/platform-authz`, which GM-102 hardens rather than rewrites: `OpenFgaClient` over Symfony HttpClient with Check, BatchCheck, Write and Read, the model id of its settings on every call, every Write with `on_duplicate: ignore` and `on_missing: ignore`, and one client per worker that keeps its connections. OpenFGA keeps the answers of Check for 10 s in its check query and iterator caches, with the cache controller at 1 s, in Compose and in a cell; the client caches nothing across requests, and only the checker of GM-102 remembers answers within one request. A check asks for `HIGHER_CONSISTENCY` when it guards a change of identity or permissions, when it is the first after a tenant switch, and for 10 s after its principal's own authorization write, the TTL of the query cache, because the controller shortens a stale answer only while the store gets checks. A check fails closed: a call takes at most 1 s, connecting included, the client does not retry, and the checker denies, logs an error and answers 503 for `OpenFgaUnavailable` and 500 for `OpenFgaRequestRefused`; the tuple projector of GM-105 leaves the retries to the consumer runtime. The latency is measured with k6 against a FrankenPHP worker in a private Compose project, by hand (`make bench-authz`); `make test` and `make qa` start OpenFGA for the integration tests.

The implementing session chose: the names of the classes, `OpenFgaClient`, `OpenFgaSettings`, `TupleKey`, `TupleFilter`, `TuplePage`, `Consistency`, `OpenFgaUnavailable`, `OpenFgaRequestRefused` and `TestStores`; `PLATFORM_TEST_OPENFGA_URL` for the `qa` container; a store of its own per test, created from a small model in `tests/Fixture` as the JSON of `fga model transform`, and deleted after the test; the index of a check in its request as its correlation id, and the requests of a large batch sent at once; a 5xx, 429, 422 or aborted 409 as `OpenFgaUnavailable` and any other 4xx as `OpenFgaRequestRefused`; and the benchmark: three OpenFGA servers on one datastore, a worker of four threads on the prod base image, four virtual users, 3000 requests a variant, the model of `contracts/authz` with 1839 tuples of 20 organizations, 200 tenants and their roles, and 200 checks of the four permissions of `tenant`, 117 of them allowed.

- The HTTP API covers the four calls. BatchCheck answers a map by correlation id, letters, digits and hyphens of at most 36 characters, and takes 50 checks a request by default; a 51st is a 400 `validation_error`. Write takes `on_duplicate` in `writes` and `on_missing` in `deletes`, since 1.10.0. Read takes no model id and answers pages of at most 100 tuples with an empty `continuation_token` on the last.
- An error is `{code, message}`. Without the options a duplicate write and the delete of a missing tuple are each a 400 `write_failed_due_to_invalid_input`. An undefined relation is a 400 `validation_error` that names the tuple. An unknown model is a 400 `authorization_model_not_found`, also for an unknown store when a model id is given. More than 100 tuples are a 400 `exceeded_entity_limit`. A tuple among both the writes and the deletes is a 400 `cannot_allow_duplicate_tuples_in_one_request`.
- A Write is all or nothing: one tuple that OpenFGA refuses writes none, and the error names the first. There are no partial results to report.
- BatchCheck answers 200 with an `error` of `input_error` or `internal_error` for a check that failed, so the client fails the whole batch.
- The JSON of a model has to reach OpenFGA as it is: decoded into PHP arrays and encoded again, `{}` becomes `[]`, which OpenFGA refuses as a syntax error.
- With the check cache of 10 s and without the controller, a default Check gives the earlier answer for 10.0 s after a write. That holds for a revoke and a grant alike, and for a direct tuple, a computed relation and `admin from organization`. With the controller at 1 s the stale answer lasts 1.0 to 1.1 s while checks run, at no measurable cost. A controller of 10 s shortens nothing.
- A check of higher consistency gives the new answer at once and stores it in the cache, so the next default check gives it too, whoever asks.
- A cache in the client adds its TTL to the server's. Filled from the server cache 9 s after a revoke, a client cache of 10 s allowed the revoked tuple for 19 s.
- A host that does not resolve fails within 2 to 8 ms and a closed port within 1 to 2 ms. An address that does not answer fails at the timeout, or up to 1 ms before it by `hrtime()`: cURL 8.14.1 counts an interval that crosses a whole second of its clock up to 1 ms too long, as it truncates a negative difference of microseconds, and Symfony HttpClient polls it within that last millisecond. During a restart of OpenFGA one check timed out after 1 s; the kept connection then worked again at the next check without an error, because cURL opens a new connection when a kept one died, which `KeptConnectionTest` pins with a server it restarts.
- Keeping the connection in the worker saves about 0.5 ms at p50 and 10 to 40 % of p99. BatchCheck of 10 costs about one cached Check, 1.36 against 0.94 ms at p50, where ten Checks in a row cost 8.45 ms; uncached, 7.65 against 16.16 ms.

### Measured for the client

`make bench-authz` on 2026-12-20: an Intel Core i5-10210U of 8 threads with 31 GiB, Linux 7.0, Docker Engine 29.10.1 and Compose 5.1.3, shared with five other Compose projects, load average 4.5 to 5.6 throughout. The worker runs FrankenPHP 1.14.1 with PHP 8.6.0 on the prod base image and Symfony HttpClient 8.2.2 over cURL 8.14.1; OpenFGA 1.23.1 runs on PostgreSQL 19.0. `compose` is OpenFGA as Compose runs it, `cache-only` the same without the controller, `uncached` without caches. The call is the time of the client method in the worker, in ms; requests draw from the 200 checks after 400 warm-up requests. Two earlier runs on the same day, before the controller was decided, agree within the noise of the load.

| Variant | p50 | p95 | p99 |
|---|---|---|---|
| Check, `compose`, connection kept | 0.94 | 1.77 | 2.88 |
| Check, `compose`, new connection | 1.46 | 2.99 | 4.83 |
| Check, `compose`, higher consistency | 1.71 | 3.47 | 5.25 |
| Check, `cache-only`, connection kept | 0.93 | 1.79 | 2.86 |
| Check, `uncached`, connection kept | 2.33 | 5.59 | 8.80 |
| Check, `uncached`, new connection | 3.76 | 7.49 | 10.56 |
| Ten Checks in a row, `compose` | 8.45 | 16.05 | 24.18 |
| Ten Checks in a row, `uncached` | 16.16 | 24.43 | 31.31 |
| BatchCheck of 10, `compose`, connection kept | 1.36 | 2.50 | 3.48 |
| BatchCheck of 10, `compose`, new connection | 1.86 | 3.48 | 5.38 |
| BatchCheck of 10, `compose`, higher consistency | 7.53 | 12.91 | 18.08 |
| BatchCheck of 10, `uncached`, connection kept | 7.65 | 13.08 | 17.26 |
| BatchCheck of 10, `uncached`, new connection | 8.30 | 14.22 | 19.10 |
| A cache in the client, in the memory of the worker thread, mostly hits | 0.01 | 2.08 | 3.00 |
| A cache in the client, in Valkey, hits | 0.08 | 0.12 | 0.16 |

| After a write | `compose` | `cache-only` | `uncached` |
|---|---|---|---|
| A revoked tuple still allowed, checks every 50 ms | 1.09 s | 10.01 s | 0.02 s |
| A granted tuple still denied, checks every 50 ms | 1.00 s | 10.05 s | 0.01 s |
| Right after a revoke: default, higher, default consistency | allowed, denied, denied | allowed, denied, denied | denied, denied, denied |
| 3 s after a revoke without checks: two checks 0.3 s apart | allowed, denied | allowed, allowed | denied, denied |

### Surprises of the client

- The cache controller does not look for writes by itself. A Check of the store starts its look, at most once per TTL, and answers from the cache meanwhile, so a store without checks keeps a stale answer for its first check.
- The first Check of the default consistency in a store starts a look as well, and it runs in the background, for 1 s at most. When it reads the changes only after a write that followed the Check, it finds that write, and the first Check after the look ended no longer gets the cached answer, however soon after the write that is. Right after a start of OpenFGA 1.23.1 a check 1.5 s after a revoke that directly followed the first Check got the new answer in 11 of 54 runs, and in none of 38 with 1.2 s between the first Check and the revoke. `RevokedTupleTest` therefore waits for that look before it writes; a stale answer is possible after a write, never certain.
- A check of higher consistency replaces the cached answer for every later default check, not only its own.
- The cache keeps a denial as long as an allowance: a tuple granted right after a denied check stays denied for the TTL.
- An unknown store is reported as an unknown model, `authorization_model_not_found`, when the request names a model.
- `docker compose run` in a `while read` loop reads the loop's input; `bench.sh` gives it `/dev/null`.

### The permission checker

Decided by the owner on 2026-12-21 for GM-102: the command and query buses keep asking the `PermissionChecker` of `platform-cqrs`, whose only checker outside `dev` is `OpenFgaPermissionChecker` of a new `PlatformAuthzBundle` in `platform-authz`, and a Symfony voter, `PermissionVoter` of `platform-cqrs`, answers `is_granted()` of the current user through the same checker. A command that changes identity or permissions marks it in its declaration, `#[RequiresPermission(..., accessChange: true)]`, and `isGranted()` takes that mark. What the checker knows of a principal across requests, workers and services, the tenant of its last check and the end of the window after its own authorization write, is in Valkey, one hash per principal; without Valkey every check asks for higher consistency. `prod` of `identity`, `audit` and the template aliases the checker to OpenFGA, and the interim checkers and the switch `interim.allowAllPermissions` of the chart are gone, so a cell answers 503 to every request that requires a permission until the chart runs OpenFGA. `dev` kept the stub until GM-145, as nothing wrote the tuples of the development stack yet. The tests of `identity` and `audit` ask a store of their own per run with the committed `contracts/authz/model.json`, which `make fga-model` writes and `make fga-test` holds against the DSL. `POST /v1/organizations` answers with the values of its command, since its creator holds no permission on the organization before the request commits. The checker records its metrics, which a request worker exports since GM-144 (see [Metrics of request workers](#metrics-of-request-workers)).

The implementing session chose: the names `OpenFgaPermissionChecker`, `CheckMemo`, `ConsistencyPolicy`, `PrincipalActivity`, `ValkeyPrincipalActivity`, `RecentAuthorizationWrites`, `CheckMetrics`, `PermissionCheckUnavailable` (503), `PermissionCheckFailed` (500) and `PermissionVoter`; the key `authz:principal:<principal>` with the fields `tenant` and `written_until` and a TTL of a day; the tenant of a check as the tenant of the request or message, else the object when it is a tenant; the settings of the client read at its first check, so that a container without them boots and its checks are unavailable; the metrics `authz.checks` (`source`, `outcome`, `consistency`) and `authz.check.duration` in seconds; the test helpers `RecordingHttpClient` and `AuthorizationModel` in `platform-authz` (`Testing`); `PLATFORM_TEST_VALKEY_URL` for the `qa` container.

- `symfony/http-client` is a dependency of `platform-authz` at runtime now, which brings it to the template; Composer refused v8.2.1 for the template's new lockfile because of security advisories and locked v8.2.2.
- A Symfony `KernelBrowser` that reboots builds a new container for each request, so a test of what a worker keeps across requests calls `disableReboot()`: its kernel then runs `kernel.reset` between requests, as a FrankenPHP worker does.

### The tuples of identity

Decided by the owner on 2026-12-21 for GM-105: the tuples of `identity` are a projection of its rows, written by a projector that re-reads the rows rather than trusting the payload of an event, so a late or replayed event never grants what the rows no longer grant. The projector is `identity-consumer` in `events`, the group `identity.authz` on `identity.events.v1`, and each event becomes a command on `command.bus` as `service:identity`. The creator of an organization, and the principal of a personal one, is its first admin, kept in the new table `organization_admin`, whose grant and revoke commands come with GM-109. The revoke path and the check that a role belongs to its tenant are built as mechanisms and pinned by tests, since no command removes a membership and no role aggregate exists yet. The reconcile is `identity:authz:reconcile` on the system connection, run by `identity-reconcile` in `core` at its start and then every day; it owns only the relations that `identity` writes and deletes only among those; its drift is the gauge `authz.reconcile.drift` by `kind`, `missing` and `surplus`; it is checked by the integration tests of `make qa`, without a check target of its own. The chart gets the projector and the reconcile with OpenFGA (GM-108).

The implementing session chose: a grant written after the commit through `TenantTransaction::afterCommit()`, which runs before the response of a request is sent, so the next request of the creator finds the tuple, and a write that fails there logged as a warning while the request succeeds; `RecentAuthorizationWrites::record()` for every user a written or deleted tuple names, through `TupleStore` of `platform-authz`, which also deletes before it writes and chunks by 100; a sync per object that reads its tuples first and its rows `FOR SHARE` after, and deletes the owned tuples no row grants; the reconcile repairing through the same sync, called directly rather than through `command.bus`, since a command returns nothing to count, and deleting the tuples of an object whose id is no canonical ULID directly; `POST /v1/organizations` now needing the user record of the login hook, as the foreign key of its admin does; `OpenFgaUnavailable` mapped to 503 for an unanswered write; and the names `TenancyAccess`, `OpenFgaTenancyAccess`, `TenancyTuples`, `TupleStore`, `AccessRepair`, `SyncTenantAccessCommand`, `SyncOrganizationAccessCommand`, `AccessProjector`, `OrganizationCreatedProjector`, `TenantCreatedProjector`, `MembershipCreatedProjector`, `AuthorizationStoreUnavailable`, `ReconcileAccessCommand`, `SystemAccessGrants`, `AccessDriftMetrics` and the problem type `role-of-another-tenant` (422).

- PostgreSQL applies the `USING` of the update policies to `SELECT … FOR SHARE` too, so a locking read needs the `UPDATE` privilege and an update policy that shows the row; `tenant_isolation`, `FOR ALL`, does inside the tenant.
- A sync that cannot lock a row that does not exist leaves one race open: a membership removed and added again while the projector reads the old event can lose its tuple until its own event or the next reconcile. It never leaves access the rows do not grant.
- The grant after the commit holds no lock: a revocation that commits between the commit of a grant and its write, at most the 1 s of the client later, has its tuple written back, which the next reconcile deletes. A command that revokes should therefore also emit a fact that the projector syncs, so the projector deletes such a tuple within the lag of its consumer. GM-41 closed this gap inside a tenant, see [Assignments of roles](#assignments-of-roles), and GM-156 for an organization admin, see [Organization admins and the last owner](#organization-admins-and-the-last-owner); it stays open for the owner and the roles of a tenant that is created outside every tenant.
- No data migration gives the organizations created before GM-105 an admin, by the standing rule of the owner: on a stack with such data their creators hold no `can_create_tenant` until an admin is granted.
- DBAL generates the names of the implicit index and foreign key of a join column from the CRC32 of the table and the column: `organization_admin` gets `IDX_689EBB132C8A3DE` and `FK_689EBB132C8A3DE`, which the migration names explicitly so that `make migrate-diff` finds nothing to change.

### The development stack

Decided by the owner on 2026-12-21 for GM-145: `dev` of `identity`, `audit` and the template asks OpenFGA for its permission checks, as `prod` does; the tests of the template followed with GM-128, see [Service API authentication](#service-api-authentication). `make up` refuses profiles that start a service reading the settings of `make fga-apply` without `authz`, before it installs or starts anything, and `make doctor` fails for such a `COMPOSE_PROFILES`. The default profiles stay `core,authz`: the grant after the commit and `identity-reconcile` write the tuples of the development stack, and `events`, with the projector, stays a choice. The check targets that start `identity` or `audit` apply the store and model of their Compose project first. A change under `contracts/authz/` or `docker/openfga/` also selects `test-identity-events`, `test-conformance` and `test-e2e`, whose flows ask OpenFGA, since GM-128 `test-new-service` too, and not `test-login`, whose flow asks nothing that requires a permission; `test-isolation` runs for every change anyway. A browser test shows the 403 of `identity` in `dev`: a user who does not administer an organization gets the page of a denied access for a new tenant of it; `make test-conformance` shows that of `audit` for the audit log of a tenant that is not the user's, and `make test-new-service` that a generated service asks OpenFGA in `dev`.

The implementing session chose: one guard, `docker/require-authz.sh`, for `make up` and `make doctor`, which finds the services whose `env_file` names `var/openfga/` in `docker compose config --no-env-resolution`, so a generated service counts too; `FGA_APPLY` of the Makefile in each check target, not a prerequisite, so that `make test-e2e cell=<file>` applies nothing; the alias of `identity` and `audit` in their main block of services, for every environment; the check of the refusal of `make up` in `make test-new-service`, of `make doctor` in `make test-edge`; `fga` among the images that the CI jobs of those targets build with the cache; and the test `ForeignOrganizationTest` of `tests/e2e`.

- The flows of the browser suite meet no stale answer of the cache of OpenFGA. Creating a tenant is an access change and reads the datastore. The grant after the commit is in OpenFGA before the response leaves `identity`, and nothing checks a tenant before its grant. The checks of its creator in the next 10 s read the datastore by the window of their own write, in `audit` too, since both services read it from the same Valkey, and the first check in another tenant reads it by the switch of tenant.
- On an existing development stack, `identity-reconcile`, which `make up` starts, writes the tenant and owner tuples of every row at its start. Organizations created before GM-105 have no admin, since no data migration adds one: their creators get the 403 for a new tenant of them until `make reset`, or they create a new organization.
- `docker compose config --no-env-resolution` keeps the `env_file` of a service as a list of paths; without it Compose reads the files into the environment, and a missing optional file leaves no trace of it.
- Measured on 2026-12-21 on the machine of the client's benchmark: `make fga-apply` takes 10 s in a new Compose project, OpenFGA and its PostgreSQL started and migrated, and 7 s again; that is what each check target adds. On a stack of the browser suite with 41 tenants, `identity-reconcile` wrote back the 82 tenant and owner tuples deleted from the store at its restart.

### The membership gate

Decided by the owner on 2026-12-21 for GM-107: the tenant resolver of `platform-tenancy` checks the membership of every tenant-scoped request right after it enters the tenant, through the port `TenantMembership`, which `PlatformAuthzBundle` implements with the relation `member` of `tenant`; so the gate runs before the request transaction and the status gate, a refused request runs no statement, and an unknown tenant, which has no tuple, answers the 403 `tenant-access-revoked` of a tenant of others. `tenant-not-found` stays the answer of the status gate, which only a member meets now. A service principal is refused, since no request carries one yet; the rule of a service that calls a tenant-scoped route comes with the first story that has one. `web` keeps its own `TenantAccessGate`, which reads the user's tenants from `identity`, and handles the `tenant-access-revoked` of any API call by forgetting the tenant as the last-used one and returning to the landing page with a warning; `web` turns the gate of the shared package off with a reason. No command removes a membership yet: GM-30 adds it, and with it the browser test of a removed user on the tenant switcher; the integration tests remove a membership through the probe of GM-105.

The implementing session chose: the problem 403 with the detail `You are no member of this tenant.` and the tenant in the log context only; the gate inside `TenantResolver` rather than a listener of its own, so that no priority changes; `membership_gate` of `platform_tenancy` enabled by default and a compiler pass that refuses a container whose gate has no `TenantMembership`, in every environment; the check of default consistency, which the tenant switch and the window of an authorization write raise; the fixture kernels of `platform-persistence`, `platform-audit` and `platform-messaging` without the gate; the owner tuples of `make test-isolation` written and deleted by its check; the listener `LeaveRevokedTenant` of `web` at priority 12 of `kernel.exception`, which takes the tenant from the URL of the refused call and else from the page, and leaves a Turbo Frame to Turbo, as no page loads a frame that calls an API.

- A removed member is refused at once when the membership is revoked through `TupleStore`: its write names the removed user, whose checks then read the datastore for 10 s. A tuple deleted otherwise, such as by hand, may be answered from the cache of OpenFGA for up to 10 s, about a second while the store gets checks; `MembershipGateTest` of `identity` shows both and the refusal at once after a switch of tenant.
- GM-109 changed the relation of the gate to `can_view_tenant`, so that an admin of the organization of a tenant passes without a membership of it; see [Organization admins and the last owner](#organization-admins-and-the-last-owner).
- GM-111 records a refusal of the gate in the audit log of the tenant, in a transaction of its own, so a refused request runs the statements of that record and still reads nothing of the tenant; see [Audit of access](#audit-of-access).

### Organization admins and the last owner

Decided by the owner on 2026-12-21 for GM-109: the membership gate checks `can_view_tenant` of `tenant`, which is `member or admin`, so an admin of the organization of a tenant enters it without a membership; `member` stays what a membership grants, and a model test pins who passes the gate. The admins of an organization change through `PUT` and `DELETE /v1/organizations/{organizationId}/admins/{userId}`, which require `can_manage_admins`, a new relation of `organization` that its admins hold, as an access change, and emit `identity.organization-admin.granted.v1` and `identity.organization-admin.revoked.v1`, facts of the cell with the organization and the user; an organization keeps its last admin, the 409 problem `organization-last-admin`. The last-owner invariant is in the domain now, `LastOwnerPolicy` with the 409 problem `tenant-last-owner`, used by `MembershipRemoval`, which no endpoint calls: the command that removes a member, with its event, comes with GM-30, and the tests reach the removal through a probe of the test environment. Listing the tenants of an administered organization in `GET /v1/me/tenants`, so that `web` lets an admin into them, is GM-147; until then `web` shows such an admin only the tenants of their memberships.

The implementing session chose: the names `GrantOrganizationAdminCommand`, `RevokeOrganizationAdminCommand`, `OrganizationAdminResource`, `LastAdminPolicy`, `LastOwnerPolicy::lockForRemovalOrDemotion()`, `MembershipRemoval`, `GetUserReferenceQuery` of the `User` module, which returns the principal id alone and the problem types `organization-admin-not-found` and `membership-not-found` (404); answers of 204 without a body, a grant of an admin that exists already changing no row and emitting nothing but writing the tuple again, and a revocation of a user who is no admin answering 404; the user by the principal id in the URL, as a UUID, which needs the user record of the login hook; the row of the organization locked for update by both commands, so that its admins change one command at a time and a grant raced by the same grant adds one admin, and the admins locked for update by the revocation; the owner memberships locked before the membership that changes, in the order of their ids; the organization admin as the aggregate of both events, the grant its version 1 and the revocation its version 2; no grant event for the first admin, whose `identity.organization.created.v1` stays the only event of a new organization, so that `make test-identity-events` keeps its three events; a projector of each event that syncs the organization; and the probe `POST /v1/tenants/{tenantId}/tenancy-probe/leave`, in which the principal leaves the tenant, for the tests.

- With the gate on `can_view_tenant`, a query that requires `can_view_tenant`, such as `GetTenantQuery`, takes the answer of the gate from the memo of the checker, so a request asks OpenFGA once for both.
- PostgreSQL locks the rows of `SELECT … ORDER BY … FOR UPDATE` in the order of the sort, so two removals that lock the owners of one tenant never deadlock; the one that waits skips the row that the first deleted when its lock comes, and sees the owners that remain.
- `PUT` of API Platform without `deserialize` reads no body and needs no `Content-Type`; with `output: false` it answers 204.
- A grant of an organization admin could overtake its revocation until GM-156: a `DELETE` that committed before the tuple of a `PUT` was written had the tuple written back, and the user administered the organization without a row until the projector or the reconcile. The grant now reads its row again with a lock for share, as a grant inside a tenant does since [GM-41](#assignments-of-roles), a sign-up included. `OrganizationAdminAccessTest` runs the revocation between the commit and the write; without the fix five of its six tests fail.
- The opposite order needs no second look: a revocation holds the lock of the organization until its commit, which a later grant waits for.
- A tenant that is created outside every tenant is still granted without a second look: `SELECT … FOR SHARE` finds no membership and no role there, because row-level security shows a role to nobody outside its tenant and a lock needs an `UPDATE` policy too. An owner replaced and removed before the write of their new tenant's tuples keeps `owner` until the event of the removal is projected, or until the reconcile.

### My permissions

Decided by the owner on 2026-12-21 for GM-113: `GET /v1/tenants/{tenantId}/me/permissions` of `identity`, tenant-scoped so that the membership gate refuses a non-member with `tenant-access-revoked` before the query runs, answers `{"permissions": [...]}`, the permissions of the catalog that the principal holds in the order of the catalog, an object rather than a bare array so that API Platform exports its schema and a field can join later. The catalog is every `can_*` relation of `tenant` in the model of `contracts/authz`, of every module, `can_view_tenant` included, which everyone past the gate holds; the permissions of an organization stay out, for an endpoint of the organization once a screen needs them. A test fails when the catalog and the `can_*` relations of `tenant` differ. `web` reads the permissions of the tenant of the page once per request, at their first use; a failure of identity or of the call, a 5xx, a timeout or an answer it cannot read, leaves the user without any of them, with a warning, so the page renders without what needs one, and any other refusal, such as the gate's, goes to the error handling as before. It hides the audit log entry of the sidebar without `can_view_audit_log` and, until [GM-154](#leaving-a-tenant) showed it to every member, the settings entry without `can_manage_tenant`. For the browser test of a member without `can_view_audit_log`, a membership has a `member` role beside `owner`, whose tuple is `tenant#member`, which the browser suite gives a user with an invitation since GM-26.

The implementing session chose: `GetMyPermissionsQuery` on `query.bus` with `#[NoPermissionRequired]`, `TenantPermissionCatalog` and the port `TenantPermissions` in `Tenancy/Application`, and `OpenFgaTenantPermissions`, which asks `OpenFgaPermissionChecker::held()` of `platform-authz`, a method of the OpenFGA checker beside `isGranted()`, so that `PermissionChecker` of `platform-cqrs` stays as it is; `held()` takes what the memo of the request answers, such as the gate's `can_view_tenant`, asks the rest in one BatchCheck with the consistency of `ConsistencyPolicy`, never as an access change, remembers its answers, records the tenant as the last of the principal, counts each check of the BatchCheck in `authz.checks` and `authz.check.duration` with the duration of the BatchCheck, and denies every permission it asked with `PermissionCheckUnavailable` or `PermissionCheckFailed` when OpenFGA does not answer or refuses; in `web`, `TenancyApi::myPermissions()`, `TenantPermissions` of `Tenancy/Application/Query` with `RequestTenantPermissions` and the Twig function `holds_permission()`, which the settings page uses to show its rename form only with `can_manage_tenant`.

- A request of the endpoint asks OpenFGA twice: a Check of the gate, `can_view_tenant`, of higher consistency after a switch of tenant, and one BatchCheck of the other permissions, whose consistency the gate's answer already decided: the default one, unless a write of the principal's own opened its window.
- API Platform puts the `description` of a `Get` into the description of its schema.

### Tenants of administered organizations

Decided by the owner on 2026-12-22 for GM-147: `GET /v1/me/tenants` of `identity` lists, besides the tenants of the principal's memberships, the tenants of the organizations it administers, each once, in the order of their ids and with the cursors as before, and marks how the principal reaches each in `access`: `member` when it has a membership of the tenant, whatever else, and `organization-admin` when it reaches it only as an admin of its organization. Outside any tenant, row-level security shows them through the `principal_access` policy of `tenant`, whose user branch gains a second condition, a row of `organization_admin` of the tenant's organization and the principal; `organization_admin` belongs to no tenant and has no row-level security. A system connection was not an option: no query handler may reach it. `web` shows these tenants in one list with the others, on the landing page with an access column and in the tenant switcher with the badge "Organization admin", lets them in through `TenantAccessGate`, and lets one become the last-used tenant and be entered at login; a user whose only tenants are administered ones does not sign up in a self sign-up cell. Since the list reads the rows of `identity`, a revoked admin loses the tenants at the next request of a page, before OpenFGA forgets the tuple. The browser test stores and deletes the row of `organization_admin` and its tuple itself, until `web` has a screen for the admins of an organization.

The implementing session chose: the enum `TenantAccess` and the value object `AccessibleTenant` in the domain of `Tenancy`, which `TenantRepository::accessibleAfter()` and `accessibleBefore()` return, replacing `ofMemberAfter()` and `ofMemberBefore()`; one DQL query with an `EXISTS` of a membership or of an organization admin, which also tells the access through a `CASE`, so the cursor and the page size stay those of the memberships alone; the policy changed in place with `ALTER POLICY` in a migration; `StoredTenants::organization()` and the `organizationId` of `StoredTenants::create()` for the kernel tests; `IdentityStore` and `StoredOrganizationAdmins` of `tests/e2e`; `UserTenants` as the new name of `MemberTenants` of `web`, which finds administered tenants too; for the isolation suite, a tenant of a second organization that each user administers without a membership, which a tenant-less request of its user sees and one of the other user does not.

- PostgreSQL renders a policy that a migration wrote as `A AND (B OR C)` as `(A AND ((B) OR (C)))` in `pg_get_expr`, with each `EXISTS` in parentheses, which the tests compare.
- `UserTenants` of `web` still finds the tenant of a page in at most 20 pages of the list, 1000 tenants; an admin of an organization with more tenants than that sees them all on the landing page, but `TenantAccessGate` refuses those after the 1000th. A tenant far down the list costs a call of the list per page before it on every request of its pages.
- The mutants of `make test-isolation` replace code of a running service, not a migration, so no mutant breaks the policy; `AdministeredTenantRowLevelSecurityTest` of `identity` proves it as the `app` role, and the existing mutant `memoized-principal-setting` now also shows the administered tenant of the other user to the load, which fails it.

### Audit of access

Decided by the owner on 2026-12-21 for GM-111: a denied request of a tenant and a grant or revocation of a relation in a tenant are entries of the audit log of the tenant, in the columns it has, with the actions `access-denied`, `grant` and `revoke`, the object of the check or the relation as the resource and the details as the values before and after; a denial is delivered through the outbox in a transaction of its own, and a permission change in the transaction of its command. Denials on tenant-less routes and the grants and revocations of organization admins belong to the cell and wait for its log (GM-124). Only the APIs record denials: `web` holds no data, turns the membership gate off, and every call it makes meets the gate and the checks of an API. The audit log records the first 10 denials of a principal in a tenant per minute, counted in Valkey, and counts the rest; no upstream limit existed then; `GM-149` added [one for a client](#limit-of-a-client-at-the-edge). On 2026-12-22, after the first review round, the owner added a limit of 30 denials of a principal in every tenant per minute, so that a principal that tries one tenant after another, which need not exist, records no more; and accepted that a refusal of the membership gate runs the transaction of its record, which changes the rule of GM-107 that a refused request runs no statement: it still reads nothing of the tenant.

The implementing session chose: the types `audit.access.denied.v1` and `audit.permission.changed.v1`, of four parts as the envelope requires, where the story named them `audit.access-denied.v1` and `audit.permission-changed.v1`; the data of a denial `permission`, `object` (`<type>:<ULID>`), `deniedBy` (`membership-gate`, `permission`, `voter`), `route` and `messageClass` for a message, the principal as the actor; the data of a change `change` (`grant`, `revoke`), `subject` (`user:<principal id>`), `relation` and `object`; `AccessAuditEmitter` and `DeniedAccessRecorder` in `platform-audit`, which every service loads; the recorder at priority 16 of `kernel.exception`, after the request transaction rolled back, dispatching `RecordDeniedAccessCommand` (`#[NoPermissionRequired]`) as the denied principal in `TenantTransaction::run()` inside the tenant of the request, because the outbox takes the actor of a command; `TenantMembership::permission()`, which `TenantAccessRevoked` keeps as `permission`, so the refusal of the gate names `can_view_tenant`; a denial of the voter recorded when its `AccessDeniedException` names one permission and an `ObjectReference`, as `denyAccessUnlessGranted()` and `#[IsGranted]` do; a fixed window per minute in the keys `audit:denials:<principal>:<tenant>:<minute>` and `audit:denials:<principal>:<minute>`, which expire a minute after their own, so a key without its expiry never holds a limit longer; the entity manager cleared before the record, or replaced once a failure closed it, so that no change of the denied request commits with the record; a denial recorded with a warning while Valkey cannot count it, and a failure to record logged as an error with the answer unchanged; the counter `audit.denials` by `outcome`, which a request worker exports since GM-144; `PermissionAudit` of `identity`, called by `CreateTenantCommand`, `SignUpCommand` and `MembershipRemoval`, with the relation of the tuple of the membership; on the side of `audit`, the resource type `<module>.<type>` by the module of `contracts/authz` that defines the type, so a denial on `tenant:<id>` names the resource `identity.tenant` of the data changes of the tenant, with `AuthorizationObjectTest` keeping the map in step with `model.json`; `AuditEventEntries`, which the three handlers share.

- The membership gate still runs no statement of the tenant: a refused request runs only the transaction of its record, `SELECT set_config`, a savepoint of `command.bus`, `INSERT INTO outbox` and the release, which `MembershipGateTest` of `identity` and `audit` pin through the statements the `doctrine` channel logs.
- The JSON of `before_values` and `after_values` is `jsonb`, which orders the keys of an object by their length and then by their bytes, so a test compares the values of an entry by key, not in the order the event gave them.
- `TenancyRows::eventsOf()` lists every event of a principal in the outbox of `identity`, so a test of a request that creates or removes a membership, or is denied, now also sees its audit event of access.

### Roles of a tenant

Decided by the owner on 2026-12-22 for GM-35: every new tenant gets two default roles in the transaction that creates it, a sign-up included, the administrator with every permission a role may hold and the auditor with `can_view_audit_log`. They are locked, neither changed nor deleted, and take their permissions from their one definition in the code, so a later change of it reaches every tenant through the reconcile instead of a data migration; tenants created before have none. A role may hold the relations of `tenant` that the model gives to `role#assignee`, the four `can_manage_members`, `can_manage_groups`, `can_manage_roles` and `can_view_audit_log`, and the model stays as it is: `can_manage_tenant` belongs to the owner and the admins of the organization, `can_view_tenant` to the members. A holder of `can_manage_roles` may give a role any of the four, also one they do not hold, which makes it a permission of an administrator; the alternative, only what the holder has, was turned down. A deletion takes the assignments of the role along, but a role that is assigned to someone needs a confirmation: without `confirm=true` the API answers the 409 `role-in-use` with how many users and groups would lose it, and the screen of GM-41 names them before it sends the confirmation. The audit log records a role as data, with its name in clear, since a deleted role would otherwise be an id alone, and each permission it gains or loses as a `grant` or a `revoke` of its assignees, those of the default roles too, so the log of a new tenant starts with ten entries instead of three.

The implementing session chose: the `Tenancy` module, whose sync of a tenant already owns the tuples of the object that the permissions of a role are on; the table `role` with the permissions as `jsonb`, a `version` of the aggregate, which its three events need, and the rows of the default roles without a name and permissions; the names unique in a tenant, compared as they are, under a lock of the tenant row, since a unique violation inside the flush of the ORM would close the entity manager; `GET /v1/permissions` outside any tenant; the translation keys in `common`, the domain of `web` for texts that several modules show, because the members and the roles will both show permissions; the events `identity.role.created.v1`, `identity.role.changed.v1` and `identity.role.deleted.v1` with the permissions of the role and never its name; `role#tenant` and `role#assignee` as relations that `identity` owns, so that a sync deletes an assignee no row grants, which is every one until GM-41 stores them; `Userset` of `platform-audit` as the subject of a permission change, which widens the schema and raises the catalog to 0.3.0; `IdCursor` and `IdPage`, which the lists of tenants and roles share; and the PHPStan rule `authz.write` of `tools/phpstan` as the architecture test of the story, because it reaches every app and package, a generated service included, where a PHPat rule on the dependency would also refuse `batchCheck()`. It refuses every write of a tuple outside `identity`, more than the story asks: no other service has a type of its own in the model yet, and a static rule cannot tell the type of a tuple built at runtime.

- A command that takes `can_manage_roles` from a role its own principal holds deletes the tuple before the commit, and the same request then reads the role for its answer. The memo of the checker still holds the answer the command was checked with. Recording the write of the principal at once would forget it, refuse the answer and roll the command back after its tuple was gone, so the write is recorded once the transaction commits.
- A permission that a role loses is gone from its assignees within the 10 s of the cache of OpenFGA, about a second while the store gets checks, since the tuple names no user. A deleted role is gone at once from the users it was assigned to directly, whom its tuples name.
- A CHECK passes when it is null: `default_role IN (…)` alone let a row with neither a default role nor a name through, which `RoleRowLevelSecurityTest` found; `role_kind` asks `default_role IS NOT NULL` first.
- API Platform answers a POST with 201 only when it can write the IRI of the new item for `Location`: the resource needs a property for each variable of the item, so a role carries its `tenantId`, as the example of the template does. Without `phpstan/phpdoc-parser` it exports the items of a `list<string>` of an input as `{}`, so the operations that take a role give the schema of their body themselves.
- `Assert\Choice` skips null, so a list of choices needs `Assert\NotNull` in its `Assert\All`. A `\u0000` of a JSON body reaches PostgreSQL, which cuts a `varchar` parameter at it and refuses it in `jsonb` (SQLSTATE 22P05); the name of a role goes to the audit log in clear, so it takes no control character.
- A grant is written after the commit, so it can overtake the revocation of a later command: when one request gives a role a permission and another takes it away before the write of the first reached OpenFGA, the assignees hold it until the next sync of the tenant, by the event of the second request, or by the reconcile where no projector runs. Every grant since GM-105 has this order; a role that is edited makes it easier to meet than a membership does. GM-41 closed this gap: see [Assignments of roles](#assignments-of-roles).
- `Read` of OpenFGA takes an object with a user and no relation, so the permissions of one role are read from a tenant without its members.

### Groups of a tenant

Verified on 2026-12-23 by `GM-32` with PostgreSQL 19.0, OpenFGA 1.23.1, Doctrine ORM 3.8 and Symfony 8.2.1.

The owner decided on 2026-12-23 for GM-32:

- whoever manages the groups may put themselves into a group and gain what its roles give, so `can_manage_groups` is a permission of an administrator, as `can_manage_roles` is; a limit to what the caller holds and a refusal of the caller's own membership were turned down;
- one list of the members of a tenant for every screen that chooses one, with their names and emails, behind the computed permission `can_view_members`, over a list of its own for the groups;
- a group with members is deleted only with a confirmation, as a role that is assigned is;
- the audit log shows the name of a group and masks its description, which is free text; a member is there by the principal id only, as a grant or a revocation;
- a name is unique in its tenant, compared as it is; a group has at most 1000 members, and a tenant any number of groups;
- the groups have an entry of their own in the navigation;
- the removal of a membership takes the user out of the groups of the tenant in the same transaction.

The implementing session chose: the tables `tenant_group`, as `group` is a reserved word of SQL, and `group_member`, which references the membership and not the user; the number of members and the version on the group, under its lock; `PUT` and `DELETE` of a member by the principal id, as for the admins of an organization; one stream of versions for a group and its members, so that the topic keeps their order; empty data for the events of a group, whose name does not travel; `TenantObject` of `platform-audit` for the object of a permission change, which widens the schema and raises the catalog to 0.5.0; `notInGroup` on the list of the members, with the permission of the groups; and the module `Access` of `web`.

- The insert of a `group_member` locks its tenant for key share, by its foreign key, which a `SELECT … FOR UPDATE` of the tenant blocks. A command that held the group and then inserted would deadlock with one that held the tenant and waited for the group, so adding a member locks the tenant for share first.
- DQL compares no association whose entity has a composite key: `m.group = g` is refused, `IDENTITY(m.group, 'id') = g.id` with the tenants compared too is not.
- Two required associations and the tenant share the column `tenant_id` of `group_member`; Doctrine writes it once.
- Deleting a group of 1000 members took 1.8 s in the kernel of the tests without the validation of the events and the debug log, which only the tests have; `web` waits 5 s for an answer. Removing the members one by one in the unit of work of Doctrine took twice as long as the one `DELETE` that `removeAll()` sends.
- The schema of an event without data declares `"properties": {}`, which `EventSchema` reads.
- The token id `submit` of `framework.form.csrf_protection` applies to the form types of the app only, so a plain `FormType` fails the stateless check.
- A grant can overtake a revocation here as it can for a role: a member added and removed before the write of the first request reached OpenFGA stays in the group there until the event of the removal is projected, or until the reconcile where no projector runs. GM-41 closed this gap: see [Assignments of roles](#assignments-of-roles).

### Assignments of roles

Verified on 2026-12-23 by `GM-41` with PostgreSQL 19.0, OpenFGA 1.23.1, Doctrine ORM 3.8 and Symfony 8.2.1.

The owner decided on 2026-12-23 for GM-41:

- the story also builds what its screens stand on, the list, the forms and the page of the roles and a list of the members that only reads, in one pull request; the removal of a member stays with GM-30;
- a grant that a revocation overtook is not written: accepting the gap until the projector or the daily reconcile deletes the tuple was turned down, as a role now reaches people;
- a group that holds a role needs a confirmation to be deleted also without members;
- whoever manages the roles may assign any role to anyone, themselves included, and the last administrator may give the role up, since the owner of the tenant stays its admin; a refusal of the caller's own assignment and a guard of the last administrator were turned down;
- who sees the members sees their effective permissions with the names of the roles and groups they come from; a plain member does not see their own;
- a role is assigned to at most 1000 members and groups together, and a member or a group has any number of roles;
- reading the permissions of a member is recorded by GM-67, for every sensitive read at once, and not by an event of its own;
- one entry *Access* in the navigation with tabs, in place of an entry each for the members, the groups and the roles.

The implementing session chose: one table `role_assignment` for members and groups, as a page of the assignees of a role shows both; an aggregate of its own for each assignment, version 1 when it is made and 2 when it is gone, so that neither the version of the role, which is its `ETag`, nor a default role changes; `PUT` and `DELETE` below the role; the second transaction for every grant of a command inside a tenant, that of a membership included, which GM-30 needs too; no second transaction outside every tenant, where a command grants only what it creates itself, which [GM-156](#organization-admins-and-the-last-owner) changed: every grant has it now, and that of an organization admin reads its row again; one answer with the roles and the permissions of a member; and every role of a group in one answer without pages, as the page of a group has one cursor and its members use it.

- The tuple of an assignment to a group names no user, and nor do those of a group that is deleted, so the principal of the command is recorded as having written its own access once the transaction commits. The other members of the group see the change within the 10 s of the cache.
- PostgreSQL refuses `FOR UPDATE` on the optional side of a join, and a lock of a joined membership would come after that of the role and break the order of the locks. `DoctrineRoleAssignmentRepository` locks the ids alone and then reads the assignments with what they name.
- A revocation flushes the deletion of its row before it deletes the tuple, so the lock for share of the second transaction makes it wait until the tuple is written, or finds the row gone. `RoleAssignmentAccessTest` runs a revocation between the commit of a grant and its write; without the second transaction three of its tests fail.
- `can_view_members` is computed in the model from the three permissions that a role gives, and an owner and an admin of the organization hold every permission without a role. An answer from the assignments alone would miss both, so `EffectivePermissions` repeats these rules of the model.
- `HINT_REFRESH` overwrites changes that are not flushed, so the assignments are read before a command changes the groups or the membership they name.

### Removing a member

Verified on 2026-12-23 by `GM-30` with PostgreSQL 19.0, OpenFGA 1.23.1, Doctrine ORM 3.8 and Symfony 8.2.1.

The owner decided on 2026-12-23 for GM-30:

- `web` gets no consumer of `identity.membership.revoked.v1`, which the story asked for: it reads the permissions of the user in every request and keeps none, so there is nothing to evict;
- the audit entry of each request of the member list, an acceptance criterion of the story, is left to GM-67, as that of the page of a member was for GM-41;
- the `ETag` of the list, another criterion, is left out: since GM-48 an `ETag` is the version that guards a `PATCH`, and no service answers 304;
- a member who administers the organization is removed like any other and keeps the tenant, and the dialog says so; a refusal was turned down;
- only an owner of the tenant or an admin of its organization removes an owner;
- whoever manages the members may remove themselves; a way to leave for everyone else came with [GM-154](#leaving-a-tenant);
- the open invitation for the address of the removed user is revoked, and the invitations that the user sent stay valid;
- the dialog on the page of the member lists the first ten roles and groups, and the API asks for no confirmation;
- the list has a search by name and email.

The implementing session chose: the rows and not OpenFGA for who may remove an owner, read with the owners locked, so that of two owners who remove each other the second is refused; the facts of the groups and the assignments of a removed member besides that of the membership, as each has a projector of its own; a search as a part of the text in any case, without an index, since the query reads the memberships of one tenant and looks up a user record for each; and a 400 for a search together with another filter.

- The names of the members are in `app_user`, an entity of the `User` module, which a DQL query of `Tenancy` cannot name without breaking the layer rules. The search is a DBAL query that names the table, as the foreign key of the membership does.
- A `GET` form puts what was searched for into the URL, and Symfony's HTTP client and router log URLs at `info`. `Redaction` of `platform-observability` replaces the value of `search`, also in the encoded `target` of `/login`, and the messages of `ApiException`, which the spans record, name a URL without its query. An access log of the proxy in front of `web` or `identity` still has it.
- `LOWER()` follows the `LC_CTYPE` of the database, which is `en_US.utf8` in the image of development and `C` in a cluster of CloudNativePG without a locale in its `initdb`, where it leaves every letter outside ASCII as it is. The search names the builtin collation `pg_c_utf8`, which every UTF-8 database has.
- A deleted membership whose transaction is still open does not free its unique `(tenant_id, user_id)`, so a user who accepts an invitation meanwhile is still a member to the acceptance, a 409, and the invitation is revoked after it.

### Leaving a tenant

Verified on 2026-12-23 by `GM-154` with PostgreSQL 19.0, OpenFGA 1.23.1, Doctrine ORM 3.8 and Symfony 8.2.1.

The owner decided on 2026-12-23 for GM-154:

- `DELETE /v1/me/tenants/{id}`, tenant-less, for the caller only; `DELETE …/me/membership` inside the tenant, and an exception for one's own membership in the removal of a member, were turned down;
- a member leaves an active and a suspended tenant, and neither one that is being provisioned nor one being deleted, whose late events would create data that the deletion takes away;
- in `web` the action is on the settings of the tenant, whose entry in the sidebar shows to every member from now on; the home page of the tenant, the rows of the list of one's tenants and the user menu were turned down;
- the dialog says in general terms what goes; naming the roles and groups would have shown a plain member what GM-41 keeps from them;
- the only owner reads beforehand why they stay, in place of a refusal after the confirmation;
- `web` has one place to leave a tenant, so the own page of a member links there; the API still lets whoever manages the members remove themselves;
- an admin of the organization without a membership reads that there is nothing to leave;
- a dialog confirms it, without a name to type;
- `identity.membership.revoked.v1` tells `left` from `removed`; the audit log stays as it is, as the actor and the subject of its revocation tell it already;
- a user who leaves their only tenant gets a personal one at the next login of a self sign-up cell, as a removed member does.

The implementing session chose: `left` for everyone who ends their own membership, also through the removal of a member; one answer, `membership-not-found`, for every tenant the caller is no member of, so that the route tells nobody which tenants exist; and the member and the owners that `identity` already answers, in place of a new read of one's own membership.

- `RouteClassifier` refuses a route with the variable `{tenantId}` outside the tenant prefix, also a declared tenant-less one, so the variable of this route is `{id}`.
- The settings of `web` open for an active tenant only, so a suspended tenant is left through the API alone. Nothing suspends a tenant yet.

### Changing the owners

Verified on 2026-12-23 by `GM-153` with PostgreSQL 19.0, OpenFGA 1.23.1, Doctrine ORM 3.8 and Symfony 8.2.1.

The owner decided on 2026-12-23 for GM-153:

- an owner of the tenant or an admin of its organization changes who owns it, the admin without a membership too, which is the way out when the only owner is unreachable; everyone with `can_manage_members` was turned down, as a role would then make owners;
- an owner may demote themselves while another one stays;
- handing a tenant over is an action of its own besides the promotion and the demotion, and its request names the replaced owner, who stays a member, so that an admin of the organization replaces one in a step; a promotion followed by a demotion alone was turned down;
- `PUT` and `DELETE` of an owner and a `POST` for the transfer, in place of a `PATCH` of the member with an `ETag`;
- an invitation never names the role of an owner, since whoever has the link accepts it;
- a tenant has at most 10 owners; no limit was turned down;
- in `web` the promotion and the transfer start on the page of the future owner, and both ask to type their name, besides a dialog that names the consequences;
- one event, `identity.membership.changed.v1`, for both directions, and a version of the membership;
- the audit log gets a grant or a revocation of `owner` and no entry about `member`.

The implementing session chose: `can_manage_tenant` as the permission, which the owners and the admins of the organization hold and no role may; `OwnershipPolicy` in place of `OwnerRemovalPolicy`, for the removal and the change alike; the order in which the two tuples of a membership are swapped; both tuples deleted at a removal; the lock of the tenant; `GET …/owners` in one answer without pages; a transfer to somebody who owns the tenant refused, also to the replaced owner, as it would leave a tenant without one; the missing owner of a transfer left to the validation of `identity`; and a name compared after Unicode normalization with its runs of space collapsed, as a browser shows them.

- In the model an owner is a member, so a user who holds both tuples has nothing that an owner has not. A demotion therefore writes `member` before the commit and deletes `owner` after that write: the user keeps the tenant at every moment, and a commit that fails leaves less than the row grants. With the usual order, `member` written after the commit, a write that failed would shut the user out until the projector ran.
- A change of the role that failed may leave the tuple of the other role: `member` of an owner is harmless until the owner is removed, whose removal deleted only `owner` and left the user in the tenant. `revokeNow()` deletes the tuples of both roles.
- `SELECT … WHERE role = 'owner' FOR UPDATE` that waited for a lock evaluates the locked rows again, but does not find a row that became an owner meanwhile, since its snapshot is older. Two promotions at nine owners made eleven, and a member who became an owner was removed by a user who manages the members through a role. Every change of the owners locks the row of the tenant for update first, and the removal of a member locks it for share. A user who accepts an invitation while their membership is being removed now waits for the removal, in place of the 409 described under [Removing a member](#removing-a-member).

### Groups of a claim

Verified on 2026-12-23 by `GM-50` with PostgreSQL 19.0, OpenFGA 1.23.1, Doctrine ORM 3.8 and Symfony 8.2.1, and by `make test-conformance` against Authentik 2026.11 and Ory Hydra v26.2.0. [Follow a group claim](runbooks/cell-deployment.md#follow-a-group-claim) is the guide for the operator of a cell.

The owner decided on 2026-12-23 for GM-50:

- the mapping is configuration of the cell in environment variables that the chart renders; a mounted file and a table with a command were turned down;
- a mapping names the tenant and the group by their ids;
- a mapped group may hold any role, the administrator's included, as for GM-32 and GM-41;
- a missing or empty claim means no groups, and a claim that `_claim_names` places elsewhere, or that is neither a text nor a list, changes nothing;
- a login goes through when its groups fail, and the next one tries again;
- a member of a group has one origin, and by hand wins over the claim; adding a member of the claim by hand has an entry of its own in the audit log;
- a member of the claim may be removed by hand and comes back at the next login; the API and `web` show the origin;
- a mapping that is gone takes its members out at their next login, and the feature off leaves them;
- the login is often enough, and accepting an invitation follows the claim too, which the story did not ask for;
- the service is the actor in the audit log, without `onbehalfof` and without the origin in the events.

The implementing session chose: the event `UserSignedIn` of the `User` module, which `Tenancy` listens to, since `Tenancy` depends on `User` and not the other way; the work after the commit of the login hook, through `TenantTransaction::afterCommit()`, in a transaction for each tenant, since row-level security shows a tenant only to a transaction that began inside it; every tenant of the user and not only the mapped ones, so that a mapping that is gone is noticed; a first read without a lock, as most logins change nothing; the tuples of the claimed members written again at each login, so that the next one repairs a grant that OpenFGA did not take, at the cost of a second transaction and one Write for each tenant in which the claim keeps the user in a group, and of checks that read the datastore for 10 s after the login; 2 s after which no further tenant begins and 500 ms for each lock, within the 5 s that `web` waits, also in the second transaction that writes the grants, to which `AccessTupleWriter` passes on the `lock_timeout` of the first, so that a row held for longer leaves every tuple of that login in the tenant to the next one; an end after the first revocation that OpenFGA does not take; the command with the ids of the groups, so that no value of the claim reaches a message, an event or a log line; and the check of the mappings as a part of `/health/ready`.

- Symfony hands every claim to the user provider, of a JWT as of the userinfo answer, `_claim_names` included, so `ApiUser` reads both the same way.
- A user without groups has an empty list at Authentik. Keycloak has been reported to send an empty object, which PHP decodes to the same empty list. Hydra sends what the consent session holds.
- Entra ID leaves the claim out above 200 groups and names it in `_claim_names` ([limits](https://learn.microsoft.com/en-us/entra/identity/users/directory-service-limits-restrictions), read on 2026-12-23). Okta documents a limit of 100 groups ([article](https://support.okta.com/help/s/article/how-to-exceed-the-100-groups-limitation-on-a-claim)); neither was tried.
- Kubernetes expands `$(NAME)` in the value of an environment variable and makes one `$` of `$$`, so the chart doubles every `$` of the mappings.

## Event contracts

For GM-58 the owner chose a Messenger middleware inside the Doctrine command transaction and a check of the active tenant transaction. The checked command principal supplies the actor. Only an explicit trusted source may supply a represented user for a service. HTTP events carry the request span, other events carry the active span and emission fails without a valid span.

Symfony Messenger 8.2.1 orders a service tagged `messenger.middleware` for `command.bus` with `after: doctrine_transaction` before handler invocation. The Symfony instrumentation of OpenTelemetry places the server span in the main request's attributes under `SpanInterface::class`. Reading the current span inside the handler instead can select the Messenger dispatch span. See [emitting an event](conventions/events.md#emit-an-event).

DBAL can reuse a nesting level after rollback. The owner chose an opaque in-memory marker per transaction and savepoint on the tenant connection. The emitter checks the marker at command entry depth, so a nested savepoint is allowed and a replacement transaction at the same depth is refused. PHPat sees RdKafka only with `ignore_built_in_classes: false`. That is PHPat's own default, and `phpstan.base.neon` sets it for every project; `make stan` refuses a project that turns it back on (GM-121). The command handler selector checks registration attributes on both classes and methods.

GM-56 uses [AsyncAPI 3.1.0](https://www.asyncapi.com/docs/reference/specification/v3.1.0), [Kafka binding 0.5.0](https://github.com/asyncapi/bindings/blob/master/kafka/README.md) and JSON Schema Draft 7. The [event conventions](conventions/events.md) describe the wire format and the tests.

The owner chose structured CloudEvents 1.0, a tenant ULID on every event for now, the existing principal text format, the aggregate UUID as subject and key, and a test-only audit example on the existing catalog. The tenant-less organization case stays with GM-71 and the dead-letter payload with GM-68. Producers validate a closed schema. Older consumers ignore new optional data fields. CI rejects all other structural changes to an existing version.

The PHP helper uses [opis/json-schema 2.6.3](https://packagist.org/packages/opis/json-schema) on PHP 8.6.0. The Docker-only checker runs [@asyncapi/parser 3.6.1](https://github.com/asyncapi/parser-js/releases), Ajv 8.20.0 and ajv-formats 3.0.1 in the same pinned Node.js 26.15.0 base as the browser tests. The container runs offline with read-only mounts for the working contracts and the baseline. Its image build needs npm access. Pinning Ajv 8.17.1 alongside the parser installed two copies of Ajv and Spectral failed to compile its own rules. Version 8.20.0 satisfies both the parser and Spectral.

Ajv 8 applies the keywords next to a `$ref` even in a Draft 7 schema, while opis 2.6.3 follows Draft 7 and ignores them. A sibling `enum` would bind in CI and not in the PHP tests, so the checker refuses a `$ref` with siblings and a schema combines them through `allOf` (GM-121).

For GM-71 the owner decided that a fact of the cell, which belongs to no tenant, travels without one: the envelope leaves `tenant` optional, each type schema requires it or forbids it, and the outbox and the inbox keep such a row with a null `tenant_id` under the rule `nullable-tenant` of the tenant schema guard. The creation of a tenant and of its owner membership happens outside any tenant and names the new tenant; `identity` lets those inserts in with the policy `outbox_creation`. The owner also decided that the contracts may break until the catalog reaches 1.0.0, when a change also raises `info.version` of `asyncapi.json`, 0.1.0 then and 0.2.0 since GM-78; the version never goes down, and `info.x-breaking-changes` states the rule, so that a baseline without it, the 1.0.0 of `main` before GM-71, may be relabelled to 0.x once, and that `identity` publishes on one topic, `identity.events.v1`. Ajv 8.20.0 in strict mode refuses a `required` property that no `properties` of the same schema declares, so a type schema that requires the tenant also declares it, with the envelope's ULID; a fact of the cell declares the boolean schema `"tenant": false`, which opis 2.6.3 and Ajv both apply. PostgreSQL 19 renders a `NULLS NOT DISTINCT` unique constraint as `UNIQUE NULLS NOT DISTINCT (…)` in `pg_get_constraintdef` and sets `indnullsnotdistinct` in `pg_index`, which the guard reads; the schema API of DBAL 4.6.0 cannot express it, so the migrations write the constraint as SQL.

### Invitations to a tenant

Verified on 2026-12-22 by `GM-14` with PostgreSQL 19.0, Traefik 3.8.1, Symfony RateLimiter 8.2.1 and libsodium on PHP 8.6.0. `make test-identity-events` sends an invitation from the API to Mailpit.

The owner decided on 2026-12-22 for GM-14:

- the link travels sealed in the email command, so the outbox holds no plain token; the mechanism is shared in `platform-messaging`, because later links, such as one to sign in once, need the same;
- a key pair, of which `identity` has the public key only, over one shared key, although External Secrets generates no key pair and a cell has to be given one;
- sending again makes a new token, ends the earlier link and starts the lifetime again; an expired invitation can be sent again, an accepted or revoked one cannot;
- the lookup function is `SECURITY DEFINER` and owned by `identity_owner`, with a policy for that role alone; a policy by a setting of the transaction, which would show the app role the whole row, and a role of its own with `BYPASSRLS` were turned down;
- the token is a query parameter of the link, which works without JavaScript, and Traefik logs no request that carries one, over the fragment, which never reaches a server;
- 20 emails an hour of a user in all of their tenants and 100 a day of a tenant, a cell may set others; without Valkey no email is sent;
- a second invitation for an address with an open one is a conflict, also when that one expired; the address of a member is one since [GM-152](#managing-the-invitations-in-web);
- a lifetime of 7 days; the list and the item are part of the story; three events on `identity.events.v1`, although nothing reads them yet; the address is erased when the invitation is accepted or revoked.

The implementing session chose: the address in lowercase, so that one unique constraint on `(tenant_id, email)` serves, as closed invitations have none; `POST …/resend` and `POST …/revoke` rather than a `DELETE`, since a revoked invitation stays readable; the three commands as access changes, because an invitation leads to a membership; the user who sends an email, not the creator of the invitation, as the one the email names and the limit counts; `expired` as a status of the API that no row holds; the link in the audit log only as a masked change of the hash of its token; `ValkeyLimitStorage` for all limits of `identity` until GM-69 shares one; and the catalog at 0.4.0, since the command changed in place.

- `FORCE ROW LEVEL SECURITY` binds the owner of a table inside its own `SECURITY DEFINER` function: without a policy for it the function finds no row and reports no error.
- A sealed box of libsodium (`crypto_box_seal`) authenticates no associated data, so the type, the aggregate and the field of the command are sealed with the secret and compared when it is opened.
- The router option `observability.accesslogs` of Traefik keeps a request out of the access log, and the rule of the option wins by its length. ``QueryRegexp(`token`, `.`)`` matches a parameter with any value, also an encoded name such as `%74oken` and a second one after an empty one, and the access log otherwise holds the whole query in `RequestPath`. The Traefik of the development stack writes no access log.
- The audit compares times to the second, so an invitation sent again within the second of its creation changed nothing for it; the hash of the token, masked, shows that a link was replaced.
- `filter_var()`, which the JSON Schema validator uses for the format `email`, refuses `a..b@example.com`, which the HTML5 mode of Symfony's `Email` constraint takes, and takes `a@[192.0.2.1]`, which that refuses; the API asks both.

### Managing the invitations in web

Verified on 2026-12-24 by `GM-152` with PostgreSQL 19.0, Symfony 8.2.1 and Playwright PHP. `InvitationsTest` of `make test-e2e` runs an invitation from the form of `web` through Mailpit to a member of the tenant.

The owner decided on 2026-12-24 for GM-152:

- the invitations are a tab of their own beside members, groups and roles, with the button that invites on their list and on that of the members;
- the list shows the open invitations, pending and expired, and through a filter the closed ones, over one list of all, in which rows without an address pile up;
- the newest comes first, in place of the oldest;
- it names who invited, by name, else by email, which the API answers for the list;
- the form is a page of its own with one address, over a dialog and over several addresses at once;
- the API refuses the address of a member of the tenant, over a warning that a second button passes and over leaving it, although GM-14 compared the address with nobody; it refuses to send an open invitation again for the same reason;
- an address with an open invitation shows a button that sends that one again, for which the problem format gets further members;
- sending again asks for no confirmation, since the guest gets a working link in the new email;
- the text of the limit says when to try again, for which `ApiClient` reads `Retry-After`; GM-69 can use the same.

The implementing session chose: `state=open` and `state=closed` as the parameter, apart from the `status` of an item; the names of the inviters in the list only, since the answer of a POST is recorded for a day; the problem types `invitee-already-member` and `invitation-limit-reached`, the latter in place of the `too-many-requests` that every limit shares; the member before the open invitation when both apply, as that one could not be sent again; the wait in minutes up to 90 and then in hours, rounded up; and the dialog of a revocation in the row, since an invitation has no page of its own.

- The address of a member is that of their user record, which the provider asserted at their last login, so a member who changed it meanwhile, or whose provider gives none, can still be invited.
- A prop of a Twig component is a variable inside its tag: with `form="…"` on `<twig:ui:Button>`, `form` in its content is that text and no longer the form of the page.
- A `<dialog>` inside a table cell inherits `white-space: nowrap` and the alignment of the cell.

### Accepting an invitation

Verified on 2026-12-22 by `GM-26` with PostgreSQL 19.0, Symfony 8.2.1 and Playwright PHP. `make test-e2e` runs an invitation from the API of `identity` through Mailpit to a member of the tenant.

The owner decided on 2026-12-22 for GM-26:

- during the login the token waits in an encrypted cookie of its own, for an hour and for `/invitation` only, over an entry in Valkey, whose reference in the session a login restart would lose, and over a cookie that names an entry in Valkey; it departs from the rule that the browser holds only a session cookie;
- the accept runs in two transactions, one outside every tenant that finds the tenant and one inside it that does the work, over policies that would let any code outside a tenant make its principal a member of any tenant, and over changing `app.tenant_id` within a transaction;
- a visitor who is not signed in sees a page that names neither the tenant nor the inviter, and what became of a link shows only after the login, since the name before it would need an endpoint without authentication; a signed-in user confirms with a button, because mail scanners open links with a GET;
- a member who opens an invitation leaves it open for someone else;
- `identity.invitation.accepted.v1` joins `identity.membership.created.v1`, with the inviter and the membership, although nothing reads it yet.

The implementing session chose: `POST /v1/me/preview-invitation` and `POST /v1/me/accept-invitation`, with the token in the body; the problem `already-member`, a 409; the refusals of the status gate for a tenant that is not active; the lock of the tenant before that of the invitation; the state pages of `web` with the status 410 for a closed or expired invitation, 404 for an unknown one and 409 for a tenant that is not active; and the invitation of `PermissionsTest` in place of a stored membership.

- An `EXCLUSIVE` table lock does not hold a plain `SELECT`, so a race that a test holds there does not show whether a row is locked before it is read; `ConcurrentAcceptInvitationTest` changes the row in a transaction of its own instead.
- A route of Playwright does not see the request that a redirect leads to, so the browser suite cannot stop the callback of a login there; `ProviderTokens` sends the authorization request itself, with the cookies of the browser.
- A path that is public in `security.yaml` never reaches the entry point of the firewall, so `RestartLoginOnRefusedToken` leads a user whose access token is refused or can no longer be refreshed to the sign-in page of the invitation and not straight to the provider. A token that expires between the page and its button leads back to the invitation with Turbo, through the 401 with `Login-Required`; without Turbo the login lands on the landing page, as after every form, where a user without a tenant signs up in a self sign-up cell, and the link has to be opened again.

## Emails

Verified on 2026-12-22 by `GM-24` with Symfony Mailer 8.2.1, Mailpit 1.34.1 and Apache Kafka 4.3.2 on PHP 8.6.0 ZTS. `make test-notification` runs `notification` and its consumer against them.

The owner decided on 2026-12-22:

- the topic keeps the name `notification.send-email.v1`, and each email is a type of its own with a closed schema, `notification.<email>.send.v<N>`; only a channel marked as one of commands may name an address, in the field `recipient`;
- the command topic and its dead-letter topic keep a record for 24 hours, and `topics.csv` has the column `segment.ms`, an hour for the two;
- the email is sent before the transaction commits, so a crash may repeat it and never loses it; a mail server that is away is retried in place, without retry topics; a final refusal of an email is dead-lettered at once and any other after five attempts;
- a consumer group that only fails for 10 minutes raises an alert of its own, `ConsumerRetrying`: an attempt that waits up to 180 s for a silent mail server reports no lag, so `ConsumerStalled`, unchanged, starts its 5 minutes again after each;
- the service keeps only what it uses of the template, and the chart and the published images include it, with its HTTP server;
- a cell gives the host, the port and the sender in its values and the user and the password in its secret store, and TLS is required;
- the chart creates the command topic before Kafka has users and access control lists; a cell with real data sends no invitation until then.

### Surprises

- Kafka deletes only closed segments, and an active segment as a whole once its newest record is past the retention. With a record a second, a topic with `retention.ms` of 20 s still held every record after 80 s; the same topic with `segment.ms` of 5 s had dropped the first 62 of 87. The default of `segment.ms` is 7 days.
- With Messenger installed, Symfony Mailer dispatches its message on the default bus, which here is `command.bus` and refuses what is no `Command`; `framework.mailer.message_bus: false` sends directly.
- `EsmtpTransport` throws the same `UnexpectedResponseException` for a refused greeting, `STARTTLS`, sender, recipient or content. Its `getDebug()` holds the commands sent on the connection since the last email, never the content, so a `RCPT TO` in it tells that the reply is about the email. A failed sign-in is a `TransportException` whose message names the user and quotes the reply.
- An `UnexpectedResponseException` of the mailer quotes the whole reply of the server, and a server may quote the recipient or a refused link. As the cause of another exception it reaches the log line of an attempt that is tried again; the span of the event names classes only since `GM-97`.
- `doctrine:schema:drop` answers "No Metadata Classes to process" for an application without an entity and leaves the tables, also with `--full-database`, so the test database of `notification` is emptied table by table.
- In debug mode the logging middleware of DBAL writes the parameters of every statement at `debug`. The outbox of a service that asks for an email inserts the address this way, and inserted the link until `GM-14` sealed it, so its `LOG_LEVEL` stays at `info` in development.
- Mailpit refuses recipients on request through its chaos API, which `MP_ENABLE_CHAOS` turns on; it keeps its messages in memory, so a restart empties it.

## Kafka client probe

The owner chose direct ext-rdkafka for the outbox relay and consumer runtime on 2026-12-14 ([GM-62 decision](https://leaflog.atlassian.net/wiki/spaces/GM/pages/4390931)). Both clients need per-message delivery tracking and ordered retry logic. Direct access also gives us control of batching and consumer shutdown. The production workers will need signal handling of their own.

Run `make test-kafka-client` to reproduce GM-62. This is a manual check. It builds [the probe](../tests/kafka-client/) from `frankenphp-dev`, which has `pcntl` since GM-65. It starts a private Compose broker, creates a single partition per client and removes the stack on exit. Neither the development catalog nor the app dependencies change.

On 2026-12-14, PHP 8.6.0 ZTS with the patched ext-rdkafka 6.0.5 and Debian's librdkafka 2.8.0 produced and consumed against Apache Kafka 4.3.2. [Koco 0.19](https://packagist.org/packages/koco/messenger-kafka) installed with Symfony Messenger 8.2.1. The October 2026 release includes Symfony 8.1+ support. The extension's PHP 8.6 build still depends on our patch.

| Probe | Direct ext-rdkafka | Koco 0.19 |
|---|---|---|
| Delivery with `acks=all` and idempotence | Register `Conf::setDrMsgCb()` and check each report. The missing topic gave error `-192` even though `flush()` returned success. | [KafkaSender](https://github.com/KonstantinCodes/messenger-kafka/blob/a7861d92f5725949aaff37a0637ffd946bc54fee/src/Messenger/KafkaSender.php) flushes per send. The same failure returned an envelope. We supply the callback through `KafkaSenderProperties` because the DSN options carry settings only. |
| Retry and offset | Disable auto commit and auto offset store. Retry the same record before polling again, then call `commit($message)` after the transaction. | Our loop holds the same envelope and calls synchronous `ack()` after commit. [KafkaReceiver](https://github.com/KonstantinCodes/messenger-kafka/blob/a7861d92f5725949aaff37a0637ffd946bc54fee/src/Messenger/KafkaReceiver.php) leaves `reject()` empty. Reading and acknowledging a later record could skip the failed one. |
| SIGTERM | The signal handler sets a flag. Finish the current flush or transaction and offset commit, then release the consumer, which closes and destroys it ([Exit of a process with a Kafka consumer](#exit-of-a-process-with-a-kafka-consumer)). | The same flag lets the sender finish its flush and the receiver acknowledge the current record. The receiver keeps its consumer private and exposes no close method. |
| W3C propagation | `producev()` sends a key and headers. Read the headers from `Message`. | Our serializer passes the key and headers through the transport in both directions. |
| Maintenance | About a dozen client-specific statements in the probe, plus shared configuration, delivery tracking, retry and signal handling. Own polling, error handling, rebalances and shutdown in production. | Adds a serializer and the sender and receiver wiring. It wraps polling and commits but still needs application logic for delivery tracking, retry and shutdown. |

The producer receives SIGKILL inside the second successful delivery callback. Only the first confirmation reaches the caller. A new producer gets SIGTERM during the third delivery callback and finishes the flush. Both consumers read all three records in order. The first transaction rolls back once. A second consumer observing the group sees `-1001` (no offset) through rollback and during the retry, then 1 after the handler finishes under SIGTERM. A fresh process resumes at the second record and advances the offset to 3. A crash after delivery can therefore leave a record eligible for republication. Consumers still need inbox deduplication.

The probe uses a real broker and an in-memory SQLite transaction to isolate commit ordering. It exercises Koco's sender and receiver directly, with no Symfony Worker or automatic retry middleware. It checks the aggregate key and extracts a remote parent from `traceparent` with the [OpenTelemetry PHP API](https://opentelemetry.io/docs/languages/php/propagation/). [Automatic instrumentation for ext-rdkafka](https://packagist.org/packages/open-telemetry/opentelemetry-auto-ext-rdkafka) exists for both paths. The probe leaves it off and does not measure exported spans, multi-member rebalances, throughput or broker failover.

## Outbox relay

Verified on 2026-12-15 by `GM-65` with ext-rdkafka 6.0.5 and librdkafka 2.8.0 against Apache Kafka 4.3.2, PostgreSQL 19.0, the Collector 0.167.0 and VictoriaMetrics 1.158.0, on PHP 8.6.0 ZTS with `pcntl`. `make test-relay` runs the relay of `platform-messaging` in its fixture kernel.

The owner decided on 2026-12-15: the relay publishes in the order of a `position` identity column that the database assigns at insert, not of the event id, whose ULID comes from the clock of each writer, and the outbox refuses a second event of one aggregate version; the emitter writes the topic of each event, from `contracts/events/asyncapi.json` shipped in the service images; the relay is checked by `make test-relay` in CI; `pcntl` is in the base images, `kafka-init` applies the topic catalog when `events` starts, and the template has a relay service; the relay holds its leader lock on the system connection, which reaches PostgreSQL without a pooler.

| Setting | Value | Why |
|---|---|---|
| `enable.idempotence`, `acks` | `true`, `all` | A retry neither duplicates nor reorders a record of one producer |
| `enable.gapless.guarantee` | `true` | A failure that would leave a gap in a partition is fatal instead of letting later records through |
| `message.timeout.ms` | `0`, no local timeout | The gapless guarantee does not cover a local timeout: a timed-out record fails while later records of its partition succeed. While the broker is away the relay waits instead, and SIGTERM purges what is still outstanding |
| `partitioner` | `murmur2_random` | The partitioner of the Java client, which Debezium uses, so a later switch to change data capture keeps each key on its partition |
| Opaque of a record | the `position` of its row | Matches each delivery report to its row; the spike matched by payload |
| Batch, poll, lock retry, shutdown, metrics | 500 rows, 250 ms, 1 s, 10 s, 5 s | `platform_messaging.relay`; the check uses 50 rows, 100 ms, 0.5 s, 5 s and 1 s |
| TCP keepalives of the lock session | 10 s idle, 5 s interval, 3 probes | PostgreSQL notices a relay whose host vanished within about 25 s and releases its lock; a killed process releases it at once |
| `message.max.bytes` | `platform_messaging.max_event_bytes` + 1024 | The producer takes every event the emitter stores. librdkafka 2.8.0 counts 197 bytes beside the event for the aggregate key, the two headers and the framing, and checks the size when a record is queued, before it reaches a broker. It accepts a `message.max.bytes` below the default `batch.size` of 1000000 (GM-122) |
| `platform_messaging.max_event_bytes` | 262144 by default, 1024 to 983040 | The largest event, and a dead-letter copy of it with its `dlq-` headers, stay within the default `message.max.bytes` of librdkafka, 1000000, which the consumer's producer of dead letters keeps; the broker's default `message.max.bytes`, 1048588, which every topic of the catalog takes, is larger still (GM-122) |
| `queue.buffering.max.kbytes` | at least the record of the largest event | A record larger than the whole queue of librdkafka is refused with `Local: Queue full` on every attempt, which the relay would take for a full queue and retry for ever (GM-122) |
| Reminder of a database outage | once a minute | `Outage::REMINDER_INTERVAL`; the retry delay stays 1 s (GM-134) |

Verified on 2026-12-18 by `GM-134` with the stack above. Before the change, `docker compose stop` of PostgreSQL for 35 s under the two relays of `make test-relay` made each of them log `The outbox relay lost its database connection.` 36 times, once per retry, and nothing when it was back, and VictoriaMetrics kept answering `outbox.leader` 1 for the leader throughout, since a relay exported no gauge until it read the database again.

Decided by the owner on 2026-12-18 for `GM-134`: a relay logs the loss of its database once at `error` with the cause, a reminder once a minute at `warning` with the time away and the latest cause, and its return once at `info` with the time away, and keeps trying every second; the consumer does the same for an attempt that cannot reach its database and keeps its warning per attempt for every other failure, and its warning of a failed pruning stays as it was; one small `DatabaseOutage` of `platform-messaging` keeps the state for both; during an outage the relay exports `outbox.leader` 0 and the lag of the backlog it read last, which keeps rising, also for a relay cut off alone while another one drains the outbox; `make test-relay` stops PostgreSQL for 30 s under both relays and requires exactly one loss and one return of each, and no leader in VictoriaMetrics meanwhile. The implementing session chose: the lines `The outbox relay lost its database connection.`, `The outbox relay has been without its database connection for {seconds} s.` and `The outbox relay reconnected to its database after {seconds} s.`, and the same of `The event consumer`, the time away in the context key `seconds`, rounded to 0.1 s, the consumer's lines with the `type`, `event_id` and `position` of the attempt; `DatabaseOutage` in `Outage` of `platform-messaging` as state only, which each worker creates for itself and asks when to log; an outage of the relay begins at any failure of the database, as the relay caught every one before, and ends when the lock answers and the backlog and one pending event are read again, so a database that answers the lock but not the reads of the outbox, as before a migration of the outbox, logs no return (after review round 1); a database that answers the reads but refuses the marks of the relay, which the grants of the role model rule out, still begins and ends an outage at every attempt; an outage of the consumer begins at an attempt with a `ConnectionException` among its causes and ends at the next attempt that fails otherwise or succeeds, and without a line when the consumer gives its record up (after review round 1); `LeaderLock::held()` throws a failure of the database after it lost the lock, so a leader whose check of the lock meets the outage first logs the loss and not `The outbox relay lost the leader lock.`; a failed read of the backlog is the loss, and its warning `The outbox relay could not read its backlog.` is gone; during an outage the report of the relay leaves the database alone; an empty read of the outbox counts as an empty backlog; the step of `make test-relay` runs last, after `relay-b` is started again, keeps PostgreSQL stopped until 31 whole seconds after the stop returned, so at least 30 s (after review round 1), and its `leaders` counts only the series with a sample of the last 5 s; `make test-audit-consumer` counts the two lines of the consumer instead of its warnings per attempt.

### Surprises

- `MeterProvider::getMeter()` of the SDK 1.19.0 answers a no-op meter while `OTEL_SDK_DISABLED` is set, unlike the tracer and logger providers, and the SDK reads the variable from `getenv()` before `$_SERVER`. `RecordedMetrics` sets it to `false` with `putenv()` while it records.
- DBAL 4.6 creates an autoincrement column of PostgreSQL as `GENERATED BY DEFAULT AS IDENTITY`; the migration makes `position` `GENERATED ALWAYS` with SQL, so no writer can choose a position.
- PostgreSQL renders a `jsonb` value with its own spacing and key order, which can be longer than the JSON that was stored, so the payload of the outbox is `json`, kept as its text (GM-122).
- In the `test` environment the JSON lines of the logs go to `CapturedLog`, so the fixture kernel of the relay check runs in `dev`.
- A command that the console registers without a description is built by `bin/console list`; the relay command carries its description in its tag, so that listing the commands of a container without `DATABASE_SYSTEM_URL` does not build the system connection.
- `docker compose pause` of the broker leaves the produce requests of the relay outstanding, which `make test-relay` uses for SIGTERM with deliveries in flight. The relay then holds only the events of its first read, since it reads again only after every report of that batch; those steps commit their batch in one transaction.
- `flush()` of librdkafka sends what is queued at once, past `linger.ms`; the relay polls after each send and flushes only to wait.
- librdkafka 2.8.0 warns at start that `enable.gapless.guarantee` is experimental, and on a fresh broker the idempotent producer retries its producer id while the transaction coordinator loads; both are logged at `info` since GM-133 ([Logs of librdkafka](#logs-of-librdkafka)).
- `extends` of Compose merges the `profiles` of the service it extends: the relay of the template overrides them with `!override [events]`, or it would start with `core` and depend on `kafka-init`, which `core` does not define.
- After `docker compose unpause` the broker stays unhealthy until its next health check, and `docker compose start` of a service that depends on it waits for it; the check starts the relays with `up --no-deps`.
- One stop of PostgreSQL shows three causes: `docker compose stop` ends the sessions with `terminating connection due to administrator command` (DBAL `ConnectionLost`), a stopped container's name no longer resolves (`could not translate host name "postgres"`), and right after the start the connection is refused, all `ConnectionException` with SQLSTATE 08006 (GM-134).
- VictoriaMetrics answers an instant query with the last sample of a series for 5 minutes after it was written, so a relay that exports nothing still shows its last `outbox.leader`; `leaders` of the check reads `last_over_time(…[5s])`. A relay of a new container is a series of its own (GM-134); one that restarts in its container keeps its series (GM-130) unless its process id changes (GM-82).
- The sample that an instant query of VictoriaMetrics answers lags behind the export of the relay by a few seconds, and by more for one read than for another: the export every second, the batch of the Collector and the ingestion of VictoriaMetrics add up. Two reads 5 s apart, the first as soon as a lag showed, saw `outbox.lag` rise by only 2 s, three times in CI; `lag-rises` of the check waits up to 15 s for a rise of 3 s instead (GM-5).

## Consumer runtime

Verified on 2026-12-15 by `GM-68` with ext-rdkafka 6.0.5 and librdkafka 2.8.0 against Apache Kafka 4.3.2, PostgreSQL 19.0, the Collector 0.167.0, VictoriaMetrics 1.158.0 and VictoriaTraces 0.13.0, on PHP 8.6.0 ZTS with `pcntl`. `make test-consumer` runs the consumer of `platform-messaging` in its fixture kernel.

A failed attempt that cannot reach the database logs the loss, a reminder and the return once each, as the relay does: [Outbox relay](#outbox-relay) has the decision of `GM-134`.

The owner decided on 2026-12-15: a dead letter is the original record unchanged, its value, key and headers, with `dlq-` headers that one shared `deadLetter` message of the AsyncAPI catalog declares for every dead-letter channel, frozen like the envelope; a failed attempt is retried in place while the consumer pauses its partitions and keeps polling, a transient failure without limit and any other five times before the record is dead-lettered; the runtime lives in `platform-messaging`, the service template gets the inbox but no consumer service, and `make test-consumer` runs in CI; the consumer prunes the inbox after 30 days through the system connection; `SystemConnectionPass` refuses an event handler that reaches the system connection; an event of a type without a handler is skipped.

| Setting | Value | Why |
|---|---|---|
| `enable.auto.commit`, `enable.auto.offset.store` | `false` | Only a processed record is committed, synchronously and after its transaction |
| `auto.offset.reset` | `earliest` | A new group reads the whole retention of its topics |
| `partition.assignment.strategy` | `range,roundrobin` | The default of librdkafka, pinned: the rebalance callback serves the eager protocol with `assign()` |
| Dead letters: `enable.idempotence`, `acks`, `message.timeout.ms`, `partitioner` | `true`, `all`, 10 s, `murmur2_random` | A dead letter that times out is sent again; it is keyed as the record it carries |
| Attempts, backoff, maximum backoff, poll, metrics | 5, 1 s, 30 s, 500 ms, 5 s | `platform_messaging.consumer`; the check uses 5, 100 ms, 1 s, 200 ms and 1 s |
| Inbox retention, prune interval, prune batch | 30 days, 1 h, 1000 rows | The check uses 1 day, 1 s and 2 rows |

### Surprises

- The `KafkaConsumer` of ext-rdkafka 6.0.5 has no `seek()`. Pausing a partition drops what librdkafka fetched for it, and resuming fetches from the record after the last one the consumer received, so the consumer keeps the record it retries in memory instead of seeking back to it.
- The extension does not define `RD_KAFKA_OFFSET_INVALID`; a group without a committed offset reads `-1001`.
- librdkafka refuses a `max.poll.interval.ms` below `session.timeout.ms`, and the broker refuses a session timeout below its `group.min.session.timeout.ms`, 6 s by default; the check's impatient consumer uses 7 s and 6 s.
- The messages of the JSON log lines are interpolated, so a check looks for the words around a placeholder, never for the placeholder.
- The query builder of DBAL has no `ON CONFLICT`; the inbox inserts in a savepoint and takes the unique violation of a duplicate as the answer, as `identity` does for its users.
- `Context::getRoot()` of the OpenTelemetry API is internal; the consumer extracts the parent from the current context, which holds no span between two records.
- The `InMemoryExporter` of the SDK 1.19.0 exports the sums of counters as deltas unless it is given a temporality preference, while the OTLP exporter sends them cumulative by default; `RecordedMetrics` records them cumulative, as VictoriaMetrics receives them.

## Exit of a process with a Kafka consumer

Verified on 2026-12-18 by `GM-125` with ext-rdkafka 6.0.5 and librdkafka 2.8.0 against Apache Kafka 4.3.2, on PHP 8.6.0 ZTS of the `dev` base image, with gdb 16.3 and the debug symbols of librdkafka 2.8.0-1 and glibc 2.41 from the Debian debug archive. `KafkaEventSourceTest` of `platform-messaging`, the PHPStan rule `rdkafka.consumerClose` and `make test-qa` pin the behaviour; [Event contracts](conventions/events.md) states the rule.

`KafkaConsumer::close()` of ext-rdkafka 6.0.5 calls `rd_kafka_consumer_close()` and forgets the handle without `rd_kafka_destroy()`, so the free handler of the object has nothing left to destroy. The four threads of the handle, `rdk:main` and three `rdk:broker…`, run until the process exits. At the exit `php_module_shutdown()` unloads `rdkafka.so` with `dlclose()`, which unmaps `librdkafka.so.1` with it, while those threads wait in `poll()` or `pthread_cond_timedwait()`. A broker thread whose `poll()` of up to 1000 ms returns before `exit_group` jumps back into `rd_kafka_transport_poll` in the unmapped library and dies with SIGSEGV, which ends the process with status 139. A consumer released without `close()` is closed and destroyed by its free handler, which joins its threads; one still referenced at the exit, in a global or a static, is freed during the shutdown of the request, before PHP unloads the extension. The heads of the `6.x` and `7.x` branches of php-rdkafka have the same `close()`; the repository has no issue tracker.

| Evidence | Result |
|---|---|
| gdb, after `close()`, the main thread held at `exit_group` | No library matching `rdkafka` is loaded and four `rdk:` threads run. Let run for 5 s, `rdk:broker1` dies with SIGSEGV at the return address of its `poll()`, `rd_kafka_transport_poll+52` |
| The same, the consumer released without `close()` | Only the main thread is left when PHP unloads `rdkafka.so` |
| The same after `close()`, with `ZEND_DONT_UNLOAD_MODULES=1` | Both libraries stay mapped, and the four threads run on for 5 s without a fault |
| A consumer in a static of a function and one in a global, neither closed nor released | Only the main thread is left when PHP unloads `rdkafka.so` |
| `KafkaEventSource` and `KafkaDeadLetterStream` against a broker, after their `close()` | 4 threads of librdkafka each before the change, none after it |
| Readers as in `make test-relay`, about 150 processes of each kind | 2 crashes in 151 processes with `close()`, none in 150 without it; observers as in `make test-consumer`, none in 150 either way |
| 20 readers or 20 observers per process, 40 processes of each kind | No crash in any kind: the fault needs a `poll()` that returns within the few milliseconds between `dlclose()` and `exit_group` |
| `make test-consumer` and `make test-relay` with the change | 20 runs in a row each, in 122 to 136 s and 101 to 114 s a run |

Both crashes in CI were clients of the checks that exited after `close()`: `check topic order once` of `make test-relay` in run 49763922641 and `check committed foreign 60` of `make test-consumer` in run 49593852191, each right after its success line. Of the processes of a cell, `events:consume`, which closed its consumer when SIGTERM stopped it, and `audit:dead-letters:replay`, which closed it at the end of every run, could exit with 139 after their last log line and flush; the relays hold only producers, whose free handler destroys them.

Decided by the owner on 2026-12-18 for `GM-125`: no code calls `KafkaConsumer::close()`; it releases the last reference to the consumer instead, in `platform-messaging`, the clients of the checks and the probe of `make test-kafka-client`, without a change to the images or to the versions of ext-rdkafka and librdkafka; a PHPStan rule of every project refuses the call, and a test without a broker shows that the event source leaves no thread behind; CI stays as it is, without core dumps or retries; nothing goes upstream for now, and the rule stays until a release of ext-rdkafka destroys the handle in `close()`. The implementing session chose: `KafkaConsumerCloseRule` for a method call, also with a constant name, `KafkaConsumerCloseCallableRule` for a first-class callable `close(...)` and `KafkaConsumerCloseArrayRule` for the callable array `[$consumer, 'close']` of a `RdKafka\KafkaConsumer`, all with the identifier `rdkafka.consumerClose`, in `tools/phpstan`, registered with the other rules in `tools/phpstan/rules.php`; PHPStan 2 reports an `instanceof` of its node classes, so each rule takes one node type; `parent::close()` of a subclass and a name only known at runtime stay unreported; the clients of the checks in `tests/` belong to no project of `make stan`, so the rule does not reach them, and no other guard does (after review round 1); `KafkaEventSourceTest` in the integration suite, which counts every thread of the process, since a thread of librdkafka names itself only once it runs, against `127.0.0.1:1`, where no broker listens, and waits up to 1 s for the count to come back, since a joined thread leaves `/proc/self/task` a moment after its join returned (after review round 1); no such test of `KafkaDeadLetterStream`, whose `open()` waits 10 s for a broker; one observer per process in the check of `audit-consumer`, freed at the exit; a comment at each place that releases a consumer.

For the callbacks of librdkafka under ZTS (GM-133):

- The error, delivery report, rebalance, offset commit and statistics callbacks run in the PHP thread, inside `poll()`, `consume()` and `flush()`, which serve the queues of librdkafka.
- `Conf::setLogCb()` of ext-rdkafka 6.0.5 also sets `log.queue=true`, so librdkafka 2.8.0 creates the log queue of a handle in `rd_kafka_new()` before it starts a thread and queues every line of the handle there; ext-rdkafka forwards that queue to the one `poll()` or `consume()` serves. The callback runs in a thread of librdkafka only when `log.queue` is set back to `false` after `setLogCb()`, and PHP code must not run in such a thread. A line logged while the handle is destroyed has no queue left and is dropped (corrected after review round 1).
- The free handler of a consumer drops its PHP callbacks before it closes the consumer, so the last revoke goes through the default assignment of ext-rdkafka, without the rebalance callback of `KafkaEventSource` and its log line, and a failed close is a PHP warning, `rd_kafka_consumer_close failed`.
- A destroyed handle has no thread left that could call back.

## Read auditing

Verified on 2026-12-24 by `GM-67` with ext-rdkafka 6.0.5 and librdkafka 2.8.0 against Apache Kafka 4.3.2 and PostgreSQL 19.0, on PHP 8.6.0 ZTS. `ReadRecorderTest` of `platform-audit`, `KafkaBestEffortPublisherTest` of `platform-messaging`, `ReadAuditApiTest` of `identity`, `AuditEntriesApiTest` of `audit`, `RouteAuditTest` of every service and `make test-identity-events` pin the behaviour. [Audit of data changes](conventions/audit.md#classify-every-route) states the rules.

A producer of the settings of `KafkaBestEffortPublisher` that sends one event of 1.5 kB and flushes, in the CLI:

| Broker | Until the delivery report |
|---|---|
| Running, the first event of a producer | 6 to 7 ms, with the connection and the producer id; 545 ms once, on a broker that had just started and whose transaction coordinator was loading (`GETPID`) |
| Running, the later events | 0.9 to 2.2 ms at the median, 1.6 to 4.0 ms at p95, over 100 and 200 events |
| A closed port, or a host that does not resolve, with a flush timeout of 100 ms | 100 to 104 ms, every event purged |
| Paused for 8 s, then stopped for 7 s, with the same producer | at most 103 ms per event; the first event after the broker was back was confirmed again |

- `purge()` with the queued and the in-flight flags and a second `flush()` empty the queue of an idempotent producer without `enable.gapless.guarantee`, and the producer goes on; an event that was in flight may have reached the broker.
- After a restart of the broker the first event of a worker thread is lost as a rule: the producer connects at once, but its producer id waits until the broker loaded its transaction coordinator, which librdkafka asks for again after 500 ms. It goes on in the background, so a later event is confirmed.
- `reconnect.backoff.max.ms` of 1000 in place of the default 10000 lets a worker find a broker that is back within a second.
- In worker mode `kernel.terminate` runs after the response was sent, so the flush holds the worker thread and not the client.
- API Platform adds a route of `NotExposed` for each resource without an item operation of its own; it is not audited.

Decided by the owner on 2026-12-24 for `GM-67`:

- what shows the data or the rights of other people is a sensitive read, and so is the audit log; the groups, the roles and the tenant are standard reads;
- the preview of an invitation is a sensitive read in the log of its tenant; the caller's own data, their permissions and the catalog of the permissions are not audited;
- `web` gives one reason for all of its routes;
- one event type for both tiers with at most 100 ids, a filter value masked unless its route shows it, two actions in the log, `sensitive-read` and `read`, and no resource id for a list;
- the HTTP containers of `identity`, `audit` and the template get a Kafka connection, and the flush timeout is 100 ms;
- the page of the audit log shows the reads on demand only;
- the request transaction of a sensitive read is writable, instead of a read-only savepoint around the read.

The implementing session chose: the classification in `platform-api` and the recorder in `platform-audit`; a 500 for a route without a classification, also outside the tests; the extra property `audit` beside `problems`; the masking by default; no `cursor` and no `limit` in the filter; the resource types `identity.user`, `identity.role-assignment` and `audit.entry`; the encoding of an event split from its storing (`EventEncoder`), so that both tiers write the same CloudEvent; one counter `audit.standard_reads` with the outcome as its attribute; the parameter `kind` of the audit API; and the outage of the broker in `make test-identity-events` instead of a check of its own.

## Logs of librdkafka

Verified on 2026-12-19 by `GM-133` with ext-rdkafka 6.0.5 and librdkafka 2.8.0 against Apache Kafka 4.3.2, on PHP 8.6.0 ZTS. `KafkaLogTest` of `platform-messaging` and `make test-relay` and `make test-consumer` pin the behaviour. [Event contracts](conventions/events.md#logs-of-librdkafka) states the rules.

Before the change, a relay and a consumer of the checks wrote these lines of librdkafka to the standard error, in its own format `%<level>|<time>|<facility>|<client>| [thrd:<thread>]: <text>`, while every other line was a JSON line. The broker was fresh, and then stopped for 40 s.

| Client | Line | When |
|---|---|---|
| producer of the relay | `%4 CONFWARN … enable.gapless.guarantee is experimental …` | At every start of the producer |
| producer of the relay, producer of dead letters | `%4 GETPID … Failed to acquire idempotence PID from broker kafka:9092/1: Broker: Coordinator load in progress: retrying` | On a fresh broker |
| every client | `%6 FAIL … kafka:9092/1: Disconnected (after <n>ms in state UP)` | The broker went away |
| every client | `%3 FAIL … Connect to … failed: Connection refused`, `… Failed to resolve 'kafka:9092' …`, `… No route to host` | While the broker is away, an identical one at most every 30 s |
| consumer | `%4 SESSTMOUT … Consumer group session timed out … revoking assignment and rejoining group` | After `session.timeout.ms` without the broker |

In the sources of ext-rdkafka 6.0.5 and librdkafka 2.8.0:

- `Conf::setLogCb()` sets `log.queue=true`, and the constructor of a client calls `rd_kafka_set_log_queue(rk, NULL)`, which forwards the log queue to the main queue. That is the queue `poll()` and `flush()` serve; `rd_kafka_poll_set_consumer()` of a `KafkaConsumer` forwards it to the queue `consume()` serves. With `log.queue`, `rd_kafka_log_buf()` only queues a line, and drops it once `rk_logq` is gone at the end of a destroy, so the callback never runs in a thread of librdkafka. The free handler of a client drops the PHP callbacks before it purges and destroys, so nothing queued by then reaches PHP.
- `rd_kafka_broker_set_error()` logs `FAIL` and sends the same text to the error callback, both or neither, with one suppression of identical errors for 30 s. A clean `Disconnected` is level 6 and still reaches the error callback. `rd_kafka_set_fatal_error0()` logs `FATAL` at level 0 only when an error callback is set, and sends `Local: Fatal error` to it as well. `Local: All broker connections are down` reaches only the error callback. Of the other error operations, `CRIT_SYS_RESOURCE` comes with a `THREAD` line at level 2, and the rest belong to features the clients do not use: the offset file store and OAUTHBEARER.
- ext-rdkafka exposes no `rd_kafka_name()`, so the callback cannot name the handle (`rdkafka#producer-1`): `KafkaLog` names the client by its role.

| Setting | Value | Why |
|---|---|---|
| Channel | `kafka` | One channel to search and filter librdkafka by; the lines of the relay and the consumer themselves stay in `app` |
| Level | syslog 0 to 7 as `emergency` to `debug`, one to one | The level librdkafka gives each line |
| Expected lines | `CONFWARN` with `enable.gapless.guarantee is experimental` and `GETPID` with `Coordinator load in progress: retrying` at `info` | Normal operation: the relay sets the gapless guarantee on purpose, and a fresh broker loads its transaction coordinator. Any other `GETPID`, such as one of a broker the producer cannot reach, stays a warning |
| Error callback | `debug`, `warning` for `Local: All broker connections are down` | Every other error comes with a log line that says the same, with its facility |
| `log_level` of librdkafka | 6, its default | `LOG_LEVEL` of the service filters; librdkafka writes level 7 only for the contexts of `debug` |

Decided by the owner on 2026-12-19 for `GM-133`, after the questions on the clients, the expected lines, the error callback and the channel:

- All five clients log through one shared piece, the replay of `audit-replay` included.
- The `CONFWARN` of the gapless guarantee and the `GETPID` retry of a loading coordinator are `info`, matched by facility and a part of the text; every other line keeps its level one to one, so a `FATAL` line is `emergency`.
- The log line is the one that counts: the error callback logs at `debug` what a log line says as well, and keeps `warning` only for `Local: All broker connections are down`. The runbook of a stuck outbox names the `FAIL` and `FATAL` lines.
- The lines go to a channel `kafka` of their own, and the `log_level` of librdkafka stays at its default.

The implementing session chose:

- `KafkaLog` in `Kafka` of `platform-messaging`, a service with the `monolog.logger` tag of the channel `kafka`, given to the five clients. It has `attach(Conf, string $client)`, which sets both callbacks, and `line()` and `error()`, which the callbacks call.
- The message is the text of the line without the `[thrd:…]` prefix, and `facility`, `client` and `thread` are in the context. The client names are `relay`, `consumer`, `dead-letters`, `replay-consumer` and `replay-producer`.
- The error callback writes `The Kafka client <client> reported <error>: <reason>` with `client`, `error`, `reason` and `code`. It replaces the five messages of the clients' own error callbacks.
- `KafkaLog` writes outside the current span, so a line belongs to no trace: the consumer activates the span of a record while it retries it or sends its dead letter, and polls meanwhile (after review round 1).
- Clients that would otherwise hold their lines until their next send, and drop them when they are released, are served:
  - `Publisher::poll()`, which the relay calls at every empty read of the outbox;
  - `DeadLetters::poll()`, which the consumer calls at every poll;
  - `ReplayPublisher::poll()`, which the replay calls at every dead letter it reads (after review round 1);
  - `KafkaDeadLetterStream::close()`, which consumes once more before it releases its consumer, so a run that cannot reach the broker logs why; a record it fetches stays uncommitted for the next run (after review round 1).
- `KafkaLogTest` covers `KafkaLog` in two places:
  - The unit tests cover the mapping, the expected lines and the error callback.
  - The integration tests use clients that reach no broker. A producer logs nothing before it is polled, even a second after it started, and then its `CONFWARN` at `info`, its `FAIL` at `error` and the error callback. A consumer serves its `FAIL` line in `receive()`. The fixture kernel of the consumer writes a line of librdkafka as a JSON line of the channel `kafka`, with every field of the service's lines.
  - After review round 1, each of the three producers refuses an oversized record, logs nothing until `poll()`, and then logs its `CONFWARN` with its client. For the relay that is the gapless warning at `info`; for the producer of dead letters and the producer of the replay it is the warning about a consumer setting. Without `attach()`, the tests of the last two fail. The consumer of the replay is covered by `make test-audit-consumer`: its run without a broker must log a `FAIL` line at `error` of `replay-consumer`. A package test of it would wait 10 s for the broker.
- The two checks read every line through `LogLines` of the package's fixtures, which requires a JSON line with the ten fields of the service. A line of librdkafka must also carry its client and facility, or its error code, and the expected lines must be at `info`.
  - `make test-relay` requires a `FAIL` line at `error` of the leader while the broker is stopped, and a `CONFWARN` at `info` of each relay.
  - `make test-consumer` stops the broker in a new last step. It requires a `FAIL` line at `error` of `consumer-impatient`, and events produced once the broker is back handled once.
  - `KillBeforeMark`, the fixture of `relay-faulty`, logs its line before the kill through the logger, so every line of that relay is a JSON line as well.
- The clients of the checks in `tests/` keep their own `Conf`, without a log callback. They are tools of the checks, and their lines of librdkafka go to the output of the check, not to a log of a service.

### Surprises

- A line is written when its client is next served, with the time of that moment. In the reproduction the consumer waited 46 s in the synchronous offset commit of its last record for the stopped broker, and that commit serves only its own reply queue, so its error callbacks arrived when the broker was back. Its log lines, then still written by librdkafka itself, were on time. Since the change, its log lines also wait for the commit to return; an idle consumer serves them within a poll.
- `FAIL` lines and error callbacks come in pairs for a clean `Disconnected` too, which the callback reported as a warning. `rd_kafka_broker_conn_closed()` logs it at `info`, at `warning` with more than one request in flight, and not at all for a connection idle for 60 s or more, which the broker's reaper of idle connections closes (after review round 1).
- `make test-consumer` shows further warnings of librdkafka, which stay warnings: `METADATA` and `SESSTMOUT` while the broker is stopped, and `MAXPOLL` of the consumer whose handler blocks past `max.poll.interval.ms`.

## Temporal workers

Verified on 2026-12-25 by `GM-80`, a spike, on linux/amd64 (8 cores, 30 GB RAM, Docker Engine 29.10.2). `make test-temporal` pins what is found here, and `ActivityWorkerTest` of `identity` what an activity finds after the one before it. [Workflows](conventions/workflows.md) is the guide.

| Component | Version | Notes |
|---|---|---|
| temporal/sdk | 2.22 | Released 2026-12-18. Installs and runs on PHP 8.6 ZTS with Symfony 8.2.2 without a patch. 2.21, which GM-80 names, was not run |
| vanta/temporal-bundle | 0.5 | Released 2026-11-07. Installs and runs without a patch. It requires `spiral/roadrunner-worker`, which the `roadrunner/*` packages of the SDK replace |
| RoadRunner | 3.5.1 | The binary of `ghcr.io/roadrunner-server/roadrunner:3.5.1`, pinned by digest, 84 MB |
| ext-grpc | 1.86.1 | For the client of the SDK only: a worker runs its workflows and activities without it. Patched, see [Extensions and decisions](#extensions-and-decisions) |
| ext-protobuf | 5.37.0 | Of the base image, with `google/protobuf` 5.37.1 in `vendor` |
| Temporal server | 1.33.0 | Its PostgreSQL plugin `postgres12` stands for 12 and newer. The schemas, `btree_gin` included, install on PostgreSQL 19.0 and the server runs on it. No statement of support for PostgreSQL 19 was found |

Decided by the owner on 2026-12-25 for `GM-80`:

- the SDK and the bundle as they are, `^2.22` and `^0.5`, not the SDK alone;
- the image of a worker is a further target of the Dockerfile of its service, with ext-grpc in it and in no other image, so the outbox relay of GM-82, which starts workflows, has to run from that image to use the client of the SDK; not ext-grpc in every base image, a PHP CLI base image or a client of our own over ext-curl;
- Temporal has a PostgreSQL 19 of its own, as OpenFGA does, not the one of the services or the development server with SQLite, and `temporal` is not among the default profiles before GM-86;
- the hello workflow lives in `tests/Fixture/Workflow` of `identity`, in `dev` and `test` only, and `make test-temporal` runs it with a CI job of its own.

### Measured for the worker

On 2026-12-25 on the machine above, which other stacks kept busy, with a load of 5 to 15 on its 8 cores.

| What | Result |
|---|---|
| Compiling ext-grpc without `-g` on 8 cores | 778 s; the layers of both other base images, with the bundled extensions, rdkafka and protobuf, take about 2 minutes |
| `make build service="qa identity-worker"` on a GitHub runner without a cache of `frankenphp-worker` | 10 min 53 s, in the job `test-temporal` of the first run of pull request #137, which took 12 min 59 s |
| Compiling ext-grpc with install-php-extensions on 4 cores, with `-g` | Failed after 1013 s, at the C files of the extension |
| `grpc.so`, stripped | 16.3 MB |
| `sockets.so` | 0.13 MB |
| `frankenphp-worker`, RoadRunner and ext-grpc | 135 MB as Docker reports it |
| Prod image of `identity` | 1,172 MB, of which 30 MB are the packages of the SDK and the bundle |
| Prod image of the worker of `identity` | 1,307 MB; 28 of its 29 layers are those of the image above |
| Memory of the profile, idle | Server 89 to 127 MB, PostgreSQL 143 to 152 MB, UI 6 to 9 MB, the worker with three PHP processes 124 MB |
| A changed file until the new code answers | 3.3 and 3.6 s with `docker/temporal/worker.sh` |
| `make test-temporal` with every image cached | 102 s |

### Surprises of the workers

- `config.m4` of ext-grpc sets `CFLAGS` and `CXXFLAGS` itself, so the header that `CFLAGS` includes for rdkafka and protobuf has no effect, and the build fails only when it reaches the C files of the extension, minutes later. It adds `-g`, which costs about a quarter of the time of a C++ file. The upstream PHP image lacks the zlib headers it needs.
- A worker with ZTS PHP is a process, not a thread: RoadRunner starts `php public/index.php` once for the workflows and `num_workers` times for the activities and talks to each through its standard input and output. The JSON lines of the service go to the standard error on the CLI, so they do not disturb that, and RoadRunner passes them on unchanged with the log channel `worker` in the mode `raw`; without it they end up as text inside its own lines.
- The bundle resets the services after activities only, not after workflow tasks.
- After PostgreSQL closed the connection, the next activity fails and closes it, and the one after it connects again.
- A command that writes to the outbox failed in an activity, with `The outbox requires a valid trace context.`: a worker has no span of its own, whether the SDK is on or off. Since GM-82 every activity runs in one, see [Workflow starts](#workflow-starts).
- An activity that calls `exit` fails with a network error of RoadRunner, which starts another process.
- The converter of the bundle writes the class of an object into the metadata of its payload (`symfony.serializer.type`) and reads the payload as that class, whatever type the reader declares. A renamed class breaks the histories that name it, and so does a class that the worker of another service lacks: relevant for GM-88 and GM-94.
- A change of a running workflow that does not fit its history fails its workflow task again and again (`WorkflowTaskFailed`, `Workflow panic` in the log of the worker) and leaves the workflow open; it completed once the code fitted again.
- The message of an exception of an activity is in the history and in the log of RoadRunner, in clear text.
- RoadRunner exits when it reaches no Temporal server at its start, but outlives a restart of the server afterwards. So a replay with `WorkflowReplayer` or `temporal:workflow:replay`, which RoadRunner runs, needs a server too, although it reads the history from a file: relevant for GM-91. `temporal server start-dev --headless` of the CLI image was ready in 1.1 s.
- `rr reset` loads changed code too, in 3 to 6 s, but once the code was broken in between, the next reset took more than 30 s. `docker/temporal/worker.sh` stops and starts RoadRunner instead.
- The HTTP API of the server (port 7243) answers 404 for a workflow id with a slash, encoded as `%2F`, such as `tenant-provisioning/<id>`. gRPC takes it. A gRPC call over HTTP/2 also works from ext-curl without ext-grpc: 200 of 200 starts, a repeated start with the same request id answers the same run, and another one the status `ALREADY_EXISTS`.
- The server needs a dynamic configuration file, or it does not start, and warns without `TEMPORAL_ALLOW_NO_AUTH` that later versions will require it.
- `temporal-sql-tool update-schema` and `setup-schema` change nothing when the schema is current, so `temporal-migrate` runs at every `up`.
- `composer` installs `symfony/translation` with the SDK, through Carbon.

### Known incompatibilities

| What | Upstream |
|---|---|
| ext-grpc does not compile on PHP 8.6 up to 1.86.1 | [grpc/grpc#44293](https://github.com/grpc/grpc/issues/44293), fixed on `master` by [grpc/grpc#43991](https://github.com/grpc/grpc/pull/43991), backport [grpc/grpc#44296](https://github.com/grpc/grpc/pull/44296) open |
| The memory of a workflow worker grows; not seen here, but not looked for either | [temporalio/sdk-php#635](https://github.com/temporalio/sdk-php/issues/635), open |
| The SDK has `Workflow::getVersion()`, but neither `patched()` nor `deprecatePatch()` | [temporalio/sdk-php#558](https://github.com/temporalio/sdk-php/issues/558), open |
| The CLI of RoadRunner, which downloads binaries, is a runtime dependency of the SDK | [temporalio/sdk-php#869](https://github.com/temporalio/sdk-php/issues/869), open |

## Workflow starts

Verified on 2026-12-25 by `GM-82` with temporal/sdk 2.22, ext-grpc 1.86.1, ext-protobuf 5.37.0 and the Temporal server 1.33.0 on PHP 8.6.0 ZTS, linux/amd64. `make test-workflow-start` and the tests of `platform-temporal` pin the behaviour; [Workflows](conventions/workflows.md#start-a-workflow) is the guide.

Decided by the owner on 2026-12-25 for `GM-82`:

- the starts are in a table of their own, `workflow_start`, although the story asks for a new row type of the outbox: `topic`, `payload` and the unique aggregate version of the outbox belong to events, and starts that wait would fill the batches of the relay. Only a service that starts workflows has the table;
- a process of its own starts them, `identity-starter` in the image of the worker and in the profile `temporal`, not the outbox relay, so that neither Temporal nor ext-grpc reaches the events, and neither the image of `identity-relay`, its checks nor the chart changes;
- one reuse policy for every type, `REJECT_DUPLICATE`; an id names one run, so a process that repeats names the occasion in its id. The state of the aggregate guards against a start after the retention of 7 days;
- a refused start is tried for as long as it takes, with a pause of its own that doubles from 1 s to 60 s, and two alerts show it, rather than being set aside after a few attempts;
- the trace context of an activity comes with this story, moved from GM-97, with code of our own rather than `temporal/open-telemetry-interceptors` 1.1.1, whose source records every header and the exceptions in its spans;
- the code is a package of its own, `platform-temporal`, so that `platform-messaging` and the services without workflows need no Temporal SDK;
- the profile `temporal` still starts without `core`: the database is an optional dependency of the starter;
- a check target and a CI job of their own, `make test-workflow-start`.

The implementing session chose: the advisory lock key next to that of the relay; a start is deleted once it is confirmed, without a mark first; polls every 250 ms, batches of 100, 2 s for a call, one attempt a second while Temporal is away; `workflows:start-pending` as the command; ULIDs and principal ids as the only types of the input; the ids of a workflow begin with its type; `DatabaseOutage` of `platform-messaging` became `Outage`, which the starter uses for Temporal too.

### Measured for the starter

| What | Result |
|---|---|
| 120 events of commands whose workflows wait for a stopped Temporal, until the relay published them | 1 s after the first command |
| Temporal back after 20 s, until the last of 3 waiting workflows started | 1.7 s after `docker compose start` returned |
| `make test-workflow-start` with every image cached, beside `make test-relay` and `make test-consumer` | 122 s |

### Surprises of the starter

- The SDK passes the header of a workflow on to its activities, child workflows and continued runs by itself, so no interceptor in the workflow is needed.
- Without the OpenTelemetry SDK (`OTEL_SDK_DISABLED`) a span built with a remote parent is that parent: the tracer of the API answers a span with its context. So the commands of an activity find the trace although the worker records nothing.
- A PHP process that ends with several exceptions of the Temporal client alive, each with a protobuf message in it, may die with status 139 in ext-protobuf 5.37.0: 47 of 80 processes with three of them, none of 80 that released them, and none of 40 without the extension. The starter keeps none. `TemporalWorkflowServiceTest` collects the cycles after each test; without that up to 23 of 30 runs of PHPUnit crashed after their last line.
- The first start after the container of Temporal stopped ends with `DEADLINE_EXCEEDED`, which the SDK turns into a `TimeoutException`, no `ServiceClientException`; both mean that Temporal is away.
- The SDK generates the request id of a start itself, a new one for each call, so a repeated start is recognised by its workflow id only.
- PHPStan refuses the `yield` of a stub call whose activity returns `void` (`method.void`): relevant for GM-86.
- Compose refuses a dependency on a service of a profile that is not enabled, unless the dependency has `required: false`.

## Tenant provisioning

Verified on 2026-12-25 by `GM-86` with the versions of [Workflow starts](#workflow-starts). `make test-tenant-provisioning` and `TenantProvisioningStepsTest` of `identity` pin the behaviour; [Workflows](conventions/workflows.md#undo-what-a-failed-run-did) is the guide and [Tenant provisioning](runbooks/tenant-provisioning.md) the runbook.

Decided by the owner on 2026-12-25 for `GM-86`:

- `temporal` is a default profile, and every check that needs a new tenant runs the real workflow, not a path of its own that activates one;
- a failed provisioning leaves the row of the tenant in the new status `failed` with the id of its founder, and nothing else; an operator provisions it again with a console command, under a workflow id of its own, and the user has no button for it. Not chosen: removing the row, which would leave a user who signed up with an organization and no way to a tenant;
- the command writes only the tenant; the membership and the roles come from the steps, and every event of the tenant goes out with its activation, so that other services never learn of a tenant that failed. Not chosen: an event per step and its opposite in the compensation;
- the sign-up takes the same way, and `web` shows a page that waits and enters the tenant by itself;
- the steps are retried as the consumers of events retry: a transient failure without a limit, any other five times, a compensation until it succeeds. Not chosen: every failure for 24 hours, or five attempts for every failure, which would turn an outage of half a minute into a failed tenant;
- the steps are the work of `service:identity` with the founder in `onbehalfof`, as for the consumers of `GM-75`;
- a check target and a CI job of their own.

The implementing session chose: `grant-access` as an activity of its own that runs twice, since the roles need tuples as well and a write to OpenFGA belongs to no other step; the count of the attempts in the workflow, because the attempt number of Temporal counts those of an outage too; the founder as a column rather than an argument of the console command; the id of the run on the tenant and in the input of every step, after the review found that a repeated `fail` of a run could undo the next one, and with it `--take-over` for a tenant whose run was terminated or lost; the removal of the policies `membership_creation` and `role_creation`, which no command needs any more; `platform-temporal` as the place of `TenantStep` and `Steps`, for GM-94; and the marks of `web` for every tenant that is not active, suspended ones included, which linked to a page that refused them before.

`founder_id` and `provisioning_run` are `NOT NULL` without a default and without a data migration: the migration fails on a database that holds a tenant, and `make reset` is the way out.

### Measured for the provisioning

On 2026-12-25 on the machine of [Temporal workers](#measured-for-the-worker).

| What | Result |
|---|---|
| A sign-up on the console until the tenant is active, the start of both consoles included | 3 and 5 s |
| `make test-tenant-provisioning` with every image cached | 167 s beside the browser suite |

### Surprises of the provisioning

- `Saga` of the SDK runs its compensations in a detached scope already, so a cancelled workflow is undone without more code.
- `RetryOptions` tells failures apart by the class name of the exception only, and only as retried or not. A limit for one kind of failure and none for another needs a loop in the workflow.
- The failure that an activity reports carries its stack trace with the arguments of each call, besides its message and those of its causes. An exception thrown anew without a cause, by code that got ids only, keeps the history free of values.
- With the OpenTelemetry SDK on, a command that an activity dispatches writes its events in the span of the dispatch, not in that of the request: only the trace is the same.
- Before `grant-access` ran, the membership gate refuses the founder with 403 `tenant-access-revoked`, before the status gate could answer 409 `tenant-provisioning`.
- An aggregate that a workflow works on needs its other writers told: the reconcile would have written the tuple of the organization of a failed tenant again every day, since the row is still there.
- The check of the starter failed on `main` after the merge of `GM-82`: VictoriaMetrics answers the last sample of a stopped starter for 30 s beside that of the running one, and the check gave up after 20 s. It asks for the highest now.

## Tenant suspension

Verified on 2026-12-25 by `GM-94` with the versions of [Workflow starts](#workflow-starts). `make test-tenant-lifecycle`, `TenantSuspensionApiTest` of `identity` and `TenantResolutionTest` of `platform-tenancy` pin the behaviour; [Workflows](conventions/workflows.md#a-workflow-that-nothing-undoes) is the guide and [Tenant lifecycle](runbooks/tenant-lifecycle.md) the runbook.

Decided by the owner on 2026-12-25 for `GM-94`:

- the operator of the cell suspends and resumes, and nobody else, so that a customer cannot lift a suspension for abuse or a debt. The owners of the tenant could not resume it in any case: its tuples are gone. Not chosen: the admins of the organization too, or console commands without an API;
- a member of a tenant that is not active learns its status although the membership gate, which finds no tuple, refuses them: `identity` looks for the membership or the admin of the organization in its rows. Anybody else gets the answer for an unknown tenant, and `audit`, which knows no members, answers so to everybody. Not chosen: the status gate before the membership gate, which would tell any signed-in user that a tenant exists;
- `tenant-suspension` and `tenant-resumption` are two workflows without a compensation, tried until they succeed; the later command wins. Not chosen: undoing themselves after five failures, or one workflow that waits for a signal;
- the workflow id names the run, `tenant-suspension/{tenantId}/{run}`, although the story asks for the tenant alone, because an id runs once;
- the story is delivered in two pull requests, the suspension and then the deletion.

The implementing session chose: `PUT` and `DELETE` on `/v1/cell/tenants/{id}/suspension`, which repeat without a key; a repeated request as the way out for a run that was lost; `version` of a tenant for its events and `revision` for its `ETag`, as a group has them; one gauge for the runs of every kind; a check target and a CI job of their own, as for the workflows before; and that `web` says why a suspended tenant cannot be opened. `web` keeps permissions for one request only, so the suspension has none to evict.

`workflow_run` and `run_started_at` are `NOT NULL` without a default: the migration fails on a database that holds a tenant, and `make reset` is the way out.

### Surprises of the suspension

- The rows of a suspended tenant still grant its access. Besides the projector and the reconcile, a grant after the commit of another command could write a tuple once the suspension had deleted them, so it reads the status under a lock for share too.
- A denied request inside a tenant is a record of the audit log of that tenant. A tenant-less route that enters the tenant of its URL leaves it again before anything handles a failure (`OperatedTenant`), or anybody could write into the log of a tenant by naming it.
- The membership gate runs before the request transaction, so what tells a refused member the status opens a transaction of its own: a refused request of `identity` reads three rows now.

## Tenant deletion

Verified on 2026-12-25 by `GM-94` with the versions of [Workflow starts](#workflow-starts). `make test-tenant-lifecycle`, `TenantDeletionApiTest` of `identity`, `DeletedTenantAuditEntriesApiTest` of `audit` and `DeleteTenantTest` of `tests/e2e` pin the behaviour; [Workflows](conventions/workflows.md#a-point-of-no-return) is the guide and [Tenant lifecycle](runbooks/tenant-lifecycle.md#delete) the runbook.

Decided by the owner on 2026-12-25 for `GM-94`:

- the audit log of a deleted tenant stays until its retention ends, and the operator of the cell reads it through an API that is audited itself. Not chosen: deleting or anonymizing the entries, which would need a new right to delete on the log;
- an admin of the organization and the operator of the cell delete a tenant, an owner who is neither does not;
- no grace period; the point of no return is right before the first removal of data, and the request confirms the tenant by its name;
- the row of the tenant goes too, without a tombstone in `identity`, and an hourly purge removes what the infrastructure tables hold of it;
- the personal organization goes with its last tenant, so that its user can sign up again;
- `web` has a page for the admins of the organization, and none for the operator.

The implementing session chose: `PUT` on `…/deletion` with a 202, which repeats without a key and is the way out for a lost run; the name compared by the API and not by `web` alone; two events only, `identity.tenant.deleted.v1` and `identity.organization.deleted.v1`, and none for each removed row, while the audit log records every one; batches of 200 rows; the recorded answers of the idempotency keys of the tenant deleted with it, since they hold names and addresses; a worker of `audit` with one process for its one activity.

### Surprises of the deletion

- `Workflow::asyncDetached()` shields only what starts inside it. The steps after the first removed data start in one detached scope, or a cancellation between two of them would end the run with half of the data gone.
- The last step cannot be recorded in `activity_execution`, whose rows belong to a tenant, and the record of `remove-tenant` is written into a tenant that this very transaction removes. No foreign key leads from that table to `tenant`, so it stays until the purge. The purge may come before another attempt, so the step takes a tenant that is gone for done.
- Two tenants of one personal organization that are deleted at the same time each find the other still there or gone by the foreign key of `tenant`, not by a query, which row-level security would answer with nothing. The repository removes the organization in a savepoint and takes the violation for "still in use".
- A run whose worker was killed cannot be recorded for the replay check: RoadRunner writes the exit of its process into the history as the failure of the attempt, which is no id.

## Activity records and payloads

Verified on 2026-12-25 by `GM-88` with the versions of [Workflow starts](#workflow-starts) and `vanta/temporal-bundle` 0.5. `ExecutionRecordsTest` of `platform-temporal` and of `identity`, `TenantProvisioningStepsTest`, `make test-qa` and `make test-tenant-provisioning` pin the behaviour; [Workflows](conventions/workflows.md#repeated-attempts) is the guide.

Decided by the owner on 2026-12-25 for `GM-88`:

- workflows and activities take and return typed values, `Ulid`, `UuidV5`, backed enums, `int`, `bool` and `DateTimeImmutable`, or a class marked `#[WorkflowPayload]` with such properties. Not chosen: always a class, whose name stays in the history and which the worker of another service lacks, or strings with an attribute, which is a promise only;
- the key of an activity is the run id and the activity id, although the story asks for the workflow id and the activity id: the activity ids start again in every run, so another run of the same workflow id would find the results of the first and silently do nothing. The checks of the state of the tenant stay, since no key tells what another run left behind;
- the records are in a tenant table of their own, `activity_execution`, for 30 days as the inbox; the console command `activities:purge` deletes them, and the container of the purge of the idempotency keys runs it. Not chosen: a container of its own, or the starter, which a service without workflows of its own does not have;
- besides the types, an interceptor cleans every failure of an activity. Not chosen: a rule that every activity uses `TenantStep`.

The implementing session chose: an advisory lock of the transaction in place of a claim that is updated later, so that a record is written once with its result and the `app` role needs no `UPDATE`; 5 s of waiting for another attempt; the payload of the converter as the recorded result, so that a repeated attempt answers what the history would have got; the failures sorted in the interceptor instead of `TenantStep`; no arrays; tests exempt from the rule, as from the other rules of `tools/phpstan`.

### Surprises of the activity records

- The converter of `vanta/temporal-bundle` reads and writes `Ulid`, `UuidV5` and enums without configuration, through the normalizers of Symfony, and an `Ulid` argument also reads the plain JSON string that the starter sends. A text that is no id fails before the activity runs.
- It writes the class of an object into the metadata of its payload and prefers it over the declared type when it reads.
- `DateTimeImmutable` loses its fractions of a second in a payload.
- The serializer writes the result of a getter like a property, so a payload class without methods is part of the rule.

## Telemetry of workflows

Verified on 2026-12-25 by `GM-97` with the versions of [Temporal workers](#temporal-workers) and [Observability](#observability). `make test-tenant-provisioning`, `VerticalSliceTest` of `tests/e2e`, `WorkflowTraceInterceptorTest` of `platform-temporal` and `ActivityTraceTest` of `identity` pin the behaviour; [Workflows](conventions/workflows.md#the-trace-of-a-workflow) is the guide.

Decided by the owner on 2026-12-25 for `GM-97`:

- the run of a workflow is one real span, made when the run ends, with an id computed from the run id. Not chosen: a short span at its start and one at its end, which show no duration and may appear twice, or the activities alone;
- alerts for a tenant that is failed or provisioning for more than five minutes come with this story, measured from the rows by the starter. Not chosen: counters of the worker, which a worker that is down does not report and which forget a tenant that is still failed;
- the worker exports two counters as deltas of one series. Not chosen: no metrics, or those of RoadRunner as well, which need a scraping receiver in the Collector;
- an exception leaves its class in a span, in every service. Not chosen: the first line of its message, which some errors of PostgreSQL fill with a value, or a rule for the spans of workflows only;
- the trace is checked by the checks there are, `VerticalSliceTest` and `make test-tenant-provisioning`, not by a target of its own.

The implementing session chose: the tenant in a header of its own (`tenant-id`), so that no activity has to name it; the export in the connection to RoadRunner, after the answer, rather than in a finalizer of the bundle, which runs after activities only; the pause of 30 s after a failed export; `for: 1m` and the severities of the alerts; and no index for the query of the gauges, which reads the `tenant` table every 5 s.

### Measured for the telemetry

On 2026-12-25 on the machine of [Temporal workers](#measured-for-the-worker), with the hello workflow of `tests/Fixture/Workflow`.

| What | Result |
|---|---|
| The flush at the end of a task, 160 tasks of 40 workflows | 0.08 ms at the median, for the tasks with nothing to export, 2.7 ms at p95, 11.9 ms for the first one of a process |
| The same without the Collector, before the pause | 1.1 s for each activity, three retries each for the spans and the logs, with two log lines at `error` |

### Surprises of the telemetry

- `temporal.pool.globalFinalizers` of the bundle, which GM-80 named for the flush, runs after activities only. A listener of the loop is no end of a task either: when an answer arrives, the SDK runs the whole loop once more inside the first, in the middle of the workflow. `TracedWorkerFactory`, the `temporal.pool.workerFactory`, therefore wraps the connection to RoadRunner.
- The batch processor of the OpenTelemetry SDK exports by itself once 512 spans wait. An activity of `tenant-provisioning` has 85 to 174, most of them statements, so without the Collector three new tenants met that limit four times within the pause of 30 s, half a second each inside an activity. The worker therefore queues 8192 spans and as many log lines and exports them in one batch.
- The SDK sets the workflow of an answer as the current one and leaves it so after the task, also once the workflow is destroyed, when its object cannot be read any more. `FlushingConnection` clears it, so that a line logged between two tasks names no run.
- The answer of an activity reaches a workflow without passing the plugin hook `runWorker()` of the SDK, which sees requests only, so the end of a run cannot be seen there.
- A replay with `temporal:workflow:replay` runs the interceptors with `isReplaying()` true up to the completion. A worker that takes a run up replays the past and completes it live, so the span is made once as a rule: not at all when the process dies between its answer and the export, and a second time when Temporal refuses the end because something new arrived for the run.
- The time of a workflow task has whole seconds, so the span of a run that another process took up begins up to a second early.
- `TracerProviderBuilder` of the OpenTelemetry SDK takes no id generator; the constructor of `TracerProvider` does.
- The SDK of Temporal numbers its commands from the time in microseconds, which its JSON codec refuses to read back. RoadRunner speaks protobuf; a test that speaks JSON resets the counter first.
- No interceptor surrounds the resumed code of a workflow, so no span can be current there. The log processors look the run up instead, and `OtlpHandler` takes the trace from the record where no span is current.

## Recorded histories

Verified on 2026-12-25 by `GM-91` with the versions of [Temporal workers](#temporal-workers). `make test-workflow-replay` and `make test-tenant-provisioning` pin the behaviour; [Workflows](conventions/workflows.md#recorded-histories) is the guide.

Decided by the owner on 2026-12-25 for `GM-91`:

- the replay runs beside a throwaway development server of Temporal, although the story asks for none, because the replayer of the SDK runs in RoadRunner, which exits without a server. Not chosen: the server of the `temporal` profile with its PostgreSQL, which reads the same file, or a replayer of our own in PHPUnit, which was not tried;
- a check target and a CI job of their own;
- until the first deployment a history that a change breaks is recorded again; from then on it stays, and the change needs a version or a new workflow type;
- the check requires a history of each workflow type and one in which each registered activity was scheduled, of any service. Not chosen: the type alone, which lets the compensation go unrecorded, or fixed paths for each type, which need a list of exceptions;
- the histories are in `contracts/temporal/<service>/<workflow type>`;
- an old branch goes once no run is open on it and the retention of 7 days has passed;
- `make test-tenant-provisioning histories=write` records every path again, besides `make record-history` for one run.

The implementing session chose: the server from the image of `temporal-cli`, so that no image is new; the names of the paths; the workflows and activities of `tests/` exempt, since no run of theirs outlives a deployment; the refusal of a history that holds more than ids, in the recorder and in the check; and a workflow of its own, `tests/workflow-replay/fixture`, with which the check tests itself, since a mutant of `tenant-provisioning` would stop to apply with the first real change of it.

### Measured for the replay

On 2026-12-25 on the machine of [Temporal workers](#measured-for-the-worker).

| What | Result |
|---|---|
| RoadRunner without a Temporal server, until it exits with 1 | 1.1 s |
| `temporal server start-dev --headless`, until it is healthy | 0.8 s, 76 MB of memory |
| `identity-worker` until RoadRunner is ready | 3.3 s |
| The replay of one history, the start of the console included | 0.3 s |
| `make test-workflow-replay` with every image cached | 31 s |

### Surprises of the replay

- `temporal:workflow:replay --workflow-id` of the bundle needs `--run-id` too, although it calls it optional: the replayer of the SDK throws without one. Read from the code, not run.
- The replayer compares the kind, the order and the names of the commands. It does not notice another length of a timer, another timeout or retry policy, other inputs of an activity or another result of the workflow.
- The history of a run that is still open replays, so nothing but the recorder tells that it covers half a path.
- `debug:temporal:activities` of the bundle lists only the first activity of each class. The check reads the others from the class.
- `getVersion()` sets the search attribute `TemporalChangeVersion`. `TemporalChangeVersion != 'x-1'` lists the runs without any version on the development server, but not on PostgreSQL, where only `IS NULL` finds them.
- A run that is reset keeps its commands up to the reset, and so its branch, but has a new `StartTime`. With `getVersion()` in the first line of the workflow a missing marker is exact: the run started before the change, or was reset from one.
- After the lowest version was raised, a history without the marker fails with `Workflow code removed support of version -1`. A history with the marker replays also once the call is gone.
- An activity that is cancelled while it waits for its next attempt leaves the payload `ACTIVITY_ID_NOT_STARTED`, a text of the server and no id.
- A history names the container of each worker (`identity` and the name of the sticky queue) and holds the stack trace of each failure. It replays without them.

## platform-cqrs

Verified on 2026-12-10 by `GM-33` with the lockfile of `packages/platform-cqrs`: Symfony 8.2.1, DoctrineBundle 3.4.2, ORM 3.8.0, DBAL 4.6.0, PHPUnit 13.5.2 and PHPStan 2.4.0, on PHP 8.6.0.

### Surprises

- Symfony 8.1 moved `AbstractBundle` and `BundleInterface` to `Symfony\Component\DependencyInjection\Kernel` and deprecated the ones in `HttpKernel\Bundle`; the kernel wraps a new-style bundle in an adapter. `HttpKernel\KernelInterface::registerBundles()` still documents the deprecated interface, so a kernel that overrides it fails PHPStan either way. The test kernel lists its bundles in a `bundles.php` instead.
- DoctrineBundle registers a DBAL middleware once per connection, as a copy of the tagged service. State the test reads has to live in a separate service the middleware receives.
- A kernel built without debug never notices that its configuration changed; the test bootstrap deletes the cached test kernels.
- PHPStan's `RuleTestCase` only reflects fixture classes it can autoload, so a fixture file with several classes misreports; the fixtures are one class per file.
- PHP 8.4 interface properties let `Command` and `Query` require `public Principal $principal { get; }`, which a readonly promoted property satisfies.
- PHPUnit 13 deprecates `expectNotToPerformAssertions()` and `expectExceptionMessage()`; Rector renames the latter to `expectExceptionMessageIsOrContains()`.
- Messenger registers a handler without `bus:` on every bus, and replaces a bus's whole middleware list with an application's own instead of merging it; the bundle checks both at compile time.
- Messenger 8.2 signs messages per transport (`sign: true`) and tells a verified envelope from another with `TrustStamp::isEnvelopeTrusted()`; an envelope dispatched in the process counts as trusted.
- A bus option, `unwrap_exceptions`, throws the exception of a single failing handler instead of a `HandlerFailedException`.
- `HandleMessageMiddleware` runs two handlers with the same name once; closures are all named `Closure`.

## Service template

Verified on 2026-12-10 by `GM-29` with the lockfile of `templates/service`: Symfony 8.2.1, API Platform 5.0.13, DoctrineBundle 3.4.2, DoctrineMigrationsBundle 4.0.1, Doctrine Migrations 3.10.0, ORM 3.8.0 and DBAL 4.6.0, on PHP 8.6.0 in FrankenPHP 1.14.1 worker mode, behind Traefik 3.8.1. `make test-new-service` generates a service from the template and checks it from the generator to the running container and the prod image.

### Surprises

- API Platform turns its Doctrine ORM integration on as soon as DoctrineBundle is installed, and then refuses to boot without `api-platform/doctrine-orm`. The template's resources are DTOs with their own providers and processors, so it sets `api_platform.doctrine.enabled: false`.
- A file in Compose's `include:` is interpolated with the `.env` of its own directory, which in a service is the Symfony `.env`. Each entry of the root `compose.yaml` therefore sets `env_file: .env`, the root one.
- In the dev image a fatal error during boot answers 200 with the error page, because `display_errors` is on. The service health check looks for `"status":"pass"` in the body, not only for the status.
- Composer guesses the version of a path package from the Git branch of the monorepo, so a lockfile written on a feature branch names that branch. The path repositories pin `dev-main` with the `versions` option and record no reference (`reference: none`), so that a change to a package's `composer.json` does not rewrite every lockfile that uses it.
- Composer 2.11 updates an installed package only when its version, one of its references or its abandoned status changed; a path package with `reference: none` has no reference and keeps its version `dev-main`. `composer install`, `update` and `reinstall` therefore leave the metadata it was installed with in `vendor/composer/installed.json`: a new `autoload.files` entry never reaches the autoloader, and its requirements and license stay the old ones. Whenever `installed.json` exists, `tools/qa` compares its path packages with `composer.lock` (about 40 ms for `web`), drops the entries that differ and dates the file before the lockfile; `composer install` then runs and installs them again. The symlink in `vendor/` stays, and a failed install leaves the lockfile newer, so the next run tries again. Comparing only when the lockfile is newer is not enough: a `composer update -w` or `composer install` that also installs a new requirement writes `installed.json` after `composer.lock`, with the old entry. `make test-qa` pins it.
- PHP-CS-Fixer sorts the imports alphabetically, so where `GardenManager\<Name>` lands next to `GardenManager\Platform` depends on the name of the service. `make new-service` runs `make fix` on the generated service.
- The listeners of `kernel.exception` run in this order: the security firewall at 1, the framework's logging at 0, API Platform's error handling at -96 and the framework's rendering at -128. The framework logs only the exception, without context. `platform-api` therefore answers a `ProblemException` at 8 and logs it itself, with its context, and answers every other exception at -64, after the firewall has turned authentication failures into HTTP exceptions and the framework has logged them.
- The framework logs every exception that is not an HTTP exception below 500 as critical. `platform-api` sets `framework.exceptions` to log failed validations and the client errors it maps at warning.
- API Platform's `ValidationException` implements Symfony's `HttpExceptionInterface`; the problem-details listener looks for violations before it looks at the status, so that it too answers `validation-failed` with `violations`.
- Rector's `AddFormatArgumentToIsValidRector` adds the format argument to `Ulid::isValid()`.
- `docker build --build-context base-dev=docker-image://gm-frankenphp-dev` builds on the base image that Compose built, without a registry.
- DBAL 4.5 deprecated every in-place change of a `Schema` (`createTable()`, `Table::addColumn()`, `setPrimaryKey()`) in favour of editors that build new objects, while `up(Schema $schema)` of Doctrine Migrations 3.10 still reads the changes from the schema it passes. A migration therefore builds its table with `Table::editor()` and adds the SQL of `$this->platform->getCreateTableSQL()`. `migrations:diff` writes SQL statements only.

## Web application

Verified on 2026-12-10 by `GM-63` with the lockfile of `apps/web`: Symfony 8.2.1 (SecurityBundle, TwigBundle, Translation, HttpClient), on PHP 8.6.0 in FrankenPHP 1.14.1 worker mode, behind Traefik 3.8.1, against authentik 2026.11.0. `make test-login` signs in as `alice` through Traefik and authentik and checks the cookie, the landing page and Valkey.

| Component | Version | Notes |
|---|---|---|
| Twig | 3.32.1 | Through TwigBundle 8.2.1 |
| web-token/jwt-library | 4.3.1 | Verifies the signature of the ID token for `oidc_login` |
| libsodium | 1.0.18 | `ext-sodium` of the FrankenPHP image; XChaCha20-Poly1305 encrypts the token store |

### Surprises

- `oidc_login` keeps the tokens in attributes of the security token, which the session serializes. `web` moves them to the token store in a `LoginSuccessEvent` listener below the `SessionStrategyListener` (priority 0), which gives the session its new id at login.
- Symfony 8.x writes `config/reference.php` and `config/schema.json` of an app whenever it builds the container in debug mode, and no option turns it off. FrankenPHP's watcher sees the write and restarts the workers once. Both files are git-ignored and kept out of the images and the PHP tools.
- PHP 8.6 warns when a class implements `SessionHandlerInterface` without `create_sid()`, which PHP 9.0 will require; PHPStan reports the warning as a non-ignorable error, and only when it loads the class anew, so a warm result cache hides it.
- PHP 8.6 deprecates a class constant named `namespace`.
- The mock session storage of the test environment names its cookie `MOCKSESSID` whatever `framework.session.name` says; the session listener still gives it the cookie flags of the session options.
- `framework.http_client.mock_response_factory` in `when@test` turns the default HTTP client, the one `oidc_login` calls discovery, JWKS, token and userinfo with, into a `MockHttpClient`. The pool `cache.security.discovery` extends `cache.app`, an array adapter in the tests, so a stub key made per process is never read from an earlier run.
- `security.route_loader` declares `/oidc/start` and `/oidc/callback` only when the routes import it as a `service` resource.
- `AuthenticatorManager` puts the new security token into the token storage before it dispatches `LoginSuccessEvent`, outside the `try` that turns an `AuthenticationException` into a failed login. An exception from a listener therefore answers 500 while the `ContextListener` still saves the token in the session; `StoreTokensOnLogin` empties the token storage before it lets the exception through.
- Without `failure_path`, a failed `oidc_login` callback, such as a reloaded callback URL whose state was used already, redirects to the default `login_path` `/login`. `web` sends it to `/login/failed`.

### Refresh of the tokens

Added on 2026-12-24 by `GM-52`, with `symfony/lock` 8.2.1 new in `web`.

Decided by the owner on 2026-12-24 for GM-52: `symfony/lock` with its store in Valkey, as `identity` uses it; a request that does not get the lock within 6 s uses the old access token while it is valid and otherwise fails with a 503, and the session stays; only a refusal by the provider ends the login, a 4xx but 408 and 429 or tokens that are not valid, while the story says any failed refresh does, because a short outage of the provider would otherwise sign everybody out; one encryption key, whose replacement ends every session, in place of an earlier key that still decrypts; the login hook of `identity` after each refresh, once the response is sent (since `GM-157` a renewal of its own, `PUT /v1/me/session`); and no refresh from 12 h after the login, because authentik keeps refreshing after its own session ended.

The implementing session chose: the refresh 30 s before the expiry, the default of Symfony; 2 s to connect and 5 s for each request to the provider, those of the login included, as for the APIs; 30 s for the lock, twice what a discovery, a token and a JWKS request may take together; the lock polled every 50 ms; a SHA-256 of the session id in the name of the lock; one attempt per request; a margin of 5 s, the longest call, in which an old access token counts as expired; the time of the login in the token store, not in the session; an unreachable provider presented as an unreachable API; and one retry of an API call whose token another request replaced.

How the providers answer a refresh, read in the source of authentik 2026.11.0 and Ory Hydra v26.2.0; `make test-conformance` refreshes against both:

| Point | authentik | Ory Hydra |
|---|---|---|
| Rotation | At every refresh (`refresh_token_threshold` 0) | At every refresh |
| The earlier access token | A JWT, valid until it expires | Deleted at once |
| A used refresh token | Works once more within 30 s (`refresh_token_reuse_grace_period`); later 400 `invalid_grant`, and every token of the login is revoked | 400 `invalid_grant`, and every token of the login is revoked, without a grace period |
| Lifetime of a refresh token | 30 days, from each refresh | 30 days, from each refresh |
| ID token | A new one, without a `nonce` | A new one, with the `nonce` of the login |
| Claims | Those of the user at the refresh | Those of the consent, unless a hook changes them |
| A deactivated user | 400 `invalid_grant` | Depends on the login application |
| The session at the provider ended | Refreshes go on | Refreshes go on |

Surprises:

- Symfony's `refresh_access_token` option of `oidc_login` takes no lock and relies on a session handler that locks the session, which `RedisSessionHandler` does not; it renews the tokens on the security token, which the session serializes. `web` leaves it off and calls a refresher of its own, `web.token_refresher`, the class of Symfony on `RefreshClient`, with a security token made for the call.
- A refresh whose answer is lost after the provider rotated the token cannot be repaired by the client: the next attempt sends a used refresh token. authentik takes it within its 30 s, Hydra ends the login. The same happens when the signing keys cannot be read for the new ID token, which `web` does at most once an hour, as it caches them.
- `OidcClient::refreshToken()` of Symfony tells only a JSON `invalid_grant` from other failures: a 4xx without a JSON body is a decoding exception without its status. `RefreshClient` of `web` sends the request itself and reads the status first.
- A parallel request may hold the earlier access token when Hydra deletes it, so a 401 alone does not mean that the login is over.
- `symfony/lock` waits without a limit in `acquire(true)`; a timeout needs a loop over `acquire()`.
- A provider whose access tokens live 30 s or less makes `web` refresh for every call.

### Expired logins of a page

Verified on 2026-12-24 by `GM-55` with the lockfile and the import map of `apps/web`, against authentik 2026.11.0 in Chromium. `FailedRefreshTest`, `LoginEntryPointTest` and `LoginControllerTest` of `web` and `ExpiredLoginTest` of `tests/e2e` pin the behaviour.

Decided by the owner on 2026-12-24 for `GM-55`: a visit of Turbo Drive and the prefetch of a link get the 401 with `Login-Required` too, which changes the decision of `GM-98`; the user is told that the session expired by a toast on the page that the login returns to; the values of a form that was submitted with an expired login are not kept.

- LiveComponent turns every redirect of an answer to a component into a 204 with `X-Live-Redirect`, and the browser visits its `Location`. A redirect that restarts a login therefore sent the whole page to the landing page, and the user did not return to the page.
- Each request that ended the session set a cookie of its own. With four Turbo Frames whose refresh the provider refused, the late answers replaced the cookie of the session in which `/login` had stored the state, and four of four logins ended on `/login/failed`. The session listener of Symfony also clears the cookie in the answer to a request with an unknown session id.
- authentik lets the origin of a redirect URI read its answers, so `fetch()` follows the whole login there: the prefetch of a link signed the user in without a click. A provider that does not allow it would leave a CORS error in the console.

Added on 2026-12-24 by `GM-155`, in Chromium; `KeptFormsTest` of `tests/e2e` pins it. Decided by the owner on 2026-12-24: the entered values of the forms are kept in `sessionStorage`, unencrypted, for 15 minutes; the restored form keeps the idempotency key and the `ETag` it was rendered with; a toast of its own says whether the values are back; what is typed to confirm a change of an owner is not kept; a user who opens another page or reloads gives the values up.

- `sessionStorage` has no lifetime, and no page of `web` can reach that of a tab that shows the provider. The tab deletes old values at its next page of `web`, and a logout leaves its time in `localStorage`, which that page compares.
- `Clear-Site-Data: "cache"`, the answer to a logout, leaves both storages as they are.

### Logout

Added on 2026-12-24 by `GM-59` with Symfony 8.2.1, against authentik 2026.11.0 and Ory Hydra v26.2.0. `LogoutTest` of `web`, `LogoutTest` of `tests/e2e` and the check `logout` of `make test-conformance` pin the behaviour.

Decided by the owner on 2026-12-24 for `GM-59`: Symfony's `logout` of the firewall with a listener of our own for the way to the provider, in place of `enable_end_session`; `identity` records the logout as `audit.cell-authentication.recorded.v1`, reported by `web` through `DELETE /v1/me/session`; the refresh token is revoked at the provider where discovery announces an endpoint; every open tab goes to the signed-out page at once, and one that missed it at its next request.

The implementing session chose: 10 minutes for the memory of a logout; a cookie of its own for the `state`, since the logout ends the session; a tab learns of the logout when the signed-out page loads, not before the way to the provider; a logout whose session had expired already ends on the signed-out page, not at the login; the text of a local logout warns of the session at the provider.

How the providers end a session, read in their source and seen by the conformance check:

| Point | authentik | Ory Hydra |
|---|---|---|
| `id_token_hint` | Required with a `post_logout_redirect_uri`; may have expired; checked for the signature, `iss` and `aud` | Required with a `post_logout_redirect_uri`; may have expired; needs a `sid` |
| `post_logout_redirect_uri` | Strict or a regular expression, of the type `logout` | Compared as it is with `post_logout_redirect_uris` of the client |
| Its own session | Ends only when the invalidation flow of the provider has a user logout stage: `default-invalidation-flow` has one, `default-provider-invalidation-flow` has none | Ends once the logout application accepts, for a login that was accepted with `remember` |
| Refresh tokens | Stay valid; the revocation endpoint deletes every token of the login | Stay valid; the revocation endpoint revokes the tokens of the login |

Surprises:

- With `default-provider-invalidation-flow`, which the blueprint of `web` had, authentik leads back to `/signed-out` like after a full logout, and the next login is silent. `web` cannot tell the two apart.
- `enable_end_session` of `oidc_login` reads the attribute `oidc_id_token` of the security token, which `web` empties at the login, and falls back to a local logout with a log line only.
- In a lazy firewall the access control runs before the logout, whatever the priorities of the listeners say, so a logout without a session went to the login of the provider until `/logout` was `PUBLIC_ACCESS`.
- After a logout, Back in Chromium showed the last page of the user from the cache of the browser, although each page is `max-age=0, must-revalidate, private`. The firewall's `clear_site_data: [cache]` empties it with the answer to the logout.
- The stateless CSRF check stores its strategy in the session after the response. After a logout that would start a session anew and set its cookie, so `EndSessionOnLogout` removes the request attribute `csrf-token`.
- The ID token travels in the URL of the end-session request, through the history of the browser and the access log of the provider. The `oidc` handler of the APIs accepts an ID token of a listed client (ADR-020), so it is worth an access token there until it expires, 5 minutes with authentik as the blueprint sets it.

### Back-channel logout

Observed on 2026-12-24 by the spike `GM-61` with Symfony 8.2.1, against authentik 2026.11.0, Ory Hydra v26.2.0 and Keycloak 26.8.4. `GM-160` built it into `web` with Symfony 8.2.2, which behaves the same. `tests/conformance/check-backchannel.php`, run by `make test-conformance` for each profile, pins the points marked with a check and the logout of `web`; Keycloak ran once by hand and is not part of any check.

Without back-channel logout `web` does not notice that the session at the provider ended: with the session of authentik ended by an administrator, the next page of `web` answered 200 before `GM-160`. A refresh does not notice it either with authentik and Hydra (checked), so the bound is an hour without a request, or 12 hours after the login, not the next refresh. A user deactivated at authentik or disabled at Keycloak is refused at the next refresh, within about 5 minutes.

What sends a logout token:

| What happens at the provider | authentik | Ory Hydra | Keycloak, with `offline_access` as `web` asks for it |
|---|---|---|---|
| Logout from another application of the session | Yes, when the flow has a user logout stage (checked) | Yes (checked) | No: each client gets an offline session with a `sid` of its own. Without `offline_access`, yes |
| Logout of the client itself | Yes, at the end-session request, before the flow ends the session (checked) | Not tried | Not tried |
| An administrator ends the session | Yes (checked) | By `sid`, yes; every session of a subject at once, none (checked) | Yes |
| The user is deactivated | Yes, one per session (checked); also when the user is deleted | Hydra has no users | None |
| New password set by an administrator | None (checked) | | Not tried |
| The session of the provider expires | Yes, when the cleanup job deletes it | Not tried | Not tried |
| The user signs in again in the same browser | Yes, for the earlier `sid`: `web` would sign in anew, without a question | Not tried | Not tried |

The logout token:

| Point | authentik | Ory Hydra | Keycloak |
|---|---|---|---|
| Header `typ` | `logout+jwt` (checked) | `JWT` (checked) | `logout+jwt` |
| `sid` and `sub` | Both (checked) | `sid` only (checked) | Both |
| `exp` | 5 minutes, the lifetime of an access token (checked) | **None** (checked), although the standard requires it | 2 minutes |
| Others | `iss`, `aud`, `iat`, `jti`, `events`, no `nonce` (checked) | The same (checked) | The same, and `typ` |
| Delivery | By the worker, 0.2 to 1 s after the end | At once | At once |
| After an answer that is no success | A 400 came again after 30 s with a new `jti`; at most 5 retries, as read in the source | Nothing after a 400; a 503 came again after 1 s | Nothing after a 400 |

What `backchannel_logout` of `oidc_login` does:

- It adds the route `POST /oidc/backchannel-logout`, which has to be listed among the tenant-less routes. `web` needed nothing else: the security token holds the `sid` of the login as `oidc_sid` already.
- It verifies the signature with the JWKS of discovery and requires `iss`, `aud`, `iat`, `exp`, `jti`, the logout event and a `sid`, and no `nonce`. It checks neither the `typ` nor whether a `jti` came before: a repeated token answers 200 and records the same `sid` again. An ID token and garbage were a 400; the check sees Symfony refuse an ID token, a changed signature and the token of another client.
- It refuses a token without `exp`, so every one of Hydra (checked), and one with `sub` alone, which the standard allows.
- It needs no index of the sessions. It remembers the hash of the ended `sid` in a cache pool in Valkey, `cache.security` unless another is configured, for a day, and at each request of a signed-in user looks up the `sid` of the login. The session and its tokens stay in Valkey until then: the next request of the browser ended both, a fetched one with the 401 `Login-Required`, a page with the redirect to the provider. They expire after an hour when the browser does not come back.
- A login whose `sid` it remembers is refused at once. authentik posts the token of a logout of `web` itself before its flow ends the session. When the session then lives on, because the browser never ran the flow or the flow has no user logout stage, the next login needs no password and has the same `sid` (checked for the browser): `web` and authentik redirected to each other without end, which would last a day. So `ForgetEndedSessionOnLogin` of `web` deletes the entry of the `sid` at a successful login (checked). Symfony has no method for it: the listener records the `sid` once more with a lifetime in the past, which deletes the entry without knowing its key.
- No `LogoutEvent` runs, only a `TokenDeauthenticatedEvent`, and Symfony neither ends the session nor touches its tokens there. `EndSessionEndedAtProvider` of `web` does, reports the logout to `identity` and revokes the refresh token, which authentik and Hydra still accept.
- It ignores a pool that did not store the entry and answers 200, so a logout would be lost while Valkey is away. `EndedSessionPool` of `web` throws instead: the provider gets a 500 and sends the token again.

Cost in Valkey, 5000 runs each on this machine: the lookup of Symfony 40 µs a request (median). An index of our own, from `sid` and from the subject to the session ids, would take 61 µs and about 280 bytes a login and 100 µs a logout.

The way of the request:

- It comes from the provider and not from the browser, without a cookie. The route of `web` through Traefik answered it in 16 ms, and so did the address of `web` inside the network at `http://web:8080`, which the standard allows for a confidential client. A provider outside the cluster needs the public route.
- The provider has to trust the certificate: the worker of authentik in development does not know the CA of mkcert, and its request to `https://app.gm.localtest.me` failed. So the blueprint of `web` names the address inside the network.
- Anybody can reach the public endpoint. An unknown key id makes Symfony fetch the JWKS at most once a minute.
- authentik deletes the access tokens of a session with it, so its userinfo endpoint refuses them, while an API that verifies the JWT itself accepts them until they expire.
- The logout token of authentik was worth an access token at `identity` until it expired: `GET /v1/me` answered it with 200, as it does an ID token (ADR-020). Since `GM-160` the APIs refuse it (checked), by its type `logout+jwt` or, for a provider that does not set it, its logout event. It still belongs into no log line.
- authentik sends a token again after any answer that is no success, the 429 of the [limit at the edge](#limit-of-a-client-at-the-edge) included: at most 5 times with a growing delay and a new token each time, as read in the source. Its requests count as those of one client, so logouts could only get lost when many thousands of sessions end at once.

The discovery documents of Microsoft Entra ID (`common`) and Google announced no back-channel logout on that day. There, and with a provider that sends a token Symfony refuses, the hour without a request and the 12 hours stay the bound.

Decided by the owner on 2026-12-24 for `GM-61`: back-channel logout is to be implemented, in a story of its own, since a session that ended at the provider otherwise lives on for up to 12 hours and the option closes that gap with little code where the provider supports it, while shorter lifetimes would sign out everybody more often; with `backchannel_logout` of Symfony and no index of our own, and with the entry of a `sid` deleted at a successful login, decided once the loop was known; `web` reports the logout to `identity` when it ends the session of the browser, at its next request, with the access token it still holds, so a browser that does not come back leaves no entry in the audit log.

Decided by the owner on 2026-12-24 for `GM-160`: the APIs refuse a logout token as an access token; an access token that expired before the browser came back is not refreshed for the entry in the audit log, so there is none then, only a log line; for the user a session that the provider ended is an expired login, with the message after the new login and the [values of the forms](#expired-logins-of-a-page) back.

The implementing session chose: a cache pool of its own for the ended sessions, `web.ended_sessions`, which clearing `cache.security` leaves alone; a login whose `sid` cannot be forgotten fails, before its tokens are stored and `identity` records it, rather than end at its next request; the report and the revocation after the response, the report before the new login when the request is its callback, by the one request that takes the tokens out of Valkey (`GETDEL`), so that several requests at once leave one entry; the report before the revocation, since a provider may end the access token with the refresh token; a login that was started in the ended session keeps its state, so its callback succeeds. A logout that arrives between the authorization at the provider and the end of the login in `web` is forgotten with the earlier one.

## Browser security headers

Added on 2026-12-24 by `GM-72` with Symfony 8.2.1, Symfony UX 3.9.0 and Turbo 8.0.23, checked in Chromium 160 of the browser suite; Firefox and Safari were not tried. [Browser security](conventions/browser-security.md) is the guide.

Decided by the owner on 2026-12-24 for `GM-72`: Symfony sets the headers of `web`, and Caddy those of the compiled assets; the violation reports go to the log, up to 60 a minute, and to a metric; `Strict-Transport-Security` for a year without `includeSubDomains`, in development too; every feature of `Permissions-Policy` off, and `Referrer-Policy: same-origin`.

The implementing session chose: a listener of our own in place of NelmioSecurityBundle; the origins of the provider from discovery, cached for an hour; `report-uri` alone, although it is deprecated, since every browser sends it at once and in one format, while Chrome keeps the reports of `report-to` back; no `'strict-dynamic'`, which would ignore `'self'` and block the `modulepreload` links that AssetMapper renders without a nonce; the progress bar of Turbo by its hash.

Surprises:

- AssetMapper maps a CSS file that JavaScript imports to a script of a `data:` URL, also when the page links the file. Chromium does not extend the nonce of the importing script to it and blocks the whole module graph, so no script of the page ran.
- `importmap()` renders a second inline script that loads es-module-shims from `ga.jspm.io` in a browser without import maps, unless `importmap_polyfill` is `false`.
- Turbo empties the `nonce` attributes of the head when it compares two pages, those of the open document too.
- In debug mode `ErrorListener` of HttpKernel removes `Content-Security-Policy` from every error page (`kernel.response`, -128), so `SecurityHeaders` runs later.
- `consoleMessages()` of Playwright answers what a page logged since its last navigation and keeps 200 messages at most, so the browser suite listens to the console events.
- `addScriptTag()` of Playwright adds an inline script, which the policy blocks; `evaluate()` is not subject to it.
- A changed bundle of `packages/` reached the container of `identity` only after `cache:clear`.

## Web-to-API client

Verified on 2026-12-11 by `GM-70` with the lockfile of `apps/web`: Symfony HttpClient 8.2.1, on PHP 8.6.0 in FrankenPHP 1.14.1 worker mode, behind Traefik 3.8.1, against `identity` and authentik 2026.11.0. `make test-login` signs in through `web`, whose login hook and landing page call `identity` through Traefik.

| Component | Version | Notes |
|---|---|---|
| Symfony HttpClient | 8.2.2 | One scoped client per API (`identity.client`), decorated by `BearerTokenHttpClient` of `platform-api-client`; OpenTelemetry's instrumentation sends the `traceparent` since GM-74 |
| W3C Trace Context | Level 1, version 00 | OpenTelemetry's `tracecontext` propagator since GM-74; until then `platform-observability` implemented it |

Decided by the owner on 2026-12-11: the generic client code lives in two packages, `platform-api-client` and `platform-observability`, and the typed `IdentityApi` in `web`; a refused access token ends the session and starts a new login; a failed login hook undoes the login; `make up` applies the migrations of the services it starts.

### Surprises

- Symfony 8.2 moved the configuration of the HTTP client to `HttpClientBundle`, which FrameworkBundle registers by itself; `framework.http_client` is an alias of it and still works.
- In 8.2 a scoped client takes its own `mock_response_factory`, so in the tests the default client answers as the OIDC stub and `identity.client` as the identity stub. The mock is the innermost transport, so the decorators of the client still run.
- With `framework.test` on, 8.2 puts a `RecorderHttpClient` around the transport; without `symfony/phpunit-bridge` it only passes requests through.
- `MockResponse` turns an empty string in its body into an idle timeout: the response throws a `TransportException` "Idle timeout reached for …" without waiting.
- Symfony 8.1 deprecates autowiring a named alias by the parameter name alone, such as `$identityClient` for `identity.client`; `#[Target('identity.client')]` names it.
- A path with a leading slash replaces the path of the base URI (RFC 3986), so `/v1/me` under `https://api.gm.localtest.me/identity/` leaves `/identity`; the typed clients use `v1/me`.
- `auth_bearer` refuses a token with a character outside `\x21-\x7E` without quoting the token. `CurlHttpClient` logs each request and response at info with the method and URL only; `MockHttpClient` logs nothing, so `platform-api-client` checks the logs of a real cURL transport against PHP's built-in web server.
- PHP's built-in web server answers one request at a time unless `PHP_CLI_SERVER_WORKERS` is set; a request that still sleeps on the server delays the next one.
- `ExceptionEvent::setResponse()` stops the propagation, so the framework's listener that logs an uncaught exception (priority 0) does not run after a listener above it answered; `RestartLoginOnRefusedToken` logs a notice itself.
- The mock session storage of the test environment does not call the session handler, so `invalidate()` there does not delete the tokens of the session; `RestartLoginOnRefusedToken` deletes them itself.
- A `kernel.exception` listener is created at the first exception of a request, such as the `AccessDeniedException` before a login, and its dependencies with it; a test that replaces such a dependency in the container does so before the first request.
- The OpenTelemetry API without the SDK has a no-op tracer whose spans carry no valid context, so its W3C propagator writes no `traceparent`.

## Error pages

Verified on 2026-12-12 by `GM-95` with the lockfile of `apps/web`: Symfony 8.2.1 (ErrorHandler, TwigBundle), Turbo 8.0.23 and Symfony UX LiveComponent 3.9.0, checked by the tests of `web`; [docs/conventions/errors.md](conventions/errors.md) is the guide.

Decided by the owner on 2026-12-12: one `Error` module decides how a failed call of an API shows, modules register problem types as tagged services, Symfony's error controller renders through an own renderer, an error of the API or a response without a problem is a 502, a timeout a 504 and an unreachable API a 503, an unknown URL passes the firewall before its 404, and a PHPStan rule finds the code that catches the failure of a call. After the first review the owner kept Symfony's level `warning` for a 4xx, and Symfony's exception page in development for an exception that is no HTTP exception only.

### Surprises

- The router (`kernel.request`, priority 32) runs before the firewall (priority 8), and the firewall does not run for the sub-request of the error controller, so an error page of a 404 of the router knows no user. The route `error_not_found` matches every URL no other route matches, so the firewall runs before its 404; a method that the route of a path does not allow is then a 404, not a 405.
- `TwigErrorRenderer` gives an error template only a `FlattenException`, and the error controller runs in a sub-request whose only attributes are `exception` and `logger`. `ErrorPageRenderer` decorates `error_renderer.html` to render with the exception itself.
- Twig wraps an exception thrown inside a template in a `Twig\Error\RuntimeError`, once per nested template or component, and `framework.exceptions` matches the class of the outer exception only; `PresentApiFailures` looks through the chain of Twig errors.
- `ErrorListener` logs an exception that is no HTTP exception at `critical`, whatever it is, and an HTTP exception of a 4xx at `warning`; `PresentApiFailures` replaces an API failure with an HTTP exception before it logs (priority 0), so a 403 or 404 of an API is a warning.
- Symfony's HttpClient throws a `TimeoutException` only for an idle timeout: the maximum duration (`Max duration was reached`) and the timeouts of cURL (`Operation timed out`, `Timeout was reached`) are plain `TransportException`s that name the timeout.
- The controller of LiveComponent shows any answer to a re-render or an action that is not `application/vnd.live-component+html`, and has no `X-Live-Redirect`, in a dialog with an iframe; its hook `response:error` can stop it with `controls.displayError = false`. The event `live:connect` hands over the component, also when an element connects again.
- Turbo 8 renders a Turbo Stream answer whatever its status. It renders the HTML of a 4xx answer to a form submission as a page and replaces the document with the HTML of a 5xx one; a page with `turbo-visit-control: reload` would make Turbo reload the URL instead.

## Web assets and design system

Verified on 2026-12-11 by `GM-83` with the lockfile and the import map of `apps/web`, on linux/amd64 in the FrankenPHP 1.14.1 images (Debian 13, glibc 2.41). `make test-assets` checks the stylesheet of development, the theme tokens and the compiled assets of the prod image; arm64 was not built. `GM-85` added Symfony UX Icons, the Lucide icons and the recipes of the app shell on the same day, checked by the tests of `web` and by hand in Chrome. `GM-92` added Symfony Form, the Live Components and the recipes of forms and tables on 2026-12-12, checked by the tests of `web`.

| Component | Version | Notes |
|---|---|---|
| Symfony AssetMapper | 8.2.1 | Import maps without a build step; `symfony/asset` 8.2.0 is the latest release of the Asset component |
| Symfony UX StimulusBundle, Turbo, TwigComponent | 3.9.0, 3.9.1, 3.9.1 | |
| Symfony UX LiveComponent | 3.9.1 | `DesignSystem:DataTable`; its controller comes from `vendor/` through `controllers.json`; `base.html.twig` links its `live.min.css` |
| Symfony Form | 8.2.2 | Without Symfony Validator; the form theme is `templates/form/theme.html.twig`. Symfony Validator 8.2.2 is a development dependency of `platform-api-client` only |
| Symfony UX Toolkit | 3.9.1 | Development only; `ux:install <recipe> --kit=shadcn` copies a recipe into `templates/components/ui` |
| shadcn kit | UX Toolkit 3.9.1 | `button`, `input`, `label`, `card`, `badge`, `alert`, copied unchanged; `sidebar` with `sheet` and `dialog`, `dropdown-menu`, `breadcrumb`, `toast` and `separator` since GM-85, with their texts as keys of the translation domain `ui` and the backdrop as the token `--overlay`; `field`, `textarea`, `native-select`, `checkbox`, `table`, `pagination`, `empty` and `skeleton` since GM-92, the texts of `pagination` as keys of `ui` |
| Symfony UX Icons | 3.9.1 | `iconify.on_demand: false`: the icons are files in `assets/icons`, which `ux:icons:import` takes from the Iconify API |
| Lucide icons | ISC (Feather icons MIT) | Through the Iconify API on 2026-12-11; the licence is `assets/icons/lucide/LICENSE` |
| symfonycasts/tailwind-bundle | 1.0.0 | `binary: /usr/local/bin/tailwindcss`, so it never downloads one |
| Tailwind CSS | 4.3.5 | Standalone binary `tailwindcss-linux-x64`, SHA-256 `e47695cee3f0d90623a91f3939b08bdee610eb5ad99340adff9d4145b284d6cc`, and `tailwindcss-linux-arm64`, SHA-256 `ffcd0d21dbd7c605dc12743ff0c0b47debc963c86b399674084c1c8f2c96ecad`, both from the release's `sha256sums.txt` and the GitHub API. The glibc builds; the image is Debian |
| twig/html-extra, twig/extra-bundle | 3.31.1, 3.31.0 | `html_cva` and `html_classes` of the kit |
| tales-from-a-dev/twig-tailwind-extra | 1.5.0 | `tailwind_classes`, with tailwind-merge-php 0.5.1 |
| @hotwired/turbo | 8.0.23 | Import map, committed in `assets/vendor` |
| @hotwired/stimulus | 3.2.2 | Import map, committed in `assets/vendor` |
| shadcn (`dist/tailwind.css`) | 4.24.1 | Import map; the custom variants and utilities the kit uses |
| tw-animate-css | 1.4.0 | Import map; the animation utilities the kit uses |

Decided by the owner on 2026-12-11: the Tailwind watcher of development is the Compose service `web-assets`, not a second process in `web`; the component demo `/_components` exists in the dev and test environments only and needs no login; the kit components live in `templates/components/ui` as `<twig:ui:…>`; the files of the import map are committed in `apps/web/assets/vendor` instead of downloaded by `importmap:install`.

Decided by the owner on 2026-12-11 for the app shell (`GM-85`): modules contribute sidebar entries as tagged services, so an entry can later depend on the tenant and the permissions; a page passes its breadcrumbs as a Twig variable; the shell is built from the kit recipes, with Symfony UX Icons and committed Lucide icons; the user menu shows the name of the session rather than of `GET /v1/me`, so the shell renders when `identity` does not answer; the behaviour in the browser (the drawer at 375 px, Escape, the timeout and the dismissal of a toast) is checked by hand for this story and automated by the end-to-end harness.

Decided by the owner on 2026-12-11 for forms and tables (`GM-92`): a list API answers `{items, next, previous}` with opaque cursors in both directions, and `web` keeps only `sort` and `cursor` in the URL; the text of a violation of a known Symfony Validator constraint is a key of `common`, of any other the message of the API; `web` has no Symfony Validator, the APIs validate; forms use the stateless same-origin CSRF check of Symfony, without the double-submit controller; the patterns are shown on `/_components` over an in-memory demo API as well as tested against stubbed responses.

### Setup

- The Dockerfile of `web` adds the binary with `ADD --checksum` in a stage per `TARGETARCH`, then copies it into the `dev` stage and the build stage of `prod`. The build stage runs `tailwind:build --minify` and `asset-map:compile` and deletes `var/tailwind`; the `prod` image serves `public/assets` through Caddy and has no binary.
- `web-assets` runs `tailwind:build --watch` from an image built from the `dev` stage of `web`, on the same bind mount. At every start it runs `tailwind:build` once, writes a marker in its `/tmp` and then starts the watcher; the marker is its health, and until then `web` serves the earlier output. `web` depends on it. In development AssetMapper compiles `app.css` on request and serves the built file.
- The test environment has no binary. The bundle is not strict there, so without a built output AssetMapper compiles the source of `app.css`, and `missing_import_mode: ignore` keeps it from refusing `@import "tailwindcss"`. That mode covers every import of a test; a missing import still fails the demo page of development, which `make test-assets` requests.
- `assets/styles/app.css` holds the theme: the colours of the kit in `:root` and `.dark`, `--radius`, `--font-sans`, `--font-mono`, `--font-heading` and `--spacing`. `@theme inline` maps them to utilities that read the variable at runtime (`.bg-primary { background-color: var(--primary) }`), so a token changes every component that uses it. `.dark` on an element switches its descendants to the dark values.

### Measured

| | |
|---|---|
| `tailwind:build` of the theme | 85 to 90 ms in the dev image, 1.1 s with the console booting |
| Tailwind binary | 109 MB, one layer of the `dev` image and of the build stage only |
| `gm-web` (`dev`) | 1,179 MB as `docker image inspect` reports it, the base image 1,020 MB |
| `gm-web-prod` | 1,095 MB, 8 MB more than before; the compiled stylesheet is 30 KB |
| `asset-map:compile` | 12 assets |

### Surprises

- The Tailwind CLI does not write its output when the content is unchanged, so the modification time of the output does not show that a build ran.
- Tailwind v4 adds classes in the incremental builds of watch mode and never removes them: a class removed from every template stays in the stylesheet until `web-assets` restarts.
- Tailwind v4 detects its sources from the working directory and skips git-ignored paths. The build stage has no `.gitignore`, so it would read `vendor/`; `app.css` imports Tailwind with `source(none)` and lists `templates` and `assets/controllers` with `@source`.
- The bundle downloads the binary into `var/tailwind/<version>` on its first build unless `binary` is set, and checks it against the release's `sha256sums.txt`. It detects musl through `phpinfo()`.
- `importmap:require` downloads from jsDelivr and pins versions only, not hashes, and it rewrites `importmap.php` without `declare(strict_types=1)`; `make fix` adds it again.
- The repository-wide `vendor/` patterns of `.gitignore` and of a Dockerfile's ignore file also match `assets/vendor`; both have an exception for `apps/web/assets/vendor/`.
- The shadcn CSS and tw-animate-css are CSS entries of the import map, so `asset-map:compile` publishes them and the import map lists them, though only `app.css` imports them and no page loads them.
- `ux:install` prints the Composer and import map packages a recipe needs and installs neither. With `components.subdirectory` it rewrites `<twig:Button>` to `<twig:ui:Button>` in the files it copies.
- The kit's `Card:Title` has the class `cn-font-heading`, which neither the kit nor the shadcn CSS defines; `app.css` defines it with `--font-heading`.
- TwigComponent requires `twig_component.defaults`, which may be empty, and `anonymous_template_directory`. StimulusBundle fails when `assets/controllers` does not exist.
- Caddy serves the versioned assets of `prod` with an `ETag` and without a `Cache-Control` header.
- AssetMapper reads every `@import "…"` of a stylesheet as an asset path. Without the built output, as in the tests, it refuses `@import "tailwindcss"` in strict mode.
- Turbo 8 prefetches a link on hover and follows a click with `fetch()`, which cannot follow the redirect of `/oidc/start` to the provider: such a link starts two extra authorization requests before Turbo falls back to a full visit, unless it has `data-turbo="false"`.
- The content of a component tag is the `content` block of an embedded template: a `{% block %}` written inside a component tag belongs to the component, cannot be overridden by a child template, and one named `content` is a duplicate. The shell layout renders the blocks of the page into variables before its component tags.
- `ux:install` installs the recipes a recipe depends on: `sidebar` also copied `sheet`, `dialog` and `button`, and the Stimulus controllers `sidebar` and `dialog`.
- The kit gives labels English defaults as props (`label = 'Toggle Sidebar'`), and the sheet, the dialog and the breadcrumb hard-code a few screen reader texts; the sheet and the dialog colour their backdrop with `bg-black/10`. A prop default may be an expression such as `'sidebar.toggle'|trans`.
- The sidebar of the kit moves its content into a `<dialog>` below its breakpoint: `showModal()` gives the drawer Escape, the focus trap and the return of the focus to the trigger.
- The `Toaster` of the kit keeps the markup of a toast in a `<template>`, which DomCrawler reads as part of the page; a test looks for toasts in `[data-slot="toast-viewport"]`.
- Turbo Drive caches a page before it leaves it, with the toasts still shown; `data-turbo-temporary` removes them from the cached copy.
- Symfony UX Icons reads `assets/icons`, which AssetMapper would also publish; `excluded_patterns` keeps the icons out of `asset-map:compile`.
- The dropdown menu of the kit is a `manual` popover where the browser supports anchor positioning, which Escape does not close; the kit handles Escape only inside the menu, and the menu takes the focus only when it has an enabled item. Our copy also closes it on Escape at its trigger.
- The `Toaster` of the kit shows at most `limit` toasts, 3 by default, and runs the timeout of the hidden ones too, so a toast beyond the limit could expire unseen. Our copy pauses the timeout of a toast while it is beyond the limit; the shell renders the flash messages the most severe first.
- The menu button of the kit's sidebar marks an active entry with `aria-current="page"`. Our copy takes the value of an `aria-current` attribute instead, which the shell sets to `true` for an entry that is active through a prefix of its route.
- Chrome on Linux does not make a window narrower than about 520 px; the drawer was checked at 375 px in a 375 px wide iframe of the same origin.
- Symfony 8.2 registers the `ValidationBundle` of Symfony Validator whenever its class exists (`#[RequiredBundle(..., ignoreOnInvalid: true)]` on `FrameworkBundle`), so a development dependency would enable validation in dev and test only. The test that checks the codes of `ConstraintCode` runs in `platform-api-client`, a library without a kernel.
- Symfony Form translates its own errors outside the domains of `web`: the listener of a value it cannot read translates `invalid_message` in the default domain, the CSRF listener `csrf_message` in the domain of the parameter `validator.translation_domain`, which exists without Symfony Validator, and a multiple `ChoiceType` its unknown values in `validators`.
- A type extension of `FormType` runs before the CSRF extension unless it is placed after it: `#[AsTaggedItem(priority: -1)]` did not move it, `#[AsTaggedItem(after: 'form.type_extension.csrf')]` did.
- Symfony 8.1 deprecates the `defaultIndexMethod` of a tagged locator; `#[AsTaggedItem('<index>')]` on the service names it instead.
- The pre-lexer of TwigComponent 3.9 keeps the body of a `{% block %}` inside a component tag as Twig, so a `<twig:…>` tag in it reaches the page as it is; `<twig:block name="…">` is lexed.
- Inside the content of a component tag, `this` is that component, not the one whose template it is; the template of `DesignSystem:DataTable` takes its values into variables first.
- TwigComponent renders the value `false` of an `aria-*` attribute as `"false"`; an attribute that should be absent is left out of the hash.
- The kit's `Alert` and `Empty` write their `data-slot` before the attributes they are given, so a `data-slot` passed to them is a second one, which the HTML parser drops.
- A Live Component answers only on the route of its `#[AsLiveComponent(route: …)]`; the response of a re-render carries the URL of its URL-bound props in `X-Live-Url`, built on the server from the `X-Live-Url` of the request. `live.min.css` hides `[data-loading=show]` and the controller shows it with `display: revert`, so such an element must not carry `hidden`.
- The stateless CSRF check accepts a request whose `Referer` is of the same origin even when its `Origin` is another.
- `ux:install` without interaction keeps an existing file of a recipe; the recipes of GM-92 left `Button`, `Label` and `Separator` as they were.

## Translations

Verified on 2026-12-11 by `GM-89` with the lockfile of `apps/web`; [docs/conventions/translations.md](conventions/translations.md) is the convention.

| Component | Version | Notes |
|---|---|---|
| Symfony Translation, Twig Bridge | 8.2.1 | `trans_default_domain … for _self`, `lint:translations` and the extractors of `translation:extract` |
| nikic/php-parser | 5.10.0 | Development only: the PHP extractor of `translation:extract` and the key check of `lint:translation-conventions` |

Decided by the owner on 2026-12-11 (`GM-89`): a translation domain and a catalogue per module, plus `common` and `ui`, instead of one `messages` domain split into directories, because `translation:extract --force` writes one file per domain into `translations/`; the key inside a domain is `<object>.<element>[.<variant>]`, and the keys of GM-83 and GM-85 only lost their domain prefix; keys are literals, with no allow-list of keys built at runtime; the check of hard-coded text reads the templates as Twig parses them, and an exception is the comment `{# i18n-ignore-next-line: <reason> #}`.

### Surprises

- `{% trans_default_domain %}` does not reach the body of an `embed` tag, and the content of every Twig component tag is one. Symfony 8.2 adds `for _self`, which applies the domain to the whole template, component content included. Twig's `t()` takes no default domain.
- The pre-lexer of Twig components writes a `<twig:…>` tag that spans several lines on one line, so every line number Twig reports below such a tag is too small, in errors too. `lint:translation-conventions` moves the line breaks of such a tag into a Twig comment after it before it parses a template.
- `translation:extract --force` without `--domain` also writes the catalogues of the Symfony bundles, such as `security.en.yaml`, into `translations/`. A new key gets the message `__<key>`.
- `lint:translations` checks the locales of `framework.enabled_locales` only, and passes without checking anything when none are set; `web` sets `[en]`.
- The file extractors read a list given to `extract()` as files, not directories.
- `trans_html` takes the default domain only when its tags argument is given, which it requires anyway.
- The `default` filter compiles to a conditional with a copy of its fallback, so a literal fallback is in the syntax tree three times.
- The translator logs a missing translation only with `framework.translator.logging`, off by default; the test environment of `web` turns it on.

## Observability

Verified on 2026-12-11 by `GM-74` on linux/amd64 with Docker Engine 29.10.1, on PHP 8.6.0 ZTS in FrankenPHP 1.14.1 worker mode. `make test-obs` checks the pipeline from a login of `alice` to Grafana.

| Component | Version | Notes |
|---|---|---|
| open-telemetry/sdk | 1.19.0 | With `api` 1.13.0, `context` 1.7.0, `sem-conv` 1.45.1. Built by `Telemetry` of `platform-observability`, not by the SDK's own autoloader (`OTEL_PHP_AUTOLOAD_ENABLED` stays off) |
| open-telemetry/exporter-otlp | 1.7.0 | OTLP/HTTP with protobuf, through `php-http/curl-client` 2.4.0 and `nyholm/psr7` 1.8.3; `google/protobuf` 5.37.0 with `ext-protobuf` |
| open-telemetry/opentelemetry-auto-symfony | 1.7.2 | HttpKernel, HttpClient and Messenger. 1.7.2 fixes GHSA-rpgv-956x-cv52: up to 1.7.0 its hook disabled `framework.trusted_hosts` |
| open-telemetry/opentelemetry-auto-doctrine | 0.5.1 | In `identity` and the template. `opentelemetry-auto-pdo` 0.6.0 also installs on PHP 8.6; only one of the two is used, or every query is two spans |
| ext-opentelemetry | 1.5.0 | Hooks work in FrankenPHP worker threads (ZTS) and in the CLI |
| OpenTelemetry Collector contrib | 0.167.0 | Image `otel/opentelemetry-collector-contrib:0.167.0`, pinned by digest. `otlp_http` exporters only, batching in their sending queue; see *Collector batching* |
| VictoriaTraces | 0.13.0 | Image pinned by digest. Jaeger API at `/select/jaeger`, Tempo API at `/select/tempo` |
| VictoriaLogs | 1.56.0 | Image pinned by digest |
| VictoriaMetrics | 1.158.0 | Image pinned by digest |
| vmalert | 1.158.0 | Image pinned by digest; see *Audit partitions*, *Alerts of the outbox and the consumers* and *Metrics of request workers* |
| vmalert-tool | 1.158.0 | Image pinned by digest, the version of vmalert; see *Alerts of the outbox and the consumers* |
| Grafana | 13.2.8 | Image pinned by digest; built-in Jaeger, Tempo and Prometheus data sources |
| victoriametrics-logs-datasource | 0.34.0 | Grafana plugin, installed when `docker/grafana/Dockerfile` builds |

Decided by the owner on 2026-12-11: VictoriaTraces stays (ADR-009), read in Grafana through its Jaeger API as the default data source and through its Tempo API for TraceQL; spans are exported per request by a batch processor flushed after `Kernel::terminate()`; the Collector runs in `core`; OpenTelemetry replaces the trace context of GM-70 behind the `TraceContext` interface; Grafana has anonymous viewers in development; `web` ignores a trace context from outside; the template is instrumented with Doctrine; `make test-obs` runs in CI.

### Measured

- Flushing one request's spans with a batch processor (CLI, local Collector, 205 requests): 0.8 ms median and 1.3 ms p95 for 5 spans, 1.1 ms and 1.6 ms for 25. A simple processor costs 0.75 ms per span inside the request instead: 3.8 ms for 5 spans, 19 ms for 25.
- In FrankenPHP worker mode with one worker thread, 200 sequential requests to `/login/failed` took 0.94 to 1.64 ms at the median without the SDK (`OTEL_SDK_DISABLED`, the instrumentation's hooks still run) and 2.00 to 2.04 ms with it, flush included, in three runs: recording and exporting the spans cost 0.4 to 1.1 ms of the worker's time per request. The flush runs after the response was sent, so the browser does not wait for it.
- Without a Collector a flush took about 0.5 s per request (three retries), hence the Collector in `core`.
- A span can be searched in VictoriaTraces about 1.3 s after its export and found by its trace id after about 3.6 s, with `-search.latencyOffset=1s` and `-insert.indexFlushInterval=1s`; with the defaults it takes 50 s and 14 s. A search can return a trace before all of its spans arrived, even with part of the export of one service: on a runner it found 9 of the 14 spans of a landing page. `make test-obs` reads each trace it checks again by its id until it gains no span for 2 s.

### Surprises

- The SDK's own autoloader only registers shutdown functions, which a FrankenPHP worker runs once, when it stops. Nothing in the SDK or the instrumentation exports per request; the batch processor has no timer and exports only when a later span ends after its 5 s delay.
- `opentelemetry-auto-symfony` ends the span of a request in a post hook of `HttpKernel::terminate()`, after every `kernel.terminate` listener, so a listener cannot flush that span; `Telemetry` hooks `Kernel::terminate()`, which returns after it.
- Symfony's `FrankenPhpWorkerRunner` calls `handle()` outside its `try`, so when `handle()` throws, for example from a `kernel.exception` listener, the kernel is not terminated; FrankenPHP reports the exception and the worker goes on. `Telemetry` also ends the request in a post hook of `Kernel::handle()` that sees an exception.
- For a request it does not sample, the instrumentation leaves the context scope attached (open-telemetry/opentelemetry-php#2158), and the next request of the worker becomes its unsampled child. `Telemetry` detaches what a request left, down to the scope that was current when `Kernel::handle()` began.
- The HTTP client instrumentation hooks `HttpClientInterface::request()`, so it records every client, the OTLP exporter's own included when it sends through Symfony HttpClient, which the SDK's discovery prefers; the exporter gets a cURL client of its own.
- `url.full` keeps the query string (an OIDC callback's `code`), and the HTTP client sets it only once the call resolved the URL; `DropUrlQuery` removes the query in `onEnding()`, an experimental hook of `ExtendedSpanProcessorInterface`.
- `OTEL_PHP_EXCLUDED_URLS` is read once per process, so in worker mode it cannot exclude the health endpoints; `SkipHealthChecks` does it per request in the sampler.
- PHPUnit loads the Composer autoloader before it applies the `<env>` of its configuration, so `OTEL_SDK_DISABLED` for the tests comes from the `qa` container.
- `Globals::registerInitializer()` and `Context::getRoot()` are internal; `Sdk::builder()->buildAndRegisterGlobal()` attaches the SDK as a context scope instead, which is why the end of a request detaches only down to the scope current at its start.
- Composer keeps the old `autoload` section of a path package in `vendor/composer/installed.json` when only that section changes, so `composer update` and `reinstall` leave `src/register.php` out of the autoloader of an existing `vendor/`. `make up` installs such a package again (see *Service template*).
- VictoriaMetrics leaves out the last 30 s of a query (`-search.latencyOffset`), unless the query sets `latency_offset`, as the event checks do with `1ms`; its series API shows a new series at once.
- Grafana's Jaeger data source needs `queryType: ""` to read a trace by its id through `/api/ds/query`.
- Grafana 13.2 builds a LogsQL query (`trace_id:="…"`) for "Logs for this trace" from both the Jaeger and the Tempo data source into the VictoriaLogs plugin. `GM-74` found that a provisioned derived field opened an empty trace query and read it as the plugin missing the `trace_id` of an OTLP log record; `GM-77` found the actual cause, provisioning's replacement of `${…}` (see *Logs*).
- The images of VictoriaMetrics, VictoriaLogs and VictoriaTraces have no shell; their `-healthcheck` flag serves the Docker health check. The Collector image has none either and runs without a health check; the services depend on it being started.

## Collector batching

Verified on 2026-12-20 for `GM-132` with the Collector contrib 0.167.0, in the configuration of development and in the one the chart renders for a cell. `make test-obs` and `make test-chart` start each and require a start log without a deprecated component or setting.

| Component | Version | Notes |
|---|---|---|
| OpenTelemetry Collector contrib | 0.167.0 | 0.144.0 renamed the exporter `otlphttp` to `otlp_http` and keeps `otlphttp` as a deprecated alias, with a warning at start; upstream names no release that removes it. 0.167.0 deprecated the `batch` processor, as of 2026-11-24, for the batching in the sending queue of an exporter (`sending_queue.batch`) or the `queue_batch` processor. Upstream plans to batch in the exporters by default from 0.171.0 (February 2027) and to remove the processor from the core repository and the distributions in 0.177.0 (May 2027) |

Decided by the owner on 2026-12-20 for `GM-132`: both configurations batch in the sending queue of each exporter instead of the `batch` processor. The queue holds 1000 exports, counted in requests, the upstream default, because it now holds the exports of the services before they are batched. The batch names only `flush_timeout: 200ms`, as the processor named only its timeout, and keeps the defaults that match the processor's: at least 8192 items and no maximum. The cell is checked after the merge, which Argo CD rolls out from `main`, by reading the start log of its Collector, a recent sample in the VictoriaMetrics of the cluster and a recent trace in its `VTSingle`, without changing anything in the cluster. The implementing session chose: the retries of 30 s unchanged; YAML anchors that share the queue and the retries among the exporters; in `make test-obs` the Collector of the stack, which the check recreates together with `web`, `identity` and Grafana, because a running Collector keeps the configuration it started with, so that the traces, logs and metrics of the check also pass the new configuration (after review round 1); in `make test-chart` a container of the image with the arguments and the configuration the chart renders; both wait for `Everything is ready` and fail on any line that contains `deprecat`, because `otelcol validate` reports neither deprecation.

### Measured

A Collector 0.167.0 on a network of its own, sent one-span trace exports over OTLP/HTTP by one client, each as soon as the one before was answered, on a connection of its own unless the row says otherwise. "Without backend" is an endpoint that does not resolve, as without `obs`; "with backend" one that answers every export with 200.

| Configuration | Without backend | With backend |
|---|---|---|
| `batch` processor, queue of 100 (before) | 300 exports in 0.2 s, and 450 over 45 s, all answered 200; the processor logs `Sender failed` and drops a batch that finds the queue full | 300 exports in 0.2 s all 200, in 2 exports to the backend; 300 over 3.7 s in 20 |
| Exporter batching, queue of 100 requests | 100 exports answered 200, every later one 503 `sending queue is full`, whether 300 came in 0.2 s or over 15 s | Of 300 exports in 0.2 s, 100 answered 200 and 200 answered 503; 300 over 3.8 s all 200, in 19 exports to the backend |
| Exporter batching, queue of 1000 requests (chosen) | Of 1500 exports in 0.8 s, 1000 answered 200 and the rest 503 | 1500 exports in 0.8 s all 200; of 1500 exports in 0.2 s over one connection, 1000 answered 200 and 500 answered 503, in 1 export to the backend (after review round 1); 300 over 3.3 s in 16 exports to the backend |
| Exporter batching, queue of 100 000 items | 1500 exports in 0.8 s all 200 | 1500 exports in 0.8 s all 200 |
| `queue_batch` processor with its defaults, exporter queue of 100 | 300 exports all 200, in 5.9 s instead of 0.2 s | 300 exports all 200 in 5.9 s, in 30 exports to the backend; 300 sent 10 ms apart also took 5.9 s |

### Surprises

- The sending queue counts an export until the batch it went into is sent or given up, so the exports waiting for the flush of a batch take room in it: the exports beyond the size of the queue within one flush of 200 ms are answered 503 whatever the backend answers, beyond 100 with the queue of before and beyond 1000 with the queue chosen.
- The `batch` processor answered every export with success and dropped what it could not queue. The sending queue answers an export that finds it full with 503, so without `obs` the services see 503 once 1000 exports wait out their retries of 30 s. GM-23 saw 503 with the processor under the load of the isolation suite; at the rates above it answered none; GM-119 found the memory limiter behind it and turned off the retries in development (see [Collector without obs](#collector-without-obs)).
- `otelcol validate` passes a configuration with either deprecation without a word. Only the start logs them: the alias at `warn`, the processor at `info` (`Deprecated component`) and at `warn`.
- With its defaults the `queue_batch` processor took about 50 exports a second: its queue of 10 requests blocks the receiver while its single consumer waits for the flush of a batch.
- The `queue_batch` processor is in the contrib image of 0.167.0, although its README lists it in no distribution.

## Collector without obs

Verified on 2026-12-20 for `GM-119` with the Collector contrib 0.167.0 in the configuration of development and `open-telemetry/sdk` 1.19.0 in `web`, with only `core` running. `make test-obs` checks it with a second Collector of that configuration on a network without the backends of `obs`.

| Component | Version | Notes |
|---|---|---|
| OpenTelemetry Collector contrib | 0.167.0 | `retry_on_failure.enabled: false` drops a batch whose export failed at once and logs `Exporting failed. Dropping data.` at `error`, one line per batch. A backend whose container does not exist fails with `lookup <host> on 127.0.0.11:53: server misbehaving`, which the exporter takes for a retryable error. The sending queue answers an export that finds it full with 503 `sending queue is full`, and the memory limiter one that comes above its soft limit, 80 % of `limit_mib`, with 503 `data refused due to high memory usage` |
| open-telemetry/sdk | 1.19.0 | `PsrTransport` sends an export again after a network error or a 429, 502, 503 or 504, up to 3 times, after 50 to 100, 100 to 200 and 200 to 400 ms, within `OTEL_EXPORTER_OTLP_TIMEOUT`; the number and the delay are arguments of `PsrTransportFactory::create()`, not settings of the environment. An export that fails for good is logged on the channel `opentelemetry` at `error` (GM-138) |

Decided by the owner on 2026-12-20 for `GM-119`: the Collector of development does not retry a failed export, so that without `obs` it drops each batch at once, its queues never fill and it answers every export of the services, and while `obs` runs it loses the batches of a backend that restarts; the SDK keeps its retries; the Collector of a cell keeps its retries of 30 s, because its backends run with it, and only a longer outage of them fills its queues; `make test-obs` pins the behaviour in a step of its own with a second Collector of the same configuration on a network without the backends of `obs`, which leaves a running `obs` alone; the services of the isolation suite run with the SDK again. The implementing session chose: 3000 requests to `web` on one worker thread before the 200 measured ones, three times the exports a queue holds; the p95 of the measured requests at most 25 ms above the p95 without the SDK, since a retry of the SDK waits 50 ms at least; the step recreates its Collector and reads only its log of the run, and requires that the Collector logged `Dropping data`, so that it reached no backend, and neither `sending queue is full` nor `Refusing data`, and that `web` wrote no line on the channel `opentelemetry`; the isolation services depend on the Collector, as `identity` does.

### Measured

- The configuration of `GM-132`, with retries of 30 s, in the stack with only `core` running and `web` on one worker thread: 3000 sequential requests to `/login/failed` took 73.5 s. The median of each 250 stayed between 5.3 and 6.1 ms, but the p95 rose from 6 to 9 ms in the first 1000 to between 494 and 595 ms in four of the eight later windows. The Collector logged `sending queue is full` 70 times and `web` 81 lines `Export failure` with `Export retry limit exceeded`.
- Without retries, in the same stack: 5000 requests took 29.6 s, the median of each 500 between 5.3 and 6.6 ms and the p95 between 6.6 and 9.6 ms, without a refused export or an export failure; without the SDK, 1500 requests had a median of 3.1 ms and a p95 between 4.0 and 4.5 ms.
- `make test-isolation` with the SDK of its two services on and only `core` running: with the configuration of `GM-132` the Collector refused 70 exports with `sending queue is full` during the load, without retries none, while it dropped 101 batches; the checks of the suite passed with both.
- A Collector without retries and without a backend on a private network, sent trace exports of 30 spans and log exports of 5 records by 16 clients in four runs of 8000 exports, each in about 1 s, and then 20 000 exports of 10 spans and 3 records by 4 clients: every export answered 200, the Collector at 92 MiB.
- The configuration before `GM-132`, with the `batch` processor and an exporter queue of 100 batches, without a backend and with the same 16 clients: the first 8000 exports all answered 200, then 4164 of the next 8000 and every later one 503 `data refused due to high memory usage`, at 356 MiB.

### Surprises

- The 503 that `GM-23` saw under the load of the isolation suite came from the memory limiter, not from the queue: the batches waiting out their retries in the exporter queue of 100 batches held more than the soft limit of 160 MiB, and `Memory usage is above soft limit. Refusing data.` was logged at `warn`.
- A median does not show the refused exports. When the retries of a batch end, the queue frees the room of all the exports of the batch at once, so the requests alternate between windows that run unhindered and windows in which every failed export holds the worker for about 0.5 s of the SDK's retries.

## Metrics of request workers

Verified on 2026-12-22 for `GM-144` with `open-telemetry/sdk` 1.19.0 and `exporter-otlp` 1.7.0 in FrankenPHP 1.14.1 worker mode on PHP 8.6.0 ZTS, the Collector contrib 0.167.0 and VictoriaMetrics, vmalert and vmalert-tool 1.158.0. `TelemetryTest`, `DeltaMetricExporterTest` and `RecordedMetricsTest` of `platform-observability`, the unit tests `authz.yaml` and `deltas.yaml` of `docker/vmalert/tests`, `make test-obs` and `make test-chart` pin the behaviour.

| Component | Version | Notes |
|---|---|---|
| FrankenPHP | 1.14.1 | The threads of a worker share one process, so `host.name` and `process.pid` give them one series of each metric. `PHP_SAPI` is `frankenphp` in a request worker and `cli` in a console command |
| open-telemetry/sdk | 1.19.0 | The exporter chooses the temporality of an instrument (`AggregationTemporalitySelectorInterface`). `TemporalityPreference::delta()` makes counters and histograms deltas and leaves up-down counters cumulative. An export with nothing new recorded sends no request |
| OpenTelemetry Collector contrib | 0.167.0 | `delta_to_cumulative`, whose old name `deltatocumulative` is a deprecated alias with a warning at start, drops a delta that is older than the last of its series, so `transform` first gives each the time it passes and no start time. Exports that pass the two at the same time lose deltas, so `queue_batch` with `num_consumers: 1` comes before both. When its queue is full, it holds an export until there is room (`block_on_overflow: true`, its default) instead of answering 503. It looks once a minute for the series that got no delta for `max_stale` and forgets their sums. It passes cumulative metrics and gauges on unchanged |
| VictoriaMetrics | 1.158.0 | Keeps every sample of a series, also several of one millisecond, and answers those in no fixed order, so a sum that grew within one millisecond looks like a counter that restarted. `-dedup.minScrapeInterval=1ms` keeps the highest of them; a longer interval keeps one sample per interval, which is right for a sum and loses deltas. A delta histogram arrives as `_bucket`, `_count` and `_sum`, which `histogram_quantile()` reads |

Decided by the owner on 2026-12-22 for `GM-144`: a request worker exports deltas, and the relays, consumers and other processes stay cumulative; it exports at the end of every request that recorded something, with its spans and log records; two recording rules over `authz.checks`, the share of the memo and the rate of denials, without an alert until OpenFGA is in the chart (GM-108); the overhead is measured on `identity` with requests that check permissions, besides `web`, with the same bound of 25 ms at p95; and, after the VictoriaMetrics of the homelab cluster turned out to deduplicate at 60 s, the Collector adds the deltas up into one cumulative counter, in development and in the chart alike, so it holds state and runs as one instance, and the counters of `audit-replay` are read with `increase_pure()` as well. The implementing session chose: `DeltaMetricExporter`, chosen by the SAPI; the names `service:authz_checks_memo:ratio5m` and `service:authz_checks_denied:rate5m`; `max_stale: 90m` with a look-back of 95 minutes in the queries (110 minutes and 2 h before review round 1); `-dedup.minScrapeInterval=1ms` for the VictoriaMetrics of development; `strategy: Recreate` for the Collector of the chart, so that no two of them write to one series during a rollout; `make test-obs` also for a change of the authorization model, whose permissions it now asks for, and `make test-chart` for one of the Collector of development, whose processors it compares with those of the chart.

### Measured

| | |
|---|---|
| 1000 requests on 4 threads of one worker that share a series, each adding 1 | deltas: `sum_over_time()` 1000; cumulative counters: `increase_pure()` 94 203 and 93 705 |
| A VictoriaMetrics with `-dedup.minScrapeInterval` of 30 s and 60 s, sent deltas | 2 of 20 and 1 of 7200 deltas kept |
| `transform` and `delta_to_cumulative` without `queue_batch`, 8 requests at a time | 6737 to 6741 of 7200 counted |
| The configuration chosen, 9600 checks by two sources, 8 requests at a time | with `-dedup.minScrapeInterval` of 1 ms and of 60 s all 9600 counted; without it 673 267 |
| The end of a request on one worker thread | spans alone 1.3 to 1.8 ms at the median and 1.8 to 3.2 ms at p95; with metrics 3.1 to 4.0 ms and 4.4 to 6.4 ms; without a new metric as with spans alone (load average 3 to 8) |
| `make test-obs`, `GET /v1/tenants/{tenantId}/me/permissions` of `identity`, 7 checks on one worker thread | 7.7 to 7.8 ms at the median and 8.7 to 9.1 ms at p95 without the SDK, 13.3 to 13.6 ms and 15.5 to 17.9 ms with it, spans and logs included, in two runs (load average 3) |
| `make test-obs`, 1000 requests to `identity`, 8 at a time on 16 threads | exactly 1000 checks in one series; 19 of 200 with cumulative counters, 198 of 200 without `queue_batch` |
| `make test-obs` | 5 min 19 s on this machine from a stopped stack, 2 min 45 s on a running one |

### Surprises

- After a gap longer than the look-back, `increase()` and `increase_pure()` of the bare counter answer 0 and the whole sum, 504 for an increase of 1. `increase_pure(last_over_time(…[95m])[5m:15s])` answers 1, because `last_over_time()` carries the last sum over the gap.
- A sum that starts from zero again above its last value looks like an increase: 2, forgotten, then 5 count as 5 within one window instead of 7. `last_over_time(…[95m]) default 0` puts zeros into the gap and gives 7. Where no such counter exists, `default 0` answers a series without labels, so the rules leave it out: their window of 5 minutes misses that way only for a gap of up to about 10 minutes more than the look-back.
- The look-back has to be a little longer than `max_stale`. A shorter one counts a whole sum anew after a gap between the two, because the Collector continues a sum that the queries no longer see; the Collector also forgets a sum up to a minute late: with `max_stale: 5s` a series kept its sum over gaps of 12 s and started from zero after gaps of 62 s and 70 s. A longer one misses deltas after a gap between the two, because the queries still see a sum that the Collector forgot: with 110 minutes and 2 h, two dead letters replayed by hourly runs with an idle run between them counted as one. With 90 and 95 minutes, neither 1 h nor 2 h lies near that range.
- A Collector that restarts leaves no gap: a series whose new sum is not smaller than its last one, such as 1 and then 1, shows no increase, nor does one that is smaller by less than an eighth: VictoriaMetrics takes 9 and then 7 for a restart, but not 9 and then 8. It does not read the start time of a sum.
- `authz.checks` counts a permission that `GET /v1/tenants/{tenantId}/me/permissions` finds not held as `denied`, one per permission and request, so `service:authz_checks_denied:rate5m` follows the pages that members open and is no rate of refused requests.
- `docker stop` lets the worker export what it recorded; `docker kill` loses what the request in progress recorded.

## Logs

Verified on 2026-12-11 by `GM-77` with the lockfiles of `apps/web`, `apps/identity` and `templates/service`, on PHP 8.6.0 ZTS in FrankenPHP 1.14.1 worker mode, with the Collector, VictoriaLogs, VictoriaTraces and Grafana of *Observability*. `make test-obs` checks a login of `alice` from the standard output of both services to a log line in Grafana.

| Component | Version | Notes |
|---|---|---|
| monolog/monolog | 3.13.0 | The latest release; there is no Monolog 4 |
| symfony/monolog-bundle | 4.1.0 | With `symfony/monolog-bridge` 8.2.2. `PlatformObservabilityBundle` prepends its two handlers as `type: service` |
| open-telemetry/sdk | 1.19.0 | Its Logs SDK: `LoggerProvider`, the batch log record processor and the OTLP logs exporter of `exporter-otlp` 1.7.0 |
| open-telemetry/opentelemetry-logger-monolog | not used | 1.3.1 copies the raw context and the exception of a record into attributes, past any formatter; `OtlpHandler` of `platform-observability` emits the normalized and redacted record instead |
| victoriametrics-logs-datasource | 0.34.0 | The latest release in the Grafana catalog on 2026-12-11. 0.35.0 to 0.36.1 are on GitHub only, where `grafana cli plugins install … 0.36.1` fails with `versionNotFound` and `--pluginUrl` installs them; 0.34.0 links a log line to its trace as well |

Decided by the owner on 2026-12-11: every service and `web` write JSON lines to the standard output and send the same records over OTLP to the Collector, flushed with the spans after the response; `OTEL_LOGS_EXPORTER=none` turns the export off where a log shipper of the cluster collects the standard output instead, decided with the cell chart. The principal comes from a shared `PrincipalIdSource` that reads the security token, the tenant from a `TenantIdSource` that the tenant story replaces. The redaction covers credential keys at any depth, JWTs and `Bearer` or `Basic` credentials in any string, and the `code`, `state` and `*token` parameters of URLs; the first review round added the values of `Authorization`, `Cookie`, `Set-Cookie` and API key header lines in any string, the string form of a request or a response. `info` is the default level; kernel tests and `make test-obs` check the criteria.

### Measured

- In FrankenPHP worker mode with one worker thread, 200 sequential requests to `/login/failed`, which write one log line each, in three alternating runs: 1.02 to 1.21 ms at the median without the SDK, 2.10 to 2.25 ms with tracing and `OTEL_LOGS_EXPORTER=none`, 3.04 to 3.28 ms with both. The OTLP log export costs about 1 ms of the worker's time per request, a second POST to the Collector after the response; the browser does not wait for it.
- A log line can be found in VictoriaLogs by its trace id about a second after the flush.

### Surprises

- Grafana's provisioning replaces `${…}` in a data source file with an environment variable, so a derived field with `url: '${__value.raw}'` arrives with an empty URL and opens an empty trace query. Written as `$${__value.raw}` it links to the trace, in the plugin 0.34.0 as in 0.36.1: the plugin passes every field of a line but `_time` and `_msg` as its labels.
- VictoriaLogs takes every resource attribute of an OTLP record as a stream field, the host name, the operating system version and the process id included; `VL-Stream-Fields` on the exporter of the Collector names the stream fields. Its `/insert/opentelemetry/v1/logs` accepts protobuf only. `-opentelemetry.consistentPrefix` (since 1.55.0) is left off: it renames the fields, `service.name` to `resource.attribute.service.name`, which the link from a span to its logs filters by.
- FrankenPHP passes `error_log()`, which Symfony's default logger uses, to the logger of Caddy, which writes it to the standard error wrapped in its own JSON; `frankenphp_log()` does the same with context fields and exists in no plain PHP CLI. `php://stdout` is the standard output of the process, which nothing else writes to.
- Every worker thread's `php://stdout` is a duplicate of the one file description of the standard output, and `flock()` locks belong to the description, so a lock on it does not keep the threads apart. A pipe writes a line longer than 4 KiB (`PIPE_BUF`) in parts: in a test, four writers of 100 KB lines on one inherited pipe interleaved their lines. `JsonLinesHandler` locks a file in the temporary directory that each handler opens itself, a description of its own; with it, the lines stayed whole in that test and in 320 concurrent refused requests to `identity`, whose `Authenticator failed.` lines are about 7 KB. PHP cannot open `/proc/self/fd/1` instead: it resolves the link to `pipe:[…]`, which does not exist. The lock needs a writable temporary directory; without one the handler writes unlocked and says so once on the standard error, so a read-only root file system needs a writable `/tmp`.
- Symfony's security logs `Authenticator successful!` before it stores the new token, so that line names no principal yet; the next one does. Its context holds the token object, whose attributes carry the OIDC tokens at that moment; the normalizer writes the token as its string, and the key `token` is redacted anyway.
- A `type: service` handler of MonologBundle gets no PSR-3 placeholder processor; the bundle registers one for every channel, after the redaction, so that a placeholder takes the redacted value.
- `StreamHandler::close()` forgets a stream it was given; Doctrine's logging connection logs `Disconnecting` from its destructor at shutdown, after the handlers were closed, and the write failed with `Missing stream url`. `JsonLinesHandler` keeps a given stream open.
- The logging middleware of DBAL, active in debug mode, logs `Connecting with parameters` at info with the password masked; the key `password` is redacted as well.

## Tenancy

Verified on 2026-12-12 by `GM-12` with the lockfiles of `apps/web`, `apps/identity` and `templates/service`, on PHP 8.6.0. `RouteTenancyTest` of each app and of the template checks every route, and the tenancy probes of `web` and `identity` the context of a request.

| Component | Version | Notes |
|---|---|---|
| symfony/http-kernel | 8.2.2 | `services_resetter` empties the `kernel.reset` services when the next main request begins, not after the response |
| symfony/routing | 8.2.2 | The matched route reaches a listener as `_route` and `_route_params`, without its path; the request of a trailing-slash redirect carries the name of the route and the controller of the redirect, so the resolver reads the tenancy of a route by name from a table classified from the route collection |
| symfony/uid | 8.2.1 | `Ulid::isValid()` accepts lowercase and the nil ULID, `Requirement::ULID` only uppercase |
| api-platform/symfony | 5.0.13 | Registers routes of its own, also with the documentation off: `api_doc`, `api_genid`, `api_validation_errors` and one per error format of its `Error` and `ValidationException` resources |

Decided by the owner on 2026-12-12 for `GM-12`: the tenant context lives in a new package `platform-tenancy`, which `web`, the services and the template load, and it names the tenant of the log lines. The tenant is a ULID in both URLs, `/t/{tenant}/…` in `web` and `/v1/tenants/{tenantId}/…` in the APIs, and a malformed one is a 404, as a malformed ULID of any other resource is. The context is a `kernel.reset` service, and the resolver also resets and fills it on every main request; a Messenger middleware that enters the tenant of a consumed message comes with the first consumer. A PHPUnit test in each app classifies every route with the classifier that the resolver uses, and an unclassified route fails at runtime too. The implementing session chose to run the resolver after the firewall, at priority 7, so that a request without a login gets a 401 or the login before a 404 about its tenant; to accept only the canonical uppercase form of a ULID; to list the tenant-less routes of other bundles by name, or by API Platform resource class, with a reason in `tenant_less_routes` and `tenant_less_resources`, where `PlatformApiBundle` adds its own and those of API Platform; and to give the providers and processors of the template the tenant of the context.

### Surprises

- For a GET or HEAD request that differs from a route only by a trailing slash, the redirectable matcher returns the name of that route with `RedirectController::urlRedirectAction` as its `_controller`. The first resolver classified the request's controller and kept the result by route name, so one such request turned the route into a 500 for the life of the worker; the first review round found it, and the tenancy of a route now comes from the route as declared.
- `KernelBrowser::disableReboot()` keeps one kernel across the requests of a test, as a worker of FrankenPHP does, and the `services_resetter` runs between them, so a kernel test shows what a worker keeps from one request to the next.
- The routes of the error resources of API Platform are named after their formats, and one of them contains a word that `make neutrality` reserves for a provider, so `PlatformApiBundle` declares those resources tenant-less by class in `tenant_less_resources`, which also covers a format a later release adds. A new route of another kind fails `RouteTenancyTest` of every service until `PlatformApiBundle::TENANT_LESS_ROUTES` lists it.
- A Live Component re-renders on `/_live/{component}/{action}`, outside `/t/{tenant}`, so the Live Components of a tenant page need a route of their own under the prefix; `ux_live_component` is tenant-less until then.

## Persistence

Verified on 2026-12-12 by `GM-15` with the lockfiles of `packages/platform-persistence`, `apps/identity` and `templates/service`, on PHP 8.6.0 and PostgreSQL 19.0. The integration tests of `platform-persistence` check the tenant transaction against `platform_test`, and `TenantTransactionTest` of `identity` that of its requests against `identity_test`.

| Component | Version | Notes |
|---|---|---|
| doctrine/dbal | 4.6.0 | A nested `beginTransaction()` is a savepoint, so only the outermost BEGIN, COMMIT and ROLLBACK reach the driver connection, where a middleware sees one transaction per unit of work. The wrapper counts the level before the driver's BEGIN, so a BEGIN that fails leaves the level at 1 |
| doctrine/doctrine-bundle | 3.4.2 | A `doctrine.middleware` tag with `connection` applies to that connection only. Every Doctrine connection gets an autowiring alias `Connection $<name>Connection` and is reachable by name through the registry. `doctrine` (`kernel.reset`) clears an open entity manager and replaces a closed one |
| open-telemetry/opentelemetry-auto-doctrine | 0.5.1 | Hooks the methods of the `Driver`, `Driver\Connection` and `Driver\Statement` interfaces, so every middleware on the call stack records a span of its own, a parent method called through `parent::` included |
| PostgreSQL | 19.0 | After a transaction-local `set_config()` commits, `current_setting('app.tenant_id', true)` is `''`, not null, for the rest of the session. `SET TRANSACTION READ ONLY` is accepted after the SELECT of the settings. A write in a read-only transaction fails with SQLSTATE 25006. A failed statement aborts the transaction until `ROLLBACK TO SAVEPOINT`, and the COMMIT of an aborted transaction is a rollback without an error: `PDO::commit()` returns true |

Decided by the owner on 2026-12-12 for `GM-15`: the tenant transaction lives in a new package `platform-persistence`, which the services and the template load and `web` does not. The transaction of a request begins eagerly, at `kernel.request` after the tenant resolver, for every main request, tenant-less routes included, read-only for a safe method, and commits with the response; the health routes are listed without one. The guard is always on: the schema tools run without it by a list of command names with reasons, and every other command, consumer and test opens a transaction with `TenantTransaction`. The package offers the system connection and a compiler pass keeps it from request handlers; no app receives `DATABASE_SYSTEM_URL` until it has a cross-tenant job, and the package's tests reach `platform_system` through `PLATFORM_TEST_SYSTEM_DATABASE_URL` of the `qa` container. Following the decision of `GM-12` on message consumers, a consumed message and a Temporal activity get only the seam `TenantTransaction::run()` until the first of them exists. The implementing session chose: the RFC 4122 form of the ULID as the setting, which a ULID column of Doctrine holds and the `::uuid` of a policy reads, and `''` outside a tenant, made at every BEGIN so that no session-level value shows through; every `TransactionSetting` in one SELECT, the seam of a later setting such as the current user; `READ ONLY` for every safe method, not only GET; a commit with a nested transaction still open rolls back and fails; `/health/ready` without a request transaction, so that a database outage fails its check with a 503 instead of the request with a 500; the system connection outside Doctrine's registry and autowiring, so that neither `ManagerRegistry::getConnection()` nor a named `Connection` argument gives it; a compiler pass that follows every reference of a tagged request handler, lazy ones included, every service locator on the way and the eager references of other services, an argument of a controller action included, but not a service closure or tagged iterator further down, so that a handler that dispatches events does not reach the listeners of the event dispatcher; a transaction in which a statement failed outside a savepoint rolls back and fails at its commit; the guard under an id that no autowiring gives; handlers of buses other than `command.bus` and `query.bus` may use the system connection.

### Surprises

- The Doctrine instrumentation records a span per middleware: with the logging and debug middlewares of debug mode, one prepared query of `identity` was six spans before `platform-persistence` and would have been seven with a middleware that extends DBAL's abstract classes, whose `parent::` call is a span of its own. The middleware classes of `platform-persistence` implement the driver interfaces instead, so in production a statement is two nested spans, the middleware's and the driver's. `opentelemetry-auto-pdo` records one span per statement whatever the middlewares are.
- With one transaction per request, a failure that code catches outside a savepoint aborts all the request's writes, and the COMMIT at the response rolled them back while the client got a 2xx; the first review round found it. The middleware now marks the transaction aborted when a statement fails, clears the mark on a successful `ROLLBACK TO`, and fails the commit of an aborted transaction.
- The `services_resetter` runs before the second request of a worker, not before the first; a transaction left open before the first request makes it fail with `TransactionAlreadyOpen`. `RequestTransaction` also rolls back what a request left open at `kernel.terminate`, after the response was sent.
- The console's `Application::run()` leaves an exception handler behind in PHPUnit, which marks the test risky; the console test of `platform-persistence` dispatches `console.command` itself and runs the command with `CommandTester`.
- Composer applies the stability flag `dev-main` to the requirements of the root project only, so `platform-persistence`, which requires `platform-tenancy`, also requires `platform-observability`, which `platform-tenancy` requires.
- A session-level advisory lock outlives the rollback of the transaction that took it, so `ConcurrentProvisioningTest` of `identity`, which may no longer run a statement outside a transaction, releases it in a transaction of its own when it fails early.

## Tenant tables and status

Verified on 2026-12-13 by `GM-28` with the lockfiles of `packages/platform-tenancy`, `packages/platform-persistence`, `apps/identity`, `apps/web` and `templates/service`, on PHP 8.6.0 and PostgreSQL 19.0. `TenantRowLevelSecurityTest` of `identity` proves the policy of the `tenant` table as the `app` role, `TenantStatusTest` the status gate of its requests, and `RepositoryTenantRuleTest` of `platform-tenancy` the repository rule; `make test-new-service` checks the policy of the template's example table.

| Component | Version | Notes |
|---|---|---|
| PostgreSQL | 19.0 | A row that `WITH CHECK` refuses, inserted or updated, fails with SQLSTATE 42501 and `new row violates row-level security policy for table "tenant"`; an UPDATE or DELETE of a row that `USING` hides affects no row and raises no error. `NULLIF('', '')::uuid` and an unset setting are both null, so outside a tenant and in a session that never made the setting a tenant table shows no row |
| doctrine/orm | 3.8.0 | The order of a composite identifier is the declaration order of its `Id` properties, for promoted properties the order of the constructor's parameters; Rector promotes declared properties back, so the constructor of a tenant entity takes the tenant first. An association names its index and foreign key `IDX_` and `FK_` with a hash, and a migration written with the editors uses those names, which `make migrate-diff` prints, so that the next diff is empty |
| doctrine/dbal | 4.6.0 | The schema editors cannot express a CHECK constraint, so the check of the tenant status is SQL in the migration, as the policy is |
| PHPStan | 2.4.0 | `ExtendedMethodReflection::getOnlyVariant()` is internal outside PHPStan, so a rule reads `getVariants()` |

Decided by the owner on 2026-12-13 for `GM-28`: the tenant resolver learns the status through a port of `platform-tenancy`, `TenantStatuses`, which a gate asks after the request transaction began; `identity` answers from its own `tenant` table, `dev` and `test` default to a stub that takes every tenant for active, any other environment needs an alias, the template's prod configuration knows no tenant until a projection of the tenant lifecycle events exists, and `web`, which holds no tenant data, turns the gate off with a reason and leaves the status to the APIs. The `tenant` table is the first tenant table, under the standard policy, and `organization` is not tenant data; later tenant tables take `(tenant_id, id)` as key, composite foreign keys and unique constraints that start with `tenant_id`. Only `active` passes: an unknown tenant is a 404 `tenant-not-found`, `provisioning` a 409, `suspended` a 403 and `deleting` a 410, each a problem of its own type. A PHPStan rule of `platform-tenancy` checks the repositories, whose `#[CrossTenant]` and `#[TenantLess]` sit on the interfaces in `Domain`, so the allowlist of `Domain` takes the attribute namespace of `platform-tenancy`; `platform-tenancy` requires `platform-api` for the problems. The implementing session chose: the gate as a listener of its own at priority 5, because the source of `identity` reads the table in the transaction that `RequestTransaction` begins at 6, after the resolver at 7; the transitions `provisioning` to `active` or `deleting`, `active` to `suspended` or `deleting`, `suspended` to `active` or `deleting`, with `deleting` final and every other transition, a repeated one included, a 409 `tenant-status-transition-not-allowed`; one method per target status; the `tenant` row referencing its organization through an ORM association, so that the foreign key is part of the mapping; a CHECK constraint on the status; the grants of the default privileges, which a test reads for both roles; the first parameter of a repository method as `Ulid $tenantId` or an entity whose `tenantId()` returns a `Ulid`, the exemptions inherited from an interface or a parent, and `#[CrossTenant]` outside a repository an error.

### Surprises

- Composer applies `dev-main` to the requirements of the root project only, so `platform-persistence` requires `platform-api` too, now that `platform-tenancy` does, and names its path repository.
- PHPStan visits the body of a class, not the methods it inherits, and analyses a trait only within the classes that use it. The first repository rule read only the class body, so a repository that extended Doctrine's `ServiceEntityRepository` exposed `findAll()` and `findBy()` unreported, and a blank `#[CrossTenant]` reason on a trait method went unnoticed; the two review rounds found them. The rule now checks every public method of the class, and the reason of an inherited or trait method's attribute, on the class line.
- The tests of `identity` that requested a tenant-scoped probe with a random tenant now need a stored, active one; `StoredTenants` commits it in the tenant's own transaction, after resetting the context that the last request of a test with `disableReboot()` left resolved.

## Tenant schema guard

Verified on 2026-12-14 for `GM-49` with PostgreSQL 19.0, DBAL 4.6.0 and Doctrine Migrations 3.10.0. `make test-rls` uses the pinned images and role setup in a separate Compose project with the PostgreSQL data directory on tmpfs and no published port. It runs the migrations and the CLI of `platform-persistence` as each service's owner. `SERVICE_DATABASES` includes `notification`, a future service. A reservation without a Composer project or migrations has no schema to check.

The owner chose a reusable DBAL check, the documented comparisons and key order, separate checks of every partition and a dedicated CI job. The implementing session chose the service-local [exception file](../apps/identity/config/tenant-schema.json), a catalog query using [pg_attribute](https://www.postgresql.org/docs/19/catalog-pg-attribute.html) for column identity, and a negative Doctrine migration over the migrated `identity` database.

- PostgreSQL 19 renders `IS NOT DISTINCT FROM` as `NOT (… IS DISTINCT FROM …)` through `pg_get_expr` on [pg_policy](https://www.postgresql.org/docs/19/catalog-pg-policy.html). The guard compares the complete rendered expressions. A PostgreSQL upgrade that changes that rendering needs a check against both policy forms. An equivalent expression written differently can fail. The guard checks for one matching policy. The tests as the app role still cover the behaviour of all policies together.
- [pg_index](https://www.postgresql.org/docs/19/catalog-pg-index.html) covers unique constraints and standalone unique indexes. Only the first `indnkeyatts` positions are keys. An included column cannot scope uniqueness. The guard reads each foreign key's ordered column pairs from [pg_constraint](https://www.postgresql.org/docs/19/catalog-pg-constraint.html).
- `TenantSchemaGuardTest` covers partition parents, intermediate partitions and leaves, both policy expressions, keys, cross-table references and malformed exceptions on `platform_test`. The generated service runs the guard before the template test replaces its migration with a generated diff.
- Since `GM-135` a foreign key whose first column is not `tenant_id` is an optional reference: the guard reads its `confmatchtype` from `pg_constraint` and compares the CHECK of its first column through `pg_get_expr()`, as it compares the policies. Since PostgreSQL 18 a CHECK may be `NOT ENFORCED`, and one that is not enforced or not valid does not count. See [Optional references between tenant tables](#optional-references-between-tenant-tables).
- Since `GM-137` the guard refuses every foreign key of a tenant table whose `conenforced` or `convalidated` is false, whatever table it references, that of an optional reference included. See [Enforced foreign keys of tenant tables](#enforced-foreign-keys-of-tenant-tables).

## Tenant isolation

Verified on 2026-12-13 by `GM-23` on linux/amd64 with Docker Engine 29.10.1, with the lockfile of `apps/identity` on PHP 8.6.0 in FrankenPHP 1.14.1 worker mode and PostgreSQL 19.0. `make test-isolation` pins the behaviour: k6 sends the requests of two tenants at once to `identity` connected directly and through PgBouncer in transaction mode, checks every answer of its isolation probe, and requires each mutant of `tests/isolation/mutants.php` to fail a check.

| Component | Version | Notes |
|---|---|---|
| PgBouncer | 1.26.1 | Image `ghcr.io/cloudnative-pg/pgbouncer:1.26.1`, pinned by digest `sha256:9f648625e11f67f5171f1edd31648c7d02a1a4a5e1b8adf7d4a9db30dce8c22b`, the image of the CloudNativePG Pooler: Debian 13, user `pgbouncer`, with `pg_isready` and `psql`. `max_prepared_statements` is 200 by default since 1.24; protocol-level prepared statements in transaction mode exist since 1.21 |
| k6 | 2.4.0 | Image `grafana/k6:2.4.0`, pinned by digest `sha256:d41bb79cd8de5a7ad619b53570e3712633e8bff0937010a5c6c57a4747e7a276`. A failed threshold exits with 99; `handleSummary()` replaces the summary at the end and writes files |
| doctrine/dbal | 4.6.0 | The `pdo_pgsql` driver sets `Pdo\Pgsql::ATTR_DISABLE_PREPARES` unless the driver options set it to false, so a statement with parameters runs as an unnamed one and no named statement stays on the session. It runs `SET NAMES` right after connecting, outside a transaction and below the middleware; PgBouncer tracks `client_encoding` per client |
| pdo_pgsql | 8.6.0 | With named statements turned on, PHP prepares one per statement and closes it right after use, inside the transaction that ran it |
| symfony/runtime | 8.2.1 | The FrankenPHP runner ends the worker script after 500 requests (`worker_loop_max`, else `FRANKENPHP_LOOP_MAX`), and FrankenPHP starts it again with a new kernel |
| FrankenPHP | 1.14.1 | `max_execution_time` holds per request in worker mode: the fatal error ends the worker script, which closes its database connection, and FrankenPHP starts it again. `exit()` in a request ends the worker script as well; *Exit of a request worker* describes the answer |
| PostgreSQL | 19.0 | `current_setting()` in a policy is evaluated at execution, so a generic plan that a named statement reuses across clients and tenants, through PgBouncer's prepared statements, still sees the setting of its own transaction. A session-level setting stays on the server connection that PgBouncer hands to the next client |

Decided by the owner on 2026-12-13 for `GM-23`: PgBouncer runs only in the isolation suite, from the image of the CloudNativePG Pooler, and the services of the stack connect to PostgreSQL directly as before, so the connection contract does not change; k6 drives the load, so that later load tests can use it; the suite runs every mutant on every run, in CI too, and runs on every change but documentation. PgBouncer in transaction mode is supported. The prepared-statement setting is DBAL's default for `pdo_pgsql`, without named statements, behind a PgBouncer of 1.21 or later with `max_prepared_statements` at its default of 200 as a safety net; the suite fails when a session holds a named statement. The implementing session chose: the isolation probe in the tests of `identity`, loaded in the dev and test environments, against the `tenant` table of `GM-28`; `isolation-direct` with two worker threads and `isolation-pooled` with four, which share the two server connections of the pooler; two new active tenants per run, for `alice` and `bob`, stored as the `app` role in the development database and removed at the end, and their access tokens from the code flow of `web` at Authentik, taken again before every load because they last five minutes; 2000 requests per service from 8 virtual users each, 3 % of them dying mid-transaction in one of five ways and 10 % on the tenant-less probe; at least one switch of tenant per 20 requests on the workers and on the server connections, and through the pooler on the server connections between workers, so that a run that proves nothing fails; four mutants, the three the owner named and the reset of the entity manager, 400 requests each; a mutant as a copy of one file with one exact piece replaced, made in a container and mounted read-only over the original; `OTEL_SDK_DISABLED` for the two services, because the Collector refuses spans once its queue is full while `obs` is not running, until `GM-119`; a `var` in a tmpfs of their own for both, so that neither they nor their mutants share the kernel cache of `identity`.

### Measured

Locally, with the stack running, the whole target took 2 min 54 s: about 35 s for the clean load and 20 to 30 s per mutant, most of it the restart of the two services.

| | `isolation-direct` | `isolation-pooled` |
|---|---|---|
| Checks of one clean run of 2000 requests | 19,438, none failed | 19,839, none failed |
| Requests whose worker served the other tenant before | 855 | 906 |
| Requests whose database session served the other tenant before | 850 | 916 |
| Requests whose database session served another worker before | | 1,682 |

The pooled path passed the same load with each combination of DBAL's default or named statements and `max_prepared_statements` of 0 or 200. With named statements and 200, PgBouncer kept seven statements prepared on a server connection across its clients, and PostgreSQL ran them with generic plans after their fifth execution.

### Surprises

- DBAL 4.6 turns off the named statements of `pdo_pgsql` unless told otherwise, so the question whether PgBouncer copes with them did not arise for the code as it is.
- Named statements worked through PgBouncer even with `max_prepared_statements = 0`, because the guard of `platform-persistence` runs every statement in a transaction and PHP closes each one inside it, on the same server connection. A statement kept beyond its transaction would not survive that.
- Only a tenant-less request showed the mutant that never resets the tenant context and lets a request enter over the tenant before it: a tenant-scoped request sets its own tenant over the stale one.
- Without the reset of the entity manager, `find()` of the other tenant's identifier returned its entity from the identity map of an earlier request, without a query, which row-level security would have refused.
- Containers that mount the same app share its `var/cache`. In debug mode a kernel rebuilds its container when a resource is newer than the cache, so a configuration file mounted over the original in one container rebuilt the cache that `identity` used, and the original, older again, did not rebuild it back: a configuration of an experiment stayed in force for the next run, which the check of the named statements caught. The two services of the suite keep `var` in a tmpfs of their own.
- A service that `extends` one of another Compose file keeps its labels, so `isolation-direct` and `isolation-pooled` replace them with `!override`, or they would take over the Traefik routers of `identity`.
- The Collector of the stack answers 503 once its queue is full while the `obs` profile is not running, and every traced request then waits for the exporter's retries. GM-119 found the memory limiter behind it, turned off the retries of the Collector in development and the SDK of the two services on again (see [Collector without obs](#collector-without-obs)).

## Exit of a request worker

Verified on 2026-12-24 by `GM-118` on linux/amd64 with FrankenPHP 1.14.1, PHP 8.6.0 ZTS and Symfony 8.2.1. `WorkerExitTest` of `platform-observability` pins the behaviour against a FrankenPHP worker, the fixture `worker-exit` of `make test-qa` the PHPStan rule, and `make test-isolation` the 500 and the rollback of `identity`.

- `exit()` in a request ends the worker script. By itself FrankenPHP answers 200 with what was printed so far, usually nothing, and starts the script again; it has no setting for it. It logs a warning for an exit status other than 0 and nothing above `debug` for 0.
- The shutdown functions of the worker script run inside the request that ended it, before the output buffers are flushed, and may still set its status and headers. They also run when the script ends between two requests, as after the 500 requests of the runner, so `WorkerExit` keeps whether a request is being answered.
- With `output_buffering = 4096`, the value of both `php.ini` files of the images, up to 4 KiB of printed text is still unsent then and is dropped. Once the headers are sent, nothing in PHP changes the status: the client gets the 200 with a cut body, and only the log shows the exit.
- An exception that leaves the callback of a request, such as one of a streamed answer, does not end the worker, but PHP keeps it as `error_get_last()`, of the type `E_ERROR`, for the later requests. `WorkerExit` clears it at the start of each request, or it would take their exit for that error.
- `Response::send()` writes a status line, after which `http_response_code()` only warns; the response code of a `header()` call replaces it.
- An exit before the kernel booted, in the first request of a worker script, gets the plain 500 page of Symfony's error handler.
- An exit in `kernel.terminate` comes after the answer is complete, so `WorkerExit` leaves it alone; only the warning of FrankenPHP shows one with a status other than 0.
- `dd()` sets the status 500 before it prints, so its dump stays the answer.
- `exit(...)` is a first-class callable since PHP 8.4. The rule does not see the name of a function in a string, such as `call_user_func('exit')`.

Decided by the owner on 2026-12-24 for `GM-118`: both a PHPStan rule against `exit` and `die` and a 500 for a request that ends its worker, because the rule does not see the code of a dependency and the 500 does not reach an answer whose headers were sent. The implementing session chose: the exception handler of Symfony as the way to the answer, as for a fatal error, so that an API answers its problem and `web` its error page; `platform-observability` as the place, because every application loads it before its kernel and it already hooks `Kernel::handle()` and `Kernel::terminate()`; `dd()` in the rule.

## Worker state and Doctrine results

For `GM-117` the owner chose a shared PHPStan rule, source-based service detection, a class attribute for exceptions and a ban on local statics without that exception. The marker lives in the analysis tool so no application or shared package needs a new dependency. The owner chose to refuse result caching on the tenant connection. Even a key with a tenant field would need to distinguish principals for membership queries outside a tenant.

| Component | Behaviour pinned by tests |
|---|---|
| PHPStan 2.4.0 | `ClassPropertiesNode` reports writes in the class and its traits, including array offsets, increments and `??=`. The scope identifies writes through an alias of `$this`. A separate rule sees method-local `static` declarations even in a readonly service. `make test-qa` exercises both rules in `tests/qa/fixtures/worker-state`. |
| DBAL 4.6.0 and ORM 3.8.0 | A DBAL query builder and an ORM SELECT with a result cache profile both reach `Connection::executeCacheQuery()`. A hit there would return rows before any driver middleware or PostgreSQL policy runs. `TenantConnection` refuses that call even with a pool supplied per query. `TenantRowLevelSecurityTest` uses one query and pool across two tenants and a tenant-less transaction. |
| DoctrineBundle 3.4.2 | The connection factory merges URL options over the compiled options. `TenantConnectionPass` installs the wrapper only on the configured tenant connection, rejects a competing wrapper or a configured DBAL result cache and checks the actual wrapper after creation. |

The owner also approved setting the owner of the two isolation services' `var` tmpfs mounts to `HOST_UID` and `HOST_GID`. On this host Docker mounted each as root with mode 0755. The non-root workers could not create `var/cache/dev` and failed the health check before k6 ran. With explicit ownership both workers created their own cache.

The service selection follows the app and template resource exclusions and covers named classes throughout package `src`, including helpers. It does not evaluate the compiled container, inspect writes inside a referenced object or verify the body of `reset()`. The existing worker suite still exercises real resets and its deliberate failures. The result guard covers results requested through the DBAL connection. ORM hydration and second-level caches are separate mechanisms and must stay off for tenant data. Metadata and DQL compilation caches remain available.

## Organizations, sign-up and idempotency keys

Verified on 2026-12-13 by `GM-31` with the lockfiles of `apps/identity` and `packages/platform-api`, on PHP 8.6.0 and PostgreSQL 19.0. The API tests of the `Tenancy` module of `identity`, `ConcurrentSignUpTest` and `ConcurrentIdempotencyKeyTest`, ten callers each in processes of their own, `TenantRowLevelSecurityTest`, `IdempotencyKeyRowLevelSecurityTest`, `OpenApiContractTest`, and `IdempotencyKeysTest` of `platform-api` pin the behaviour.

| Component | Version | Notes |
|---|---|---|
| api-platform/symfony | 5.0.13 | `api:openapi:export` works with `enable_docs: false` and writes OpenAPI 3.2.0, pretty-printed and without a final newline. An operation without a name has the operation id `api_<path>_<method>`, one with a name that name. `defaults` of an operation become defaults of its route, and a `HeaderParameter` in `parameters` documents a header |
| doctrine/doctrine-bundle | 3.4.2 | `doctrine:schema:drop --full-database` respects `schema_filter`, so a table the filter leaves out survives the rebuild of a test database |
| doctrine/dbal | 4.6.0 | The schema editors express neither a `UNIQUE NULLS NOT DISTINCT` constraint nor a default that is an expression, so both are SQL in the migration. `Table::edit()` copies a table into an editor, and the comparator of the schema manager turns the change into `ALTER TABLE` |
| PostgreSQL | 19.0 | Permissive policies of one table are combined with OR, also a `FOR INSERT` policy with one `FOR ALL`. An INSERT without `RETURNING` needs no policy that shows the new row. An INSERT whose unique key an open transaction already inserted waits for it, and fails with a unique violation after its commit or goes on after its rollback |
| symfony/clock | 8.2.0 | No 8.2.1 exists; `platform-api` requires `^8.2` for its tests |
| authentik | 2026.11.0 | The built-in scope mapping `email` sets `email_verified` to `False` for every user, so the test users of the blueprints cannot sign up until a scope mapping of our own asserts it |

Decided by the owner on 2026-12-13 for `GM-31`: the idempotency keys are the core of `GM-48`, in `platform-api`: bound to the principal, with a fingerprint of the request and the recorded answer, in a table of the service written in the request transaction, 24 hours, opt-in per route, for the two creating endpoints of `identity` now. The OpenAPI document of an app is exported to `contracts/openapi` by `make openapi` and compared by a test of the app, which `make test` and so CI run. Self sign-up is the tenant-less `POST /v1/me/sign-up`, which `web` calls after a login; the login hook stays as it was, so a user whose email is not verified can still sign in. A new tenant is active at once until the provisioning workflow exists, and the `tenant` table gets an INSERT-only policy for rows inserted outside any tenant; the request that creates a tenant cannot read it back. `SELF_SIGNUP` is a setting of the cell in the root `.env`, `true` in development. After the first review round the owner kept the table of the idempotency keys as one table and the one exception to the rule of tenant tables: `tenant_id` null outside any tenant, a policy with `IS NOT DISTINCT FROM` and a surrogate primary key `id`; a key of a principal could later show only to that principal through the current-user setting of `GM-38`. The implementing session chose: `CreateOrganizationCommand` and `SignUpCommand` without a permission, because the sign-up policy of the cell decides, and `CreateTenantCommand` with `can_create_tenant` on the organization; `email_verified` only as the JSON `true` and with an `email` claim, so that a sign-up always has a name; the personal organization marked by `personal_principal_id`, unique, and stored in a savepoint, so that concurrent sign-ups leave one; personal organization and tenant named after `name`, else `preferred_username`, else `email`; the key, its fingerprint over method, path, query and body, `Content-Type`, `Content-Location` and `Location` as the recorded headers, `Idempotency-Replayed: true` on a replay, a 400 for a key that is not 1 to 255 visible ASCII characters; the tenant of a key as the default of its column, so that `platform-api` needs no tenancy; `symfony/security-core` and `psr/clock` as requirements of `platform-api`, already in every lockfile.

### Surprises

- A personal organization that a concurrent sign-up inserted first stops the next insert of the same principal until that sign-up commits. The repository inserts it in a savepoint, as the login hook inserts the user record, and the loser answers the winner's organization.
- The table of the idempotency keys is not mapped by an entity, so `make migrate-diff` would drop it; `schema_filter` leaves it out in `dev` only, because the test bootstrap drops the full database before it migrates and kept the table with the filter set in every environment.

## Keys on every POST and versions on every PATCH

Verified on 2026-12-23 by `GM-48` with api-platform 5.0.13, Doctrine DBAL 4.6.0 and PostgreSQL 19.0. `IdempotencyKeysTest` and `ConditionalRequestsTest` of `platform-api`, `ConcurrentChangeTest`, `ConcurrentIdempotencyKeyTest` and the API tests of `identity`, and `WriteRoutesTest` of `identity`, `audit` and the template pin the behaviour. [Repeated and concurrent writes](conventions/writes.md) describes it.

The owner decided on 2026-12-23 for GM-48:

- the key is required on every POST, over a key that is only accepted;
- a request whose key another one holds waits for its answer, at most 3 s, and is a 409 after that, over a 409 at once and over a wait without an end;
- the invitations take a key, and closing one erases its address from the recorded answers, over keeping it for the day, encrypting the answers and an exemption;
- the login hook, the sign-up, the bootstrap token and the preview and the acceptance of an invitation are exempt, each with a reason;
- an hourly command in a container or CronJob of its own purges the keys, over the outbox relay and over the requests themselves, which see their own tenant only; the retention stays 24 hours;
- the `ETag` counts what the PATCH changes: a version and a GET for the tenant, a counter of its own for the name and the description of a group, and the version of a role;
- after a 412 the form keeps the entered values beside the saved ones, and sending it again replaces them;
- `PUT` and `DELETE` take neither header.

The implementing session chose: both guards on every route without a declaration, so that a forgotten one is refused and not open; the exemptions by route name in the configuration, as those of the request transaction and the tenancy; the principal of `CurrentPrincipal`, with its kind, as the owner of a key, since the template authenticates no request, so `platform-api` no longer requires `symfony/security-core`; `If-Match: *` as missing, and a list or a weak tag as stale; the id of the answer's JSON object as the resource it is about; the `ETag` of an invitation too, although nothing patches one; and the names of the problem types.

### Surprises

- Caddy appends the encoding to the `ETag` of an answer it compresses, from 512 bytes on with `encode` of the base image: `"1"` becomes `"1-gzip"`, `"1-br"` or `"1-zstd"`. A kernel test never sees it; `ConcurrentEditTest` of `tests/e2e` edits a group whose answer is compressed.
- API Platform sets an `ETag` of its own on every GET, a hash of the body, unless `defaults.cache_headers.etag` is `false`. It would never match a version.
- A private property of a resource whose class has a method of the same name is in the schema of the OpenAPI document, though not in the answer, until `#[ApiProperty(readable: false, writable: false)]` hides it.
- `ContainerBuilder::hasExtension()` is false for every other bundle inside `loadExtension()`, which gets a container of its own; it answers in `prependExtension()` only.
- `lock_timeout` bounds the wait of an INSERT for the transaction that inserted the same unique key. PostgreSQL answers SQLSTATE 55P03, for which DBAL 4.6.0 has no exception class of its own. `set_config('lock_timeout', …, true)` inside a savepoint is undone when the savepoint is rolled back, and stays when it is released.
- `SELECT … FOR UPDATE` of one row queues its waiters on the lock of the tuple, which `pg_locks` shows as `tuple` for all but the first. A race test that counts the waiters locks the table instead.

## Problem responses in the OpenAPI documents

Verified on 2026-12-23 by `GM-120` with the lockfiles of `apps/identity`, `apps/audit` and `packages/platform-api`: API Platform 5.0.13 and Symfony 8.2.1, on PHP 8.6.0. `SharedProblemsTest` of `identity`, `DeclaredProblemsTest` of each service and the unit tests of `platform-api` pin the behaviour; [Problem responses](conventions/problem-responses.md) describes it.

Decided by the owner on 2026-12-23 for GM-120:

- an operation lists the problems of its module, and everything shared is derived, over an attribute on the message and over lists written in full;
- one schema per problem type, over one shared schema with the types as a list or in prose;
- the tests check the shared problems and every problem that a test provokes, over the shared ones only and over an analysis of what the code throws;
- the 503 where the code answers it on purpose and one `default` response for any other failure, over a 500 on every operation and over no 5xx.

The implementing session chose: the extra property `problems`, because the argument `errors` of an operation takes only exceptions of API Platform, which the domain may not use; the messages of an operation from the imports of its provider and processor; a shared response for a status with one problem, which keeps the document of `identity` at about 300 KB; the declaration of what a request can reach, so not of `not-a-user`, since no request carries a service, nor of `event-too-large` and `role-of-another-tenant`, which no endpoint of today can provoke.

### Surprises

- The kernel ignores an exception that a listener of `kernel.response` throws while it answers another exception, and sends the first answer. A check of a problem response throws at `kernel.terminate`, which the kernel browser reaches after every request.
- API Platform documents a 400 and a 422 for every POST, PUT and PATCH, a 404 for every other operation, and `application/json` as a second format of each, whatever the operation answers. The argument `errors` turns them off for one operation; `defaults` takes no `errors`.
- API Platform answers a body with a field of the wrong type with a 400, not with violations, and an `Accept` it does not know with a 406 before anything else of the operation runs.
- `type()`, `title()` and `status()` of a `ProblemException` are read from an instance without its constructor (`newInstanceWithoutConstructor()`), so they may not depend on a property.

## Memberships and the tenants of a user

Verified on 2026-12-13 by `GM-38` with the lockfiles of `apps/identity` and `packages/platform-persistence`, on PHP 8.6.0 and PostgreSQL 19.0. `MembershipRowLevelSecurityTest`, `TenantRowLevelSecurityTest`, the API tests of `GET /v1/me/tenants`, of the creation of tenants and of the sign-up, `OpenApiContractTest`, `RequestTransactionTest` of `platform-persistence` and `make test-isolation` pin the behaviour.

| Component | Version | Notes |
|---|---|---|
| PostgreSQL | 19.0 | A policy whose expression reads another table depends on that table: `DROP TABLE` of it fails with SQLSTATE 2BP01 while the policy exists, so `doctrine:schema:drop --full-database`, which knows no policies, cannot drop it. A subquery inside a policy runs under the policies of the table it reads. A foreign key check bypasses row-level security, so a membership may reference a tenant row that its transaction cannot see |
| doctrine/orm | 3.8.0 | An association that is part of the identifier (`#[ORM\Id]` on a `ManyToOne`) orders the inserts of one flush after its target, and its join column must not set `nullable`, which is deprecated there. `orderBy()` takes PHP 8.6's `SortDirection`; a string is deprecated. The schema of the mapping adds an index on such a join column even when the primary key starts with it |
| doctrine/migrations | 3.10.0 | `doctrine_migrations.services` replaces the `SchemaProvider` that `migrations:diff` compares the database with; `OrmSchemaProvider` is internal, so `MigrationSchema` builds the schema with `SchemaTool` itself and adds the foreign keys between modules with `Schema::edit()` |
| api-platform/symfony | 5.0.13 | Without `phpstan/phpdoc-parser` or `phpdocumentor/reflection-docblock` the property info of `identity` cannot read `list<…>`, so an array of objects is exported as `items: {}`; `#[ApiProperty(schema: …)]` declares it. A `QueryParameter` without a filter is documented and its value read from the operation's parameters in the provider |

Decided by the owner on 2026-12-13 for `GM-38`: the current user is `app.principal_id`, a `TransactionSetting` of `platform-persistence`, set in every transaction to the principal id of the authenticated user, `''` without one, and the user branches of the policies apply only while `app.tenant_id` is empty, so the policy itself keeps them out of a tenant; the owner membership is written outside any tenant through an INSERT-only policy that admits only the acting principal's own `owner` membership; `membership.user_id` references `app_user`, so creating a tenant or signing up before the login hook is a 404 `user-not-found`, and the role is a text column with a CHECK, only `owner` for now; the principal branch of the idempotency keys is left to `GM-48`. The implementing session chose: `Membership` in the `Tenancy` module, keyed by `(tenant_id, id)` through its association with `Tenant`, unique `(tenant_id, user_id)`; the policies `principal_access` on `membership` and `tenant`, `FOR SELECT`, and `membership_creation`; `PrincipalIdSetting` reading the `PrincipalIdSource` of `platform-observability`, the source of the principal of the log lines; `GET /v1/me/tenants` in the list shape of `GM-92`, 50 tenants per page in the order of their ids, the cursor base64url of `a` or `b` and the ULID, a 400 `cursor-invalid` for any other; the user record checked through `GetCurrentUserQuery` of the `User` module; the test bootstraps of `identity` and the template drop the policies of `public` before the schema; a fifth mutant of `make test-isolation`, `memoized-principal-setting`. Tenants created before this change have no member, and nothing fills one in, because no cell runs in production yet: in a development database they are missing from `GET /v1/me/tenants`, and a principal whose sign-up created one gets no other, until `make reset`.

## First cell operator

Verified on 2026-12-14 for GM-34 in `identity` with PHP 8.6.0, PostgreSQL 19.0 and Valkey 9.2.2. See [the runbook](runbooks/cell-bootstrap.md) and `BootstrapApiTest`.

| Component | Version | Finding |
|---|---|---|
| symfony/rate-limiter | 8.2.1 | Its interfaces only: the windows are counted by [platform-rate-limit](#rate-limits). |
| api-platform/symfony | 5.0.13 | With a POST-only resource and no output, marking the input property unreadable omitted it from the exported schema. The explicit writeOnly schema keeps it in the request contract. |

The owner chose to preserve a configured namespace, generate one only on an empty cell, expire tokens after 24 hours, require explicit reissue after expiry, and keep the local audit append-only for the application and system roles. The authenticated principal needs a login record. Creating an organization still needs a verified email. The operator bypasses only the invite-only restriction on that operation. The owner chose five attempts per minute per user, a shared Valkey counter, rejection on store failure, and no response replay on redemption as an exception to ADR-018.

The implementation uses a singleton row with a unique, checked flag. A row lock serializes redemption and reissue. The expiry check runs after taking the lock. The command generates 32 random bytes, sends only their hex representation's SHA-256 digest over the bus and prints the clear value once after commit. The operator is a foreign key to `app_user`. The two cell-wide tables have no tenant column. Audit delivery belongs to GM-5, shared rate limiting to GM-69 and authorization integration to GM-7.

## Audit log

Verified on 2026-12-15 for `GM-73` with the lockfile of `apps/audit`, which `make new-service` copied from the template (ORM 3.8.0, DBAL 4.6.0, Doctrine Migrations 3.10.0), on PHP 8.6.0 and PostgreSQL 19.0. `AuditEntryTableTest` of `audit` and `make test-rls` pin the behaviour.

| Component | Version | Notes |
|---|---|---|
| PostgreSQL | 19.0 | A partition created with `PARTITION OF` takes the indexes and unique constraints of its parent, but neither its row-level security nor its policies or grants; it gets the default privileges of its owner instead. A statement that names the parent is checked against the grants and policies of the parent, one that names a partition against those of the partition. With forced row-level security and no policy, a partition shows no row and takes none. `CREATE TABLE … PARTITION OF` holds an `ACCESS EXCLUSIVE` lock on the parent until its transaction ends, so reads and inserts of `audit_entry` wait for it; `SHARE UPDATE EXCLUSIVE` conflicts with itself and not with them. A row whose partition key has no partition fails with SQLSTATE 23514. The primary key and every unique index of a partitioned table must contain the partition key. `TRUNCATE` is a privilege of its own, which row-level security does not limit |
| doctrine/dbal | 4.6.0 | The schema editors know no partitioning, so the migration appends `PARTITION BY RANGE (occurred_at)` to the `CREATE TABLE` that `getCreateTableSQL()` returns first; `CREATE INDEX` on the parent makes a partitioned index. `datetimetz_immutable` is `TIMESTAMP(0) WITH TIME ZONE`, which rounds to the second, so 23:59:59.5 on the last day of a month lands in the partition of the next month; the `time` that `OutboxEmitter` writes has no fraction. The schema manager leaves partitions out of the introspected schema, and `dropSchemaObjects()` drops the parent and with it its partitions |
| doctrine/orm | 3.8.0 | `doctrine:schema:drop --full-database` drops nothing when no entity is mapped ("No Metadata Classes to process"), so the test bootstrap of `audit`, which maps none, drops the schema with the schema manager of DBAL |

Decided by the owner on 2026-12-15 for `GM-73`: `audit_entry` holds the entries of a tenant only, under the standard rule of tenant tables, and a fact of the cell has no entry until a later story adds a log of the cell; `audit_app` and `audit_system` keep only `SELECT` and `INSERT` on the table and every partition, as on `bootstrap_audit`; the partition of a month comes from a `SECURITY DEFINER` function of `audit_owner`, which the migration calls and the partition job can call, and which no other role may execute until that job decides; no DEFAULT partition, so an entry of a month without its partition is refused. The implementing session chose: the column names and types, the actor and `on_behalf_of` in the text form of a principal that the envelope uses, `resource_id` as a UUID, the form of the subject of an event, `trace_id` as 32 hex characters; the key `(tenant_id, id, occurred_at)`, the unique `(tenant_id, source_event_id, occurred_at)` and the indexes `(tenant_id, occurred_at, id)`, `(tenant_id, actor, occurred_at)` and `(tenant_id, resource_type, resource_id, occurred_at)`; months in UTC, the partitions named `audit_entry_<YYYY>_<MM>`; `audit_entry_create_partition(date)` with a fixed `search_path` and time zone, which returns the name of the partition, returns an existing one as it is, refuses a table of its name that is no partition and lets a concurrent call wait on a `SHARE UPDATE EXCLUSIVE` lock of the parent; removing the `Example` module and its table, and pointing the tracing and logging tests of the template at its outbox probe.

## Audit events

Verified on 2026-12-15 for `GM-76` with ORM 3.8.0, DBAL 4.6.0, DoctrineBundle 3.4.2, Symfony Messenger 8.2.1, Deptrac 4.7.3 and PHPStan of `tools/phpstan`, on PHP 8.6.0 and PostgreSQL 19.0. `AuditListenerTest` of `platform-audit` and `AuditedTenancyTest` of `identity` pin the behaviour; [Audit of data changes](conventions/audit.md) is the guide.

| Component | Version | Notes |
|---|---|---|
| doctrine/orm | 3.8.0 | `UnitOfWork::commit()` dispatches `onFlush` before the flush begins its transaction and `postFlush` after it committed it; a flush without changes dispatches both too. The change sets, the scheduled insertions and deletions and the data an entity was loaded with are readable in `onFlush` only, so `AuditListener` reads them there and records them in `postFlush`, once the rows are written: a flush that fails records nothing, also when a caller catches its failure inside an open transaction. An exception of `postFlush` leaves the unit of work uncleaned and propagates from `flush()` |
| symfony/messenger, symfony/doctrine-bridge | 8.2.1 | The middleware `doctrine_transaction` flushes the entity manager after the middleware behind it returned, so after `CommandScope` has closed the scope of the command; a listener of that flush has no command principal. `FlushInCommand` is tagged `messenger.middleware` with `after:` the class of `CommandScope`, which `MessengerPass` matches by service id and by class, so it runs inside it |
| deptrac/deptrac | 4.7.3 | A string literal that names a class counts as a dependency on it, so the PHPStan rule of `platform-audit` spells the name of the attribute `Doctrine\ORM\Mapping\Entity` in two parts: a package may not depend on the attributes that declare an entity |

Decided by the owner on 2026-12-15 for `GM-76`: the Domain layer may use `GardenManager\Platform\Audit\Attribute`, so an entity carries its audit marks; `platform-audit` adds `FlushInCommand` to `command.bus` right after `CommandScope`; `Organization`, `User`, `CellBootstrap` and `BootstrapAudit` of `identity` are not audited, since the audit log holds the entries of a tenant only, and `bootstrap_audit` stays; the name of a tenant is masked. The implementing session chose: the type `audit.data.changed.v1`, of four parts as every type, so its source is `urn:gm:audit`; every audit event an aggregate of its own, version 1, because the outbox refuses a second event of one version of an aggregate, which the facts of `identity.events.v1` already take for a tenant and a membership; the data `action`, `resourceType` of the form `<service>.<resource>`, `resourceId` in the RFC 4122 form, `before` and `after` as objects, `{}` when empty; the forms of the values; `"[masked]"` for a masked value other than null; the identifier and the tenant out of `before` and `after`; the `updatedAt` of a tenant excluded, as the `time` of the event holds it; a field whose name contains `mail` refused unless masked or excluded, by the PHPStan rule and by `AuditEmitter`; an event longer than `max_event_bytes` failing its command, as any event does; the test-only `audit.sample.recorded.v1` kept beside it.

## Audit consumer

Verified on 2026-12-15 for `GM-78` with ext-rdkafka 6.0.5 and librdkafka 2.8.0 against Apache Kafka 4.3.2, PostgreSQL 19.0, the Collector 0.167.0 and VictoriaMetrics 1.158.0, with DBAL 4.6.0, ORM 3.8.0 and Doctrine Migrations 3.10.0, on PHP 8.6.0. `make test-audit-consumer`, `DataChangedHandlerTest` and `DataChangedContractTest` of `audit` pin the behaviour; [Audit of data changes](conventions/audit.md) is the guide.

| Component | Version | Notes |
|---|---|---|
| doctrine/dbal | 4.6.0 | The exception converter of PostgreSQL turns SQLSTATE 08006, a connection that cannot be made, as when the host of the database does not resolve, into `ConnectionException`, and a message with `terminating connection` or `server closed the connection` into `ConnectionLost`, a subclass, after which the connection closes itself and connects again on the next statement. Both are transient for the consumer, so a stopped database holds the offsets until it is back. SQLSTATE 42P01 of a missing table is `TableNotFoundException`, which is not, so a consumer that started before its migrations would dead-letter its events |
| doctrine/migrations | 3.10.0 | `doctrine:migrations:up-to-date` fails while a migration is not applied or the table of the versions is missing, and passes for the `app` role, which may only read that table, once they are applied |
| PHP | 8.6.0 | `new DateTimeImmutable()` reads every form of RFC 3339 that the envelope allows, `t` and `z` in lowercase and fractions included |

Decided by the owner on 2026-12-15 for `GM-78`: an event handler that changes data translates its event into a command on `command.bus`, with the principal of its own service, as a processor translates a request; `audit.data.changed.v1` requires `time`, changed in place with the catalog raised from 0.1.0 to 0.2.0, so an audit event without one is a dead letter of the schema; `make test-audit-consumer` runs in a private Compose project with a CI job; the container of a consumer waits until `doctrine:migrations:up-to-date` passes before it runs `events:consume`. The implementing session chose: the group `audit.entries` and `audit-consumer` in `events`, as the relay; `ConsumedEvent::$time`; `AuditEntry` as an ORM entity, `#[NotAudited]`, identified by `(tenant_id, id)` while the primary key of the table also holds `occurred_at` for its partitions, with the `schema_filter` of `dev` still leaving `audit_entry` out; a new ULID as the id of an entry, the event id as `source_event_id`, the trace id from `traceparent`, none for an empty side of `before` or `after`; no special path for SQLSTATE 23514 or 23505, which fail the attempts and are dead-lettered, until GM-126 absorbed the 23505 of an entry that exists; `consumer.processed` with the outcome `handled` of the group as the count of the recorded entries, without an instrument of its own.

Verified on 2026-12-17 for `GM-126` with the lockfiles of `apps/audit` and `packages/platform-messaging` (DBAL 4.6.0, ORM 3.8.0, Symfony Messenger 8.2.1), on PHP 8.6.0 and PostgreSQL 19.0. `DoctrineAuditEntryRepositoryTest` and `DataChangedHandlerTest` of `audit`, `ConsumerTest` and `ConsumerKernelTest` of `platform-messaging` and `make test-audit-consumer` pin the behaviour.

| Component | Version | Notes |
|---|---|---|
| PostgreSQL | 19.0 | A unique violation of a partitioned table names the index of the partition that the parent's unique index created, such as `audit_entry_2026_12_tenant_id_source_event_id_occurred_at_idx` or `audit_entry_2026_12_pkey`, never the parent's `audit_entry_source_event`; `pdo_pgsql` gives no constraint name of its own. So `DoctrineAuditEntryRepository` tells the violation of a source event by the entry it finds afterwards, in the same transaction |
| doctrine/orm | 3.8.0 | A flush that fails, also on a unique violation that a caller catches, closes the entity manager, and the next `flush()` throws `EntityManagerClosed`; `FlushInCommand` flushes after every command handler, so the entry of the audit log is inserted with the query builder in a savepoint, as `identity` inserts its personal organizations |
| symfony/messenger | 8.2.1 | An exception of a command handler, such as `AuditEntryAlreadyRecorded`, passes `doctrine_transaction`, which rolls its savepoint back, and leaves `command.bus` unwrapped, so the event handler that dispatched the command catches it; the span of the dispatch records it with the status error |

Decided by the owner on 2026-12-17 for `GM-126`: a handler tells the consumer runtime that what its event does is already done with the exception `EventAlreadyProcessed` of `platform-messaging`, which `TenantEventProcessor` catches inside the tenant transaction, so the inbox claim commits, and `EventProcessor::process()` answers a `ProcessOutcome` (`Handled`, `HeldByInbox`, `AlreadyProcessed`) instead of whether the handler ran; such a record counts as `consumer.processed` with the outcome `duplicate`, and a log line of its own tells it from one the inbox held; the repository of the audit log inserts an entry with the query builder in a savepoint and, after a unique violation, looks up the entry of its source event in the same transaction, absorbing the violation when it is there and throwing it again otherwise; the integration test of `audit` runs the event through the real `EventProcessor` on PostgreSQL, `ConsumerTest` shows that the outcome commits and dead-letters nothing, and `make test-audit-consumer` shows it against Kafka. The implementing session chose: the names `EventAlreadyProcessed`, `ProcessOutcome` and `AuditEntryAlreadyRecorded`, a `ProblemException` of `AuditLog` with the type `audit-entry-already-recorded` and the status 409, which `RecordAuditEntryCommandHandler` throws when `AuditEntryRepository::add()` answers false and `DataChangedHandler` turns into `EventAlreadyProcessed`; no savepoint of the processor around the handler, so that a handler that catches a failed statement outside a savepoint still fails the commit with `AbortedTransaction`; the option `once` of the sample handler of `platform-messaging`, which writes its row in a savepoint and finds the event processed before when the row is there; a step of `make test-audit-consumer` that deletes the inbox row of a recorded event, produces the record again and requires one entry, the inbox row in its tenant, the offset committed, no dead letter, no failed attempt and the log line.

## Audit query API

Verified on 2026-12-15 for `GM-81` with the lockfile of `apps/audit` (API Platform 5.0.13, Symfony 8.2.1 with SecurityBundle and Validator, ORM 3.8.0, DBAL 4.6.0, DoctrineBundle 3.4.2, opis/json-schema 2.6.3), on PHP 8.6.0 and PostgreSQL 19.0. `AuditEntriesApiTest`, `AuditEntryPartitionPruningTest` and `OpenApiContractTest` of `audit` pin the behaviour; [Audit of data changes](conventions/audit.md) describes the endpoint.

| Component | Version | Notes |
|---|---|---|
| api-platform/symfony | 5.0.13 | A `QueryParameter` with `constraints` gets none of those API Platform derives from its `schema`, whose `pattern`, `enum` and `minimum` then only document it. A violation is a `ValidationException` whose `propertyPath` is the name of the parameter, which `platform-api` answers as 422 `validation-failed`; an array given for a string parameter, such as `actor[]=…`, is a violation of its type. The `ValidationFailedException` of the Symfony Validator, thrown by a provider, arrived as a 422 `unprocessable-content` without its violations, so the provider of `audit` throws API Platform's `ValidationException`. With `strictQueryParameterValidation` an undeclared query parameter throws `ParameterNotSupportedException`, a `ProblemExceptionInterface` but no HTTP exception, which `platform-api` answers as 500 unless `exception_status` maps it; `audit` maps it to 400. `#[ApiProperty(required: true)]` puts a property in the `required` of the exported schema. A `Get` with `uriVariables: ['tenantId']` on a resource without that property documents the path parameter as a string, "AuditEntries identifier" |
| PostgreSQL | 19.0 | `pdo_pgsql` sends a query with parameters as an unnamed statement, which PostgreSQL plans with their values, so `EXPLAIN` of the query the repository ran shows only the partitions its bounds on `occurred_at` leave: `occurred_at >= :from AND occurred_at < :to` of one month scans one partition, and the keyset condition `occurred_at <= :at AND (occurred_at < :at OR id < :id)` leaves out the later months, which the `OR` alone would not. DQL has no row comparison |
| doctrine/doctrine-bundle | 3.4.2 | In a kernel in debug mode, as the test environment boots, every query is recorded in `doctrine.debug_data_holder` as an array of its SQL, parameters and types, which `AuditEntryPartitionPruningTest` explains |
| PHP | 8.6.0 | `DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP')` reads `Z` as well as an offset; a day that does not exist, such as February 30, is a warning of `getLastErrors()`, not a failure. It also reads the year 0 and offsets up to `+99:99`, which PostgreSQL refuses with SQLSTATE 22008 and 22009 (it takes offsets up to ±15:59), so the pattern of `from` and `to` takes only an offset that is an hour of a day, the provider refuses a year outside 1 to 9999 in UTC and binds the instant in UTC, and the cursor takes a time from 1970 to the last second of 9999. Symfony's `Regex` passes an empty string, so a filter takes `NotBlank(allowNull: true)` first |
| opis/json-schema | 2.6.3 | Its default draft is 2020-12, the dialect of the schemas of OpenAPI 3.2, so the exported document registered whole as a schema resource validates an answer against `#/components/schemas/AuditEntries` |

Decided by the owner on 2026-12-15 for `GM-81`: the audit log is listed newest first by `occurred_at`, the time of the change, and within a second by the entry id, with a cursor that holds both, so the id stays the ULID of the arrival and a cursor or a time range bounds the partitions read; `audit` authenticates with the firewall of `identity` in this story, with the OIDC settings and `CELL_NAMESPACE` in its `compose.yaml` and `authentik-init` among the dependencies of `audit`, but not of `audit-migrate`, `audit-relay` and `audit-consumer`; the `actor` filter matches the actor column exactly, without `on_behalf_of` and without an index for it; the contract test validates the answers against the exported document with opis/json-schema, a dev requirement of `audit`. The implementing session chose: the parameters `actor`, `action`, `resourceType`, `resourceId` (a ULID or a UUID), `from` inclusive and `to` exclusive in RFC 3339 to the second, `limit` 1 to 100 and 50 by default, and `cursor`; strict query parameter validation; the cursor base64url of `a` or `b`, the Unix time and the ULID, a 400 `cursor-invalid` for any other; cursors in both directions, as `GET /v1/me/tenants`; no `sort`, as the order is fixed; the item `{id, occurredAt, actor, onBehalfOf, action, resourceType, resourceId, before, after, traceId}` without `source_event_id`, the time in UTC with `Z`, the resource id in its RFC 4122 form and an empty side `null`; `InMemoryPermissionChecker` as the checker of the test environment of `audit`; the tracing, logging and outbox tests of `audit` sending an access token and granting `can_write_samples`.

For `GM-129` the implementing session chose: `InvalidCursor` and `OpaqueCursor` in the namespace `Pagination` of `platform-api`, the problem with the type, title, status and detail of the copies of `identity` and `audit` that it replaces and the first 64 characters of the cursor in the context of its log line; `OpaqueCursor` encodes a position as base64url without padding and decodes only the text it would give, unsigned, so that the shape of a position stays with the cursor class of its list; the cursor classes of `identity` and `audit` keep their shapes and refuse a position they would not write by comparing it with the one they write; no list, and so no cursor, in the service template; the OpenAPI documents unchanged, as they declare no problem responses.

## Audit log page

Verified on 2026-12-16 for `GM-84` with the lockfile of `apps/web` (Symfony 8.2.1, UX Live Component and Twig Component 3.9.0), Grafana 13.2.8, VictoriaTraces 0.13.0 and Playwright PHP 1.6.0, on PHP 8.6.0. `AuditLogControllerTest`, `HttpAuditLogApiTest`, `GrafanaTraceLinksTest` and `DataTableTest` of `web` and `tests/AuditLog` of `tests/e2e` pin the behaviour.

| Component | Version | Notes |
|---|---|---|
| symfony/form | 8.2.2 | `handleRequest()` submits a form without a name on `GET` only when the query holds one of its fields, so a visit of the page without a filter leaves the filter form unsubmitted; the controller submits it empty then, and every visit reads the list through `FormSubmission`. `DateTimeType` with `widget: single_text` and `with_seconds` renders `datetime-local` and reads and writes `Y-m-d\TH:i:s`; a value it cannot read is `validation.date` of `common` through `TransformationFailureMessages` |
| symfony/uid | 8.2.1 | `Uuid::isValid()` refuses an RFC 4122 string whose version or variant bits Symfony does not know, as most ULIDs are in that form, such as the resource ids of `audit`; `Ulid::fromString()` reads it. `HttpAuditLogApi` checks the form of a resource id with a pattern |
| symfony/ux-live-component | 3.9.1 | A `LiveProp` that is not writable, such as the `parameters` of `DesignSystem:DataTable`, travels in the signed props of the component, so a re-render cannot change it. `createLiveComponent()` of the tests renders a component with its own blocks, not those of the page that embeds it; a table source keeps a string under the name of each column, which the default cell shows |
| Grafana | 13.2.8 | Explore opens a trace from `/explore?schemaVersion=1&panes=<JSON>&orgId=1`, a pane `{datasource, queries: [{refId, datasource: {uid}, queryType: "", query: <trace id>}], range: {from, to}}` with the range in milliseconds; on the Jaeger data source the trace view names the trace id as a button. A trace that VictoriaTraces does not hold yet is a `404 Not Found` of the query, which Explore does not repeat by itself |
| Playwright PHP | 1.6.0 | `BrowserContext::waitForPopup()` returns the page that a click on a link with `target="_blank"` opens. The `textContent()` of a kit component, such as a badge, ends in a line break, so a test trims it |

Decided by the owner on 2026-12-16 for `GM-84`: `make test-e2e` starts the slice the audit log page needs, `audit`, the `events` profile with `identity-relay`, Kafka and `audit-consumer`, and Grafana with VictoriaTraces of `obs`, so every browser test runs on it, as GM-87 will; the trace link is built from `GRAFANA_URL`, `https://grafana.gm.localtest.me` by default and empty for no link, and `GRAFANA_TRACES_DATASOURCE`, `victoria-traces` by default, the Jaeger data source, and opens Explore with the trace id, which the browser test follows to the trace view; the page shows the principal of an actor as it is, the signed-in user as you, translates the actions and the resource types `web` knows, shows a resource id as a ULID, the times and the filters in UTC, and the changed fields before and after in a `<details>` with a masked value as a badge, without calling `identity`; the module `AuditLog` of `web` calls `audit` through the scoped client `audit.client`, `web` does not depend on `audit` in Compose, `DesignSystem:DataTable` takes `parameters` that reach `TableSource::page()`, and the controller reads the page through `FormSubmission`, so a refused filter shows at its field without a second call. The implementing session chose: pages of 20 entries; the route `audit_log` at `/t/{tenant}/audit-log` and its sidebar entry with `lucide:scroll-text` before the settings; the time range of the trace link one hour on each side of the change; the link opening a new tab; a click on an actor or a resource filtering the log by it while the other filters stay; the Stimulus controller `query-form`, which leaves empty fields out of the URL of a `GET` form; the error state with a link to the page without its query where a filter or a cursor fails; the 422 of a refused filter, which Turbo renders in place, so the URL keeps the last view that was listed.

### Measured

| | |
|---|---|
| `make test-e2e grep=AuditLog` with the stack running | 33 s for the five tests of the audit log, 19 renames in the browser included |
| An audit entry | recorded by `audit-consumer` about a second after the request that made it, through the outbox, `identity-relay` and Kafka; its trace in VictoriaTraces sometimes a few seconds later |
| The `test-e2e` job | 8 min 24 s on its first run with the slice, [run 49678944856](https://github.com/GardenManager/platform/actions/runs/49678944856); 7 min 41 s to 8 min 43 s on the four runs before it with `web` and `identity` only: building the images takes most of it |

## Audit partitions

Verified on 2026-12-16 for `GM-90` with vmalert 1.158.0 against VictoriaMetrics 1.158.0, the Collector 0.167.0 and PostgreSQL 19.0, with DBAL 4.6.0, ORM 3.8.0, symfony/clock 8.2.0 and open-telemetry/sdk 1.19.0, on PHP 8.6.0. `MaintainAuditPartitionsCommandTest`, `PartitionPolicyTest` and `AuditPartitionCommandHandlersTest` of `audit`, `make test-audit-partitions` and `make test-rls` pin the behaviour; [Audit of data changes](conventions/audit.md#keep-the-partitions) describes the job and [Audit partitions](runbooks/audit-partitions.md) its alerts.

| Component | Version | Notes |
|---|---|---|
| vmalert | 1.158.0 | Image `victoriametrics/vmalert`, pinned by digest, the version of VictoriaMetrics; it has a shell, `wget` and a `-healthcheck` flag. `-rule.evalDelay` defaults to 30 s, the `-search.latencyOffset` of VictoriaMetrics, so with an evaluation every 15 s a sample shows in a rule 30 to 45 s after it arrived. `-notifier.blackhole` evaluates without a notifier, `-remoteWrite.url` writes the series `ALERTS` and `ALERTS_FOR_STATE`, and `-remoteRead.url` restores the state at a restart. `/api/v1/alerts` lists the pending and firing alerts only; a firing alert carries the labels of its series, such as `service.name` of the OTLP resource. `absent_over_time()` fires at the first evaluation without data |
| PostgreSQL | 19.0 | `DROP TABLE` of a partition takes `ACCESS EXCLUSIVE` on the parent, as `CREATE TABLE … PARTITION OF` does, so reads and inserts of `audit_entry` queue behind either; `lock_timeout` set for the transaction, by `SET LOCAL` or `set_config('lock_timeout', …, true)`, bounds their wait and that of an advisory lock, also inside the `SECURITY DEFINER` function, which sets only its `search_path` and time zone, and fails it with SQLSTATE 55P03. Forced row-level security binds the owner too, so the owner cannot count the entries of a partition it drops |
| open-telemetry/sdk | 1.19.0 | The default resource detectors (`OTEL_PHP_DETECTORS=all`) add the host and the process, its id included, and VictoriaMetrics makes every resource attribute a label, so each run of a short command reports to a series of its own: two runs of the job were two series of `audit.partitions.ahead`, and a rule over the last value of each would keep firing for an old run. With `none` only the environment, the SDK and the service remain, and two runs were one series |
| symfony/clock | 8.2.0 | The `clock` service is a `Clock` without a clock of its own, which reads the global clock, so `ClockSensitiveTrait::mockTime()` moves the time of every service of a kernel test |

Decided by the owner on 2026-12-16 for `GM-90`: the record of each partition created or dropped goes to a local table of the `audit` database, `audit_partition_change`, written in the transaction of the change and read-only for the `app` and `system` roles, as `bootstrap_audit` of `identity` is, until a log of the cell exists, with a log line besides; the job runs on the owner role, in Compose in a container of its own that runs it once the migrations are applied and then every hour, and no other role gets `EXECUTE` on `audit_entry_create_partition()`, so that the `system` role of the consumer can never drop a partition; the alert rules run in vmalert of the `obs` profile against VictoriaMetrics, in the rule format of Prometheus and without a notifier, and `make test-audit-partitions` with a CI job checks that the alert fires and clears; the job keeps 3 months ahead and 12 months of entries in development, from `.env.dist`, and the Symfony `.env` has no default for either, so every other environment sets both. The implementing session chose: a month is dropped once its end lies the retention in the past, so no entry younger than the retention goes; 1 to 24 months ahead and at least 1 month of retention, as whole numbers, checked before any change, the reason of a refusal on the standard error and in a log line; `--months-ahead` to override the months ahead for one run, but no option for the retention, so that no run drops more than its setting says; a refusal of every role that does not own `audit_entry`, a dry run included; one command on `command.bus` and one transaction per partition, which waits at most 5 s for a lock, so that one partition that fails leaves the others done and the run fails; a transaction-level advisory lock of the partitions and `lock_timeout`, both set through the query builder, before the check whether the partition exists, so that two runs record one change; a drop handler that refuses a month within the retention whatever the plan said; the columns of `audit_partition_change` and an ORM entity of it, `#[NotAudited]`; the log lines at `notice`; a span per run, whose trace id the records and the log lines carry; the gauges `audit.partitions.ahead`, up to the first gap after the current month, and `audit.partitions.newest`, the first day of the newest month in Unix time, recorded after every run, a dry run too; the alerts `AuditPartitionMissing` (`critical`) over the last value of the past 3 hours and `AuditPartitionJobSilent` (`warning`) after 3 hours without one; the run of the job in `make test-rls` before the guard; the hourly loop of `audit-partitions`.

## Audit log of the cell

Decided by the owner on 2026-12-24 for `GM-124`: what belongs to no tenant is audited in a log of its own. Its events have types of their own, `audit.cell-data.changed.v1`, `audit.cell-access.denied.v1`, `audit.cell-permission.changed.v1` and `audit.cell-resource.read.v1`, whose schemas forbid the tenant, rather than the types of a tenant with an optional one; `audit` recognises the operator of the cell through OpenFGA, with the new type `cell` whose `operator` `identity` writes when the bootstrap token is redeemed; `bootstrap_audit` is gone, and `CellBootstrap` is audited in its place, so the retention drops its entries in time; the log has an API and no page in `web`, and the reads of `GET /v1/me` and `GET /v1/me/tenants` stay unaudited, since the caller reads their own data.

The implementing session chose: a table of its own, `cell_audit_entry`, since `audit_entry` holds the entries of a tenant only (`GM-73`), with the partitions, the retention and the grants of `audit_entry` and the policy `outside_every_tenant`; one partition job and one replay for both logs, whose gauges report what both reach; `cell: true` of `#[Audited]`, checked against the mapping, so that neither a forgotten tenant nor a forgotten mark puts a change into the wrong log; `EntityAudit` for a row inserted without the entity manager; the limit of the denials outside every tenant as that of a tenant; the id of the cell in the authorization model, its `CELL_NAMESPACE`; `identity.cell-operator.granted.v1` for the projector, as for every other grant; `audit_partition_change` stays, as the job runs as the owner of the logs, without an outbox.

`CellAuditTest` of `platform-audit`, `AuditedCellTest`, `BootstrapApiTest` and `OutboxPermissionAuditTest` of `identity`, `CellAuditEntryTableTest`, `CellAuditContractTest` and `CellAuditEntriesApiTest` of `audit` and `make test-audit-consumer` pin the behaviour; [Audit of data changes](conventions/audit.md#the-audit-log-of-the-cell) is the guide.

| Component | Version | Notes |
|---|---|---|
| api-platform/metadata | 5.0.13 | `parameters` of `#[ApiResource]` apply to every operation that has none of its own, so the two operations of one resource share their query parameters; a separate resource class would repeat them, as a constant holds no object |
| symfony/dependency-injection | 8.2.1 | An attribute registered for autoconfiguration and repeated on a class adds one tag each, so a handler takes the events of several types |

## Replay of dead letters

Verified on 2026-12-17 for `GM-131` with Kafka 4.3.2, ext-rdkafka 6.0.5 with librdkafka 2.8.0, PostgreSQL 19.0 and DBAL 4.6.0, on PHP 8.6.0. `DeadLetterReplayTest` and `DeadLetterRecordTest` of `platform-messaging`, `MissingPartitionDeadLettersTest`, `MissingPartitionSelectorTest`, `PartitionPolicyTest` and `MaintainAuditPartitionsCommandTest` of `audit`, `make test-audit-consumer` and `make test-chart` pin the behaviour; [Audit of data changes](conventions/audit.md#replay-the-events-of-a-missing-partition) describes the replay of `audit` and [Audit partitions](runbooks/audit-partitions.md#replay-the-dead-letters-of-a-missing-month) runs it by hand.

| Component | Version | Notes |
|---|---|---|
| ext-rdkafka with librdkafka | 6.0.5, 2.8.0 | A `KafkaConsumer` that assigns itself its partitions, outside any rebalance, reads the offsets of its `group.id` with `getCommittedOffsets()` and commits to it with `commit()` while the group has no member; a second run of the replay in `make test-audit-consumer` started from the offsets the first committed. A run releases its consumer at the end, which closes and destroys it ([Exit of a process with a Kafka consumer](#exit-of-a-process-with-a-kafka-consumer)) |
| doctrine/dbal | 4.6.0 | The first line of the message of an entry of a month without a partition, which `dlq-message` keeps, is `An exception occurred while executing a query: SQLSTATE[23514]: Check violation: 7 ERROR:  no partition of relation "audit_entry" found for row`; the values of the row follow on the next line. `MissingPartitionDeadLettersTest` builds its dead letters from the message of a real refused insert |
| open-telemetry/sdk | 1.19.0 | With `setAutoShutdown(true)` a process exports its metrics again when it exits, after `Telemetry::flush()`. Two processes that added 2 and 3 to a cumulative counter of one series wrote 2, 2, 3 and 3 to VictoriaMetrics 1.158.0, whose `increase()` gives 1; with `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta` they wrote 2 and 3, since the export at the exit has no change, and `sum_over_time()` gave 5, until the Collector added deltas up (see [Metrics of request workers](#metrics-of-request-workers)). VictoriaMetrics stores a delta sum as it comes. A counter that a run never increments exports no point |

Decided by the owner on 2026-12-17 for `GM-131`: the audit events that `audit-consumer` dead-lettered for a month without a partition (SQLSTATE 23514) are replayed automatically, by a command of their own with a consumer group of their own, every hour, in Compose by a loop container of the `events` profile and in a cell by a CronJob of the chart, as the app role with Kafka; it replays only a dead letter whose month has a partition within the retention, leaves every other one and counts what it replays; the mechanics of the replay are generic, in `platform-messaging`, with an interface through which the service decides for each dead letter to replay, leave or wait, and `audit` implements the rule of SQLSTATE 23514; the partition job also creates the missing months between its oldest partition within the retention and the current month, so the events of a month that passed without a partition are recorded once the job runs again, while a month that the retention dropped never comes back; the CronJob comes with the change, and the owner moves `images.tag` of the homelab cell in home-ops after the merge, while a run may fail meanwhile because the image of the cell has no such command. The implementing session chose: `DeadLetterReplay` with `DeadLetterSelector`, `ReplayDecision` (replay, leave, wait), `KafkaDeadLetterStream` and `KafkaReplayPublisher`, configured by `platform_messaging.replay` with a `group` of its own, which must differ from that of the consumer, and the brokers and settings of the consumer; a run reads up to the high watermark each partition had when it began, so it ends; it assigns itself the partitions instead of joining the group, and starts each from the committed offset of its group or the start of the retention; only a dead letter that the consumer's group wrote for the topic of its dead-letter topic reaches the selector, and one of another group or naming another topic stays; a dead letter is committed after the broker confirmed its replay, so a run that stops in between sends it again, which the inbox absorbs; one that waits stops its partition uncommitted, so the next run decides again; the counters `dead_letters.replayed`, `dead_letters.left` and `dead_letters.waiting`, which the run flushes, exported with delta temporality by the process of each run, so that the runs add up (after review round 1); a test of the replay against a real broker only, `make test-audit-consumer`, since Kafka is not mocked in an integration test, with the decision rule tested on the test database without Kafka (after review round 1); in `audit` the command `audit:dead-letters:replay` and the group `audit.replay`; a dead letter is replayed only for the reason `retries-exhausted` with both `SQLSTATE[23514]` and `no partition of relation "audit_entry" found for row` in its message, so a check violation of another kind stays; the month of the event's `time` decides through `PartitionPolicy::admits()` with the settings of the partition job, read by `PartitionSettings`: a month past the retention never, even while its partition is not yet dropped, a month that the job creates on its next run later, so its dead letter waits, and a month before the oldest partition or beyond the months ahead never; the partitions read once per run through `ListAuditPartitionsQuery`; the CronJob at minute 47 of every hour, after the partition job at minute 17, with `concurrencyPolicy: Forbid`; no alert of its own, since `AuditPartitionMissing` fires a month before the first such dead letter; the step of `make test-audit-consumer` that dead-letters an event of the month after the next with one of a month past the retention behind it in the same partition of the dead-letter topic, lets the first run of `audit-replay` wait without reading the second, fails a run without a broker, runs `audit-partitions`, requires one entry after the next run and nothing sent by the run after it, replays an event of a month dropped and created again, and requires the sums of the counters of the runs.

## Alerts of the outbox and the consumers

Verified on 2026-12-19 for `GM-130` with vmalert and vmalert-tool 1.158.0 against VictoriaMetrics 1.158.0, the Collector 0.167.0, Kafka 4.3.2, PostgreSQL 19.0, ext-rdkafka 6.0.5 with librdkafka 2.8.0 and open-telemetry/sdk 1.19.0, on PHP 8.6.0. The unit tests of `docker/vmalert/tests`, `make test-relay`, `make test-consumer` and `make test-chart` pin the behaviour; [Stuck outbox](runbooks/stuck-outbox.md) and [Event consumer](runbooks/event-consumer.md) handle the alerts.

| Component | Version | Notes |
|---|---|---|
| vmalert-tool | 1.158.0 | Image `victoriametrics/vmalert-tool`, pinned by digest. `unittest` takes test files in the format of Prometheus, whose `input_series` write a series with the dotted names of OTLP, such as `outbox.lag{service.name="identity"}`; it evaluates without the delay of vmalert and answers the last sample of a series for 5 minutes, as VictoriaMetrics does. Each expected alert names its `groupname` and lists its annotations, or the test fails; a YAML anchor shares them. A test over a day of evaluations takes about 12 s. It exits with 1 when a test fails |
| VictoriaMetrics | 1.158.0 | An instant query answers the last sample of a series for 5 minutes after it stopped, and then nothing: the `outbox.leader` 1 of a killed relay stayed for 5 minutes. `increase_pure()` counts a counter that appears within its window from 0; `increase()` did as well for a first value of 1, but not for a first value of 40. `increase_pure()` also counts a counter whose previous sample lies more than about 20 minutes before the end of a window of 15 minutes from 0, so after such a gap the dead letters of a consumer since its start count again; `increase()` did so for a value of 3, not for 40 |
| vmalert | 1.158.0 | `$labels` of a template is a map, so a label of an OTLP resource is read with `index $labels "service.name"`; `humanizeDuration` writes 390 as `6m 30s`. vmalert writes a sample of `ALERTS` with its `alertstate` at every evaluation of an active alert, which `count_over_time()` counts; it re-reads its rules on SIGHUP. In its container `localhost` resolves to `::1` first, where it does not answer, so `wget` reaches its API at `127.0.0.1` |
| open-telemetry/sdk | 1.19.0 | With the default detectors a relay or a consumer reports `host.name`, the id of its container or the name of its pod, and `process.pid`, usually 7 under `init: true`, among other attributes of the host and the process: a container that restarts keeps its series when its process gets the same id, which it does not always (6 and 7 for a restarted `identity-starter`, GM-82), a new container or pod starts another. A relay that stops on SIGTERM reports `outbox.leader` 0 last, a killed one its last value |

### Measured

| | |
|---|---|
| The leader query of the runbook before, `sum by (service.name) ({__name__="outbox.leader"}) == 0`, with both relays of the relay check killed | the last 1 of the killed leader hid it for 5 minutes, then the series were gone and it returned nothing: it never fired |
| `OutboxLeaderMissing` with both relays killed | pending after about 30 s, firing after 1 min 30 s, cleared 52 s after the relays started again |
| `OutboxLagHigh` with the broker stopped under two relays | the lag above 60 s after 62 s, pending after 1 min 48 s, firing after 6 min 43 s; with both relays replaced by new containers, cleared about 40 s after the outbox drained, while a rule without a window stayed firing for 5 more minutes on their last lag |
| A relay restarted in its container, a relay replaced by a new container, the leader of two restarted | no alert; both relays replaced at once left the leader alert pending for one evaluation |
| `make test-relay` | 6 min 14 s to 6 min 18 s on this machine, from 2 min 51 s before the alerts; the job of CI 7 min 49 s in [run 50535919575](https://github.com/GardenManager/platform/actions/runs/50535919575) |
| `make test-consumer` | 6 min 45 s to 7 min 38 s on this machine, from 2 min 37 s before the alerts; the job of CI 8 min 38 s in the same run |

Found: the consumer records an exception on the span of a record at every failed attempt, and the SDK keeps 128 events of a span (`OTEL_SPAN_EVENT_COUNT_LIMIT`). When it ends the span of a record retried more often, it writes `OpenTelemetry: [warning] Dropped span attributes, links or events` with its own logger to the standard error, a line that is no JSON line of the service. With the default backoff of the consumer, up to 30 s, that takes about an hour of transient failures; a first run of the stall step of `make test-consumer` with 150 failures wrote it. [GM-138](https://irrigation-controller.atlassian.net/browse/GM-138) follows it up; see [Own lines of the OpenTelemetry SDK](#own-lines-of-the-opentelemetry-sdk).

Decided by the owner on 2026-12-19 for `GM-130`: each relay process stays a series of its own, with the default detectors, and the rules read the samples of the last 30 s only, so that a restart neither fires, keeps nor hides an alert; `OutboxLeaderMissing` counts a service whose relays reported in the past day, and fires during a database outage too, as the story asks; the unit tests of `vmalert-tool` prove the thresholds, the firing and the clearing, the restarts and the stale series, and the live checks the pending state with the real series; the chart ships the new rules; the rules of the consumers come in this story: `ConsumerStalled` for a group with records behind that processed none in the last minute, for 5 minutes, and `ConsumerDeadLettered` at once, as a `warning`, for every dead letter of the last 15 minutes. The implementing session chose: the files `outbox.yaml` and `consumer.yaml` with the groups `outbox` and `consumer`; the names `OutboxLagHigh`, `OutboxLeaderMissing`, `ConsumerStalled` and `ConsumerDeadLettered`, `critical` but the last, and `runbook_url` as the audit rules have; the alerts by `deployment.environment.name`, `service.namespace` and `service.name`, those of the consumers by group as well, and the dead letters by topic and reason; the highest lag of the relays of a service, which fires also for a relay that alone lost its database while another drains the outbox, rather than the lowest, which a relay without its database that read an empty backlog would hold at 0, with a unit test of each case (after review round 1); the services of the past day as `or 0 * group by (…) (last_over_time(…[1d]))`; a stall per member, the lag of a process unless it processed a record in the last minute, summed for its group, so that a member that processes does not hide one that does not; `increase_pure()` for the counters, and the dead letters that count again after a gap of the metrics documented rather than avoided (after review round 1); a new runbook, [Event consumer](runbooks/event-consumer.md); the unit tests in `docker/vmalert/tests`, beside the rules, run by the service `vmalert-tool` of `obs` with `scale: 0`; in `make test-relay` the lag alert pending while the broker is stopped, a new container of the leader meanwhile, whose log the check reads before it replaces it (after review round 1), the alert cleared after the drain, `ALERTS` without a firing outbox alert before PostgreSQL is stopped, and with both relays killed the leader alert pending while VictoriaMetrics still answers their last flag of 1, and cleared once a relay leads; in `make test-consumer` the dead-letter alert firing for each of the four reasons, and, after a minute without a processed record, a record of 100 transient failures, about 1.5 minutes, during which the stall alert is pending, and which it never fires; a `VMRule` per `files/*-alerts.yaml` of the chart, each a link to its file of rules, and `make test-chart` requiring one for every file; `docker/vmalert/` selecting `make test-relay` and `make test-consumer`.

## Own lines of the OpenTelemetry SDK

Verified on 2026-12-20 for `GM-138` with open-telemetry/api 1.13.0, open-telemetry/sdk 1.19.0 and open-telemetry/exporter-otlp 1.7.0, Monolog 3.13.0 and MonologBundle 4.1.0, on PHP 8.6.0 ZTS. `SdkLogTest`, `SdkLogFallbackTest` and `MonologWiringTest` of `platform-observability`, `ConsumerTest` of `platform-messaging` and `make test-consumer` pin the behaviour.

| Component | Version | Notes |
|---|---|---|
| open-telemetry/api | 1.13.0 | Every class of the API, the SDK and the exporters logs through `ConfiguredLogger` or `LogsMessagesTrait` into `Logging::logWriter()`, which it creates once per thread, at the first line: with `OTEL_PHP_LOG_DESTINATION` unset, or `psr3`, a `Psr3LogWriter` of the logger in `LoggerHolder`, and without a logger an `ErrorLogWriter`, whose `error_log()` writes `OpenTelemetry: [<level>] <message> in <file>(<line>)` as plain text to the standard error of a console command, and in FrankenPHP as a JSON line of Caddy's logger `http.handlers.php` on the standard error, at `info` with `syslog_level` `notice` whatever the SDK's level; `none`, `stderr`, `stdout`, `error_log` and `trigger_error` ignore the logger. `LoggerHolder::set()` therefore has to come before the first line, and a logger set later is not used until `Logging::reset()` drops the writer. Composer loads the SDK's `_autoload.php` before the files of the packages that depend on it, and its `SdkAutoloader` reads `OTEL_PHP_AUTOLOAD_ENABLED`: an invalid value, such as `yes`, makes it log `Invalid boolean value …` before `Telemetry` exists. `OTEL_LOG_LEVEL`, `info` by default, drops lower lines before the writer. The SDK adds `source`, the class that logs, to the context, and a failure of the logger is swallowed |
| open-telemetry/sdk | 1.19.0 | `Span::end()` logs `Dropped span attributes, links or events` at `warning`, with the trace id, the span id and the dropped counts in the context; a span keeps the first `OTEL_SPAN_EVENT_COUNT_LIMIT` (128) events and drops the later ones, the last failures of a long retry among them. `recordException()` of the SDK's `Span` takes the time of an event as its third argument, that of the API's `SpanInterface` does not |
| open-telemetry/exporter-otlp | 1.7.0 | A failed export of spans, log records or metrics, such as one to a Collector that is stopped or answers 503, is `Export failure` at `error` with the exception; a partial success `Export partial success` at `error` |

### Measured

| | |
|---|---|
| `make test-consumer` | 7 min 55 s on this machine, from 6 min 45 s to 7 min 38 s before the stall step of 150 failures and the stopped Collector |
| The record retried 150 times | handled about 2.5 minutes after it was produced; its consumer span in VictoriaTraces counts 150 failed attempts and holds the exceptions of the attempts 1 to 10 and 150; no line of the SDK |
| A consumer with the Collector stopped | `Export failure` at `error` in the channel `opentelemetry`, with the exception of the exporter in the context, at its next flush |

Found: the other lines the SDK writes through its own logger in the services, `web` and the workers. A failed export, as above, at every flush that has something to export, so in every request of a worker while the Collector is away. At `warning`: `Dropped log attributes` of a log record with more than 128 attributes; an invalid `tracestate` of an incoming request (`TraceState`); a setting of the environment the SDK cannot use, such as `Invalid boolean value …` or `Ignoring OTEL_RESOURCE_ATTRIBUTES: …`, of which only one that the SDK's autoloader writes stays text on the standard error; `HTTP client rejected TLS options`; an OTLP answer whose body cannot be read. At `error`: `Unhandled export error` of the batch processors. Before `GM-138` none of them was a JSON line of the service; in `web` and the APIs they were lines of Caddy at `info` on the standard error, which the JSON lines check of `make test-obs` does not read.

Decided by the owner on 2026-12-20 for `GM-138`: the SDK's lines go to the Monolog of the service once its kernel booted, in a channel that `OtlpHandler` leaves out, and before that, or without a kernel, to JSON lines of a fallback logger with `JsonLinesHandler` only, so that a line gets the tenant, the principal, the redaction and `LOG_LEVEL` of the service and lands in `CapturedLog` in tests; they are JSON lines only and never go over OTLP, which a failed export would loop through, so they reach VictoriaLogs only through a log shipper of the standard output; the SDK's level is the level of the line, one to one; the span of a record keeps the exceptions of its first ten failed attempts, each with its attempt, then only that of the last, and the number of failed attempts as an attribute. The implementing session chose: `SdkLog` of `platform-observability` (`Log`), a PSR-3 logger that `Telemetry::register()` sets in `LoggerHolder` before it builds the SDK, also when `OTEL_SDK_DISABLED` is set, which `RecordedSpans` turns on in tests, followed by `Logging::reset()`, so that a writer the SDK's autoloader created does not keep the later lines as text (after review round 1); the channel `opentelemetry`, which `PlatformObservabilityBundle` declares to MonologBundle and leaves out of `platform_otlp`, and whose logger it attaches to `SdkLog` in `boot()` and detaches in `shutdown()`, through the public alias `platform_observability.sdk_logger`; the attached loggers kept as a stack, so that a second kernel that boots and shuts down, as the tests of a production kernel do, gives the lines back to the first (after review round 1); the fallback with `CorrelationProcessor`, without a principal or a tenant, `RedactingProcessor` and the placeholders, at `LOG_LEVEL` of the environment, else `info`; the trace id and span id of a dropped span stay in the context, and the line has the trace of the current span, none when the consumer ends the span of a record, whose scope it detached; `OTEL_PHP_LOG_DESTINATION` stays unset; `Consumer::RECORDED_FAILURES` of 10, the event attribute `consumer.attempt` and the span attribute `consumer.failed_attempts`, outside the namespaces of the semantic conventions, as the metrics of the consumer are; the last exception recorded when the span of the record ends, since `recordException()` of the API's `SpanInterface` takes no time, whether the record was then handled, dead-lettered or given up; in `make test-consumer` a record of 150 transient failures, about 2.5 minutes, whose span in VictoriaTraces holds the attempts 1 to 10 and 150 and counts 150, and a step that stops the Collector until a consumer logs `Export failure` at `error` in the channel `opentelemetry`; `LogLines` counting the SDK's lines by level and requiring the `source` of each.

## Audited associations

Verified on 2026-12-17 for `GM-123` with ORM 3.8.0 and DBAL 4.6.0, on PHP 8.6.0 and PostgreSQL 19.0. `AuditListenerTest` of `platform-audit` pins the behaviour; [Audit of data changes](conventions/audit.md#what-an-audit-event-holds) is the guide.

| Component | Version | Notes |
|---|---|---|
| doctrine/orm | 3.8.0 | A to-one association whose join columns share a column with a field, such as `tenant_id`, writes that column as well: the INSERT names it once, with the value the association gives it, so an empty association writes null into it, on insert and on update, and fails its `NOT NULL`. An association that may be empty cannot share `tenant_id`, and join columns of its own broke the rule of tenant tables that the guard of `make test-rls` checked, a foreign key that starts with `tenant_id`, until `GM-135` gave them a rule of their own: see [Optional references between tenant tables](#optional-references-between-tenant-tables). `EntityManager::getReference()` makes no reference to an entity with an association in its key: an entity as that part fails the hash of the identity map, which joins the key as text, and its id fails the typed property of the proxy; `find()` takes the id. The unit of work holds that part of the key of an entity it loaded as text, so `AuditedEntity` reads the key from the entity |
| PostgreSQL | 19.0 | A foreign key is checked past row-level security: the `app` role inside one tenant inserted a row whose foreign key referred to a row of another tenant that it could not see |

Decided by the owner on 2026-12-17 for `GM-123`: the audit records an association by the identifier of its entity besides the tenant, the tenant part found as the tenant of an audited entity, by the identifier mapped to the column `tenant_id`, whatever the join columns of the association are named; the flush fails for an association to an entity of another tenant, whose tenant the event would not carry; the findings on Doctrine and PostgreSQL above lead to `GM-135`, which decides how an association between tenant tables that may be empty is mapped and kept in the tenant. The implementing session chose: the identifier of an entity of the association found the same way as the resource of an audited entity, its only identifier when it has one, the tenant itself for an entity keyed by the tenant alone, and the refusal of more than one besides the tenant, also while the association is empty; the check of the tenant only where the tenant part is left out; of the fields and associations mapped to `tenant_id` alone, one of the identifier as the tenant, and none of them recorded; the values of a key read from the entity, its associations by the key of their entity; no change to the PHPStan rule, which judges no association; the fixtures in `platform_test`, which the guard does not check: `Seedling`, with its allotment and a bed through `tenant_id` and an optional tray through columns of its own, `Tray`, audited and keyed by its allotment and an id as a membership of `identity` is, with an optional bed, and `Annotation`, whose reading has two identifiers besides its tenant.

## Optional references between tenant tables

Verified on 2026-12-19 for `GM-135` with ORM 3.8.0, DBAL 4.6.0 and Doctrine Migrations 3.10.0, on PHP 8.6.0 and PostgreSQL 19.0. `DoctrineExampleRepositoryTest` of the service template, which `make test-new-service` runs on the generated service, proves the mapping through Doctrine and the refusals as the `app` role; `TenantSchemaGuardTest` of `platform-persistence` pins the rule of the guard.

| Component | Version | Notes |
|---|---|---|
| doctrine/orm | 3.8.0 | `BasicEntityPersister::prepareUpdateData()` writes every join column of a to-one association, null for an empty one, and a join column has no `insertable` or `updatable`: an association whose join columns share `tenant_id` with the tenant field cannot be empty, and one over a generated column fails every insert with SQLSTATE 428C9, since Doctrine writes the column. Set to an entity of another tenant, an association that shares `tenant_id` writes that tenant into it. A many-to-one association to `self::class` over `(parent_tenant_id, parent_id)` loads lazily, joins in DQL and takes a reference from `getReference()` of an entity keyed by its tenant field and an id |
| doctrine/dbal | 4.6.0 | `ForeignKeyConstraint::editor()->setMatchType(MatchType::FULL)` writes `MATCH FULL`. The schema introspection of PostgreSQL reads every foreign key as `SIMPLE`, and the comparator compares neither the match type nor CHECK constraints, which it does not read: the diff of a table with an optional reference stays empty, and a migration that `make migrate-diff` writes has `MATCH SIMPLE` and no CHECK. A foreign key that no association maps is dropped by the diff unless a schema provider adds it |
| PostgreSQL | 19.0 | A CHECK holds when its expression is null, so `CHECK (parent_tenant_id = tenant_id)` holds for an empty reference, and `pg_get_expr()` renders it as `(parent_tenant_id = tenant_id)`. The CHECK is evaluated before the trigger of the foreign key, so a reference to a row of another tenant fails with SQLSTATE 23514 and the name of the CHECK. `MATCH FULL` refuses a row in which one of the columns of the foreign key is null and the other is not, with SQLSTATE 23503; `pg_constraint.confmatchtype` is `f` |

What the throwaway probe of the implementing session showed, as the `app` role in one tenant, with the tray of another tenant committed beside it:

| Mapping | Empty, set, changed and cleared through Doctrine | A reference to the tray of another tenant | `make migrate-diff` afterwards |
|---|---|---|---|
| Join columns `(tenant_id, tray_id)` shared with the tenant field | The empty insert fails with `new row violates row-level security policy` | Refused by row-level security, because the association wrote the other tenant into `tenant_id` | Empty |
| Join columns of its own, `MATCH FULL` and `CHECK (tray_tenant_id = tenant_id)` | All pass, with lazy loading and a DQL join | Refused by the CHECK, or by the foreign key for the id of another tenant under its own tenant; a half-null row by `MATCH FULL` | Empty |
| `tray_id` as a field, the foreign key `(tenant_id, tray_id)` in the database only | All pass, without an association | Refused by the foreign key | Drops the foreign key |
| `tray_tenant_id` generated from `tenant_id` and `tray_id` | Every insert fails with SQLSTATE 428C9 | Refused by the foreign key, for a row written in SQL | Not tried |
| Shared `tenant_id`, with a trigger that writes it back | All pass | Refused by row-level security or the foreign key | Empty |

Decided by the owner on 2026-12-19 for `GM-135`: an optional reference to another tenant table has join columns of its own, `(<name>_tenant_id, <name>_id)`, a foreign key `MATCH FULL` to `(tenant_id, id)` and `CHECK (<name>_tenant_id = tenant_id)`, while a required association keeps sharing `tenant_id`; the guard of `make test-rls` knows the pattern as a rule of its own, without an entry in `tenant-schema.json`; the template shows it with an optional `parent` of its example, in its entity, its migration and an integration test as the `app` role, without a change to its API; the refusal of the audit at the flush stays as a second line. The implementing session chose: the CHECK in the one form `(<name>_tenant_id = tenant_id)`, which the guard compares as PostgreSQL renders it, as it compares the policies, and names `<table>_<name>_tenant`; an optional reference only in a table of the standard rule or the `tenant` table, since the CHECK holds for every tenant where `tenant_id` is null; a CHECK or a foreign key of an optional reference that is `NOT ENFORCED` or `NOT VALID` does not count, after the first review round; the names of the foreign key and its index that the mapping gives, so that the next diff is empty; `Example::changeParent()` without a check of its own in the domain; the fixtures of `platform-audit` with `MATCH FULL` and the CHECK on the optional tray of a seedling and the optional bed of a tray; the probe not committed.

## Enforced foreign keys of tenant tables

Verified on 2026-12-19 for `GM-137` with PostgreSQL 19.0. `TenantSchemaGuardTest` of `platform-persistence` pins the rule, and `make test-rls` passes on `identity`, `audit` and the service that `make test-new-service` generates.

| Component | Version | Notes |
|---|---|---|
| PostgreSQL | 19.0 | A foreign key `NOT ENFORCED` has no triggers and checks no row; `pg_constraint` records it with `conenforced` and `convalidated` both false. A foreign key `NOT VALID` checks the rows written after it but not those before, with `convalidated` false until `VALIDATE CONSTRAINT`. `VALIDATE CONSTRAINT` and `ALTER CONSTRAINT … ENFORCED` both check the existing rows and make the key valid. The owner of a table may write all of these, so a migration can write them. For a key to a partitioned table PostgreSQL keeps a copy on the referencing table for each partition, under a generated name and with the `conenforced` and `convalidated` of the key, which cannot be altered or dropped on its own; its `conparentid` names a constraint of the same table, the key or, below a sub-partitioned target, the copy above it. A key that a migration writes to a partition itself has no such parent |

Decided by the owner on 2026-12-19 for `GM-137`: the guard of `make test-rls` refuses every foreign key of a tenant table that is not enforced or not valid, whatever table it references, a table without a tenant such as `app_user` or `organization` of `identity` included, and whatever the rule of the tenant table, the `nullable-*` tables included; a key still `NOT VALID` after the last migration fails, with no exception in `tenant-schema.json`. The keys of a table without a tenant, such as `cell_bootstrap.operator_id` of `identity`, stay outside the guard. The implementing session chose: the message `<table>: FOREIGN KEY <name> to <target> must be enforced and valid`, also beside the message of a key whose columns do not map the tenant; each partition of the referencing table on its own, as for the other rules, but a key to a partitioned table once, without the copies PostgreSQL keeps for its partitions (after review round 1), while a key to a partition itself still counts (after review round 2); the check of an optional reference folded into it, so that there its foreign key only has to be `MATCH FULL`, while its CHECK stays enforced and valid; one test that adds an unenforced and an unvalidated key to the `tenant` table, to another tenant table and to a table without a tenant, and to a table without a tenant from the `tenant` table and from a table of each `nullable-*` rule (after review round 1), and then enforces and validates them, and one for a partitioned table on either side and a key to a partition itself (after review rounds 1 and 2).

When the rule came, the migrated catalogs held these foreign keys, all enforced and valid, and no migration wrote `NOT ENFORCED` or `NOT VALID`: in `identity`, `membership` to `tenant`, `membership.user_id` to `app_user`, `tenant.organization_id` to `organization` and `cell_bootstrap.operator_id` to `app_user`; in the generated service the optional `parent` of `example`; none in `audit`, and none from an outbox, an inbox or the idempotency keys.

## Onboarding and the tenant of the URL

Verified on 2026-12-13 by `GM-47` with the lockfiles of `apps/web`, `apps/identity` and `tests/e2e`, on PHP 8.6.0 and authentik 2026.11.0. The kernel tests of the `Tenancy` and `Home` modules of `web`, `RenameTenantApiTest` and `OpenApiContractTest` of `identity`, the browser tests of `tests/e2e/tests/Tenancy` and the token fixtures of `make test-authentik` pin the behaviour.

| Component | Version | Notes |
|---|---|---|
| api-platform/symfony | 5.0.13 | A resource without an item GET gets a hidden GET item operation for its IRIs: at `/<resource>/{id}.{_format}` when it has an `id`, else at the skolem path `/.well-known/genid/{id}`, whose route name every such resource shares, so the last one registered wins. Under a tenant prefix either route is outside the prefix and unclassified; a `NotExposed` operation with the tenant-scoped `uriTemplate` of the resource takes its place and answers 404. A `Patch` with `read: false` and an `input` class deserializes the body into the input without a provider; `application/json` is a 415 there, `application/merge-patch+json` is the format |
| authentik | 2026.11.0 | A scope mapping of a blueprint replaces a built-in one for its scope when the provider lists it instead; `request.user.attributes` is a dictionary, so `.get("email_verified")` reads an attribute the admin API set. `POST /api/v3/core/users/` with the bootstrap token creates a user, `set_password/` sets its password, and `DELETE` removes it |

Decided by the owner on 2026-12-13 for `GM-47`: the story ships without a logout, which `GM-59` added. The last-used tenant is in Valkey under `web:last_tenant:<principal id>` for 30 days after its last use, so that it outlives the session, and only the redirect after a login reads it (since `GM-159` its write also answers the earlier value, see [Recorded switches of the tenant](#recorded-switches-of-the-tenant)); ADR-021 records it, since ADR-015 named the session. The scope mapping `email` of `web.yaml` asserts `email_verified` for the users of the development provider unless their attribute says otherwise, and the browser tests create a user per test through authentik's API and delete it afterwards. The tenant-scoped write of the two-tab test is the rename of a tenant, `PATCH /v1/tenants/{tenantId}` with `can_manage_tenant`, denied in production until `GM-7`. A last-used tenant that is no longer accessible is shown by a kernel test of `web`, and a tenant URL of another user by a browser test; the membership gate of the APIs is `GM-107`. The implementing session chose: the `Tenancy` module of `web` over `identity.client`; `/` lists the tenants of the user and sends a user without one to `/welcome`, the onboarding; a login that would land on `/` enters the tenant of the sign-up or the last-used tenant while it is one of the user's active tenants, unless it was asked to return to `/` (the `target` of `/login`, or the restart of a login after a refused token, which the owner decided after the first review round); `TenantAccessGate` (`kernel.request`, priority 6) lets a tenant page in only for such a tenant, looked up in the pages of `GET /v1/me/tenants`, at most 20, and redirects any other to `/` with a warning; `SELF_SIGNUP` read by `web` too, for the automatic sign-up, the button of the onboarding and the link to a new organization; the two creating forms send an idempotency key generated with the form; the 403 `permission-denied` keeps its error page, since a problem type registered as form errors would turn every such 403 of a page into a 500; no Live Component on a tenant page yet.

### Surprises

- `SignsIn` of the kernel tests of `web` asserted that a login lands on `/`; a last-used tenant that an earlier test left in Valkey made the order of the tests matter, so `StubOidcProvider::start()` forgets every last-used tenant.
- The session strategy of Symfony migrates the session at login and keeps its attributes, so the mark of a login asked to return to a page survives the login; it is told by the path and query of the page and forgotten once read.
- Turbo 8 prefetches a link when the pointer rests on it, with `X-Sec-Purpose: prefetch`, and shows that answer when the link is clicked soon after, without another request. A prefetch of a tenant page must not make it the last-used tenant, and the click on a prefetched link would never reach the server, so the links into another tenant are not prefetched, and a prefetch from a page of the same tenant, by its `Referer`, counts as using it. `GETEX` with `EX` (Valkey 9.2, phpredis 6.4 `getEx()`) reads the value and extends its life in one command.

## Data services

Verified on 2026-12-10 by `GM-36` on linux/amd64 with Docker Engine 29.10.1 and Compose 5.1.3. `make test-infra` checks the role model and the clients.

| Component | Image digest | Notes |
|---|---|---|
| PostgreSQL 19.0 | `sha256:4ea94de574c17f0372722806c949757050fbb1cd7648410fe45d6bba275cc00e` | Debian 13 (`19.0-2.pgdg13+1`), the same base as the PHP images. The image's default locale `en_US.utf8` is kept |
| Valkey 9.2.2 | `sha256:1789cb9924bde095461d6d1f4543deefa5929aaff7808a86f4b8f0f275a60b91` | Default configuration: RDB snapshots in the `valkey-data` volume, no password |
| Mailpit 1.34.1 | `sha256:1c0beb8db617aa61841cfcbb166529a6c246f606059038e3b0bf08d609fbfb3d` | Messages kept in memory; the image's own health check (`/mailpit readyz`) |

### Surprises

- Since PostgreSQL 18 the official image keeps its data in `/var/lib/postgresql/<major>/docker` and declares the volume at `/var/lib/postgresql`. A volume mounted at the old `/var/lib/postgresql/data` is not used.
- During the first initialisation the image runs a temporary server that listens on the Unix socket only. A health check through the socket reports ready too early; `pg_isready --host=127.0.0.1` waits for the real server.
- `docker compose up --wait` handles a one-shot container badly. One that is still running when the wait starts counts as ready, so `make up` would return before it finished and miss its failure; one that has already exited with 0 fails the wait with `container ... exited (0)`, unless another service depends on it with `service_completed_successfully`. Which of the two happens depends on timing. `postgres-init` therefore idles after `init.sh` and turns healthy through a marker file.
- `up` leaves a running container with an unchanged configuration alone, and the content of a bind-mounted script is not part of that configuration. `make up` therefore recreates `postgres-init` after starting the stack; on a fresh stack `init.sh` runs twice.
- The image sets `POSTGRES_PASSWORD` for the superuser only when it creates the data directory. With a changed password `postgres-init` cannot log in, and `make up` fails until `make reset`.
- By default every role may call `lo_create`, `lo_creat` and `lo_from_bytea`, so the privileges of a table do not stop a role from storing data in large objects. `init.sh` revokes them in each database, because `pg_proc` is per database.
- A superuser's `REVOKE` acts as the owner of the object, so it does not remove a privilege that another role passed on with a grant option, and it fails on dependent privileges without `CASCADE`. `init.sh` revokes with `CASCADE` from every grantee except the owner.
- By default PostgreSQL grants `EXECUTE` on every new function to `PUBLIC`. Only the global form, `ALTER DEFAULT PRIVILEGES FOR ROLE ... REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC`, removes that; the `IN SCHEMA` form can only add privileges.
- The PHP 8.6 build of phpredis 6.4.0RC3 returns `true` for a `PING` without an argument.

## Rate limits

Added on 2026-12-24 by `GM-69` with Symfony RateLimiter 8.2.1, phpredis 6.4.0RC3 and Valkey 9.2.2. `ValkeyWindowTest` and `RequestLimitTest` of `platform-rate-limit` and `RateLimitTest` of `web` and `identity` pin the behaviour. [Rate limits](conventions/rate-limits.md) is the guide.

Decided by the owner on 2026-12-24 for `GM-69`:

- 120 requests a minute of a client address for each limiter of `web`; 300, for large offices, and 60 were turned down;
- in `identity`, 30 a minute of a principal for looking up and accepting invitations, for creating and resending them, and for the logout; the login hook and the sign-up have no limit, since a refused login hook fails the login (`GM-157` gave the login hook one, once each call left an entry in the audit log);
- without Valkey the new limits let every request pass, with a warning and a metric; the bootstrap token and the invitation emails stay closed;
- `/csp-reports` is limited at the edge only (`GM-149`), since counting a report costs `web` as much as answering it;
- an atomic counter in Valkey behind the interfaces of Symfony RateLimiter, in place of its storage with a lock, a deviation from the story. The bootstrap and the email limits use it too, and `identity` needs `symfony/lock` no more.

The implementing session chose: a package of its own, since only `web` and `identity` need it; a fixed window that begins with the first request; the /64 network of an IPv6 client; the limits by address before the firewall, so that a refused request reads and starts no session; one limiter for every way to start a login; the problem type `too-many-requests`, which a 429 without a class had before; a page of 429 in `web` in place of the error page of 500 for a 429 of an API without a page that stays; one log line per window and client, without the address.

Surprises:

- The limiters of Symfony read and write their state in two steps under a lock. `RedisStore` cannot block, so `acquire(true)` tries again about every 100 ms without a limit of time, and the lock lives 300 s: a worker that dies while it holds the lock would stop every request of the same client for that long.
- The routes of the login do not see every login that starts: a page opened without one goes to the provider from the exception listener of the firewall, which first keeps the page in a new session. `LimitLoginStarts` runs before it.
- Listeners of the same priority run in the order of their bundles, so `PlatformRateLimitBundle` stands before `PlatformTenancyBundle`, and a request over the limit costs no permission check.

### Limit of a client at the edge

Added on 2026-12-24 by `GM-149` with Traefik 3.8.1 and Valkey 9.2.2. `make test-edge` and `make test-chart` pin it. [Rate limits](conventions/rate-limits.md#at-the-edge) is the guide.

Measured before, without a limit, from the access log of Traefik:

| Client | Requests to `web` or the APIs | Most in 1 s | Most in 60 s | Burst that refuses nothing at 50 a second |
|---|---|---|---|---|
| the browser of `make test-e2e` to `web` | 3134, 2340 of them assets | 66 | 623 | 36 |
| `web` to the APIs in `make test-e2e` | 1649 | 32 | 366 | 3 |
| `web` to the APIs in `make test-login` and `make test-conformance` | 77 | 39 | 77 | 11 |

Decided by the owner on 2026-12-24 for `GM-149`:

- 50 requests a second and 250 at once of one client; 100 with 500 and 20 with 150 were turned down;
- no `inFlightReq`: only a limit below the 4 threads of a pod would protect them, and it would break the load of one page;
- one count in Valkey or the Redis of the cell for all instances of Traefik, although an outage of it then answers 500; a count per instance was turned down;
- in development `web` keeps calling the APIs through Traefik, as one client.

The implementing session chose: one middleware and so one count for `web` and the APIs; the /64 network of an IPv6 client, as `platform-rate-limit` counts; 500 ms to connect to Valkey and 1 s for an answer; the metrics of Traefik over OTLP to the Collector in place of an access log, which would hold addresses and paths.

Surprises:

- Without `redis` each router has a count of its own for the same middleware, so the two routers of `web` would double the limit. With `redis`, since Traefik 3.4, the key is the middleware and the client.
- Traefik forgets a client 2 s after its last request, whatever the burst. Measured: 254 requests passed, 57 a second later, and 254 again after each pause of 2.2 s.
- `ipStrategy.depth` reads `X-Forwarded-For`, which Traefik removes from an untrusted client. The client is then the empty text, and all clients share one count. The same goes for `excludedIPs`.
- The default client of `inFlightReq` is the host of the request, not the address as for `rateLimit`.
- The Kubernetes provider refuses a `redis.secret` without both `username` and `password`; `default` is the user of a Redis with a password only.
- With Valkey stopped a request answered 500 after 1.8 s, with Valkey paused after 1 to 2 s.
- The metrics of a router count the answers of its middlewares, so `traefik_router_requests_total` holds the 429 and the 500 of the limit.

## Connection to Valkey

Verified on 2026-12-24 by `GM-143` on linux/amd64 with PHP 8.6.0, phpredis 6.4.0RC3, Symfony Cache and DependencyInjection 8.2.1, Valkey 9.2.2 and FrankenPHP 1.14.1. `ValkeyConnectionTest` of `platform-api` pins the behaviour of the connection, `UnreachableValkeyTest` of `web`, `identity`, `audit` and the template that a service and its cache pools use it.

Decided by the owner on 2026-12-24 for `GM-143`:

- 0.5 s for a connect and 1 s for an answer. The readiness probe of Kubernetes gives up after 1 s, and `web` waits 5 s for an API. A command takes less than 1 ms here. Linux sends a lost packet of an open connection again after about 0.2 s, so 1 s survives two losses, but that of a connect only after 1 s, so one lost packet fails a connect;
- one wait per request or message, not one per command, and no pause beyond the request (one that runs longer than the 5 s of the pause may wait again), so that a Valkey that is back is used at once;
- the connection recovers after an outage, which it did not before, although the story did not name it;
- one place for the values, the shared `ValkeyConnection`, in place of `REDIS_URL` in every `.env` and in the chart, as the story had it.

The implementing session chose: the cache pools on the `Redis` service instead of a connection of their own, since the tokens of a request are checked with the discovery documents and keys of `cache.security.discovery`; a pause of 5 s in a process without `kernel.reset`; one attempt to open a closed connection again; and a class that extends `RedisProxy` of Symfony Cache, which is `@internal`, since Symfony Lock, the session handler and `RedisAdapter` need a `Redis`.

One wait per request has a price when Valkey only stalls: a command that takes longer than 1 s fails the rest of its request too, though Valkey answers again. A token refresh of `web` that meets this between the answer of the provider and the write loses the new tokens, and the user may have to sign in again. In `identity` a revocation cannot record that its user is to be checked with higher consistency, as without Valkey at all, so for up to 10 s that user may get a cached answer.

### Measured

With an address that drops every packet, in a worker of the prod kernel:

| Request | Before, 30 s | With a timeout of 1 s alone | Now |
|---|---|---|---|
| `/health/ready` of `web` | 31 s | 1.0 s | 0.51 s |
| `/` of `web` with a session | more than 45 s | 1.0 s | 0.51 s |
| `GET /v1/me` of `identity` | | 2.0 s | 0.51 s |
| `GET /v1/tenants/{tenantId}/me/permissions` of `identity`, denied | | 4.0 s | 0.52 s |
| `POST /v1/me/session` of `identity`, the login hook, without the OpenTelemetry SDK and so a 500 | | 5.2 s | 0.52 s |

A Valkey that takes connections and does not answer costs `web` 1.0 s. The lock of a token refresh lives 30 s and the calls of the provider take at most 15 s, so the few commands under it fit.

### Surprises

- The `read_timeout` of Symfony Cache is 0 by default, which means `default_socket_timeout` of PHP, 60 s.
- When Valkey closed an open connection, phpredis opens it again up to 10 times inside the next command (`Redis::OPT_MAX_RETRIES`), each with the connect timeout, so an address that drops packets cost ten timeouts. The option takes effect only when it is set after `connect()`, which replaces it.
- After these attempts failed, the `Redis` object stays unusable: every later command throws `went away` at once, also when Valkey is back. A lazy connection of Symfony Cache keeps that object, so a worker that got a request while Valkey restarted answered 500 and was not ready until its process ended, which no liveness check noticed.
- `Redis::isConnected()` asks nothing over the network, 0.3 µs. It is false after a failed command and still true for a connection that Valkey closed since the last one.
- `ServicesResetter` skips a service that implements `LazyObjectInterface` and says that it is not initialized, so `ValkeyConnection` says it is during its pause.
- A lazy connection of Symfony Cache implements `ResetInterface`, but a service declared as `class: Redis` gets no `kernel.reset` tag from it. That reset would open a connection per request, about 1.2 ms.
- An address where nothing listens refuses a connect at once and hides all of this in a test. A listener whose accept queue is full drops the packets of a connect.
- The timeouts do not bound the resolution of the host name, which the resolver of the container does.

## Authentik

Verified on 2026-12-10 by `GM-57` on linux/amd64 with Docker Engine 29.10.1 and Compose 5.1.3. `make test-authentik` checks what the blueprints provision, from a container of the dev base image and from the host.

| Component | Image digest | Notes |
|---|---|---|
| authentik 2026.11.0 | `sha256:2621c13c611ef730d1c8bbc807bd4d7e2e786738347352f1c9cc05dcbd005398` | Released 2026-12-03. One image for `server` and `worker`; 2.11 GB uncompressed. Runs as uid 1000 with its own health check, `ak healthcheck` |
| PostgreSQL 18.7 for authentik | `sha256:64c8b0d31e4ab6ea665e8426ea406a94bf52de3c05b3a4a8bf713704eefa9328` | `postgres:18.7-trixie`, Debian 13 (`18.7-1.pgdg13+5`). authentik supports PostgreSQL 14 to 18; 19 is not named. Its superuser `authentik` owns the database |

Settings that differ from the upstream compose file:

- No Docker socket and no root on the worker: upstream mounts the socket to manage outposts, which development does not use.
- `AUTHENTIK_WEB__BASE_URL` is `https://auth.gm.localtest.me`; since 2026.11 authentik does not start without a base URL.
- Startup analytics, the update check and error reporting are off; mail goes to Mailpit.
- The blueprints are mounted read-only at `/blueprints/custom`, beside the built-in ones.
- `authentik-init`, on the dev base image, applies the blueprints of the repository and any failed blueprint again and waits for the result; upstream has no such step.
- The health check keeps the image's command and intervals and adds `start_interval: 2s`, so that `make up` notices the healthy state early; the start period is 300 s, for the migrations of a new database.

### Time

Measured on 2026-12-10 on the machine of the [FrankenPHP base images](#frankenphp-base-images), with the images already pulled.

| Step | Time |
|---|---|
| `make up` after `make reset`, until `authentik-init` is healthy | 3 min 11 s; Authentik alone, from `up` to healthy server and worker on a new database: 2 min 22 s, most of it the migrations. `authentik-init` then waits for the blueprints |
| `make up` on a running stack | 9 s, most of it `authentik-init` applying the blueprints again |
| `make up` after a change of `WEB_OIDC_CLIENT_SECRET` | 43 s: server and worker restart with the new environment |
| `make test-authentik` right after `make up` | 20 s, the token profile included |

The pull of the Authentik image was not timed; it is 2.11 GB uncompressed.

### Surprises

- authentik 2026.11 sets `jit = off` for its own role in its database when it starts (`ALTER ROLE … IN DATABASE … SET jit = off`), if `jit` still has the PostgreSQL default. `init.sh` of the service databases resets every role setting, so an authentik database there would be changed back at every `make up`.
- Server and worker report healthy before the worker has applied the blueprints: for up to about a minute after they turn healthy, many blueprint instances show the status `unknown`, and the client `web` and the test users may not exist yet. `authentik-init` waits until the worker has no blueprint task left in `/api/v3/tasks/tasks/` (`actor_name` and the unfinished `aggregated_status` values), so `make up` returns only then.
- On a new database the worker runs `blueprints_discovery` twice at startup, and each run queues an apply of every blueprint whose last applied hash differs, so every blueprint is applied twice, partly at the same time on the worker's two threads. Two applies of one blueprint can end in a PostgreSQL `deadlock detected`, and when the failing one finishes last its instance stays `error`: the hourly discovery does not apply it again, since the hash the other apply stored matches the file. A status read while the duplicate applies still run can be `successful` and turn `error` a moment later. `web.yaml` also fails while `system/providers-oauth2.yaml` has not yet created the scope mappings it names. `authentik-init` therefore waits until no blueprint task is unfinished, applies again every instance that is not successful, one at a time and before the blueprints of the repository, and then checks every instance. One of three starts on a new database left `default/flow-oobe.yaml` in `error` this way.
- The worker applies a blueprint file again only when its content changes; a changed `!Env` value, such as `WEB_OIDC_CLIENT_SECRET`, is not part of that hash. `authentik-init` therefore applies the blueprints of the repository again at every `make up`.
- A blueprint entry for a user with `state: present` and a `password` sets the password again on every apply, with a new `password_change_date`, and any `present` entry for a user moves its `last_updated` even when nothing differs. Providers, applications and groups stay unchanged. The users are therefore `state: created`, and the groups list their members.
- `authentik_blueprints.metaapplyblueprint` takes the blueprint to apply in `attrs.identifiers`; given as the entry's own `identifiers`, validation fails with `identifiers: This field is required`.
- The worker watches the blueprint directory and applies a changed file again, so editing a blueprint takes effect without a restart.
- `POST /api/v3/managed/blueprints/{uuid}/apply/` only queues the task and answers at once. The outcome, with the importer's warnings, is in `/api/v3/tasks/tasks/?rel_obj_id={uuid}`. Changes made by a blueprint create no `model_created` or `model_updated` events.
- In issuer mode global the issuer is `https://auth.gm.localtest.me/`, while the discovery document stays under the application, at `/application/o/web/.well-known/openid-configuration`, and the end-session endpoint too (`/application/o/web/end-session/`). The discovery URL and the expected issuer are separate settings for that reason.
- The provider signs with the built-in `authentik Self-signed Certificate`; its JWKS at `/application/o/web/jwks/` holds one RS256 key.
- New OAuth2 provider defaults in 2026.11: a reused refresh token revokes its whole family after a grace period of 30 s (`refresh_token_revoke_family_on_reuse`, `refresh_token_reuse_grace_period`), claims are included in the ID token, and the logout method is back-channel.
- Redirect URIs carry a type, `authorization` or `logout`; the post-logout redirect of RP-initiated logout is a `logout` URI.
- The flow executor API (`/api/v3/flows/executor/<slug>/`) answers a JSON POST with a redirect to a GET of the next challenge and needs no CSRF token; `make test-authentik` signs in through it.
- A provider created through the API has no grant types: `grant_types` is empty by default, and the token endpoint then refuses every grant with `invalid_grant`.

### Token profile

Observed on 2026-12-10 by `GM-60` with authentik 2026.11.0, through the authorization code flow with PKCE as `alice`, and read in the source of the image. `docker/authentik/check-tokens.php`, run by `make test-authentik`, checks these points and compares the tokens, normalized, with the fixtures in [docker/authentik/tokens](../docker/authentik/tokens); `make test-authentik tokens=write` writes them again. The default modes are observed on a temporary client that the check creates and deletes; it leaves the issuer mode and the subject mode at authentik's defaults and copies everything else from `web`, the signing key and the token lifetime included.

| Point | Issuer mode global, subject mode user UUID (`web`) | Default issuer mode (per provider) and subject mode (hashed user id) |
|---|---|---|
| Discovery document | `/application/o/<slug>/.well-known/openid-configuration`; nothing answers at the issuer | The same path, which lies under the issuer |
| `iss` | `https://auth.gm.localtest.me/` | `https://auth.gm.localtest.me/application/o/<slug>/` |
| `sub` | The user's UUID | SHA-256 of the user's numeric id and the installation id: 64 hexadecimal digits |
| Access token | A JWS, RS256, header `typ` `JWT`; `aud` and `azp` the client id as a string; 5 minutes | The same, with the signing key and lifetime of `web` |
| ID token | The header and claims of the access token without `azp`, `scope` and `uid` | The same |
| Refresh token | Opaque, 128 characters | The same |

- Both tokens carry the claims of the requested scopes (`email`, `email_verified`, `name`, `given_name`, `preferred_username`, `nickname`, `groups`) and share their `jti`. Since `GM-47` the scope mapping `email` of `web.yaml` sets `email_verified` to `true` unless the email is empty or the user's attribute `email_verified` is `false`; authentik's built-in mapping sets `false` for every user.
- Neither token is typed `at+jwt` (RFC 9068), so Symfony's `enforce_at_jwt_type` has to stay off, and the `oidc` handler then accepts an ID token of the same client as well.
- Another client of the instance gets the same `iss` and `sub`, and its own client id as `aud` and `azp`, never a list. With the same signing key the JWKS of `web` verifies its tokens; the userinfo endpoint accepts them, and introspection by `web` calls them inactive.
- authentik's own defaults for a new provider are no signing key, which signs with HS256 and the client secret so that the JWKS cannot verify the tokens, and an access token lifetime of one hour. The blueprint of `web` sets the signing key and five minutes.
- `iss` is built from the scheme and host of the request that obtains the token. A client that calls the token endpoint at another address, such as the container's own port inside the Docker network, gets another `iss`; services reach authentik at `https://auth.gm.localtest.me` through the alias of `traefik`.
- Introspection needs the credentials of the client that the token was issued to, or of a client whose provider the token's provider lists in `jwt_federation_providers`.
- The userinfo endpoint refuses an ID token with 401 and answers the `nonce` of the authorization request.
- A scope mapping can replace `aud`, with a list too, in both tokens: the claims of the mappings are merged over the standard ones. This is not documented upstream.
- The callback carries no `iss` parameter (RFC 9207), and the discovery document announces none.
- The order of the scopes in `scope` changes from one token to the next.
- `exp` is set when the token is created and `iat` when it is encoded, so `exp - iat` is sometimes 299.
- The installation id lives in the authentik database, so after `make reset` the hashed user id differs; so does the UUID, because the users are created again.

### Authentication events

Observed on 2026-12-24 by `GM-64` with authentik 2026.11.0, and read in the source of the image where the text says so. `docker/authentik/check-events.php`, run by `make test-authentik`, checks the points marked with a check and compares each event, normalized, with the fixtures in [docker/authentik/events](../docker/authentik/events): the answer of the events API, the default body of a webhook and the body a mapping gives. `make test-authentik events=write` writes them again.

What authentik offers:

| Way | What it gives | Limits |
|---|---|---|
| Events API, `/api/v3/events/events/` | Every event for `event_retention`, 365 days by default, oldest or newest first, filtered by `actions`, `client_ip` or `username`. A service account with `authentik_events.view_event` alone reads it | Pages by number of at most 100 events, no cursor. `created` is set before the row is written, so a reader has to overlap its windows and drop the ids it knows. The parameter `created__gte` is ignored without an error; `search=created >= "2026-12-24 00:00"` works. The subject of a user needs a further permission, on the users |
| Webhook, a notification rule with an event matcher policy per action | One POST per event, 1.5 s after the start of the sign-in on an idle stack. A mapping in Python chooses the body and the headers, and can look up the subject | See the delivery below |
| Log of the server | A JSON line `Created Event` with the same content | Without the id of the event |

The events:

| Action | authentik emits it for | Checked |
|---|---|---|
| `login` | A login at authentik. A login of `web` that the session of authentik answers has none, only another `authorize_application`; a refresh of the tokens, granted or refused, has neither | The first two |
| `login_failed` | Each wrong password, also of a deactivated user with the right one, and each unknown user; as read in the source also a wrong one-time code, a failed WebAuthn assertion and a denied Duo push | A wrong password and an unknown user |
| `logout` | A logout whose flow ends the session of authentik; as read in the source also a session that authentik ends because its network or place changed or its user was deactivated | The first |
| `authorize_application` | Each authorization of a client | Yes |

An account lockout has no login event of its own: `authenticator_locked` exists in the source, and counting failures up to a lock needs an Enterprise licence there. An application whose policy refuses the user shows an error page of authentik and never leads back to `web`.

How they map to an audit entry:

- **Principal.** `user` holds the number of the user at authentik, the username and the email, never the `sub` of the tokens, so the event alone gives no principal id. A webhook mapping can add it, `str(ak_user_by(pk=event.user["pk"]).uuid)` for the subject mode user UUID of `web`; another subject mode needs another expression. (Checked)
- **Unknown user.** The number is null, and `username`, `email` and `context.username` hold in clear whatever was typed, which may be a password in the wrong field. The default body of a webhook and the log line hold it too. (Checked)
- **Tenant.** None: a login comes before a tenant is chosen, so it is a fact of the cell.
- **Trace.** The `traceparent` of the request is not kept; `http_request.request_id` is authentik's own. A login that `web` started holds the `state` and the `nonce` of the authorization request in `http_request.args`. (Checked)
- **Personal data.** The username, the email, the client address, the user agent and, with a GeoIP database, the place. The key per data subject that is to encrypt personal fields needs a subject, which an unknown user has not, so such text could never be erased.
- **Secrets.** The password of a failed login and the `id_token_hint` of a logout are masked. (Checked)

How a webhook is delivered:

- Not in order: of three failed logins the third arrived before the second.
- At least once, and not for ever: an answer other than a 2xx and a refused connection are tried again: the first retry was due 18 and 28 s later, and one arrived up to 20 s after it was due; the delay grows and there are at most 5 retries (`worker.task_max_retries`), as read in the source; then the task is rejected, and only the events API still has the event. That the first one is queued is checked.
- Once per member of the destination group of the rule, so `send_once` belongs on the transport.
- The queue is in the database of authentik: with the worker stopped, the webhook came once it ran again. The event and its task are written one after the other, not in one transaction, as read in the source, so a crash in between sends nothing.
- A receiver that does not answer stops authentik: the worker has one process with two threads and waits 30 s for an answer, so two hanging webhooks delayed every other background task from 0.4 s to 26.8 s.

authentik deletes the events of a user together with the user (`gdpr_compliance`, on by default), while an audit log that had taken them would keep them. (Checked)

What `web` observes with any provider:

| Moment | What is known | Today |
|---|---|---|
| Successful callback | The user, the access token, the trace | An entry of the log of the cell since `GM-157`, see [Recorded logins](#recorded-logins) |
| Logout in `web` | The same | An entry of the log of the cell since `GM-59` |
| Another tenant than the last one | The user, the tenant, the trace | An entry of the log of the tenant entered since `GM-159`, see [Recorded switches of the tenant](#recorded-switches-of-the-tenant) |
| Refused refresh | The user of the session, but no valid access token to report it with | A log line, then a new login |
| Failed callback: an unknown `state`, an error of the provider, a failed exchange of the code | A reason and no user | The page `/login/failed`, and since `GM-158` a log line and a count in `login.failures`, see [Failed login callbacks](#failed-login-callbacks) |
| Wrong password, unknown user, lockout, a refused application at the provider | Nothing: the browser never comes back | Nothing |

An adapter, had the owner chosen one, would belong into `identity`, which derives the principal id and writes the authentication events of the cell to its outbox; `audit` only consumes. authentik signs no webhook and gets no token for it: a mapping can add a header with a fixed secret, which whoever may read the mapping at authentik knows. A reader of the events API needs a token of authentik instead and no endpoint of ours, keeps its place across retries and outages, and is the better way of the two. Either is a caller without a permission, so its command would be `#[NoPermissionRequired]`, and it needs a limit, since anybody can fail a login.

Ory Hydra was not tried here: it holds neither users nor passwords, so the application that shows its login page is the one to know of a failed login.

Decided by the owner on 2026-12-24 for `GM-64`, recorded as ADR-022: the audit log takes authentication events only from what `web` observes, the same with every provider, and no adapter for the events of a provider is built, so failed passwords stay in the log of the provider; login and logout become a kind of entry of their own, `authentication`, beside `change` and `read`; a failed login without a user is no entry but a log line and a metric by reason, so every entry keeps an actor and nobody can fill the log without signing in; besides the login the switch of the tenant is recorded, in the log of the tenant that the user enters, while a refused refresh stays a log line.

### Recorded logins

Added on 2026-12-24 by `GM-157`. `RecordedLoginTest` of `identity`, `AuditKindTest` of `audit` and `AuthenticationEntriesTest` of `tests/e2e` pin it, and `make test-conformance` checks it with both providers. [Logins and logouts](conventions/audit.md#logins-and-logouts) is the guide.

Decided by the owner on 2026-12-24 for `GM-157`:

- `POST /v1/me/session` stands for a completed login only, and `web` renews the record of the user after a refresh with `PUT /v1/me/session`; a field in the body of the POST and a second call for the entry were turned down;
- a login whose entry cannot be written fails, unlike a logout: the entry is written with the record of the user, in one transaction and one database, so a login has hardly another way to fail than before;
- 30 logins a minute of a user at `identity`, which passes without Valkey, since each call leaves an entry; this changes the decision of `GM-69`.

The implementing session chose: the limiter `login` with `LOGINS_PER_USER_AND_MINUTE`; the version 0.7.0 of the event catalog for the new action; the page of the audit log of `web` as it is, since the log of a tenant has no entry of the kind `authentication` until the switch of the tenant is recorded.

### Recorded switches of the tenant

Added on 2026-12-24 by `GM-159`. `ReportTenantSwitchTest` and `LastUsedTenantTest` of `web`, `EnterTenantApiTest` of `identity`, `AccessAuditContractTest` of `audit` and `TenantSwitchEntriesTest` of `tests/e2e` pin it. [Switches of the tenant](conventions/audit.md#switches-of-the-tenant) is the guide.

Decided by the owner on 2026-12-24 for `GM-159`:

- every change of the last-used tenant is a switch, also from none, as after a sign-up, an invitation or 30 days; a login that returns to the last-used tenant is none; only a switch from a known tenant, and an entry for the first tenant of every login, were turned down;
- 30 switches a minute of a user at `identity`, which passes without Valkey; reporting a tenant once an hour at most was turned down, so two tabs on two tenants leave an entry for each page that alternates;
- the page of the audit log shows them on demand only;
- the event `audit.authentication.recorded.v1`, the counterpart of the cell's type for a tenant, whose entry has the tenant as its resource and never names the tenant the user came from;
- `POST /v1/tenants/{tenantId}/me/session` takes the report, without an idempotency key, as the login hook does.

The implementing session chose: the report after the response, so that the page waits for nothing and a lost report is a warning; the action `tenant-switch`; the version 0.8.0 of the event catalog; the permission `can_view_tenant` for the command; that a sign-up no longer writes the last-used tenant itself, or the first tenant of a user would have no entry.

Found on the way: `SET … EX … GET` answers `false` in phpredis both for a key that did not exist and for an error such as `WRONGTYPE` or `OOM`, and only `getLastError()` tells the two apart. A failed connection throws instead. The server span of a request ends with `HttpKernel::terminate()`, so a call of a `kernel.terminate` listener is still in the trace of the page.

## Symfony security and OIDC

Read on 2026-12-10 by `GM-60` in the source of `symfony/security-http` and `symfony/security-bundle` 8.2.1 and in the 8.2 documentation.

- `access_token` with the `oidc` handler: `audience` takes a list, and `aud`, a string or a list, has to name one of them; `azp` is not checked. `issuers` defaults to what the discovery documents announce. `discovery.base_uri` resolves `.well-known/openid-configuration` as a relative URL, so a base with a path ends with a slash. `algorithms` defaults to `RS256`. `iat`, `exp`, `aud` and `iss` are required, `nbf` is checked when present.
- `enforce_at_jwt_type` defaults to false in 8.2 and to true in 9.0; leaving it unset triggers a deprecation.
- The `oidc` handler refuses two discovery documents that announce the same issuer, so with one issuer per cell every API reads one discovery document, and every client whose tokens reach the APIs signs with the key that document publishes.
- `oidc_user_info` calls the userinfo endpoint on every request, does not cache the answer, and checks neither the issuer nor an audience.
- An `oauth2` handler validates tokens by introspection (RFC 7662), with `issuer`, `audience` and a cache.
- `oidc_login` takes one provider per firewall: `provider_uri` is the issuer, and `discovery_uri` a discovery document elsewhere, whose announced issuer is still compared with `provider_uri`, a trailing slash aside. It checks the ID token's `iss` against the issuer that discovery announces, `aud` against `client_id`, `azp` when present, and `nonce`, and requires `sub`. The `iss` parameter of the callback is required only when discovery announces it.
- `oidc_login` keeps the tokens in the attributes `oauth2_access_token`, `oidc_id_token`, `oauth2_refresh_token` and `oauth2_access_token_expires_at` of the security token; the 8.2 blog post names the first one `oidc_access_token`. Its default paths are `/oidc/start` and `/oidc/callback`.
- `oidc_login` in 8.2.1 offers RP-initiated logout (`enable_end_session`) and back-channel logout (`backchannel_logout`), and refreshes tokens (`refresh_access_token`), see [Refresh of the tokens](#refresh-of-the-tokens).
- Verified by `GM-63` against authentik: `provider_uri` set to the issuer and `discovery_uri` to the document under `/application/o/web/` work together; `client_secret_basic` authenticates the client; with `user_data_source: userinfo` the claims of the `profile` and `email` scopes arrive; `offline_access` brings a refresh token. An unauthenticated request starts the login at the entry point, which keeps the URL it came from, and the callback returns there.

### Failed login callbacks

Added on 2026-12-24 by `GM-158`, with `symfony/security-http` 8.2.2. `CountFailedCallbacksTest` of `web` pins it. [Failed logins](runbooks/cell-deployment.md#failed-logins) explains the reasons to an operator.

Decided by the owner on 2026-12-24 for `GM-158`:

- a failure of a started login that the story does not name counts under the nearest of its reasons: before the exchange of the code, such as another `iss`, no `code` or no discovery document, as `provider-error`, and from the exchange on, such as an invalid ID token, no keys or no claims of the user, as `code-exchange`; a reason of its own was turned down;
- a fifth reason, `internal-error`, for a failure of `web` itself, such as without Valkey, a deviation from the four of the story, so that the counter also rises when nobody can sign in because of `web`;
- the line `Authenticator failed.` that Symfony writes at `info` stays, although it may quote the `error_description` of the provider, since it alone names the cause.

The implementing session chose: the metric `login.failures` with the label `reason`; one warning per callback; `unknown-state` for a callback without a state, or with a parameter that is no text, a 400; a callback of a user who is signed in, such as a reloaded one, counts too; one over its rate limit does not, since `rate_limit.requests` has it.

Surprises:

- `oidc_login` throws a plain `AuthenticationException` for an unknown state, an error of the provider and a failed exchange alike; only the message differs. `web` tells them apart by what `oidc_login` did: it removes the login from the session once the state matched, whatever comes next, and it calls `exchangeCode()` of its client only when the provider granted the login.
- `oidc_login` reads the discovery document after it matched the state, so a provider that is away fails a callback there when the cached document expired.
- A failure in a listener of `LoginSuccessEvent`, such as the login hook, is no `LoginFailureEvent` but an exception of the request.

## Service API authentication

Verified on 2026-12-10 by `GM-66` with the lockfile of `apps/identity`: Symfony 8.2.1 (SecurityBundle, HttpClient), web-token/jwt-library 4.3.1 and API Platform 5.0.13, on PHP 8.6.0 in FrankenPHP 1.14.1 worker mode, against authentik 2026.11.0 and PostgreSQL 19.0. `make test-login` calls the login hook and `GET /v1/me` of `identity` with the access token of `alice` through Traefik.

- `security.yaml` picks the token handler of `access_token` when the container compiles, and the prod image compiles it at build time without the environment. `ConfiguredAccessTokenHandler` of `platform-security` therefore builds Symfony's `OidcTokenHandler` or `OidcUserInfoTokenHandler` itself, at runtime, from `OIDC_ACCESS_TOKEN_HANDLER`, and the firewall names it as a custom `token_handler`.
- `OidcTokenHandler::enableDiscovery()` with a client keyed by an issuer refuses a discovery document that announces another issuer, and verifies a token only with the keys of the issuer in its `iss`. The handler of `platform-security` keys its client by `OIDC_ISSUER`. The discovery document and the key sets are cached in `cache.security.discovery` under `platform_security.access_token.<handler>.<hash of the discovery URL and the issuer>`, so a changed setting does not read an entry of the old one; `oidc_user_info` caches the document without expiry. In development `identity` fetched the discovery document and the JWKS of authentik once.
- `OidcTokenHandler` builds its `OidcDiscovery` without an issuer, and then nothing refuses a discovery URL over plain HTTP. `OidcSettings` refuses one unless its host is a loopback, as `OidcDiscovery::isSecureUrl()` decides.
- Without `entry_point` and `failure_handler`, the `access_token` authenticator answers a missing or refused token with a `text/plain` 401. The firewall's exception listener sets that response before `platform-api` sees the exception, so `BearerChallenge` is both. A refused token only logs its reason, at info on the `security` channel, such as `Unsupported input.` for a string that is no JWT.
- The router listener runs before the firewall, so an unknown route answers 404 even without a token.
- Symfony's `oidc` handler puts every claim of the token into the attributes of the user badge, and `oidc_user_info` the answer of the userinfo endpoint. With `oidc_user_info` the `azp` check therefore acts only when that answer carries one.
- API Platform 5 leaves out a null property unless the resource sets `skip_null_values: false` in its normalization context; `MeResource` sets it, so `displayName` and `email` are always present.
- A `Post` operation with `input: false` takes a request without a body and without `Content-Type`.
- PostgreSQL aborts the transaction at a unique violation. DBAL 4 nests `Connection::transactional()` in a savepoint, so the insert of the login hook rolls back to the savepoint alone when a concurrent first call inserted the record, and the transaction of the command goes on: ten first calls leave one row. The repository updates only when the name or the email differ from the record it read.
- `SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY` makes PostgreSQL refuse a write in every later transaction of the session, autocommit statements included, with `SQLSTATE 25006`; the test of `GET /v1/me` relies on it.

### The service template

Verified on 2026-12-24 by `GM-128` with the lockfile of `templates/service`: symfony/security-bundle, -core and -http 8.2.2, symfony/security-csrf 8.2.0, web-token/jwt-library 4.3.2 and spomky-labs/pki-framework 1.7.0. `AuthenticationTest` and `ExampleApiTest` of the template and `make test-new-service` pin the behaviour.

Decided by the owner on 2026-12-24 for `GM-128`: the `Example` module requires `can_view_tenant` and `can_manage_tenant`, which the model defines, in place of permissions of its own, so the tests of the template ask OpenFGA as those of `audit` do and a generated service answers a real token without a change of the model; and `NoAuthentication`, `DevelopmentPrincipal` and `StubPermissionChecker` are gone from `platform-cqrs`, so no environment has a principal or a checker by default.

- Composer refused 8.2.1 of symfony/security-bundle and -http for the new packages of the lockfile because of security advisories and locked 8.2.2, as it did for symfony/http-client with GM-102.
- The firewall builds its token handler and its user provider for every request, so a service without the OIDC settings or `CELL_NAMESPACE` answers 500 even to a request without a token, and only the health endpoints work.
- Without a `PermissionChecker` the container fails to build with the `ServiceNotFoundException` of Symfony, which names the missing service, since `PermissionMiddleware` of both buses needs it; no compiler pass is needed for it. `CurrentPrincipal` may be missing where nothing uses it, as in `notification`.

## Service identities

Verified on 2026-12-24 by `GM-75` with authentik 2026.11.0 and Ory Hydra v26.2.0, whose token endpoints were called directly, and with the lockfile of `packages/platform-security`: Symfony 8.2.1 (SecurityHttp, HttpClient, Lock, Cache), phpredis and Valkey as in [Data services](#data-services). `make test-conformance` calls `identity` and `audit` as a service at both providers, and `make test-authentik` checks the clients. [Service identities](conventions/service-identities.md) is the guide.

The token that the client credentials grant gives a client:

| Point | authentik | Ory Hydra, a client with `access_token_strategy: jwt` |
|---|---|---|
| `iss` | That of the tokens of `web`, in issuer mode global | That of the tokens of `web` |
| `aud` | The client id as a string, whatever `audience` the request names | A list: the `audience` of the request, which the client must list, and empty without one |
| Client | `azp`; no `client_id` | `client_id`; no `azp` |
| `sub` | The UUID of the service account `ak-<provider>-client_credentials`, which authentik creates at the first token and which stays the same | The client id |
| Claims of a person | None without scope mappings | None |
| `token_type`, `expires_in` | `Bearer`, 300 | `bearer`, 299 or less |
| Signing key | That of `web`, as the blueprint sets it | One of its JWKS |
| ID token | One beside the access token, without `azp`, which the APIs refuse for its audience | None |
| A wrong secret | 400 `invalid_grant` | 401 `invalid_client` |

### Surprises

- The userinfo endpoint of Hydra answers an access token of the client credentials grant with `iss`, `iat` and `aud`, the client id, and neither `sub` nor any other claim, so Symfony's `oidc_user_info` handler refuses it.
- A lazy connection of Symfony Cache that cannot connect throws the `InvalidArgumentException` of Symfony Cache, not a `RedisException`; `RedisStore` of Symfony Lock on it ends in a `LockAcquiringException`, since `Lock::acquire()` wraps every exception.
- `AccessTokenAuthenticator` replaces the user loader of a badge only when it is a `FallbackUserLoader`, so a token handler that gives the badge a loader of its own chooses the user without the user provider of the firewall.
- The client credentials grant of authentik also takes `username` and `password`, any user and an app password of theirs, and then compares no client secret: `ClientCredentialsTokenRequest` checks only the policies of the application, and an application without a binding admits everybody. A user may create an app password on their own, so `bob` got an access token with the `azp` `service-identity`, which the APIs would have taken for that of `service:identity`. The policy of each application in `services.yaml` therefore admits only the generated account of its client, and `make test-authentik` tries it as `bob`.
- The access token of a service without a person passes every check of a user token but its client, so the client alone tells the two apart.

Decided by the owner on 2026-12-24 for `GM-75`:

- the whole mechanism is built, although no service calls another one: only `web` calls the APIs, with the token of the user, and the Temporal activities planned in GM-86 and GM-94 run in the service they change. The clients exist in the blueprints, and no container and no cell gets a secret before a service calls another one;
- the token of a service is a signed JWT in every cell, also where those of the users are opaque and the userinfo endpoint answers them, rather than recognised by the `aud` of Hydra's userinfo answer, which no specification defines, or by introspection, which ADR-020 rejected;
- no service gets a relation in OpenFGA, which the story asked the bootstrap of the cell to write: no message of a service requires a permission. The first need brings its relation, its tuple and its audit;
- a consumer represents the user of the event it handles, for every handler, rather than a handler that says so itself, and a request to an API names no user a service acts for.

The implementing session chose:

- `OIDC_SERVICE_CLIENTS`, a list of `<client id>=<service name>`, rather than a name derived from the client id, and a client in that list or in `OIDC_AUDIENCES`, not in both;
- the token in Valkey encrypted under a key derived from the client secret, so that it needs no setting of its own;
- 30 s before the expiry as the time of the next token, a wait of 6 s for the lock and 5 s for a request, as `web` has them for its refresh;
- `NotAUser` in `platform-cqrs`, for every operation that only a user can call.

## Mock OIDC provider

Verified on 2026-12-11 by `GM-79` on linux/amd64 with Docker Engine 29.10.1 and Compose 5.1.3, against `web` and `identity` with the lockfiles of `main` at 68ab69b. `make test-conformance` runs the login of `web` and the token validation of `identity` against Authentik and against this provider, switched by the settings of ADR-020 alone.

| Component | Image digest | Notes |
|---|---|---|
| Ory Hydra v26.2.0 | `sha256:ff67c7fb5f95074fa53374d41151713554960504b340cd3f95b09e65deaea2a9` | `oryd/hydra`, released 2026-03-20, the latest open-source release; later 26.x releases are Ory Network and enterprise only. Alpine 3.21, 73.7 MB, runs as `nonroot`, has `wget` for the health check. Healthy 2 s after `up`, about 30 MiB of memory |

Chosen by the owner over `ghcr.io/navikt/mock-oauth2-server` 8.0.1 (505 MB, JWT access tokens only) because it issues opaque access tokens, so `oidc_user_info` runs against a real provider, and lets a test sign a user in headless with a fixed subject. Dex issues JWT access tokens; `node-oidc-provider` would need a Node container and a configuration of our own.

Settings in `tests/conformance/compose.yaml`: storage in a PostgreSQL 19 of its own in a tmpfs (see [The store of Hydra](#the-store-of-hydra)), issuer `https://oidc.gm.localtest.me/realm` with `urls.self.public` under the same path, opaque access tokens of five minutes, no login or consent pages, `--sqa-opt-out`.

### Token profile

The profile `hydra` against the profile `authentik`, as `make test-conformance` runs them:

| Point | `authentik` | `hydra` |
|---|---|---|
| Discovery document | `/application/o/web/.well-known/openid-configuration`, not under the issuer | `<issuer>/.well-known/openid-configuration`, under the issuer |
| `iss` | `https://auth.gm.localtest.me/`, with a trailing slash | `https://oidc.gm.localtest.me/realm`, a path without a trailing slash, exactly as configured |
| Subject claim | `sub`, the user's UUID | `oid`, `conformance|alice`, set at the login; `sub` is `alice` |
| Access token | A JWS, RS256; `aud` and `azp` the client id; `oidc` handler | Opaque, `ory_at_…`; `oidc_user_info` handler |
| ID token | RS256, `aud` the client id as a string | RS256, header `typ` `JWT`, `aud` a list with the client id, no `azp` |
| Profile claims | `name`, `preferred_username`, `email` and more | Only what the consent puts into the session: `preferred_username` and `email`, so the display name falls back to the user name |
| Refresh token | Opaque, 128 characters | Opaque, `ory_rt_…` |
| Token response | `token_type` `Bearer` | `token_type` `bearer`, lowercase |

- The userinfo endpoint answers an access token of any client of the instance with `iss`, `sub`, `aud` (a list), `auth_time`, `iat`, `rat` and the claims of the consent session, without `azp`, and refuses the ID token with 401 `request_unauthorized`. With `oidc_user_info` the `azp` check of `platform-security` therefore never acts, and a token of any client of the provider passes, as ADR-020 says.
- Introspection is on the admin port and asks for no client credentials. A client can get JWT access tokens instead (`access_token_strategy: jwt`): `aud` is then the granted audience, a list that is empty unless the consent grants one, with `client_id` and `scp` and no `azp`.

### Surprises

- The discovery document and the JWKS are served at the root of the public port whatever the issuer's path; the endpoints the document announces follow `urls.self.public`. An issuer with a path therefore needs the proxy to strip it, as Traefik does with `/realm`.
- Without `--dev`, Hydra serves plain HTTP on both ports and only warns that HTTPS is disabled; Traefik terminates TLS in front of it, and nothing needs `serve.tls.allow_termination_from`.
- `LOG_LEVEL` takes `warn`, not `warning`; another value stops Hydra at start with a schema error.
- Hydra sends anonymous usage reports to Ory unless it runs with `--sqa-opt-out`.
- The admin API takes a chosen `client_id` when it creates a client, and `PUT /admin/clients/{id}/lifespans` sets the lifetimes of one client's tokens; the conformance check gives a second client eight-second access tokens for the expiry case.
- Login and consent are accepted with `PUT /admin/oauth2/auth/requests/{login,consent}/accept`; `redirect_to` of the answer continues the flow in the browser, which carries Hydra's CSRF cookies from the authorization request.
- The database of Hydra is in memory, so Hydra forgets its clients with it; the conformance check creates them at every run.
- Authentik, seen by the conformance check: the token endpoint called at `http://authentik-server:9000` issues tokens with `iss` `http://authentik-server:9000/`, signed with the key of `web`, which `identity` refuses; a changed `access_token_validity` of a provider takes effect at the next token request.

### Symfony with a second provider

- `oidc_login` signs in against Hydra with the same configuration: an opaque access token, a lowercase `token_type`, an ID token whose `aud` is a list, and `user_identifier_claim` set to `oid`, which the userinfo answer carries.
- `oidc_user_info` works against Hydra, the first real provider it ran against: `identity` asks the userinfo endpoint once per request and reads `OIDC_SUBJECT_CLAIM` from the answer. A token of another provider is refused there, with 401, by the provider's own userinfo endpoint.
- `oidc_login` caches the discovery document under a key derived from its URL, and `platform-security` under one derived from the URL and the issuer, so recreating `web` and `identity` with another profile reads no entry of the previous one.
- `oidc_login` of `symfony/security-http` 8.2.1 fetches the JWKS again for an ID token whose `kid` it does not hold only when the keys it holds were fetched at least 60 s earlier (`ROTATION_COOLDOWN` of `OidcSignatureVerifier`), and the cache outlives a recreated `web`. Hydra makes new keys on every new database, so a login at a Hydra started on one within 60 s of the last fetch of the previous one fails with `The ID token signature is invalid.` and lands on `/login/failed`. `make test-conformance provider=hydra` right after another run of the check therefore failed; a full run, whose Authentik profile comes first, did not. [The keys of a restarted Hydra](#the-keys-of-a-restarted-hydra) says what the check does about it.

### The store of Hydra

Verified on 2026-12-24 for `GM-9` on linux/amd64 with Hydra v26.2.0 and PostgreSQL 19.0, on a Hydra alone that a client signed in to and out of, over and over, while a second request revoked the refresh token during the last redirect of the logout, as `web` does after its logout response.

- `DSN=memory` is SQLite with a shared cache, where a statement that meets a lock of another connection fails at once, whatever the busy timeout. Hydra logs `Unable to serialize access due to a concurrent update in another session`, and the browser lands on `/oauth2/fallbacks/error?error=error&error_description=The+error+is+unrecognizable`. The check `logout` of `make test-conformance` failed with that page in two CI runs, whose Hydra left no log.
- The pool of Hydra has two connections per CPU unless the DSN sets `max_conns`. With one connection Hydra hung for a single user, and with the default for six users on one CPU, until the requests timed out; with 20 it did not.

| Store | One user | Several users at once |
|---|---|---|
| `memory` | 1 of 248 logouts failed with half a CPU, none of 533 with two, none of 315 without the revocation | Three users: 14 of 118 and 6 of 80 logouts failed, and earlier steps of the login too |
| `memory` with `max_conns=1` | Hangs | |
| SQLite file with a write-ahead log | None of 197 failed | Three users: hangs, also with `max_conns=20` |
| PostgreSQL | None of 157 failed | Three users: none of 146 failed; six users: one hang |
| PostgreSQL with `max_conns=20` | | Six users: none of 472 failed |

Decided by the owner on 2026-12-24 for `GM-9`: a PostgreSQL of its own for Hydra, and the logs of Hydra, its migrations and its database printed when `make test-conformance` fails, rather than the logs alone. A retry of the refused step was not tried: it would cover that one step, and Hydra may have used the logout request up by then.

### The keys of a restarted Hydra

Verified on 2026-12-17 for `GM-136` on linux/amd64 against `web` with the lockfile of `main` at 62637fb (Symfony 8.2.1) and Hydra v26.2.0.

- `cache.security.discovery` of `symfony/security-bundle` 8.2.1, the pool of the discovery documents and the JWKS of `oidc_login` and of the `oidc` and `oidc_user_info` handlers, is private, and its parent is `cache.app`: in `web` the Valkey of development, so it outlives a recreated `web`.
- Hydra answers its JWKS with `Cache-Control: private, no-cache, no-store, must-revalidate` and no `max-age`, so `oidc_login` keeps it for its default of 3600 s.
- `bin/console cache:pool:clear cache.security.discovery` empties the private pool through `cache.global_clearer`, in about 0.3 s.
- `PUT /admin/keys/hydra.openid.id-token` of Hydra's admin API replaces the key set of its ID tokens: the JWKS then publishes the key of the request in place of the one Hydra generated. `POST /admin/keys/<set>` answers the keys it generates with their private parameters. The check uses neither.

`make test-conformance` empties the pool in `web` each time it recreates `web`, for every profile and at the restore. `make test-conformance provider=hydra` right after a full run failed at the login of `alice` before, and passes since, also twice in a row. Either step alone would do for runs of the check one after another: a mutant whose restore does not empty the pool passes twice in a row too, while the script of `main` right after it fails; the step before each profile also covers a run that stopped before its restore. CI is not affected either way: each job starts from a fresh stack.

Decided by the owner on 2026-12-17 for `GM-136`: the check empties the discovery cache of `web` whenever it recreates it, rather than giving Hydra signing keys that survive its restarts, which would put a private key of the mock provider into the repository, or waiting out the cooldown when the previous Hydra stopped less than 60 s earlier; CI runs the Hydra profile once, without a second run right after the first. The implementing session chose: the whole pool rather than its JWKS entry alone, whose key is a hash of the `jwks_uri`; at every recreate, the restore included, rather than before the Hydra profile alone, so that the script names no provider there; no change to `web` or its cache settings.

Since 2026-12-24 (`GM-9`) the check empties the pool in `identity` and `audit` too, by the owner's decision. `identity` checks the signed token of a service with the keys it holds, so at a new Hydra it refused that token with a 401 in every run that started right after another on the same stack, seven of seven, with the scripts of `main` and with those of this change, and in none of three after the pools of `identity` and `audit` were emptied by hand.

### The audit API

Verified on 2026-12-17 for `GM-127` on linux/amd64 against `web`, `identity` and `audit` with the lockfiles of `main` at 74d8aed. Since then the check switches `audit` with `web` and `identity` and calls the audit log of a tenant of `alice`, `GET /v1/tenants/{tenantId}/audit-entries`, in every case in which it calls `GET /v1/me` of `identity`: with her stored access token, without one, with an expired one, with one of another issuer or client, and with the tokens of the other profiles' providers. `audit` reads the same settings of ADR-020 and the same firewall of `platform-security` as `identity`, so it accepts and refuses the same tokens.

- In development `audit` asks OpenFGA for `can_view_audit_log` since GM-145, while `StubTenantStatuses` takes every tenant for active. The check takes an active tenant of `alice` from `GET /v1/me/tenants` of `identity`, whose owner tuple `identity` wrote at her sign-up.
- At Authentik `alice` has a tenant after her first login, since the email scope mapping marks her email verified and `web` signs her up. Hydra's tokens carry no `email_verified`, so her logins stay on the onboarding. The check then asks Hydra for another token of `web`, whose consent session carries `email_verified: true` as a JSON boolean, which the userinfo endpoint answers as it is, and signs her up with it through `POST /v1/me/sign-up`; her stored token lists the new tenant, since both carry the same `oid`.
- The sign-up needs a cell with self sign-up. In an invite-only cell (`SELF_SIGNUP=false`) `identity` answers it with the 403 `self-signup-disabled`, so the checks of `audit` fail for want of a tenant while those of `identity` still run.
- A stack on which the check ran once keeps that tenant, so the later logins of Hydra's `alice` land on the landing page rather than the onboarding; a fresh stack, as in CI, shows the onboarding at both logins first.

Decided by the owner on 2026-12-17 for `GM-127`: the check gets the tenant of Hydra's `alice` by signing her up through `identity` with a token whose email Hydra verified, rather than with any ULID, which `audit` in development would accept, or with a tenant written into the database of `identity` and removed again. The implementing session chose: `audit` in every case of `identity` rather than in some of them; the tenant of each profile's `alice` in the token it leaves for the other profiles, so that the restore asks `audit` for a tenant of the principal of that token; the migrations of `audit` before the first profile, as for `identity`; no change to `audit` or to its settings.

### Time

`make test-conformance` on a running stack, before it covered the group claim: 71 to 111 s for both profiles, the restore and the cross-provider check, 62 s before it covered `audit`; 45 to 69 s for `provider=hydra` alone, also right after another run. On a stack it starts from nothing, the first start of Authentik included, about 5 minutes.

## End-to-end tests

Verified on 2026-12-12 by `GM-104` on linux/amd64 with Docker Engine 29.10.1, against a stack started by `make test-e2e`. The suite is the Composer project [tests/e2e](../tests/e2e); its runner is the `e2e` service of [tests/e2e/compose.yaml](../tests/e2e/compose.yaml), built from [tests/e2e/docker/Dockerfile](../tests/e2e/docker/Dockerfile) on the `dev` base image. arm64 was not built.

| Component | Version | Notes |
|---|---|---|
| Playwright PHP | 1.6.0 | `playwright-php/playwright`, a community project (MIT, not Microsoft's). PHP talks JSON-RPC over standard input and output to its Node.js bridge, `vendor/playwright-php/playwright/bin/playwright-server.js`, which requires the `playwright` npm package. Runs on PHP 8.6.0, which upstream does not list |
| PHPUnit | 13.5.2 | As in the other projects |
| Playwright | 1.66.0 | The npm package `playwright`, installed globally in the image at this exact version; the bridge finds it through `NODE_PATH`. Its own `package.json` asks for `^1.62.0` and comes without a lockfile, so `vendor/bin/playwright-install` is not used |
| Chromium | Chrome for Testing 160.0.8195.19 | Playwright's headless shell, revision 1259, with ffmpeg revision 1013 for the videos; `playwright install --with-deps --only-shell chromium` installs both and their Debian 13 packages into `/ms-playwright`, which follows the Playwright version |
| Node.js | 26.15.0 | Active LTS; the binary of `node:26.15.0-trixie-slim`, pinned by digest `sha256:d1bc497dd8ceb2b022365a924f667bca16d1cfe64079911ede70f426a8346818`. Playwright 1.66 needs Node.js 20 or later |
| libnss3-tools | 3.110 | Debian 13 package; `certutil` adds the root CA to Chromium's NSS database |
| axe-core | 4.14.1 | The npm package `axe-core` (MPL-2.0), released 2026-11-16, installed globally in the image at this exact version beside `playwright`; `Accessibility` evaluates its `axe.min.js` in a page and runs the rules tagged `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa` and `wcag22aa` |

Decided by the owner on 2026-12-12: the browser runs through Playwright PHP and PHPUnit, so that tests are PHP like the rest of the repository; Node.js inside the test image is acceptable, because the "no Node" rule is that of the asset pipeline of `web`, and the repository still has no `package.json`, lockfile or `node_modules`, which `make test-assets` checks. The runner is a service of `tests/e2e/compose.yaml`, used by `make test-e2e` only, on the default network, so it reaches `app.gm.localtest.me` and `auth.gm.localtest.me` through the aliases of Traefik whatever ports Traefik publishes on the host. The test user is `alice` of the blueprints, signed in through Authentik's sign-in page once per run, whose cookies the later pages of the run reuse; the cookies stay in the runner's `/tmp`, and each run starts with a new login. A failed test leaves its screenshot, HTML, console log, trace and video in `var/e2e`, which the CI job uploads only when the suite fails, for 14 days. The CI job runs on the paths of `make test-login` but `tests/login/`, on `tests/e2e/`, and on the QA toolchain, which checks the code of `tests/e2e` in that job only. There is no `make init`: the acceptance criterion reads "after `make up`", and `make test-e2e` also sets up what it needs on a fresh clone, as `make up` does.

Decided by the owner on 2026-12-12 for the accessibility baseline (`GM-101`): the automated check is axe-core through this harness, with the rules of WCAG 2.0, 2.1 and 2.2 at levels A and AA and no exception; the gallery shows both themes on one page, so one check covers both, and the app shell is checked with and without `?theme=dark`. The contrast of the theme is a unit test of `web` over the tokens of `app.css`, not a browser check, so it runs in `make qa`: text 4.5:1, the focus ring as the kit draws it and the boundaries of controls 3:1. The tokens that failed it changed, a visible change of the design that the owner accepted: in the light theme `--muted-foreground` 0.556 to 0.54, `--destructive` to Tailwind's red-700, `--input` 0.922 to 0.65, `--ring` 0.708 to 0.27 and `--sidebar-ring` 0.708 to 0.64; in the dark theme `--input` from 15 % to 38 % white and `--ring` 0.556 to 0.78. The first run of axe-core with the new tokens found only the 20 px `Sidebar:MenuAction` (2.5.8), which is 24 px now. The gallery and the routes of the other demos stay in the dev and test environments, the test environment being the twin of development for the kernel tests. The owner checks the toasts and the overlays by hand with Orca on Linux.

Decided by the owner on 2026-12-16 for the smoke test of the vertical slice (`GM-87`): the outbox relay sends each event in a producer span `send <topic>` of its own, a child of the trace context of the event, from the send to its delivery report, while the record and its `traceparent` header keep the context of the event, so the consumer span stays a sibling of the producer span under the server span of the request that wrote the event; the slice test reads the trace of an audit entry from a Jaeger query API at `TRACES_URL`, which the Compose stack sets to the data source proxy of the Jaeger data source of Grafana, through Traefik and for the anonymous viewer, and another deployment to any Jaeger query API the runner reaches, with the bearer token `TRACES_TOKEN` when it needs one; `make test-e2e` itself proves the failure without the consumer, after the whole suite passed: it stops `audit-consumer`, requires the slice test to fail naming the missing audit entry, starts the consumer again and runs the slice test once more on the same stack, so that the suite never needs Docker; every run creates a fresh user through the API of the provider with `PROVIDER_API_TOKEN`, which a cluster gives as the token of a service account that may manage users, in a cell with self sign-up; a stuck event gets a failed producer span at every attempt of the relay, about once a second, without a cap, as the relay logs every attempt. The implementing session chose: `VerticalSliceTest` in `tests/Slice`, in which the new user signs up at the first login and then creates a second organization and its tenant through the forms of `web`, so the trace of the creation starts at a request of `web`; the checks of the trace in `SliceTrace`, which `SliceTraceTest` shows failing for each missing step: every span in the trace of the entry, the server span of `web` as its root, its client span calling the server span of `identity`, producer spans `send audit.events.v1` of `identity` and consumer spans `process audit.events.v1` of `audit` of the same events, compared as sets of event ids so that an event sent or delivered again passes, all children of that server span of `identity`, and an `INSERT audit_entry` of `audit` below a consumer span of each event; the Jaeger answer that the backend holds no such trace as not yet there, a server error or no answer retried within the bound, any other answer, such as the 404 of a wrong `TRACES_URL`, a failure at once; the trace link of `GM-84`, which the slice test follows into Grafana after the API, instead of a test of its own, waiting for Explore under the base URL of the link, its port and path included; `E2E_ARRIVAL_SECONDS`, 60 s by default, as the bound of every wait for the audit log, the trace backend and Grafana, polled every half second, and 15 s while the consumer is stopped; the settings of the runner `APP_URL`, `PROVIDER_URL`, `PROVIDER_API_TOKEN`, `TRACES_URL` and `TRACES_TOKEN`, which replace `AUTH_URL` and `AUTHENTIK_BOOTSTRAP_TOKEN` of the runner; the logs of every container of the profiles since the start of a failed run in `var/e2e/logs/<service>.log` and the last answer of the trace API as `trace.json` among the artifacts of the slice test when it does not pass, which `keepOnFailure()` of `BrowserTestCase` keeps; the attributes of the producer span (`messaging.system`, `messaging.operation.type` and `.name`, `messaging.destination.name`, `messaging.kafka.message.key`, `messaging.message.id` and `cloudevents.event_id`, the event id as a ULID as the consumer span has it) and its status, the error of a failed report or of a refusal, or `No delivery report` when its batch ends otherwise.

### Measured

| | |
|---|---|
| `gm-e2e` | 2,162 MB as `docker image inspect` reports it, the `dev` base image 1,020 MB: Node.js 153 MB, `playwright` 20 MB, the browser with its packages and fonts 653 MB |
| Cold build of the `e2e` stage | 74 s with the base image cached, most of it downloading the browser and the Debian packages |
| The suite | 11 s for four tests: 6 s for the three at the stack, one login through Authentik included, and 5 s for `ArtifactsTest`, which runs four fixture tests in a PHP process of its own |
| `make test-e2e` with the stack running | 18 s; 51 s from a stopped stack |
| The `test-e2e` job | 6 min 7 s on its first run, without caches: 134 s building the images, 202 s for `make test-e2e` with the start of the stack |
| A trace | 10 MB for a test that signs in, most of it screenshots of the sign-in page; 46 KB for a page with a stored login |
| `make test-e2e` on the slice (`GM-87`) | 3 min 29 s with the stack running, twice in a row on the same stack: 2 min 28 s for the 51 tests of the suite, then about a minute for the slice test with `audit-consumer` stopped, which fails after its 15 s bound, and for the slice test again |
| `VerticalSliceTest` | 14 s with the stack running, a login through Authentik, the sign-up and the creation of a tenant included; the entry shows at the first or second load of the audit log, and the trace holds every step of the slice at the first or second read |
| The trace of the creation of a tenant | 363 spans of `web`, `identity` and `audit`, 370 KB as JSON of the Jaeger API |

### Surprises

- Chromium on Linux trusts the certificates of the NSS database in `$HOME/.pki/nssdb`, not those of the system trust store, to which the dev entrypoint adds the root CA for PHP and curl. Without the entrypoint of the image, the first `goto()` fails with `net::ERR_CERT_AUTHORITY_INVALID`.
- `getByTestId()` of Playwright PHP 1.6.0 always builds `[data-testid="…"]` and ignores `selectors()->setTestIdAttribute()`; `BrowserTestCase::testId()` finds the `data-test` marks of `web`.
- A failed expectation of Playwright PHP is an `AssertionException`, a `RuntimeException`, which PHPUnit counts as an error; `BrowserTestCase` registers it as a failure type. The expectations poll from PHP: one on a missing element waits for the 30 s timeout of the action it polls with.
- `toHaveText()` of Playwright PHP's `Expect` checks that the text contains the expected one; `toHaveExactText()` compares it.
- Rector's `AddDoesNotPerformAssertionToNonAssertingTestRector` counts only calls named like `assert…` as assertions and would mark a test that only uses `expect()` as one without; the Rector configuration of `tests/e2e` skips that rule, and `failOnRisky` still fails a test without any assertion.
- Enter in the password field of Authentik's flow did not submit the stage, though it did in the username field; `ProviderLogin` clicks the submit button of each stage.
- PHPUnit 13 marks every method that names the running test and `status()` as internal. `BrowserTestCase` tells a passed test by a `#[PostCondition]` method, which runs only after a test method that passed, and names the artifact directory through `nameWithDataSet()` with an inline ignore.
- `docker compose up --wait` returns once the containers are healthy, which can be before Traefik routes to them; the bootstrap of the suite waits until `web` and Authentik answer through Traefik.
- A video is complete only once its page is closed, and `video()->saveAs()` waits for that; `Recording` reads the path first, closes the context, then copies the file.
- `isClosed()` of Playwright PHP 1.6.0 knows only a page closed through the same object. Its bridge reports no closing, and may announce a tab twice, once from `waitForPopup()` and once by itself, so `pages()` may still hold a closed tab. `Recording::policyViolations()` leaves such a tab out.
- Playwright PHP 1.6.0 has no `waitForTimeout()`; a test waits for a condition with `waitForFunction()` or an expectation.
- In the shadcn kit the ring of an invalid control (`aria-invalid:ring-destructive/20`) replaces the focus ring of an input, a textarea, a checkbox and a native select, so focusing an invalid control changed nothing visible; `aria-invalid:focus-visible:ring-ring/50` in our copies shows the focus over it. `GalleryTest` counts only what is visible: a ring of 0 px or a transparent shadow is no focus indicator.
- The destructive button and badge of the kit draw their focus in `destructive` at 20 % to 40 % instead of the ring, about 1.5:1 to 2.2:1, and their label on the hover tint at 4.4:1. Our copies keep the ring of the kit; the button tints by 15 % on hover (dark 25 %), a badge used as a link by 15 % in both themes.
- Tab moves through the day, the month and the year of an `<input type="date">` while `document.activeElement` stays the input; `GalleryTest` counts it as one control.
- In debug mode TwigBundle adds its profiler extension, whose `twig.profile` records every rendered template, and UX Twig Component enables its profiler, whose `TwigComponentLoggerListener` keeps every rendered component; only the data collectors of a profiler reset them, and `web` has no profiler. A FrankenPHP worker keeps its kernel, so the development worker grew by about 6 MB with each render of the gallery and stopped at the 128 MB of `memory_limit` after about fifteen, with a fatal error as the answer. `web` tags `twig.profile` with `kernel.reset` and turns the profiler of Twig Components off; `WorkerResetTest` holds both.
- A trace holds what a page typed, the password of the test user included, which is the development default of `.env.dist` in CI.
- The data source proxy of Grafana, `/api/datasources/proxy/uid/<uid>/…`, answers the anonymous viewer of the stack with the Jaeger query API of VictoriaTraces, the JSON of VictoriaTraces itself; a trace it does not hold is a `404` with `{"data":[],"errors":[{"code":404,"msg":"trace not found"}]}`. Every tag value comes as text, the span kind as the tag `span.kind`.
- The trace view of Grafana renders only the rows in view, so the text of a span far down a trace of hundreds of spans, such as the spans of `audit` after those of `identity`, is not in the page; the slice test checks the spans through the API and in Grafana only the trace id and the spans at its start.
- The Doctrine instrumentation records every statement, transaction and savepoint of a service six times, each span the child of the one before with the same name: it hooks the methods of every connection and statement class of the DBAL middleware chain, such as `TenantTransactionConnection`. The trace of the creation of a tenant has 363 spans, most of them these; a test that walks it goes by the parents, not by the depth.
- The page that `waitForPopup()` returns belongs to the browser context of the page that opened it, whose Playwright trace records it; the screenshot, HTML and video of a failure are those of the recorded page only.

## Continuous integration

Verified on 2026-12-10 by `GM-51` on GitHub-hosted runners, in the run of the pull request that added the workflow and in a rerun of it. [.github/workflows/ci.yaml](../.github/workflows/ci.yaml) is the workflow of every pull request and push, and [.github/workflows/cold-build.yaml](../.github/workflows/cold-build.yaml) the weekly build without a cache (see [The cold build](#the-cold-build)); [.github/actions/setup](../.github/actions/setup/action.yaml) prepares Docker in every job that needs it but `test-ci`.

| Component | Version | Notes |
|---|---|---|
| Runner image | `ubuntu-24.04` | GitHub-hosted, x64 |
| Docker Engine | 28.0.4 | Preinstalled on the runner, already with the containerd image store, so the setup step leaves the daemon alone. Older than the 29.10 the local stack is verified with; every check passes on it |
| Docker Compose | 5.1.3 | Installed by `docker/setup-compose-action`, the version of the local stack |
| Buildx | 0.33.0 | Installed by `docker/setup-buildx-action` with the `docker` driver |
| Docker Compose and Buildx of `test-ci` | 2.38.2 and 0.39.1 | Preinstalled on the runner, unpinned: `test-ci` goes without the setup step, and its `tests/ci/check-build.sh` only prints bake definitions. Verified on 2026-12-20 by `GM-6` on runner image `ubuntu24/20261129.29` |
| `actions/checkout` | 7.0.1 | Every action is pinned by commit SHA, the release in a comment |
| `actions/cache` | 6.1.0 | Composer downloads in `var/qa/composer/cache`, one key for the repository: `actions/cache/restore` in every job that runs Composer, `actions/cache` with `lookup-only` and its post step in the `cache` job, which alone saves it |
| `docker/setup-compose-action` | 2.4.0 | |
| `docker/setup-buildx-action` | 4.4.1 | |
| `crazy-max/ghaction-github-runtime` | 4.1.0 | Exposes `ACTIONS_RUNTIME_TOKEN` and the cache URLs, which BuildKit's `type=gha` cache needs, to `run` steps |
| Docker Engine of `test-build-cache` | 28.0.4 | `docker:28.0.4-dind@sha256:4de6a5668da5d138bf9c18b29d2702e43c8773daee085087ba4fac61a6d34b7f`, the runners' engine with BuildKit 0.20.2, started by `tests/build-cache/check.sh` with the containerd image store, on the runner and locally; in CI the check fails when the runner's engine is of another version |
| `actions/upload-artifact` | 7.0.2 | The artifacts of a failed run of `make test-e2e`, `var/e2e`, kept 14 days |

### The GitHub Actions cache

Decided by the owner on 2026-12-20 for `GM-139`, after the cache of the repository held 10.74 GB, above its limit of 10 GB, mostly in entries that nothing read: only `main` writes the BuildKit and Composer caches, each has one writer, and every other job, pull request and branch reads the caches of `main`. A new job, `cache`, writes the BuildKit scope of every image that another job builds with the cache, on every push to `main` and on a run by hand on `main`, whatever `plan` selects; `publish-images` writes the scopes of the three prod images it builds anyway, on `main` only. The Composer cache has one key for the repository; the `cache` job saves it on a push to `main` when the key is missing, from an empty cache, after installing every project that a job of CI installs, and a hit does nothing. The entries of the merged pull requests #78 and #79 and of the deleted branch of `GM-6`, 4.9 GB that no run could read any more, were deleted before the change; the per-job Composer entries of `main` are deleted after the merge, and its BuildKit entries are left to eviction. No run by hand: the push of the merge is a full run, as it changes `.github/`.

The implementing session chose: `cache=gha` to read and `cache=gha-write` to read and write, in `tools/build`, `tools/publish-images` and the Makefile; the input `composer` of `.github/actions/setup` with `restore`, `save` and `none`, and no job key any more; `make composer-cache`, which installs the apps, the packages, the QA tools, `templates/service` and `tests/e2e`, since the fixtures of `tests/qa` lock no other package and `tests/kafka-client` runs by hand only; the Composer cache of the `cache` job only on a push, as the story asks, not on a run by hand; one `make build` of the eleven images with the Compose files of `tests/e2e` and `tests/events`; `ignore-error=true` kept on the writes; `make test-new-service` without `cache=gha`, whose only image with a scope, `probe-prod`, has no writer; the binary caches of `docker/setup-compose-action` and `docker/setup-buildx-action`, about 32 MB per ref, left as they are: a job saves them on its own ref when its restore missed, as two jobs of the first run of pull request #80 did after a 429 of the cache service; no job-level concurrency group for the `cache` job, since GitHub cancels a pending job when a third run joins its group, and `ci` fails on a cancelled job.

On 2026-12-20, before the change:

| | Entries | Size |
|---|---|---|
| Every entry | 1463 | 10.74 GB |
| Composer, a key per job and lockfile state | 120 | 5.49 GB |
| BuildKit blobs | 817 | 5.11 GB |
| `main` | 592 | 5.86 GB |
| Merged pull requests and a deleted branch | 871 | 4.88 GB |

`make composer-cache` from an empty cache filled 67 MB in 42 s on this machine, about one per-job entry of before.

The first run of pull request #80, [run 50664814292](https://github.com/GardenManager/platform/actions/runs/50664814292), read the caches of `main` and exported none. Its ref held only the two binary caches afterwards. 29 of its 30 Composer restores took the newest per-job entry of `main` through the prefix, and one was refused with 429. The cache service answered 429 three times in the whole run; in run 50645557131 it had refused 20 of 37 Composer restores alone.

### The layer cache of bake

Decided by the owner on 2026-12-20 for `GM-140`:
- `tools/build` builds in two bake calls: first the base images that the services name as `target:` contexts, into the local image store; then the services, each base as the `docker-image://` context of its tag.
- The Compose files keep their `service:` contexts.
- `make test-build-cache` checks the cache in a CI job of its own.
- CI shows the hits on `main` after the merge, through three reruns of `publish-images` and a full run. A pull request reads only the caches of `main`, whose keys the change replaces.

The cause is docker/buildx#3878, open since 2026-06 and reproduced upstream with BuildKit 0.33.1. A stage built on a `target:` context misses the imported cache from its first step at random, though every record and blob of it is in the cache.

Measured on 2026-12-20 on this machine, each read on a fresh `docker:28.0.4-dind` engine (BuildKit 0.20.2, the runners' engine), with Buildx 0.33.0 and Compose 5.1.3. Each variant filled a `type=local` cache once and read it four times; the fill took the base layers from the local builder, as a cold build of the base failed then (see below).

| Variant | `vendor` stages from the cache (`web`, `identity`, `audit`) | `qa 1/4` from the cache | Read of the prod images | Read of `qa` |
|---|---|---|---|---|
| One bake call, `target:` contexts (before) | 4 of 12 | 0 of 4 | 36 to 50 s | 20 to 24 s |
| One bake call, a symlink as the context path of each target | 4 of 12 | 0 of 4 | 38 to 43 s | 18 s |
| A bake call per target after the base images, `docker-image://` contexts | 12 of 12 | 4 of 4 | 24 to 41 s | 16 to 17 s |
| Two bake calls, `docker-image://` contexts (chosen) | 12 of 12 | 4 of 4 | 20 to 29 s | 15 to 16 s |

- **The `target:` context alone causes the misses.** `qa`, whose context no other target shares, missed in every read. A separate context path per target changed nothing, and the shared repository root of the services in the second call causes no miss.
- **The cache key of `FROM` a local image stays stable while the base image comes from the cache.** The image id of the loaded base differed in every read, since its config holds the time of the build, yet every step after it came from the cache. BuildKit keys an image by the chain of its layers.
- **A Compose build after `tools/build` runs the first steps after a base image again.** With its `target:` contexts it ran `qa 1/4` to `qa 3/4` again (7.3 s); with `docker-image://` contexts it came wholly from the cache (3.4 s). The owner kept the Compose files.
- **The misses in CI before the change:**
  - `qa 1/4` ran again in the `cache` job and in every `qa` build of pull request #81, about 5 s each;
  - in `publish-images` of the merge of `GM-139`, the `vendor` stage of `identity` and `web` ran again, about 10 s each;
  - in `test-e2e` the Chromium install after the base image ran again, 23 s.

  After GM-139 a `type=gha` import took 0.4 to 1.1 s.
- **A warm `make build` takes longer:** 4.1 to 4.4 s before and 6.4 s after on this machine.
- **The cache key of a local image differs between versions of BuildKit.** A cache that Docker Engine 29.10.1 (BuildKit 0.35.1) wrote gave a fresh 28.0.4 engine its base images, but none of the steps after them. `make test-build-cache` therefore writes its cache again on an engine of the runners' version. In CI the writer and every reader run on the same engine.
- **A local cache export of several targets reports harmless errors.** `--cache=local-write:<dir>` of several targets in one bake call on Docker Engine 29.10.1 prints lines such as `ERROR: (*service).Write failed: … ref layer-sha256:… locked for 7.4ms`, and succeeds: BuildKit retries the blob that another export writes at the same time.
- **Composer fails when another process creates a directory of its cache at the same moment.** `test-build-cache` of `GM-161`, whose four services installed at once into an empty cache mount, ended with `/tmp/composer-cache/files/symfony/type-info exists and is not a directory`: Composer asks `is_dir()` and then `file_exists()`, and another install created the directory in between. The mounts are `sharing=locked` since, so the installs run one after the other; four of them took 14 s in place of 9 s from an empty cache on this machine. Six tries without the lock did not repeat the failure here.
- **The base images could not be built without a layer cache then.** install-php-extensions 2.13.4 installed no PEAR (`pear: not found`, then `pecl: not found`) on a fresh engine, because pear.php.net serves its installer empty. `GM-141` fixed it; see [PEAR](#pear).

### The cold build

Decided by the owner on 2026-12-21 for `GM-141`, after the layer caches had hidden for days that the base images no longer built (see [PEAR](#pear)): [.github/workflows/cold-build.yaml](../.github/workflows/cold-build.yaml) builds the FrankenPHP base images without a layer cache every Monday at 04:17 UTC, by hand, and for a pull request that changes `docker/frankenphp/` or the workflow. Its job `cold-build` runs `make test-images` without `cache=` on a fresh runner, whose builder holds no cache: a step before the build fails unless `docker buildx du` reports a total of `0B`. It sets up Docker with `.github/actions/setup` without Composer, uses no layer or Composer cache, and stays out of `ci`, so it never blocks a merge. Only a build without a cache sees a download that broke, such as the PEAR installer or a package of PECL or Debian; the schedule finds one within a week.

The first run, for pull request #83 on Docker Engine 28.0.4, [run 50757369126](https://github.com/GardenManager/platform/actions/runs/50757369126), passed in 2 min 20 s: the builder held `0B`, the PEAR step reported PEAR 1.10.18, the bundled extensions with opentelemetry and redis took 71 s, rdkafka and protobuf 26 s, the dev layer 15 s, and every check of `make test-images` passed.

Decided by the owner on 2026-12-25 for `GM-80`: a job of its own, `cold-build-worker`, builds `frankenphp-worker`, RoadRunner and ext-grpc, in the same workflow, so that the time of `cold-build` stays as it is.

### Security advisories

On 2026-12-24 `GM-161` updated every package with an advisory of Packagist, in every lockfile that held an affected version: 17 Symfony components to 8.2.2 (browser-kit, cache, dom-crawler, error-handler, form, http-client, http-foundation, http-kernel, mailer, mime, monolog-bridge, routing, security-bundle, security-core, security-http, serializer, validator), Twig to 3.32.1, the UX packages Icons, LiveComponent, Toolkit and Turbo to 3.9.1, and `spomky-labs/pki-framework` to 1.7.0, the version the template had; 1.6.5 has the fix too. TwigComponent 3.9.1 came along because LiveComponent 3.9.1 requires it. Nothing else moved, so FrameworkBundle, Config and other components without an advisory are at 8.2.1 in most lockfiles and at 8.2.2 in the newer ones.

Decided by the owner on 2026-12-24 for `GM-161`: [.github/workflows/composer-audit.yaml](../.github/workflows/composer-audit.yaml) runs `make composer-audit` every Monday at 04:47 UTC, by hand, and for a pull request that changes the workflow; it stays out of `ci`, so an advisory published in the meantime blocks no pull request. An abandoned package is reported and fails nothing. `tests/qa/fixtures/composer-audit` keeps a lockfile with a known advisory on purpose.

The advisories that concern a feature of this code base:

| Advisory | Where it concerns us |
|---|---|
| CVE-2026-149601: a session handler without a lock let a concurrent request write a session back that a logout had destroyed | The sessions of `web` in Valkey. `RedisSessionHandler` writes a session it has read only while it still exists. `TokenStoreSessionHandlerTest` pins it |
| CVE-2026-149603: a crafted multipart body made `Request::createFromGlobals()` tell whether a file exists on the server, or open a connection to any host | Every service: each request is built this way, before the firewall, whether its route takes an upload or not |
| CVE-2026-149604, CVE-2026-149606: a subject with invalid UTF-8 or long runs of white space exhausted the memory or took seconds | The subject of the invitation email holds the names of the inviter and the tenant. `notification`, the only sender, had 8.2.2 already |
| CVE-2026-149602, CVE-2026-149622: malformed values, or several lines, of a trusted forwarded header let a client choose its address | The rate limits by address of `web` rely on it, but neither condition holds: no app trusts `Forwarded`, and Traefik sends `X-Forwarded-For` as one line |
| CVE-2026-149629, CVE-2026-151728: a login kept, and a logout did not destroy, a session that was saved before | The login and logout of `web`. No code of ours saves the session earlier |
| CVE-2026-149630: `{exception}` in the message of an exception was replaced with the whole exception in the log, once per occurrence | Every service logs exceptions with placeholders. `ProblemDetailsListener` of `platform-api` had the same flaw for the text of a client, such as a taken name or a reused idempotency key: nine occurrences made a line of 4.5 KB one of 45 KB. It breaks the placeholder up, as Symfony does |
| CVE-2026-152709, CVE-2026-152722, CVE-2026-152727, CVE-2026-152733, CVE-2026-152734: props, redirects and error responses of Live Components | `DesignSystem:DataTable`. Its writable props are two strings, its actions share no name with a mutator, it has no child component and no redirect to a URL of a client |

The other advisories are about features that no code here uses, such as `HttpCache`, remember-me, login links, `UriSigner`, Redis Sentinel and Cluster, S/MIME, the CSV and XML encoders and the sandbox of Twig, or about development tools.

### Run time

The first run of the pull request ran every job, because it changed `.github/`; no cache existed yet. The rerun used the caches the first run wrote.

| Job | First run | Rerun |
|---|---|---|
| Plan | 5 s | 7 s |
| test-ci | 12 s | 7 s |
| Cross-cutting | 2 min 38 s | 56 s |
| qa (each package, the tooling) | 2 min 44 s to 3 min 44 s | 1 min 2 s to 1 min 14 s |
| test-images | 2 min 18 s | 65 s |
| test-edge | 3 min 40 s | 1 min 20 s |
| test-infra | 3 min 1 s | 1 min 38 s |
| test-new-service | 4 min 4 s | 2 min 33 s |
| test-qa | 3 min 59 s | 1 min 10 s |
| Whole run | about 4 min 15 s | about 3 min |

In the rerun every layer of the FrankenPHP base images came from the cache (`CACHED` in the build log, the PECL builds included), and each job restored its Composer downloads from its own key.

### Surprises

- On GitHub Free, a private repository has neither branch protection nor rulesets; the API answers 403. No check can be made required there.
- `docker compose build --print` prints the bake definition Compose would build, with the project's tags and `service:` build contexts turned into `target:` contexts. `docker buildx bake --file -` reads it from standard input.
- `docker buildx bake --set` fails for a target that is not in the definition. `--set '*.cache-from+=…'` appends to a list instead of replacing it.
- A `type=gha` cache scope holds one index. Two targets that write the same scope overwrite each other's index, so `tools/build` gives every service and every base image its own scope and writes it with `mode=max`. Two jobs that write the same scope overwrite each other's index as well, each with an export of its own; only the `cache` job and `publish-images` on `main` write.
- BuildKit's `type=gha` cache needs `ACTIONS_RUNTIME_TOKEN` and the cache URL, which GitHub passes to actions but not to `run` steps.
- The `docker` driver exports caches only with the containerd image store.
- `docker/setup-docker-action` starts a second Docker daemon with its own socket. Traefik watches `/var/run/docker.sock`, the runner's preinstalled daemon, and would not see the containers of the other one, so CI keeps the preinstalled daemon.
- A required check that is skipped counts as passed. The `ci` job therefore runs with `if: always()` and fails itself when a job it needs failed or was cancelled.
- A matrix over an empty list fails the workflow; the per-project job is skipped when `plan` selects no project.
- With `cancel-in-progress: false`, GitHub still cancels a queued run when a newer one joins the same concurrency group. Pushes to `main` therefore get a group per run.
- `actions/cache` saves only under a key it did not restore exactly. With one key for every job that saves, the first job to finish would fix the cache's content until a lockfile changes; so one job saves, after installing every project.
- Two pushes to `main` in quick succession run their `cache` jobs at the same time, each in a concurrency group of its own. The export that ends last sets the index of each scope, so when the older run ends last, pull requests miss the layers of the newer `main` until the next push writes them.
- `actions/cache` with `lookup-only` sets `cache-hit` to `true` on an exact hit and leaves it empty on a miss, not `false`; on a miss its post step saves the path at the end of a job that passed, and on a hit it saves nothing. A composite action runs the post step of an action it uses.
- `docker buildx bake --print` gives `cache-from` and `cache-to` as lists of objects, such as `{"mode":"max","scope":"qa","type":"gha"}`, with Buildx 0.33.0; `tests/ci/check-build.sh` compares only their `type`, `scope` and `mode`. `--set '*.cache-from+=…'` adds every scope to every target of the definition, the base images included.
- `docker buildx bake --print` gives the one output of a prod build without a registry as `{"type":"docker"}` with Compose 5.1.3 and Buildx 0.33.0, and as `{"load":"true","push":"false","type":"docker"}` with the runner's preinstalled Compose 2.38.2 and Buildx 0.39.1. `tests/ci/check-build.sh` therefore compares only the number and the types of the outputs. It reads the definition by the layout Buildx prints it in, the targets indented by four spaces and their keys by six; another layout fails every check of its outputs and tags, and never passes one.

## Deployment

For GM-93 the owner chose a thin Helm chart of the vertical slice, `deploy/charts/garden-manager`, which GM-100 made [the chart of a whole cell](#the-chart-of-a-whole-cell), and keeps what is specific to a cell, its Argo CD Application, its values and its OIDC client, in the GitOps repository of its cluster: for the homelab, the owner's home-ops, whose Application takes the values from there and the chart from this repository. [Deploy a cell](runbooks/cell-deployment.md) is the runbook.

| Component | Version | Notes |
|---|---|---|
| Helm | 4.3.2 | Image `alpine/helm:4.3.2`, pinned by digest, for `make test-chart` only: the version that Argo CD 3.6.4 of the homelab renders with |
| kubeconform | 0.7.0 | Image `ghcr.io/yannh/kubeconform:v0.7.0`, pinned by digest. The schemas of the custom resources come from the [datreeio CRDs catalog](https://github.com/datreeio/CRDs-catalog) at commit `c8d113b`, those of Kubernetes from the `master` of its default location. See [Schema downloads](#schema-downloads) |
| yq | 4.50.1 | Image `mikefarah/yq:4.50.1`, pinned by digest |
| CloudNativePG PostgreSQL | 19.0 | Image `ghcr.io/cloudnative-pg/postgresql:19.0-system-trixie`, pinned by digest. One cluster of the cell, with the role model of development; its psql sets the privileges before the migrations. See [Databases of a cell](#databases-of-a-cell) |
| OpenFGA, Temporal | 0.4.4, 1.10.0 | The official Helm charts, in `deploy/charts/garden-manager/charts`; 1.9.0 of Temporal for `make test-databases`. See [OpenFGA and Temporal of a cell](#openfga-and-temporal-of-a-cell) |
| CloudNativePG | 1.30.2 | Helm chart 0.29.2, that of the homelab, for `make test-databases`. 1.31.0 is out |
| Barman Cloud plugin | 0.16.0 | Helm chart 0.9.0, for `make test-databases`; it needs CloudNativePG 1.30 and cert-manager |
| K3s | 1.36.7 | Image `rancher/k3s:v1.36.7-k3s1`, pinned by digest, for `make test-databases` only: the version of the homelab |
| Argo CD, External Secrets, cert-manager | 3.6.4, 2.15.0, 1.21.3 | Helm charts 10.20.4, 2.15.0 and v1.21.3, those of the homelab, for `make test-databases` |
| Garage | 2.6.0 | Image `dxflrs/garage:v2.6.0`, pinned by digest, the object store of `make test-databases` |

Decisions of the owner:

- **Authorization.** Until OpenFGA (GM-102) and the tenant statuses (GM-107) exist, an explicit interim switch, off by default, lets every check pass with a warning per check, and makes `audit` take every tenant for active. Only a cell without real data turns it on.
- **Images.** The `publish-images` job, the only one with `packages: write`, pushes the prod images of every commit of `main` to the public `ghcr.io/gardenmanager`, tagged with the commit. The values of a cell pin the tag, so a new version is a commit of the GitOps repository.
- **Traces.** Until GM-110 the cell runs a Collector and a `VTSingle` of its own and pushes its metrics to the VictoriaMetrics of the cluster. The runner of the end-to-end test reads the Jaeger API on a route of the cluster's network only. The trace link of `web` points at the owner's Grafana, which the test checks without opening (`OPEN_TRACE_LINK=false`).
- **Databases.** The cell runs its own CloudNativePG, not the shared PostgreSQL 17 of the homelab, for PostgreSQL 19 and the three roles of each database. The homelab cell has no backups.
- **Provider.** The homelab cell has no group gate at Authentik. Its end-to-end runner gets a short-lived API token per run, from a role that may only create users and, through Authentik's initial permissions, set the password of and delete the users it created.

### The chart of a whole cell

Decided by the owner on 2026-12-26 for `GM-100`:

- an umbrella chart with a local library chart for the pods, over a subchart per service or helpers alone;
- `cell.mode` as a rule, a dedicated cell is invite-only, over a preset of sizes and replicas;
- one `mode` for each dependency, `installed` or `expected`; OpenFGA and Temporal refuse `installed` until GM-108 adds it, rather than a simple installer that GM-108 would replace;
- a Valkey of the chart as the installed Redis, since no later story brings one;
- routes of the Gateway API with Traefik as the gateway, whose `Middleware` stays the limit of a client, over standard resources without a limit or a shared `Gateway`;
- the images `identity-worker` and `audit-worker` published by CI for every commit of `main`;
- the installation on a cluster with the slice test is shown by GM-108, not by GM-100.

The implementing session chose: the names of the settings; the JSON schema for the shape of the values and the templates for what is missing, since an error of the schema names a path but not the reason; a PodDisruptionBudget with `maxUnavailable: 1` for each process with more than one replica; the reconcile at 03:27 and the purge of `audit` at minute 37; 256 MB with `volatile-lru` and an append-only file for the Valkey; no cache scope for the prod images of the workers.

- Traefik 3.8.1 takes any `Middleware` of its CRDs as an `ExtensionRef` filter of an `HTTPRoute`, once the provider of its CRDs runs too, and removes headers with the standard `RequestHeaderModifier`. It reads nothing about access logs or tracing from an `HTTPRoute`. Read in its source (`pkg/provider/kubernetes/gateway/httproute.go`), not tried on a cluster.
- The port of a listener has to be that of an entry point of Traefik as its container listens on it.
- Helm 4.3.2 checks the values against `values.schema.json` in `lint` and `template`, before any template runs, and lists every violation with its path. It loads the library chart from `charts/` without a `repository` in `Chart.yaml` and without a lock file.
- RoadRunner 3.5.1 answers `/ready?plugin=temporal` and `/health?plugin=temporal` with 200 about 3 s after the start, and still does while Temporal is away, so its probes restart no worker in an outage. The prod image of `audit-worker` ran so as user 10001 without capabilities, took about 150 MiB idle, and stopped with 0 within 6 s of SIGTERM.
- Valkey 9.2.2 runs as user 10001 on a volume of that group, and `valkey-cli ping` exits with 0 without the password, so the probe reads the answer.
- `docker run` for each call of Helm and yq made `make test-chart` take 100 s and more; one running container of each and `docker exec`, with the sections at the same time, take about 30 s.

### Databases of a cell

Decided by the owner on 2026-12-26 for `GM-103`:

- one CloudNativePG cluster per cell with a `Database` for each service, over a cluster per service: fewer pods and volumes, one backup, and a restore that brings every database to the same time; a restart or a failure then meets every service;
- backups with the Barman Cloud plugin, over the support inside CloudNativePG, which 1.31 is the last release to have, and over a nightly `pg_dump`;
- the privileges and the migrations at every sync, over a job per version: a sync without changes starts the jobs, which run no migration, and takes back a privilege that somebody changed by hand;
- a synchronous standby with `dataDurability: preferred` in a cluster of more than one instance, over `required`, which stops every write without a standby, and over none; without `failoverQuorum`, which makes CloudNativePG refuse a failover that could lose a confirmed change and leaves the cell down instead;
- the restore from the values of the cell, over a manifest by hand;
- no Pooler for now;
- the checks on a K3s of one node in a container, in CI too, rather than on the virtual machines of the mesh spike.

The implementing session chose: `Prune=false` on the `Cluster`, so that a changed name or mode never deletes data; TLS as a condition of `pg_hba`; `max_connections` 200; a restore into a cluster of another name, whose folder in the object store is its name; one file for the privileges, `docker/postgres/privileges.sql`, for development and the chart.

- CloudNativePG 1.30 manages the attributes and passwords of roles (`managed.roles`, continuously), and of a `Database` the owner, extensions, schemas and foreign data wrappers, but no privilege. 1.31 adds `permissions` for a database and a schema, which it applies when the resource changes only; default privileges stay outside. The owner of a database may set all of them itself, also on the schema `public`, which belongs to `pg_database_owner`. Only the revocation of `lo_create()`, `lo_creat()` and `lo_from_bytea()` needs a superuser: `postInitTemplateSQL` does it in `template1`, and a `Database` copies it.
- `initdb` always creates an application database, `app` when none is named. It stays empty, and `pg_hba` keeps every role out. The default queries of the metrics exporter run there, so the revocation of `CONNECT` in the databases of the services does not touch them.
- `spec.cluster` of a `Database` is immutable, so its name holds that of the cluster and a restore creates new ones. The finalizer of a `Database`, which it has with `retain` too, goes only through the primary of its cluster or with the `Cluster`. Argo CD waits for a pruned resource before its next wave, so with the earlier cluster down it would never reach the services: `PruneLast=true` prunes the `Database`s after every other wave.
- The container of the Barman Cloud plugin takes its resources from `instanceSidecarConfiguration` of the `ObjectStore` and has none without it.
- With `ServerSideDiff=true` Argo CD 3.6.4 shows no difference for the `Cluster`, the `Database`s and the `ExternalSecret`s after a sync, without any `ignoreDifferences`.
- Argo CD 3.6.4 knows the health of a `Cluster` and a `Database`, not of a `DatabaseRole`, the resource for a single role that is new in 1.30.
- K3s in a container on a host without `br_netfilter`: pods on one node reach a service, but its answer crosses the bridge without the translation of kube-proxy and is dropped, so DNS times out. `--kube-proxy-arg=masquerade-all=true` sends it back through the node.
- Argo CD reads a `file://` repository from a volume of its repository server. Its server creates the project `default`, so without the server a manifest has to.

### OpenFGA and Temporal of a cell

Decided by the owner on 2026-12-26 for `GM-108`:

- the official Helm charts, over templates of our own, and Temporal 1.10.0 instead of the 1.9 of the story, since it runs the server of development;
- a preshared key for OpenFGA, over tokens of the provider, which would make every permission check depend on it; in a cell only, not in development;
- mutual TLS and a network policy for Temporal, over the policy alone or an authorizer with tokens;
- the store, the model and the namespace come from a job of this story rather than of GM-112, in an image of its own with the scripts of development, over a console command of `identity`;
- the UI of Temporal only with a host, behind the provider, on the network of the cluster and without write actions;
- two pull requests: this one, and one for the whole cell with the slice test, which runs by hand and not in CI.

The implementing session chose: the packages of the charts in the repository, so that a sync downloads nothing and their content is fixed, which `Chart.lock` does not do; the aliases `openfga-server` and `temporal-server`; a ConfigMap for the ids whose data is not in Git, so that the job needs the right to change one ConfigMap only; the store named after the cell; the workloads two sync waves later; `internalEntryPoints` and `internalPort` in place of the settings of the traces, since the UI uses them too; 15 connections for each process of Temporal and for OpenFGA; the 512 shards of the chart, which cannot change later; `clientNamespaces` for a Temporal that cells share; one restart annotation that names the database cluster.

Verified with Argo CD 3.6.4 on K3s 1.36.7, which `make test-databases` pins:

- **The hooks of Helm do not hold.** Read from the charts, and the reason why the way below was taken without trying them: Argo CD maps `pre-install` to `PreSync`, so the schema job of Temporal would run before the `Cluster` of the same Application exists, and `post-install` to `PostSync`, which waits for a healthy OpenFGA, which waits for the migration. Both charts let the job take other annotations: `argocd.argoproj.io/hook: Sync` with a wave after the `Database`s and before the servers. `schema.useHelmHooks: false` turns the hooks of Temporal off, and a `null` in `values.yaml` removes each hook annotation of OpenFGA.
- **The jobs run at every sync and change nothing when the schema is current.** The versions and the number of recorded updates stay the same.
- **A new version of the Temporal chart** brings the schema up first. From 1.9.0 to 1.10.0 the schema of the visibility store goes from 1.14 to 1.15; it was there 9 s before the first pod of the new server.
- **No difference from Git** after a sync, the ConfigMap that the job fills included, with `ServerSideDiff=true`. Argo CD does not create the pods of `helm test` that both charts render.
- Temporal 1.32 and 1.33 do not start as a user that their image does not know: `user: Current requires cgo or $USER set in environment`. `USER` in the environment of the pods is enough.
- `postgres12_pgx` and OpenFGA connect with TLS to the CloudNativePG cluster on PostgreSQL 19.0, without checking its certificate, as the services do. The role owns its database, which is enough for `btree_gin`.
- The chart of Temporal wires the certificate of the frontend, but not the one with which the system workers of the server call it: `server.config.tls.systemWorker`.
- RoadRunner 3.5.1 has no setting that turns TLS off once `.rr.yaml` has a `tls` section, so the chart gives it as `-o temporal.tls.…` options. It loads the certificate of the client again for each connection, and the CA at its start only.
- **External Secrets 2.15.0 replaces an edited Secret** of an `ExternalSecret` with `refreshPolicy: CreatedOnce`: a password written by hand was another generated one within 8 s. So a generated secret changes only by deleting it.
- A `PodDisruptionBudget` whose selector matches the completed pod of a Job allows no disruption, `jobs.batch does not implement the scale subresource`. The migration of OpenFGA has the labels of its server, so the budget leaves out every pod with `batch.kubernetes.io/job-name`.
- The UI of Temporal reads its port from `TEMPORAL_UI_PORT`, which Kubernetes sets to `tcp://…` in every pod beside a Service `temporal-ui`; `enableServiceLinks: false` keeps it out. Seen when a whole cell was installed.
- The UI of Temporal 2.61 checks the signature, the client and the expiry of the ID token at each call when OIDC is configured, and does not start without the provider. Read in its source.
- Helm 4.3.2 warns about `openfga-server.postgresql.image`, a value of the PostgreSQL chart that the chart of OpenFGA carries and that stays off.

| Measured, idle, one replica of each | |
|---|---|
| Memory of `temporal-history` with 512 shards | 201 MiB |
| Of the frontend, matching and worker processes of Temporal | 42 to 47 MiB each |
| Of OpenFGA | 16 MiB |
| Connections of Temporal and of OpenFGA | 25 of at most 60, and 1 of at most 15 |

The K3s of the check enforces no network policy. The one of Temporal was tried by hand on 2026-12-26 in a K3s whose bridge isolates its ports, so that the traffic between pods passes iptables: with pods that carry the labels of the chart, the starter, both workers, the bootstrap and the UI reach port 7233 and no other of Temporal but the metrics, `web` and `identity` only the metrics, and Temporal every port of its own.

Not tried: a renewed certificate and a changed key.

### Surprises

- `docker push` of an image of the containerd image store, whose index carries an attestation manifest, puts every manifest of it to the tag; ghcr.io refused one with 403 and kept only the attestation manifest under the tag. A push of BuildKit (`docker buildx bake --push`) sends the manifests by digest and tags only the index, so `tools/build` pushes the published images itself.
- `docker buildx bake --push` on the definition of `docker compose build --print`, whose every target has the output `type=docker`, adds a second output `type=image,push=true` (`setPushOverride` of Buildx 0.33.0) instead of replacing it. BuildKit runs the exporters of a build at the same time, and each writes the name of the image into the containerd image store with an update and, when the name is missing, a create. BuildKit 0.20.2, which Docker Engine 28.0.4 of the runner embeds, fails the exporter whose create comes second with `image "<name>": already exists`; BuildKit 0.28.0 (Docker Engine 29.3.0) updates again then ([moby/buildkit#6477](https://github.com/moby/buildkit/pull/6477)). `publish-images` failed so on three of the seven pushes to `main` on 2026-12-20, and again when one of them was rerun, mostly when every step came from the cache. A one-step build with Buildx 0.33.0 on `docker:28.0.4-dind` exported twice with `--push` and failed 28 of 60 times; with the output replaced by `type=registry` it exported once and never failed in 60 runs. On `docker:29.10.1-dind` it exported twice with `--push` and never failed in 30 runs. `tools/build` replaces the output of a published image with `--set <service>.output=type=registry`, which `make test-ci` checks with `docker buildx bake --print`.
- Helm 4 follows a symbolic link inside the chart that points elsewhere in the repository, with a warning, and so does Argo CD: `files/topics.csv` and `files/audit-alerts.yaml` link to the catalog and the rules of development.
- A new cell has no `audit.partitions.ahead` until the first run of the hourly CronJob, so `AuditPartitionJobSilent` fired at once on the first sync. The chart runs the job as a hook of every sync before the alerts, and the rule is pending for 10 minutes: VictoriaMetrics shows a sample only 30 s after it arrives.
- The Application of a cell has two sources, so `.status.sync.revision` is empty; `.status.sync.revisions[0]` is the commit of the chart.
- Strimzi copies the labels of the `Kafka` resource, the tracking label of Argo CD included, to the resources it creates; Argo CD leaves them alone, because they have owner references.
- Without a health check of Applications in the parent Application, sync waves of child Applications only order their creation: the Application of a cell waits for the operators by retrying its sync.

### Schema downloads

`make test-chart` has kubeconform download the schemas of the chart from `raw.githubusercontent.com`. On 2026-12-24 two CI runs failed there with `failed downloading schema at … giving up after 3 attempt(s)`, about 3 s after they began, while other schemas of the same run arrived.

- GitHub answered those requests, with a 429 or a 5xx: kubeconform 0.7.0 does not print which. A failed connection adds its cause after `attempt(s):`, and any other status reads `error while downloading schema at … received HTTP status`. GitHub reported no incident for that time.
- kubeconform tries a download three times within 3 s, or after the `Retry-After` of a 429 or 503, and has no setting for it. By the owner's decision for GM-11 the check runs it again after waits of 15, 30, 60 and 120 s, 225 s in all for the whole check, while a schema fails to download and no manifest is invalid. A longer outage fails the check: with no schema at all after about 10 minutes, since kubeconform then retries for each resource, about 48 s a run, so the job has 15 minutes. With a long `Retry-After` on every answer it would run out of them without a report. An invalid manifest and a kind without a schema (404) fail at once.
- `-cache` keeps the schemas for the later tries of a run only. It never keeps a 404, and kubeconform looks for a custom resource at its default location first, so a full cache does not replace the network: without it, 41 of the 64 resources failed.

### Measured

On the homelab, the first sync of a clean namespace took about 2 minutes, in one pass. A chart commit rolled out within 5 minutes, at the next poll of Argo CD, without a command: the sync took 27 s.

## Istio ambient on Cilium

Spike `GM-115`, on 2026-12-26: Istio 1.32.2 in ambient mode on Cilium 1.20.5 and K3s v1.36.7+k3s1, on a throwaway cluster of three Ubuntu 24.04 nodes (kernel 6.8) with the Cilium values, the BGP peering and the Traefik of a cluster configured like ours. `make spike-istio-ambient` builds it, pins the findings below as assertions, but for those marked *seen once*, and removes it; no real cluster was touched. The Confluence page [Service Mesh](https://irrigation-controller.atlassian.net/wiki/spaces/GM/pages/4522004) has the plan of a rollout.

Decisions of the owner:

- **No mesh on the real cluster for now.** It comes up again once a cell holds real data and the chart gives each service a service account of its own, a label on its pods that joins them to the mesh, and databases and Kafka that stay out.
- **Traefik stays outside.** `web` takes plain connections on its port, and a network policy lets only Traefik and the probes in; the calls between the services use mutual TLS. Turned down: Traefik in the mesh, which makes the ingress of every application of the cluster depend on ztunnel, and a gateway of Istio behind Traefik, where the hop from Traefik stays plain all the same, or beside it, which loses the middlewares of Traefik.
- **`bpf.masquerade`** is decided at that time, from a new measurement.
- **The spike.** Virtual machines in one container rather than K3s in containers, whose Cilium would load its programs into the kernel of the host; the published images of the services in small manifests rather than the chart, which has no OpenFGA and Temporal yet; a target that runs by hand rather than a CI job.

### The Cilium settings

`cni.exclusive: false`, `socketLB.hostNamespaceOnly: true` and `bpf.masquerade: false`.

- `cilium upgrade` changes the ConfigMap only. No agent restarts, so nothing is in force until the DaemonSet rolls, and then node by node at whatever restarts an agent first.
- While an agent restarts with the changed `hostNamespaceOnly`, the pods of its node open no connection to the address of a service, DNS included, for about 8 to 13 s. A restart of the agents without a changed setting caused no outage of a second. Open connections survive, and the router keeps its routes through graceful restart, but 0 to 11 % of the new connections of clients outside were reset during a rollout. No other pod restarts.
- `bpf.masquerade: false` also moves the routing on the host from eBPF to the stack (`Host: Legacy` in `cilium-dbg status`). Its effect on the throughput was not measured.
- `cilium upgrade --helm-values` merges onto the stored release: the earlier values file, which has no `socketLB`, leaves `hostNamespaceOnly: true` in place. A rollback spells it out.
- With `bpf.masquerade: true` the probes of pods in the mesh fail, while their traffic passes. `AMBIENT_ENABLE_HOST_PROBE_LOCAL_ROUTE=true` on `istio-cni`, experimental and off by default since 1.32.2, repairs them.
- With `cni.exclusive: true` and a running mesh Cilium throws the plugin of Istio out of `05-cilium.conflist`, Istio then writes it back, and its node agents lose their readiness (both *seen once*).

### Policies

- Under network policies that deny ingress, the probes of a pod in the mesh come from `169.254.7.127`, which Cilium takes for `world`. A rule for `169.254.7.127/32` and one for port 15008 are enough for the probes and the traffic; policies that deny egress need port 15008 as well.
- A rule for port 15008 opens every port of the pod to that peer, since Cilium sees the tunnel only. Ports are then a matter of an `AuthorizationPolicy`.
- `AuthorizationPolicy` of layer 4 tells `web`, `identity`, `audit` and `notification` apart by service account, in one namespace, and exempts the probes. The chart sets no service account, so all pods of a cell would share one identity.
- Services join one at a time through the label `istio.io/dataplane-mode: ambient` on their pods, without a namespace each. A pod that joins or leaves while it runs loses its open connections (*seen once*); a label in the pod template replaces it instead.
- The label on the namespace of a cell also catches its databases and Kafka. The network policy that Strimzi creates has no rule for port 15008, so Kafka goes silent while the `Kafka` and its pod report that they are ready; with such a rule it answers. The Redis of the chart has a network policy without that rule too, which was not tried; it should stay out as well. With STRICT, Strimzi and CloudNativePG, which stay outside, lose their pods as well (*seen once*). `istio.io/dataplane-mode: none` keeps the pods out, through `inheritedMetadata` of the `Cluster` and the pod template of the `Kafka`.
- PostgreSQL, Kafka and Temporal outside the mesh serve pods inside it.

### Traefik

- The label on its namespace takes the running pods in; a call through Traefik failed or waited for up to 1.2 s then. In the mesh it works, passes the address of the client on, also that of the PROXY protocol, and with `nativeLB`. STRICT on its namespace drops every client.
- Without ztunnel, Traefik in the mesh reaches no application, those outside the mesh included.
- A gateway of Istio behind Traefik appends the address of Traefik to `X-Forwarded-For`. One beside it keeps an `X-Forwarded-For` that the client made up, which Traefik drops.

| Path, 400 requests on one connection | p50 | p95 |
|---|---|---|
| Traefik outside, to a pod in the mesh, plain | 1.6 ms | 2.4 ms |
| Traefik in the mesh, to a pod in the mesh | 2.0 ms | 2.8 ms |
| The gateway beside Traefik, to a pod in the mesh | 1.8 ms | 2.5 ms |
| Traefik in the mesh, the gateway, a pod in the mesh | 2.7 ms | 4.7 ms |

The parts of the mesh took, almost idle, about 50 MiB for `istiod`, and on each node 6 MiB for ztunnel and 17 to 40 MiB for `istio-cni`; a replica of the gateway took 29 MiB.

### Failures

- Without the node agent `istio-cni` no new pod starts on the node, in the mesh or outside.
- A rollout of ztunnel causes no outage of a second for new connections, but closes the open ones of the mesh.
- Pods that are still in the mesh when Istio is removed are cut off until they are replaced.
- A worker of the services whose database connection breaks within a transaction, as when ztunnel goes away, may answer 500 from then on, with `There is already an active transaction` (*seen once*). It is a fault of the application, not of the mesh, and `/health/ready` keeps the pod out of its service until a restart.

### Rollback

The policies go first, then the labels, then Istio with its custom resource definitions, those of the Gateway API included unless something else uses them, then the Cilium settings with every key spelled out and a rollout of the agents, then a restart of every workload that holds a connection to a service.

| Step done, since the start | Time |
|---|---|
| The application works with its pods out of the mesh | 8 s |
| Istio is removed | 45 s |
| The Cilium settings are back and the agents rolled | 117 s |
| The workloads are restarted and the application works as before | 153 s |

The runs took 147 to 200 s, the longest on a loaded machine. A cluster with more workloads takes longer for the last step.

The last step reaches beyond the mesh: a connection that any pod opened to the address of a service while `hostNamespaceOnly` was on hangs once it is off, because Cilium no longer translates it. `audit-consumer`, which has no TCP keepalive on its database connection, was still waiting after four minutes (*seen once*); nothing was lost, since the outbox and Kafka kept the events.

## Host tooling

The only software the host needs. The Makefile relies on `docker compose up --wait` and on `--profile '*'`.

| Component | Version | Notes |
|---|---|---|
| Docker Engine | 29.10 | Version the local stack was verified with (`GM-13`); older versions are untested |
| Docker Compose plugin | 5.1 | Same; the standalone `docker-compose` v1 binary is not supported. CI pins 5.1.3 |
| Docker Buildx | 0.33 | `make build` builds through `docker buildx bake`; CI pins 0.33.0 |
| GNU Make | 4.4 | The Makefile uses GNU Make functions |

## Unverified at kickoff

These were not confirmed from an official source and must be checked by the story that first depends on them:

- PostGIS support for PostgreSQL 19
