# syntax=docker/dockerfile:1

# Pins and patches are explained in docs/versions.md.
ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1.14.1-php8.6.0-trixie@sha256:73beb7cdadacdd8bfd1872de5c73ae8c7511a75fd07d98127ec1ac1a4560e9fe

# The commit is release 1.10.26 of pear/pearweb_phars, whose installer installs PEAR 1.10.18.
FROM scratch AS pear
ADD --checksum=sha256:a71349da29f1a6e3f0792695b167e582375a93c70c0e9d35e7c4675697c5f039 \
    https://raw.githubusercontent.com/pear/pearweb_phars/72aa5f771f56aaf826641b21159453f993e44450/install-pear-nozlib.phar /


FROM ${FRANKENPHP_IMAGE} AS base

ENV SERVER_NAME=:8080
EXPOSE 8080

# install-php-extensions downloads PEAR itself only when pecl is missing.
RUN --mount=type=bind,from=pear,source=/install-pear-nozlib.phar,target=/usr/local/src/gm/install-pear-nozlib.phar \
    set -eux; \
    php -n -dshort_open_tag=0 -dopen_basedir= -derror_reporting=1803 -dmemory_limit=-1 \
        /usr/local/src/gm/install-pear-nozlib.phar -d /usr/local/lib/php -b /usr/local/bin; \
    pecl version

RUN set -eux; \
    install-php-extensions \
        intl \
        mbstring \
        pcntl \
        pdo_pgsql \
        sockets \
        opentelemetry-1.5.0 \
        redis-6.4.0RC3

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

# The Xdebug commit is the 3.6.0alpha1 tag.
# The trust store and the Caddy state directories are writable for any uid the container runs as.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git unzip; \
    rm -rf /var/lib/apt/lists/*; \
    install-php-extensions xdebug/xdebug@653e0443683790877b99e4e7a8adedf84b8e298b; \
    cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"; \
    chmod a+rwx /etc/ssl/certs /usr/local/share/ca-certificates /config/caddy /data/caddy

ADD --checksum=sha256:564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de \
    --chmod=0755 \
    https://getcomposer.org/download/2.11.4/composer.phar /usr/local/bin/composer

COPY conf.d/20-app.dev.ini $PHP_INI_DIR/conf.d/
COPY --chmod=0755 dev-entrypoint.sh /usr/local/bin/dev-entrypoint

# ENTRYPOINT resets the inherited CMD.
ENTRYPOINT ["dev-entrypoint"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]


FROM base AS prod

ARG APP_UID=10001

# Removes the build toolchain except gcc-N-base, a libstdc++6 dependency.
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

USER ${APP_UID}:${APP_UID}


# On the upstream image, so that a change of the extensions of base does not compile it again.
FROM ${FRANKENPHP_IMAGE} AS grpc

ADD --checksum=sha256:53f6c04acb54089b625086158cf388fd38320623c0aa131768e8668f6d2d063f \
    https://pecl.php.net/get/grpc-1.86.1.tgz /usr/local/src/gm/

# config.m4 overrides CFLAGS and CXXFLAGS, but not CPPFLAGS.
RUN --mount=type=bind,source=php86-compat.h,target=/usr/local/src/gm/php86-compat.h \
    set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends zlib1g-dev; \
    cd /usr/local/src/gm; \
    tar -xzf grpc-1.86.1.tgz; \
    cd grpc-1.86.1; \
    phpize; \
    CPPFLAGS='-include /usr/local/src/gm/php86-compat.h' ./configure; \
    sed -i '/^C\(XX\)\{0,1\}FLAGS = /s/ -g / /' Makefile; \
    make -j"$(nproc)"; \
    mkdir -p "/worker$(php-config --extension-dir)" "/worker$PHP_INI_DIR/conf.d"; \
    strip -o "/worker$(php-config --extension-dir)/grpc.so" modules/grpc.so; \
    echo 'extension=grpc' > "/worker$PHP_INI_DIR/conf.d/docker-php-ext-grpc.ini"


# What the image of a Temporal worker adds to that of its service: ext-grpc and RoadRunner.
FROM scratch AS worker

COPY --from=grpc /worker/ /
COPY --from=ghcr.io/roadrunner-server/roadrunner:3.5.1@sha256:b278c5b1bb29171f5306ad36bab0c7130ea12fe790ff914b5418a7312a93a4b5 \
    /usr/bin/rr /usr/local/bin/rr
