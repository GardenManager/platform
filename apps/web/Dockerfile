# syntax=docker/dockerfile:1

# Built from the repository root. The build contexts base-dev and base-prod are the FrankenPHP base images.

ARG TARGETARCH

# The Tailwind CSS standalone binary for glibc; the version and checksums are those of docs/versions.md.
FROM scratch AS tailwind-amd64
ADD --checksum=sha256:e47695cee3f0d90623a91f3939b08bdee610eb5ad99340adff9d4145b284d6cc --chmod=0755 \
    https://github.com/tailwindlabs/tailwindcss/releases/download/v4.3.5/tailwindcss-linux-x64 /tailwindcss

FROM scratch AS tailwind-arm64
ADD --checksum=sha256:ffcd0d21dbd7c605dc12743ff0c0b47debc963c86b399674084c1c8f2c96ecad --chmod=0755 \
    https://github.com/tailwindlabs/tailwindcss/releases/download/v4.3.5/tailwindcss-linux-arm64 /tailwindcss

FROM tailwind-${TARGETARCH} AS tailwind


# Development: the code is bind-mounted and its dependencies are installed by `make up`.
FROM base-dev AS dev

COPY --link --from=tailwind /tailwindcss /usr/local/bin/tailwindcss
WORKDIR /srv/gm/apps/web


FROM base-dev AS vendor

COPY --link --from=tailwind /tailwindcss /usr/local/bin/tailwindcss
WORKDIR /srv/gm/apps/web
ENV APP_ENV=prod \
    COMPOSER_MIRROR_PATH_REPOS=1

COPY --link packages/ /srv/gm/packages/
COPY --link apps/web/composer.json apps/web/composer.lock ./
RUN --mount=type=cache,id=composer,sharing=locked,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-dev --no-autoloader --no-scripts --no-interaction --no-progress

COPY --link apps/web/ ./
RUN set -eux; \
    composer dump-autoload --no-dev --classmap-authoritative; \
    php bin/console tailwind:build --minify; \
    php bin/console asset-map:compile; \
    rm -rf var/tailwind; \
    php bin/console cache:warmup --no-debug


# Serves the compiled assets of public/assets; it has no Tailwind binary.
FROM base-prod AS prod

WORKDIR /app
ENV APP_ENV=prod \
    FRANKENPHP_CONFIG="worker ./public/index.php" \
    CADDY_SERVER_EXTRA_DIRECTIVES="import /app/config/assets.caddyfile"

COPY --link --from=vendor --chown=10001:10001 /srv/gm/apps/web ./
