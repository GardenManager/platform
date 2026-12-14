# syntax=docker/dockerfile:1
FROM base

RUN docker-php-ext-install pcntl

WORKDIR /probe
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/cache \
    COMPOSER_CACHE_DIR=/tmp/cache composer install --no-interaction --no-progress --no-plugins --no-scripts

COPY *.php check.sh ./
ENTRYPOINT ["sh", "check.sh"]
