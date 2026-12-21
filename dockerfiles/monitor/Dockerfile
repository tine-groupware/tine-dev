# Self-contained E2E monitor image for k8s/prod: tests, node_modules and Chrome
# baked in, no mounts. Env vars of the deployment win over the baked-in .env files.
# Built by the CI, see monitor_image in .gitlab-ci.yml (context: tine20 tests/ dir).

ARG APP_VERSION
FROM ghcr.io/tine-groupware/tine-dev/puppeteer:${APP_VERSION}

# The e2e tests + their node dependencies + the exact Chrome version
# pinned by e2etests/package-lock.json. The base image sets
# PUPPETEER_SKIP_DOWNLOAD=true, so npm ci does not download a browser.
COPY e2etests/ /usr/share/tests/e2etests/
RUN cd /usr/share/tests/e2etests \
    && npm ci --no-audit --no-fund \
    && PUPPETEER_CACHE_DIR=/opt/puppeteer npx puppeteer browsers install chrome \
    && rm -rf /root/.npm
# Use the baked-in Chrome for Testing, not the base image's distro chromium
ENV PUPPETEER_CACHE_DIR=/opt/puppeteer
ENV PUPPETEER_EXECUTABLE_PATH=

# /usr/share/tests belongs to root, USER node cannot write the monitor result there
ENV MONITOR_RESULT_FILE=/tmp/tine-e2e-monitor-external-websites/result.json

WORKDIR /usr/share/tests/e2etests

# Unprivileged user (uid 1000)
USER node
