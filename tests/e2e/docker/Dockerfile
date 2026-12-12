# The runner of the end-to-end suite: PHP of the dev base image, Node.js for the bridge of Playwright PHP,
# Playwright's headless Chromium with its system libraries, and axe-core, which the accessibility checks inject.
FROM node:26.15.0-trixie-slim@sha256:d1bc497dd8ceb2b022365a924f667bca16d1cfe64079911ede70f426a8346818 AS node

RUN npm install --global --no-fund --no-audit --no-update-notifier playwright@1.66.0 axe-core@4.14.1


FROM base

# The bridge of Playwright PHP requires `playwright`, which it finds through NODE_PATH.
ENV NODE_PATH=/usr/local/lib/node_modules \
    PLAYWRIGHT_BROWSERS_PATH=/ms-playwright

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/playwright /usr/local/lib/node_modules/playwright
COPY --from=node /usr/local/lib/node_modules/axe-core /usr/local/lib/node_modules/axe-core

RUN set -eux; \
    node /usr/local/lib/node_modules/playwright/cli.js install --with-deps --only-shell chromium; \
    apt-get install -y --no-install-recommends libnss3-tools; \
    rm -rf /var/lib/apt/lists/*

COPY --chmod=0755 e2e-entrypoint.sh /usr/local/bin/e2e-entrypoint

ENTRYPOINT ["e2e-entrypoint"]
CMD ["php", "vendor/bin/phpunit"]
