# syntax=docker/dockerfile:1

# FrankenPHP base images of the PHP services (GM-16).
#
#   dev   Xdebug, Composer, Git; php.ini-development; trusts a mounted mkcert root CA
#   prod  no development tooling or compiler; non-root user without capabilities;
#         php.ini-production with OPcache sized for Symfony
#
# Built by `make build` through the frankenphp-dev and frankenphp-prod services in
# compose.yaml, checked by `make test-images`. docs/versions.md records every version
# below and why it is pinned or patched.

# FrankenPHP 1.14.1, PHP 8.6.0 (ZTS), Debian 13 "trixie". Upstream rebuilds the tag
# whenever the official PHP image changes, so the digest pins the exact image.
ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1.14.1-php8.6.0-trixie@sha256:73beb7cdadacdd8bfd1872de5c73ae8c7511a75fd07d98127ec1ac1a4560e9fe

FROM ${FRANKENPHP_IMAGE} AS base

# TLS terminates in front of FrankenPHP: at Traefik locally, at the ingress in
# Kubernetes. An unprivileged port lets prod run without any capability.
ENV SERVER_NAME=:8080
EXPOSE 8080

# Extensions that build on PHP 8.6 as published. intl, mbstring and pdo_pgsql come
# with PHP; the PHP 8.6 images no longer enable mbstring, which PHPUnit requires.
# redis 6.3.0, the latest stable release, does not build on PHP 8.6; 6.4.0RC1 is
# the first release that does, and RC3 the latest.
RUN set -eux; \
    install-php-extensions \
        intl \
        mbstring \
        pdo_pgsql \
        opentelemetry-1.5.0 \
        redis-6.4.0RC3

# rdkafka and protobuf still use C macros that PHP 8.6 removed. They build with a
# header that restores them, force-included for these two builds only. protobuf
# 5.38.0RC1 carries the upstream fix, but the PECL channel kept refusing it at
# random for hours after its release, which made builds fail; 5.37.0 installs
# reliably.
RUN --mount=type=bind,source=php86-compat.h,target=/usr/local/src/gm/php86-compat.h \
    set -eux; \
    CFLAGS='-g -O2 -include /usr/local/src/gm/php86-compat.h' install-php-extensions \
        rdkafka-6.0.5 \
        protobuf-5.37.0

COPY conf.d/10-app.ini $PHP_INI_DIR/conf.d/


FROM base AS dev

ENV XDEBUG_MODE=off \
    COMPOSER_ALLOW_SUPERUSER=1 \
    MKCERT_ROOT_CA=/usr/local/share/mkcert/rootCA.pem

# Xdebug 3.5 refuses PHP 8.6; 3.6.0alpha1 supports it but is not on PECL, so it is
# built from GitHub, pinned to the commit of the 3.6.0alpha1 tag.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git unzip; \
    rm -rf /var/lib/apt/lists/*; \
    install-php-extensions xdebug/xdebug@653e0443683790877b99e4e7a8adedf84b8e298b; \
    cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

# Composer 2.11.4 is a security release that has no composer/composer image yet.
ADD --checksum=sha256:564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de \
    --chmod=0755 \
    https://getcomposer.org/download/2.11.4/composer.phar /usr/local/bin/composer

COPY conf.d/20-app.dev.ini $PHP_INI_DIR/conf.d/
COPY --chmod=0755 dev-entrypoint.sh /usr/local/bin/dev-entrypoint

# Setting ENTRYPOINT clears the inherited CMD, so it is repeated here.
ENTRYPOINT ["dev-entrypoint"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]


FROM base AS prod

ARG APP_UID=10001

# The upstream image keeps the toolchain that builds extensions (PHPIZE_DEPS).
# install-php-extensions marks every package it finds as manually installed, so
# purging PHPIZE_DEPS alone leaves gcc-14, cpp-14 and binutils behind: the
# compiler, preprocessor, assembler and linker packages are purged by name. This
# does not shrink the image, whose lower layers still hold them, but leaves no
# compiler in the running container. gcc-*-base stays: libstdc++6 depends on it.
# `setcap -r` lets the non-root user start frankenphp when Kubernetes drops all
# capabilities; it costs 60 MB, because changing the capability copies the
# binary into this layer.
RUN set -eux; \
    toolchain="$(dpkg-query -W -f '${db:Status-Abbrev} ${Package}\n' \
        'binutils*' 'cpp*' 'gcc*' 'g++*' 'libc6-dev' 'libcrypt-dev' 'linux-libc-dev' \
        'libgcc-*-dev' 'libstdc++-*-dev' 2>/dev/null \
        | awk '$1 == "ii" && $2 !~ /^gcc-[0-9]+-base$/ { print $2 }')"; \
    apt-get purge -y --auto-remove $PHPIZE_DEPS $toolchain; \
    rm -rf /var/lib/apt/lists/*; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    groupadd --gid "$APP_UID" app; \
    useradd --uid "$APP_UID" --gid app --no-create-home --home-dir /nonexistent \
        --shell /usr/sbin/nologin app; \
    setcap -r /usr/local/bin/frankenphp; \
    chown -R app:app /config/caddy /data/caddy

COPY conf.d/20-app.prod.ini $PHP_INI_DIR/conf.d/

# Numeric, so that Kubernetes can verify runAsNonRoot.
USER ${APP_UID}:${APP_UID}
