# syntax=docker/dockerfile:1

# `make` mounts the repository at its host path and runs this image as the host user.
FROM base

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends shellcheck; \
    rm -rf /var/lib/apt/lists/*

COPY qa.ini $PHP_INI_DIR/conf.d/30-qa.ini
# Rector's parallel workers ignore -d options; tools/qa adds this directory through PHP_INI_SCAN_DIR.
COPY rector.ini $PHP_INI_DIR/rector.d/rector.ini

ENTRYPOINT []
CMD ["sh"]
