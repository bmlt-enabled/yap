# The rehearsal's driver (#1685) in a container: what rehearse.sh needs on the
# host, so that only Docker does. Built and run by ../rehearse-in-docker.sh,
# which mounts the checkout; nothing of yap is baked in. Staging, the system
# under test, is ../Dockerfile and does not change.
# Build context: docker/rehearsal/runner/.
FROM composer:2.10 AS composer
FROM node:24-trixie-slim AS node
FROM docker:29-cli AS docker

FROM php:8.3-cli-trixie

# openssl, perl, curl: rehearse.sh itself. git, unzip: Composer. tzdata: the
# host's TZ, which the browser of the admin-ui row follows.
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git openssl perl tzdata unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pcntl pdo_mysql \
    && printf 'memory_limit = -1\n' > "$PHP_INI_DIR/conf.d/zz-rehearsal.ini"

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# The CLI only: it talks to the host's Docker through the mounted socket.
COPY --from=docker /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker /usr/local/libexec/docker/cli-plugins/ /usr/local/libexec/docker/cli-plugins/

# The browser of exactly the @playwright/test that npm ci installs: the wrapper
# passes the version in src/package-lock.json.
ARG PLAYWRIGHT_VERSION
ENV PLAYWRIGHT_BROWSERS_PATH=/ms-playwright
RUN test -n "$PLAYWRIGHT_VERSION" \
    && npx --yes "playwright@$PLAYWRIGHT_VERSION" install --with-deps chromium \
    && chmod -R a+rX /ms-playwright \
    && rm -rf /root/.npm /var/lib/apt/lists/*

# Tool state goes here, not in $HOME, which is the host user's path. DOCKER_HOST
# wins over any context in a Docker config that happens to be mounted.
ENV DOCKER_HOST=unix:///var/run/docker.sock \
    DOCKER_CONFIG=/tmp/docker \
    COMPOSER_HOME=/tmp/composer \
    npm_config_cache=/tmp/npm \
    npm_config_update_notifier=false

COPY entrypoint.sh /usr/local/bin/yap-rehearsal-runner
RUN chmod 0755 /usr/local/bin/yap-rehearsal-runner
ENTRYPOINT ["yap-rehearsal-runner"]
