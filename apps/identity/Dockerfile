# syntax=docker/dockerfile:1

# Built from the repository root. The build contexts base-dev and base-prod are the FrankenPHP base images, and
# base-worker what the image of a Temporal worker adds to them.

# Development: the code is bind-mounted and its dependencies are installed by `make up`.
FROM base-dev AS dev

WORKDIR /srv/gm/apps/identity


FROM dev AS worker-dev

COPY --from=base-worker / /


FROM base-dev AS vendor

WORKDIR /srv/gm/apps/identity
ENV APP_ENV=prod \
    COMPOSER_MIRROR_PATH_REPOS=1

COPY --link packages/ /srv/gm/packages/
COPY --link contracts/events/ /srv/gm/contracts/events/
COPY --link apps/identity/composer.json apps/identity/composer.lock ./
RUN --mount=type=cache,id=composer,sharing=locked,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache composer install --no-dev --no-autoloader --no-scripts --no-interaction --no-progress

COPY --link apps/identity/ ./
RUN set -eux; \
    composer dump-autoload --no-dev --classmap-authoritative; \
    php bin/console cache:warmup --no-debug


FROM base-prod AS prod

WORKDIR /app
ENV APP_ENV=prod \
    FRANKENPHP_CONFIG="worker ./public/index.php"

COPY --link --from=vendor --chown=10001:10001 /srv/gm/apps/identity ./
# Where %kernel.project_dir%/../../contracts/events leads from /app.
COPY --link --from=vendor /srv/gm/contracts/events /contracts/events


FROM prod AS worker

COPY --from=base-worker / /
HEALTHCHECK --interval=5s --timeout=3s --start-period=30s --start-interval=1s \
    CMD ["curl", "-fsS", "http://127.0.0.1:2114/health?plugin=temporal"]
CMD ["rr", "serve", "--silent"]
